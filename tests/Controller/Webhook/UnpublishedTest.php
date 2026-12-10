<?php

declare(strict_types=1);

namespace Elgentos\PrismicIO\Controller\Webhook;

use Elgentos\PrismicIO\Api\ConfigurationInterface;
use Elgentos\PrismicIO\Exception\ApiUnavailableException;
use Elgentos\PrismicIO\Model\Api;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Prismic\Api as PrismicApi;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * An unpublished document can no longer be fetched, so the webhook compares the rewrites the module
 * created with the documents that are still published. A failing API must never remove rewrites.
 */
class UnpublishedTest extends TestCase
{
    private const STORE_ID = 1;

    private const OTHER_STORE_ID = 2;

    /** @var mixed[] */
    private array $payload = ['documents' => ['XyZ123']];

    /** @var array<int, StoreInterface> */
    private array $stores;

    private StoreInterface $currentStore;

    /** @var array<int, array<int, string[]>> Published type and uid pairs per store id */
    private array $publishedDocuments = [];

    /** @var array<int, mixed[]> Query options per call */
    private array $queries = [];

    private UrlFinderInterface&MockObject $urlFinder;

    private UrlPersistInterface&MockObject $urlPersist;

    private PrismicApi&MockObject $prismicApi;

    private LoggerInterface&MockObject $logger;

    private Json&MockObject $result;

    private Unpublished $controller;

    protected function setUp(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getContent')->willReturnCallback(fn (): string => (string) json_encode($this->payload));

        $this->result = $this->createMock(Json::class);
        $this->result->method('setData')->willReturnSelf();
        $this->result->method('setHttpResponseCode')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($this->result);

        $this->stores = [
            self::STORE_ID => $this->createStore(self::STORE_ID, 'default'),
            self::OTHER_STORE_ID => $this->createStore(self::OTHER_STORE_ID, 'other')
        ];
        $this->currentStore = $this->stores[self::STORE_ID];

        $this->prismicApi = $this->createMock(PrismicApi::class);
        $apiFactory = $this->createMock(Api::class);
        $apiFactory->method('create')->willReturn($this->prismicApi);

        $this->urlFinder = $this->createMock(UrlFinderInterface::class);
        $this->urlPersist = $this->createMock(UrlPersistInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->controller = new Unpublished(
            $request,
            $resultFactory,
            $this->urlFinder,
            $this->urlPersist,
            $this->createConfiguration(),
            $this->createStoreManager(),
            $apiFactory,
            $this->logger
        );
    }

    public function testTheRewriteOfAnUnpublishedDocumentIsDeleted(): void
    {
        $this->givenUrlRewrites([
            $this->createUrlRewrite(10, 'landing_page', 'about-us'),
            $this->createUrlRewrite(11, 'landing_page', 'contact')
        ]);
        $this->givenPublishedDocuments(self::STORE_ID, [['landing_page', 'contact']]);

        $this->urlPersist->expects($this->once())
            ->method('deleteByData')
            ->with([UrlRewrite::URL_REWRITE_ID => [10]]);
        $this->logger->expects($this->once())
            ->method('info')
            ->with($this->stringContains('"about-us"'));
        $this->result->expects($this->once())->method('setData')->with(['success' => true]);

        $this->controller->execute();
    }

    public function testTheRewriteOfAPublishedDocumentIsKept(): void
    {
        $this->givenUrlRewrites([$this->createUrlRewrite(10, 'landing_page', 'about-us')]);
        $this->givenPublishedDocuments(self::STORE_ID, [['landing_page', 'about-us']]);

        $this->urlPersist->expects($this->never())->method('deleteByData');
        $this->result->expects($this->once())->method('setData')->with(['success' => true]);

        $this->controller->execute();
    }

    public function testNothingIsDeletedWhenTheApiFails(): void
    {
        $this->givenUrlRewrites([$this->createUrlRewrite(10, 'landing_page', 'about-us')]);
        $this->prismicApi->method('query')->willThrowException(new ApiUnavailableException('Timeout'));

        $this->urlPersist->expects($this->never())->method('deleteByData');
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('Timeout'));
        $this->result->expects($this->once())->method('setHttpResponseCode')->with(500);
        $this->result->expects($this->once())->method('setData')->with(['success' => false]);

        $this->controller->execute();

        $this->assertSame($this->stores[self::STORE_ID], $this->currentStore, 'The current store is restored');
    }

