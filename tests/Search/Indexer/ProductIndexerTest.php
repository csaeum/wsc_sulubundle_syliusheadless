<?php

/*
 * This file is part of WSC_SuluBundle_SyliusHeadless.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search\Indexer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ProductDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ProductIndexer;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\TaxonNameResolver;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft den Durchlauf: Shop lesen, Dokumente schreiben.
 *
 * Läuft weder gegen einen Sylius-Shop noch gegen einen OpenSearch — beide
 * Gegenstellen sind Mocks.
 */
#[CoversClass(ProductIndexer::class)]
final class ProductIndexerTest extends TestCase
{
    private const string INDEX = 'wsc_search_website_de_1';

    public function testEveryProductOfEveryPageIsWritten(): void
    {
        $shop = $this->shopWith(5);
        $search = $this->searchMock();

        $written = $this->indexer($shop, $search, batchSize: 2)->index(self::INDEX, $this->context());

        self::assertSame(5, $written);

        $ids = $this->writtenIds($search);
        self::assertCount(5, $ids);
        self::assertSame('product:p1', $ids[0]);
        self::assertSame('product:p5', $ids[4]);
    }

    public function testDocumentsAreWrittenInBatches(): void
    {
        $search = $this->searchMock();

        $this->indexer($this->shopWith(5), $search, batchSize: 2)->index(self::INDEX, $this->context());

        // Drei Blöcke (2 + 2 + 1), nicht fünf einzelne Anfragen.
        self::assertCount(3, \array_filter(
            $search->calls(),
            static fn (string $call): bool => 'POST /_bulk' === $call,
        ));
    }

    public function testTheNamedIndexIsWrittenNotTheAlias(): void
    {
        // Der Alias zeigt während des Laufs noch auf den alten Index. Wer hier
        // den Alias schriebe, füllte den Stand, der gerade ausgeliefert wird.
        $search = $this->searchMock();

        $this->indexer($this->shopWith(1), $search)->index(self::INDEX, $this->context());

        foreach (\explode("\n", \trim($search->lastRawBody('POST', '/_bulk'))) as $line) {
            if (\str_contains($line, '_index')) {
                self::assertStringContainsString('"_index":"' . self::INDEX . '"', $line);
            }
        }
    }

    public function testTheIndexIsRefreshedSoTheResultIsImmediatelyVisible(): void
    {
        $search = $this->searchMock();

        $this->indexer($this->shopWith(1), $search)->index(self::INDEX, $this->context());

        self::assertContains('POST /' . self::INDEX . '/_refresh', $search->calls());
    }

    public function testCategoriesOfTheProductReachTheDocument(): void
    {
        $search = $this->searchMock();

        $this->indexer($this->shopWith(1), $search)->index(self::INDEX, $this->context());

        $lines = \explode("\n", \trim($search->lastRawBody('POST', '/_bulk')));
        $document = \json_decode($lines[1], true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($document);
        self::assertSame('T-Shirts', $document['categories']);
    }

    public function testProgressIsReportedWithTheTotal(): void
    {
        $seen = [];

        $this->indexer($this->shopWith(5), $this->searchMock(), batchSize: 2)->index(
            self::INDEX,
            $this->context(),
            static function (int $done, int $total) use (&$seen): void {
                $seen[] = $done . '/' . $total;
            },
        );

        self::assertSame(['2/5', '4/5', '5/5'], $seen);
    }

    public function testARejectedDocumentStopsTheRun(): void
    {
        // Sonst gälte ein halb gefüllter Index als fertig und würde scharf
        // geschaltet.
        $search = $this->searchMock();
        $search->on('POST', '/_bulk', [
            'errors' => true,
            'items' => [['index' => ['_id' => 'product:p1', 'error' => ['reason' => 'mapping set to strict']]]],
        ]);

        $this->expectException(SearchIndexException::class);

        $this->indexer($this->shopWith(2), $search)->index(self::INDEX, $this->context());
    }

    /**
     * @return list<string>
     */
    private function writtenIds(OpenSearchMock $search): array
    {
        $ids = [];

        foreach ($search->requests() as $request) {
            if ('/_bulk' !== $request['path']) {
                continue;
            }

            foreach (\explode("\n", \trim($request['body'])) as $line) {
                $decoded = \json_decode($line, true, 512, \JSON_THROW_ON_ERROR);

                if (\is_array($decoded) && isset($decoded['index']['_id'])) {
                    $ids[] = (string) $decoded['index']['_id'];
                }
            }
        }

        return $ids;
    }

    /**
     * Ein Shop mit der gewünschten Zahl Produkte, zwei je Seite.
     */
    private function shopWith(int $productCount): ShopApiMock
    {
        $mock = new ShopApiMock();

        $mock->onPath('taxons', fn (): MockResponse => $mock->collection([
            ['code' => 't_shirts', 'name' => 'T-Shirts'],
        ]));

        $mock->onPath('products', function (string $url) use ($mock, $productCount): MockResponse {
            $perPage = \str_contains($url, 'productTaxons.taxon.code') ? $productCount : 2;
            \parse_str((string) \parse_url($url, \PHP_URL_QUERY), $query);
            $page = \is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;

            $members = [];

            for ($i = ($page - 1) * $perPage + 1; $i <= \min($page * $perPage, $productCount); ++$i) {
                $members[] = ['code' => 'p' . $i, 'name' => 'Produkt ' . $i, 'slug' => 'produkt-' . $i];
            }

            return $mock->item([
                'hydra:totalItems' => $productCount,
                'hydra:member' => $members,
                'hydra:view' => $page * $perPage < $productCount
                    ? ['hydra:next' => '/api/v2/shop/products?page=' . ($page + 1)]
                    : [],
            ]);
        });

        return $mock;
    }

    private function searchMock(): OpenSearchMock
    {
        return (new OpenSearchMock())
            ->on('POST', '/_bulk', ['errors' => false, 'items' => []])
            ->on('POST', '/' . self::INDEX . '/_refresh', ['_shards' => ['successful' => 1]]);
    }

    private function indexer(ShopApiMock $shop, OpenSearchMock $search, int $batchSize = 50): ProductIndexer
    {
        $client = new SyliusApiClient($shop->httpClient(), ShopApiMock::BASE_URL);
        $catalog = new CachedCatalogClient($client, new ArrayAdapter(), enabled: false);
        $products = new ProductRepository($catalog, new ProductMapper());

        return new ProductIndexer(
            $products,
            new TaxonNameResolver(new TaxonRepository($catalog, new TaxonMapper()), $products),
            new ProductDocumentFactory(),
            new OpenSearchClient($search->httpClient(), OpenSearchMock::BASE_URL),
            itemsPerPage: 2,
            batchSize: $batchSize,
        );
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'de_DE', 'EUR');
    }
}
