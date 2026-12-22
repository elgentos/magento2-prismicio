<?php

declare(strict_types=1);

namespace Elgentos\PrismicIO\Model\ItemProvider;

use Elgentos\PrismicIO\Api\ConfigurationInterface;
use Elgentos\PrismicIO\Model\Api;
use Elgentos\PrismicIO\ViewModel\LinkResolver;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sitemap\Model\SitemapItem;
use Magento\Sitemap\Model\SitemapItemFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Prismic\Api as PrismicApi;
use Prismic\Predicates;
use stdClass;

class PrismicPagesTest extends TestCase
{
    public function testFallbackPagesAreIncludedWithoutTranslatedDuplicates(): void
    {
        $local = $this->document('NL-A', 'translated-nl', 'nl-nl', ['EN-A']);
        $translated = $this->document('EN-A', 'translated-en', 'en-gb', ['NL-A']);
        $fallback = [
            $translated,
            $this->document('EN-B', 'fallback-b', 'en-gb'),
            $this->document('EN-C', 'fallback-c', 'en-gb'),
            $this->document('EN-D', 'fallback-d', 'en-gb')
        ];
        $provider = $this->provider(['nl-nl' => [$local], 'en-gb' => $fallback], 'en-gb');

        foreach ([1, 2] as $storeId) {
            $items = $provider->getItems($storeId);
            self::assertSame(
                ['translated-nl', 'fallback-b', 'fallback-c', 'fallback-d'],
                array_map(static fn(SitemapItem $item) => $item->getUrl(), $items)
            );
            foreach ($items as $item) {
                self::assertSame('0.5', $item->getPriority());
                self::assertSame('daily', $item->getChangeFrequency());
                self::assertSame('2026-01-01T00:00:00+0000', $item->getUpdatedAt());
            }
        }
    }

    public function testDisabledFallbackOnlyQueriesPrimaryLanguage(): void
    {
        $provider = $this->provider(['nl-nl' => [$this->document('NL-A', 'local', 'nl-nl')]]);
        self::assertSame('local', $provider->getItems(1)[0]->getUrl());
    }

    public function testFallbackEqualToPrimaryLanguageDoesNotDuplicateItems(): void
    {
        $provider = $this->provider(['nl-nl' => [$this->document('NL-A', 'local', 'nl-nl')]], 'nl-nl');
        self::assertCount(1, $provider->getItems(1));
    }

    public function testEmptyPrimaryLanguageIncludesFallback(): void
    {
        $provider = $this->provider([
            'nl-nl' => [],
            'en-gb' => [$this->document('EN-B', 'fallback-b', 'en-gb')]
        ], 'en-gb');
        self::assertSame(['fallback-b'], array_map(
            static fn(SitemapItem $item) => $item->getUrl(),
            $provider->getItems(1)
        ));
    }

    public function testEmptyFallbackKeepsPrimaryDocuments(): void
    {
        $provider = $this->provider([
            'nl-nl' => [$this->document('NL-A', 'local', 'nl-nl')],
            'en-gb' => []
        ], 'en-gb');
        self::assertSame('local', $provider->getItems(1)[0]->getUrl());
    }

    public function testTranslationOnLaterPrimaryPageWins(): void
    {
        $provider = $this->provider([
            'nl-nl' => [
                $this->document('NL-B', 'local-b', 'nl-nl'),
                $this->document('NL-C', 'local-c', 'nl-nl'),
                $this->document('NL-A', 'local-a', 'nl-nl', ['EN-A'])
            ],
            'en-gb' => [$this->document('EN-A', 'translated-en', 'en-gb', ['NL-A'])]
        ], 'en-gb');
        self::assertSame(['local-b', 'local-c', 'local-a'], array_map(
            static fn(SitemapItem $item) => $item->getUrl(),
            $provider->getItems(1)
        ));
    }

    public function testSitemapFilterAppliesToFallbackDocuments(): void
    {
        $provider = $this->provider([
            'nl-nl' => [$this->document('NL-A', 'local', 'nl-nl')],
            'en-gb' => [
                $this->document('EN-B', 'excluded', 'en-gb'),
                $this->document('EN-C', 'fallback-c', 'en-gb')
            ]
        ], 'en-gb', ['excluded']);
        self::assertSame(['local', 'fallback-c'], array_map(
            static fn(SitemapItem $item) => $item->getUrl(),
            $provider->getItems(1)
        ));
    }

    public function testWildcardPrimaryWithoutFallbackKeepsAllTranslations(): void
    {
        $provider = $this->provider([
            '*' => [
                $this->document('NL-A', 'translated-nl', 'nl-nl', ['EN-A']),
                $this->document('EN-A', 'translated-en', 'en-gb', ['NL-A'])
            ]
        ], null, [], '*');

        self::assertSame(['translated-nl', 'translated-en'], array_map(
            static fn(SitemapItem $item) => $item->getUrl(),
            $provider->getItems(1)
        ));
    }