    public function testNothingIsDeletedWhenTheApiReturnsNoDocuments(): void
    {
        $this->givenUrlRewrites([$this->createUrlRewrite(10, 'landing_page', 'about-us')]);
        $this->givenPublishedDocuments(self::STORE_ID, []);

        $this->urlPersist->expects($this->never())->method('deleteByData');
        $this->result->expects($this->once())->method('setHttpResponseCode')->with(500);

        $this->controller->execute();
    }

    public function testRewritesOfAnotherTypeOrAnotherStoreAreKept(): void
    {
        $this->givenUrlRewrites(
            [
                $this->createUrlRewrite(10, 'landing_page', 'about-us'),
                $this->createUrlRewrite(11, 'blog_post', 'about-us'),
                $this->createUrlRewrite(12, 'landing_page', 'sale', self::STORE_ID, 'catalog/category/view/id/3'),
                $this->createUrlRewrite(13, 'landing_page', 'about-us', self::OTHER_STORE_ID)
            ],
            [self::STORE_ID, self::OTHER_STORE_ID]
        );
        $this->givenPublishedDocuments(self::STORE_ID, [['landing_page', 'contact']]);
        $this->givenPublishedDocuments(self::OTHER_STORE_ID, [['landing_page', 'about-us']]);

        $this->urlPersist->expects($this->once())
            ->method('deleteByData')
            ->with([UrlRewrite::URL_REWRITE_ID => [10]]);

        $this->controller->execute();
    }

    public function testAFailingStoreDoesNotBlockTheCleanUpOfAnotherStore(): void
    {
        $this->givenUrlRewrites(
            [
                $this->createUrlRewrite(10, 'landing_page', 'about-us'),
                $this->createUrlRewrite(11, 'landing_page', 'about-us', self::OTHER_STORE_ID)
            ],
            [self::STORE_ID, self::OTHER_STORE_ID]
        );
        $this->givenPublishedDocuments(self::STORE_ID, []);
        $this->givenPublishedDocuments(self::OTHER_STORE_ID, [['landing_page', 'contact']]);

        $this->urlPersist->expects($this->once())
            ->method('deleteByData')
            ->with([UrlRewrite::URL_REWRITE_ID => [11]]);
        $this->result->expects($this->once())->method('setHttpResponseCode')->with(500);
        $this->result->expects($this->once())->method('setData')->with(['success' => false]);

        $this->controller->execute();
    }

    public function testOnlyStoresOfTheRepositoryInThePayloadAreCheckedAtItsMasterRef(): void
    {
        $this->payload += ['domain' => 'shop-uk', 'masterRef' => 'fresh-ref'];
        $this->givenUrlRewrites(
            [$this->createUrlRewrite(11, 'landing_page', 'about-us', self::OTHER_STORE_ID)],
            [self::OTHER_STORE_ID]
        );
        $this->givenPublishedDocuments(self::OTHER_STORE_ID, [['landing_page', 'contact']]);

        $this->urlPersist->expects($this->once())
            ->method('deleteByData')
            ->with([UrlRewrite::URL_REWRITE_ID => [11]]);

        $this->controller->execute();

        $this->assertSame('fresh-ref', $this->queries[0]['ref'] ?? null);
        $this->assertSame('en-gb', $this->queries[0]['lang'] ?? null);
    }

