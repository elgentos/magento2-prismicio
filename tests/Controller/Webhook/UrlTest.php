<?php

declare(strict_types=1);

namespace Elgentos\PrismicIO\Controller\Webhook;

use Elgentos\PrismicIO\Api\ConfigurationInterface;
use Elgentos\PrismicIO\Exception\ApiUnavailableException;
use Elgentos\PrismicIO\Helper\GetStoreView;
use Elgentos\PrismicIO\Model\Api;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewrite as UrlRewriteResource;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Model\UrlRewrite;
use Magento\UrlRewrite\Model\UrlRewriteFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Prismic\Api as PrismicApi;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * A document that cannot be fetched, because it is not available yet or the API fails, must not stop the
 * other documents of the webhook and is fetched again.
 */
class UrlTest extends TestCase
{
    private Api&MockObject $apiFactory;

    private PrismicApi&MockObject $prismicApi;

    private LoggerInterface&MockObject $logger;

    /** @var string[] Request paths of the saved rewrites */
    private array $savedRequestPaths = [];

    private Url $controller;

    protected function setUp(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getContent')->willReturn((string) json_encode(['documents' => ['doc-a', 'doc-b']]));

        $result = $this->createMock(Json::class);
        $result->method('setData')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($result);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $getStoreView = $this->createMock(GetStoreView::class);
        $getStoreView->method('getCurrentStoreView')->willReturn($store);

        $configuration = $this->createMock(ConfigurationInterface::class);
        $configuration->method('getWebhookSecret')->willReturn('');
        $configuration->method('getUrlRewriteContentTypes')->willReturn(['landing_page']);

        $this->prismicApi = $this->createMock(PrismicApi::class);
        $this->apiFactory = $this->createMock(Api::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $urlRewriteResource = $this->createMock(UrlRewriteResource::class);
        $urlRewriteResource->method('save')->willReturnCallback(
            function (UrlRewrite $urlRewrite) use ($urlRewriteResource): UrlRewriteResource {
                $this->savedRequestPaths[] = $urlRewrite->getRequestPath();

                return $urlRewriteResource;
            }
        );

        $this->controller = new Url(
            $request,
            $configuration,
            $storeManager,
            $this->apiFactory,
            $resultFactory,
            $this->createMock(UrlFinderInterface::class),
            $this->createUrlRewriteFactory(),
            $this->createMock(UrlPersistInterface::class),
            $urlRewriteResource,
            $this->logger,
            $getStoreView,
            [0]
        );
    }

    public function testADocumentThatFailsIsRetriedWithoutStoppingTheOthers(): void
    {
        $this->apiFactory->method('create')->willReturn($this->prismicApi);

        $attempts = [];
        $this->prismicApi->method('getByID')->willReturnCallback(
            function (string $documentId) use (&$attempts): stdClass {
                $attempts[$documentId] = ($attempts[$documentId] ?? 0) + 1;
                if ($documentId === 'doc-a' && $attempts[$documentId] === 1) {
                    throw new ApiUnavailableException('Timeout');
                }

                return $this->createDocument($documentId);
            }
        );

        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('"doc-a"'));

        $this->controller->execute();

        $this->assertSame(['doc-a' => 2, 'doc-b' => 1], $attempts);
        $this->assertEqualsCanonicalizing(['doc-a', 'doc-b'], $this->savedRequestPaths);
    }

    public function testAnUnavailableApiIsRetried(): void
    {
        $this->apiFactory->expects($this->exactly(2))
            ->method('create')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new ApiUnavailableException('The Prismic API failed recently')),
                $this->prismicApi
            );
        $this->prismicApi->method('getByID')->willReturnCallback(
            fn (string $documentId): stdClass => $this->createDocument($documentId)
        );

        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('API unavailable'));

        $this->controller->execute();

        $this->assertEqualsCanonicalizing(['doc-a', 'doc-b'], $this->savedRequestPaths);
    }

    private function createDocument(string $uid): stdClass
    {
        return (object) ['type' => 'landing_page', 'uid' => $uid, 'lang' => 'en-us'];
    }

    /**
     * The factory is generated by Magento, so it only exists in an installed shop
     *
     * @return MockObject
     */
    private function createUrlRewriteFactory(): MockObject
    {
        // setMethods() works whether or not the class exists, onlyMethods() and addMethods() need one or the other
        $factory = $this->getMockBuilder(UrlRewriteFactory::class)
            ->disableOriginalConstructor()
            ->setMethods(['create'])
            ->getMock();
        $factory->method('create')->willReturnCallback(
            fn (): UrlRewrite => $this->getMockBuilder(UrlRewrite::class)
                ->disableOriginalConstructor()
                ->onlyMethods([])
                ->getMock()
        );

        return $factory;
    }
}