    public function testWildcardPrimaryWithFallbackKeepsAllPrimaryTranslations(): void
    {
        $local = $this->document('NL-A', 'translated-nl', 'nl-nl', ['EN-A']);
        $english = $this->document('EN-A', 'translated-en', 'en-gb', ['NL-A']);
        $other = $this->document('EN-B', 'other', 'en-gb');
        $provider = $this->provider([
            '*' => [$local, $other, $english],
            'en-gb' => [$english, $other]
        ], 'en-gb', [], '*');

        self::assertSame(['translated-nl', 'other', 'translated-en'], array_map(
            static fn(SitemapItem $item) => $item->getUrl(),
            $provider->getItems(1)
        ));
    }

    private function provider(
        array $documents,
        ?string $fallback = null,
        array $excludedUids = [],
        string $primaryLanguage = 'nl-nl'
    ): PrismicPages {
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $stores = [];
        foreach ([1, 2] as $storeId) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn($storeId);
            $store->method('isUseStoreInUrl')->willReturn(true);
            $store->method('getBaseUrl')->willReturn('https://example.test/store' . $storeId . '/');
            $stores[$storeId] = $store;
        }
        $storeManager->method('getStore')->willReturnCallback(static fn($id) => $stores[$id]);
        $configuration = $this->createMock(ConfigurationInterface::class);
        $configuration->expects(self::atLeastOnce())->method('getSitemapContentTypes')->willReturn('landing_page');
        $configuration->method('getContentLanguage')->willReturn($primaryLanguage);
        $configuration->method('getApiPageSize')->willReturn(2);
        $configuration->method('hasContentLanguageFallback')->willReturn($fallback !== null);
        if ($fallback === null) {
            $configuration->expects(self::never())->method('getContentLanguageFallback');
        } else {
            $configuration->method('getContentLanguageFallback')->willReturn($fallback);
        }
        $sdk = $this->createMock(PrismicApi::class);
        $sdk->expects(self::atLeastOnce())->method('query')->willReturnCallback(
            function ($predicates, $options) use ($documents) {
                self::assertEquals([Predicates::at('document.type', 'landing_page')], $predicates);
                self::assertSame(2, $options['pageSize']);
                self::assertArrayHasKey($options['lang'], $documents);
                $all = $documents[$options['lang']];
                return (object) [
                    'total_pages' => (int) ceil(count($all) / 2),
                    'results' => array_slice($all, (($options['page'] ?? 1) - 1) * 2, 2)
                ];
            }
        );
        $api = $this->createStub(Api::class);
        $api->method('create')->willReturn($sdk);
        $resolver = $this->getMockBuilder(LinkResolver::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['resolve'])
            ->getMock();
        $resolver->expects(self::atLeastOnce())->method('resolve')->willReturnCallback(
            static function ($document) use ($stores) {
                self::assertContains($document->store, $stores);
                self::assertSame('Document', $document->link_type);
                return $document->store->getBaseUrl() . $document->uid;
            }
        );
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->expects(self::atLeastOnce())->method('create')->willReturnCallback(
            static function ($class, $data) {
                return new SitemapItem($data['url'], $data['priority'], $data['changeFrequency'], $data['updatedAt']);
            }
        );
        $configReader = $this->createStub(PrismicPageConfigReader::class);
        $configReader->method('getPriority')->willReturn('0.5');
        $configReader->method('getChangeFrequency')->willReturn('daily');

        $arguments = [
            new SitemapItemFactory($objectManager), $api, $configuration, $storeManager, $resolver, $configReader
        ];
        if (!$excludedUids) {
            return new PrismicPages(...$arguments);
        }

        $provider = $this->getMockBuilder(PrismicPages::class)
            ->setConstructorArgs($arguments)
            ->onlyMethods(['filterDocumentsForSitemap'])
            ->getMock();
        $provider->expects(self::atLeastOnce())->method('filterDocumentsForSitemap')->willReturnCallback(
            static fn(array $documents) => array_filter(
                $documents,
                static fn($document) => !in_array($document->uid, $excludedUids, true)
            )
        );
        return $provider;
    }

    private function document(string $id, string $uid, string $language, array $alternates = []): stdClass
    {
        return (object) [
            'id' => $id,
            'uid' => $uid,
            'type' => 'landing_page',
            'lang' => $language,
            'alternate_languages' => array_map(static fn($id) => (object) ['id' => $id], $alternates),
            'last_publication_date' => '2026-01-01T00:00:00+0000',
            'data' => new stdClass()
        ];
    }
}
