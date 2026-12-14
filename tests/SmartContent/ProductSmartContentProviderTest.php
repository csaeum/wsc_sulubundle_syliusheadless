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

namespace WSC\SuluSyliusHeadlessBundle\Tests\SmartContent;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Admin\TaxonSelectionController;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Content\ResourceLoader\ProductResourceLoader;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopAvailability;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\SmartContent\ProductSmartContentProvider;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft, was aus den Einstellungen des Blocks als Abfrage beim Shop ankommt.
 *
 * Das ist die eigentliche Leistung dieser Klasse: Sulu spricht von Datenquelle,
 * Sortierung und Versatz — die Shop-API von Taxon-Code, `order[...]` und Seite.
 */
#[CoversClass(ProductSmartContentProvider::class)]
final class ProductSmartContentProviderTest extends TestCase
{
    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testTheChosenCategoryBecomesTheTaxonFilter(): void
    {
        $this->provider()->findFlatBy(['locale' => 'de', 'dataSource' => 'caps', 'limit' => 4], []);

        self::assertStringContainsString('productTaxons.taxon.code=caps', $this->lastUrl());
    }

    public function testWithoutACategoryTheWholeCatalogIsAsked(): void
    {
        $this->provider()->findFlatBy(['locale' => 'de', 'limit' => 4], []);

        self::assertStringNotContainsString('productTaxons', $this->lastUrl());
    }

    public function testSortingIsTranslatedIntoTheOrderParameterOfTheShop(): void
    {
        $this->provider()->findFlatBy(
            ['locale' => 'de', 'limit' => 4],
            ['price' => 'desc', 'name' => 'asc'],
        );

        $url = \urldecode($this->lastUrl());

        self::assertStringContainsString('order[price]=desc', $url);
        self::assertStringContainsString('order[translation.name]=asc', $url);
    }

    public function testAnUnsupportedSortingIsDroppedInsteadOfSentAlong(): void
    {
        // Die Shop-API übergeht unbekannte Sortierungen stillschweigend; was
        // sie nicht auswertet, wird deshalb gar nicht erst mitgegeben.
        $this->provider()->findFlatBy(['locale' => 'de', 'limit' => 4], ['rating' => 'desc']);

        self::assertStringNotContainsString('order', \urldecode($this->lastUrl()));
    }

    public function testTheOffsetBecomesAPageNumber(): void
    {
        $this->provider()->findFlatBy(['locale' => 'de', 'limit' => 5, 'offset' => 10], []);

        self::assertStringContainsString('page=3', $this->lastUrl());
        self::assertStringContainsString('itemsPerPage=5', $this->lastUrl());
    }

    public function testTheSearchTermNeverReachesTheShop(): void
    {
        // Merkposten aus #13: `search` und `name` filtern bei Sylius nicht,
        // sie liefern den ganzen Katalog. Der Block darf sie nicht mitgeben.
        $this->provider()->findFlatBy(['locale' => 'de', 'limit' => 4, 'search' => 'cap'], []);

        $url = $this->lastUrl();

        self::assertStringNotContainsString('search', $url);
        self::assertStringNotContainsString('name=', $url);
    }

    public function testResultCarriesCodeAndName(): void
    {
        $found = $this->provider()->findFlatBy(['locale' => 'de', 'limit' => 4], []);

        self::assertSame([
            ['id' => 'cap_1', 'title' => 'Wintermütze'],
            ['id' => 'cap_2', 'title' => 'cap_2'],
        ], $found);
    }

    public function testCountAsksForASinglePageOnly(): void
    {
        self::assertSame(17, $this->provider()->countBy(['locale' => 'de', 'dataSource' => 'caps']));

        self::assertStringContainsString('itemsPerPage=1', $this->lastUrl());
    }

    public function testTheBlockLoadsItsProductsWithTheLoaderFromTheManualSelection(): void
    {
        self::assertSame(ProductResourceLoader::getKey(), $this->provider()->getResourceLoaderKey());
    }

    public function testTheCategoryTreeIsOfferedAsTheDataSource(): void
    {
        $configuration = $this->provider()->getConfiguration();

        self::assertTrue($configuration->hasDatasource());
        self::assertSame(TaxonSelectionController::RESOURCE_KEY, $configuration->getDatasourceResourceKey());

        // Blättern gehört auf die Kategorieseite (#18), nicht in einen Block.
        self::assertFalse($configuration->hasPagination());
    }

    private function lastUrl(): string
    {
        $urls = $this->shop->requestedUrls();

        return \end($urls) ?: '';
    }

    public function testADisturbedShopEmptiesTheBlockInsteadOfTheWholePage(): void
    {
        // Der Block ist einer von vielen auf einer redaktionellen Seite. Steht
        // der Shop, bleibt er leer — die Seite bleibt (#20).
        $this->shop->onPath('channels', fn (): MockResponse => $this->shop->serverError());

        $availability = new ShopAvailability();
        $provider = $this->provider($availability);

        self::assertSame([], $provider->findFlatBy(['locale' => 'de'], []));
        self::assertSame(0, $provider->countBy(['locale' => 'de']));
        self::assertFalse($availability->isAvailable());
    }

    private function provider(?ShopAvailability $availability = null): ProductSmartContentProvider
    {
        $this->shop->onPath('products', fn (): MockResponse => $this->shop->collection([
            ['code' => 'cap_1', 'name' => 'Wintermütze'],
            // Ohne Namen bleibt der Code stehen — eine leere Zeile hilft niemandem.
            ['code' => 'cap_2'],
        ], 17));

        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL);

        return new ProductSmartContentProvider(
            new ProductRepository(new CachedCatalogClient($client, new ArrayAdapter()), new ProductMapper()),
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE']]],
                new ChannelProvider($client, new ArrayAdapter()),
            ),
            $availability ?? new ShopAvailability(),
        );
    }
}