    public function testAllPagesOfPublishedDocumentsAreRead(): void
    {
        $this->givenUrlRewrites([
            $this->createUrlRewrite(10, 'landing_page', 'about-us'),
            $this->createUrlRewrite(11, 'landing_page', 'contact')
        ]);
        $this->prismicApi->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls(
                $this->createResponse([['landing_page', 'home']], 2),
                $this->createResponse([['landing_page', 'contact']], 2)
            );

        $this->urlPersist->expects($this->once())
            ->method('deleteByData')
            ->with([UrlRewrite::URL_REWRITE_ID => [10]]);

        $this->controller->execute();
    }

    /**
     * @param UrlRewrite[] $urlRewrites
     * @param int[] $storeIds Store views the rewrites are looked up for
     */
    private function givenUrlRewrites(array $urlRewrites, array $storeIds = [self::STORE_ID, self::OTHER_STORE_ID]): void
    {
        $this->urlFinder->expects($this->once())
            ->method('findAllByData')
            ->with([UrlRewrite::ENTITY_TYPE => 'custom', UrlRewrite::STORE_ID => $storeIds])
            ->willReturn($urlRewrites);
    }

    /**
     * @param int $storeId
     * @param array<int, string[]> $documents Pairs of type and uid
     */
    private function givenPublishedDocuments(int $storeId, array $documents): void
    {
        $this->publishedDocuments[$storeId] = $documents;
        $this->prismicApi->method('query')->willReturnCallback(
            function (array $predicates, array $options): stdClass {
                $this->queries[] = $options;

                $storeId = (int) $this->currentStore->getId();

                return $this->createResponse($this->publishedDocuments[$storeId] ?? [], 1);
            }
        );
    }

    /**
     * @param array<int, string[]> $documents Pairs of type and uid
     * @param int $totalPages
     * @return stdClass
     */
    private function createResponse(array $documents, int $totalPages): stdClass
    {
        return (object) [
            'results' => array_map(
                fn (array $document): stdClass => (object) ['type' => $document[0], 'uid' => $document[1]],
                $documents
            ),
            'total_pages' => $totalPages
        ];
    }

    private function createUrlRewrite(
        int $id,
        string $type,
        string $uid,
        int $storeId = self::STORE_ID,
        ?string $targetPath = null
    ): UrlRewrite {
        return new UrlRewrite([
            UrlRewrite::URL_REWRITE_ID => $id,
            UrlRewrite::ENTITY_TYPE => 'custom',
            UrlRewrite::REQUEST_PATH => $uid,
            UrlRewrite::TARGET_PATH => $targetPath ?? sprintf('prismicio/direct/page/type/%s/uid/%s', $type, $uid),
            UrlRewrite::STORE_ID => $storeId
        ], new JsonSerializer());
    }

    private function createStore(int $id, string $code): StoreInterface&MockObject
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);

        return $store;
    }

    private function createStoreManager(): StoreManagerInterface&MockObject
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($this->stores);
        $storeManager->method('getStore')->willReturnCallback(
            fn (?int $storeId = null): StoreInterface => $this->stores[$storeId] ?? $this->currentStore
        );
        $storeManager->method('setCurrentStore')->willReturnCallback(
            function (StoreInterface $store): void {
                $this->currentStore = $store;
            }
        );

        return $storeManager;
    }

    private function createConfiguration(): ConfigurationInterface&MockObject
    {
        $byStore = fn (string $default, string $other): callable
            => fn (StoreInterface $store): string => $store->getId() === self::OTHER_STORE_ID ? $other : $default;

        $configuration = $this->createMock(ConfigurationInterface::class);
        $configuration->method('getWebhookSecret')->willReturn('');
        $configuration->method('getApiEnabled')->willReturn(true);
        $configuration->method('getUrlRewriteContentTypes')->willReturn(['landing_page']);
        $configuration->method('getContentLanguage')->willReturnCallback($byStore('en-us', 'en-gb'));
        $configuration->method('getApiEndpoint')->willReturnCallback(
            $byStore('https://shop.cdn.prismic.io/api/v2', 'https://shop-uk.cdn.prismic.io/api/v2')
        );

        return $configuration;
    }
}
