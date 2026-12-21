<?php

/**
 * Copyright Elgentos BV. All rights reserved.
 * https://www.elgentos.nl/
 */

declare(strict_types=1);

namespace Elgentos\PrismicIO\Controller\Webhook;

use Elgentos\PrismicIO\Api\ConfigurationInterface;
use Elgentos\PrismicIO\Model\Api;
use Exception;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewriteCollectionFactory;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Model\UrlRewrite;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite as UrlRewriteData;
use Prismic\Api as PrismicApi;
use Prismic\Predicates;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

/**
 * An unpublished document is no longer served by the Prismic API, so it cannot be looked up by its id.
 * Instead, every rewrite the module created is checked against the documents that are still published.
 */
class Unpublished implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Url::createUrlRewrite() points every rewrite it creates to this route
     */
    private const TARGET_PATH_PREFIX = 'prismicio/direct/page/type/';

    private const TARGET_PATH_PATTERN = '#^prismicio/direct/page/type/(?<type>[^/]+)/uid/(?<uid>[^/]+)$#';

    private const ENTITY_TYPE_CUSTOM = 'custom';

    /**
     * Largest page size the Prismic API accepts
     */
    private const PAGE_SIZE = 100;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly ResultFactory $resultFactory,
        private readonly UrlRewriteCollectionFactory $urlRewriteCollectionFactory,
        private readonly UrlPersistInterface $urlPersist,
        private readonly ConfigurationInterface $configuration,
        private readonly StoreManagerInterface $storeManager,
        private readonly Api $apiFactory,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ?ResultInterface
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        $payload = json_decode($this->request->getContent() ?? '', true);

        if (!$payload) {
            return $result->setData([
                'success' => true
            ]);
        }

        if (!$this->protectRoute($payload)) {
            return null;
        }

        if (empty($payload['documents'])) {
            return $result->setData([
                'success' => true
            ]);
        }

        $success = $this->cleanUpUrlRewrites($payload);
        if (!$success) {
            $result->setHttpResponseCode(500);
        }

        return $result->setData([
            'success' => $success
        ]);
    }

    public function createCsrfValidationException(
        RequestInterface $request
    ): ?InvalidRequestException {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * Each store view is only compared with its own published documents, so a failing store view is skipped alone
     *
     * @param mixed[] $payload
     * @return bool False when a store view could not be cleaned up
     */
    private function cleanUpUrlRewrites(array $payload): bool
    {
        $repository = $this->getPayloadString($payload, 'domain');

        // The cached master ref can predate the unpublish, the payload carries the ref of the repository that changed
        $masterRef = $repository !== null ? $this->getPayloadString($payload, 'masterRef') : null;
        $queryOptions = array_filter(['ref' => $masterRef]);

        $success = true;
        foreach ($this->findModuleUrlRewritesByStore($repository) as $storeId => $urlRewrites) {
            $success = $this->cleanUpStore($this->storeManager->getStore($storeId), $urlRewrites, $queryOptions)
                && $success;
        }

        return $success;
    }

    /**
     * @param StoreInterface $store
     * @param UrlRewrite[] $urlRewrites
     * @param array<string, string> $queryOptions
     * @return bool
     */
    private function cleanUpStore(StoreInterface $store, array $urlRewrites, array $queryOptions): bool
    {
        try {
            $publishedDocuments = $this->getPublishedDocuments($store, $queryOptions);
            $this->deleteUrlRewrites(array_filter(
                $urlRewrites,
                fn (UrlRewrite $urlRewrite): bool => !isset($publishedDocuments[$this->getDocumentKey($urlRewrite)])
            ));
        } catch (Exception $exception) {
            // Deleting on an incomplete set of published documents would remove rewrites of live pages
            $this->logger->error(sprintf(
                'Prismic unpublished webhook: no url rewrites deleted for store "%s", %s',
                $store->getCode(),
                $exception->getMessage()
            ));

            return false;
        }

        return true;
    }

    /**
     * Rewrites created by Url::createUrlRewrite() for the content types of each store view
     *
     * @param string|null $repository
     * @return array<int, UrlRewrite[]>
     */
    private function findModuleUrlRewritesByStore(?string $repository): array
    {
        $contentTypesByStore = $this->getUrlRewriteContentTypesByStore($repository);
        if (!$contentTypesByStore) {
            return [];
        }

        // Filtering on the target path in the query keeps other custom rewrites, such as redirects, out of memory
        $collection = $this->urlRewriteCollectionFactory->create()
            ->addFieldToSelect([
                UrlRewriteData::URL_REWRITE_ID,
                UrlRewriteData::REQUEST_PATH,
                UrlRewriteData::TARGET_PATH,
                UrlRewriteData::STORE_ID
            ])
            ->addFieldToFilter(UrlRewriteData::ENTITY_TYPE, self::ENTITY_TYPE_CUSTOM)
            ->addFieldToFilter(UrlRewriteData::STORE_ID, ['in' => array_keys($contentTypesByStore)])
            ->addFieldToFilter(UrlRewriteData::TARGET_PATH, ['like' => self::TARGET_PATH_PREFIX . '%']);

        $urlRewrites = array_filter(
            $collection->getItems(),
            fn (UrlRewrite $urlRewrite): bool => $this->isModuleUrlRewrite($urlRewrite, $contentTypesByStore)
        );

        $urlRewritesByStore = [];
        foreach ($urlRewrites as $urlRewrite) {
            $urlRewritesByStore[(int) $urlRewrite->getStoreId()][] = $urlRewrite;
        }

        return $urlRewritesByStore;
    }

    /**
     * @param UrlRewrite $urlRewrite
     * @param array<int, string[]> $contentTypesByStore
     * @return bool
     */
    private function isModuleUrlRewrite(UrlRewrite $urlRewrite, array $contentTypesByStore): bool
    {
        $contentType = $this->matchTargetPath($urlRewrite)['type'] ?? null;

        return in_array($contentType, $contentTypesByStore[(int) $urlRewrite->getStoreId()] ?? [], true);
    }

    /**
     * @param string|null $repository Only store views connected to this repository, all when null
     * @return array<int, string[]>
     */
    private function getUrlRewriteContentTypesByStore(?string $repository): array
    {
        $stores = array_filter(
            $this->storeManager->getStores(),
            fn (StoreInterface $store): bool => $this->isManagedStore($store, $repository)
        );

        $contentTypesByStore = [];
        foreach ($stores as $store) {
            $contentTypesByStore[(int) $store->getId()] = $this->configuration->getUrlRewriteContentTypes($store);
        }

        return $contentTypesByStore;
    }

    private function isManagedStore(StoreInterface $store, ?string $repository): bool
    {
        $hasContentTypes = (bool) $this->configuration->getUrlRewriteContentTypes($store);
        $isConnectedToRepository = $repository === null || $this->getRepositoryName($store) === $repository;

        return $hasContentTypes && $isConnectedToRepository && $this->configuration->getApiEnabled($store);
    }

    /**
     * The repository name is the first part of the endpoint host, as in https://{name}.cdn.prismic.io/api/v2
     *
     * @param StoreInterface $store
     * @return string
     */
    private function getRepositoryName(StoreInterface $store): string
    {
        $host = (string) parse_url($this->configuration->getApiEndpoint($store), PHP_URL_HOST);

        return explode('.', $host)[0];
    }

    /**
     * @param StoreInterface $store
     * @param array<string, string> $queryOptions
     * @return array<string, true> Keyed by type and uid, see getDocumentKey()
     * @throws Exception
     */
    private function getPublishedDocuments(StoreInterface $store, array $queryOptions): array
    {
        $currentStore = $this->storeManager->getStore();

        // Api::create() connects to the repository of the current store, a store view can have a repository of its own
        $this->storeManager->setCurrentStore($store);
        try {
            $publishedDocuments = $this->queryPublishedDocuments(
                $this->apiFactory->create(),
                $this->configuration->getUrlRewriteContentTypes($store),
                [...$queryOptions, 'lang' => $this->configuration->getContentLanguage($store)]
            );
        } finally {
            $this->storeManager->setCurrentStore($currentStore);
        }

        if (!$publishedDocuments) {
            throw new RuntimeException('Prismic returned no published documents');
        }

        return $publishedDocuments;
    }

    /**
     * @param PrismicApi $api
     * @param string[] $contentTypes
     * @param array<string, string> $queryOptions
     * @return array<string, true>
     */
    private function queryPublishedDocuments(PrismicApi $api, array $contentTypes, array $queryOptions): array
    {
        // The uid is part of the document metadata, fetching a single field leaves out the content
        $fetch = implode(',', array_map(fn (string $contentType): string => $contentType . '.uid', $contentTypes));

        $documentKeys = [];
        $page = 1;
        do {
            $response = $api->query(
                [Predicates::any('document.type', $contentTypes)],
                [...$queryOptions, 'fetch' => $fetch, 'pageSize' => self::PAGE_SIZE, 'page' => $page]
            );

            $documentKeys[] = array_map(
                fn (stdClass $document): string => $document->type . '/' . ($document->uid ?? ''),
                $response->results ?? []
            );
        } while ($page++ < (int) ($response->total_pages ?? 0));

        return array_fill_keys(array_merge(...$documentKeys), true);
    }

    /**
     * @param UrlRewrite[] $urlRewrites
     * @return void
     */
    private function deleteUrlRewrites(array $urlRewrites): void
    {
        if (!$urlRewrites) {
            return;
        }

        $this->urlPersist->deleteByData([
            UrlRewriteData::URL_REWRITE_ID => array_map(
                fn (UrlRewrite $urlRewrite): int => (int) $urlRewrite->getUrlRewriteId(),
                array_values($urlRewrites)
            )
        ]);

        foreach ($urlRewrites as $urlRewrite) {
            $this->logger->info(sprintf(
                'Prismic unpublished webhook: deleted url rewrite "%s" of store %d',
                $urlRewrite->getRequestPath(),
                $urlRewrite->getStoreId()
            ));
        }
    }

    private function getDocumentKey(UrlRewrite $urlRewrite): string
    {
        $match = $this->matchTargetPath($urlRewrite);

        return $match['type'] . '/' . $match['uid'];
    }

    /**
     * @param UrlRewrite $urlRewrite
     * @return array<int|string, string> Holds the type and uid, empty when the module did not create the rewrite
     */
    private function matchTargetPath(UrlRewrite $urlRewrite): array
    {
        preg_match(self::TARGET_PATH_PATTERN, (string) $urlRewrite->getTargetPath(), $match);

        return $match;
    }

    /**
     * @param mixed[] $payload
     * @param string $key
     * @return string|null
     */
    private function getPayloadString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function protectRoute(array $payload): bool
    {
        $accessToken = $this->configuration->getWebhookSecret($this->storeManager->getStore());

        // An empty secret means no authentication, as documented in the system configuration
        if ($accessToken === '') {
            return true;
        }

        $secret = $payload['secret'] ?? '';

        return is_string($secret) && hash_equals($accessToken, $secret);
    }
}
