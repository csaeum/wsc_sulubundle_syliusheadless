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
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\TaxonNameResolver;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft den Weg zu den Kategorienamen.
 *
 * Entscheidend ist, dass **nicht** über `productTaxons` am Produkt aufgelöst
 * wird: Das wären je Zuordnung zwei weitere Aufrufe. Stattdessen je Kategorie
 * eine gefilterte Produktliste.
 */
#[CoversClass(TaxonNameResolver::class)]
final class TaxonNameResolverTest extends TestCase
{
    public function testEveryProductGetsTheNamesOfItsCategories(): void
    {
        $mock = $this->shopWithTwoCategories();

        $names = $this->resolver($mock)->resolve($this->context());

        self::assertSame(['T-Shirts', 'Herren T-Shirts'], $names['shirt-1']);
        self::assertSame(['T-Shirts'], $names['shirt-2']);
    }

    public function testCategoriesComeFromFilteredListsNotFromProductTaxons(): void
    {
        $mock = $this->shopWithTwoCategories();

        $this->resolver($mock)->resolve($this->context());

        self::assertSame(0, $mock->countCalls('product-taxons'), 'Jede Auflösung kostete einen eigenen Aufruf.');

        $filtered = \array_filter(
            $mock->requestedUrls(),
            static fn (string $url): bool => \str_contains($url, 'productTaxons.taxon.code'),
        );
        self::assertCount(2, $filtered, 'Eine gefilterte Liste je Kategorie — nicht mehr.');
    }

    public function testANameIsNotRepeatedWhenTheSubtreeOverlaps(): void
    {
        // Der Filter arbeitet auf dem Unterbaum: Dasselbe Produkt taucht unter
        // der Ober- und der Unterkategorie auf.
        $names = $this->resolver($this->shopWithTwoCategories())->resolve($this->context());

        self::assertSame(\array_unique($names['shirt-1']), $names['shirt-1']);
    }

    private function shopWithTwoCategories(): ShopApiMock
    {
        $mock = new ShopApiMock();

        $mock->onPath('taxons', fn (): MockResponse => $mock->collection([[
            'code' => 't_shirts',
            'name' => 'T-Shirts',
            'children' => ['/api/v2/shop/taxons/mens_t_shirts'],
        ]]));

        $mock->onPath('taxons/mens_t_shirts', fn (): MockResponse => $mock->item([
            'code' => 'mens_t_shirts',
            'name' => 'Herren T-Shirts',
        ]));

        $mock->onPath('products', function (string $url) use ($mock): MockResponse {
            // Die Oberkategorie liefert beide Produkte, die Unterkategorie nur
            // eines — so verhält sich die Shop-API tatsächlich.
            $members = \str_contains($url, 'mens_t_shirts')
                ? [['code' => 'shirt-1']]
                : [['code' => 'shirt-1'], ['code' => 'shirt-2']];

            return $mock->collection($members);
        });

        return $mock;
    }

    private function resolver(ShopApiMock $mock): TaxonNameResolver
    {
        $client = new SyliusApiClient($mock->httpClient(), ShopApiMock::BASE_URL);
        $catalog = new CachedCatalogClient($client, new ArrayAdapter(), enabled: false);

        return new TaxonNameResolver(
            new TaxonRepository($catalog, new TaxonMapper()),
            new ProductRepository($catalog, new ProductMapper()),
        );
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'de_DE', 'EUR');
    }
}
