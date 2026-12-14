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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Routing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductOptionRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSlugGenerator;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Controller\CategoryPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteDefaults;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteLoader;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft, wann aus einer Adresse eine Shop-Route wird — und wann nicht.
 *
 * Die Reihenfolge der Prüfungen ist die Aussage dieser Klasse: erst
 * Zeichenketten, dann die Seitenstruktur, erst zuletzt der Shop. Jede Stufe,
 * die zu früh nachgibt, kostet bei jedem Tippfehler in der Adresse eine
 * Anfrage.
 */
#[CoversClass(ShopRouteLoader::class)]
#[CoversClass(ShopRouteDefaults::class)]
final class ShopRouteLoaderTest extends TestCase
{
    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testAProductAddressBecomesARouteToItsController(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/p/winter-cap'));

        self::assertCount(1, $collection);

        $route = \array_values(\iterator_to_array($collection))[0];

        self::assertSame(ProductPageController::class, $route->getDefault('_controller'));
        self::assertSame('CAP_1', $route->getDefault(ShopRouteDefaults::CODE));
        self::assertSame('/p/winter-cap', $route->getPath());
    }

    public function testACategoryAddressKeepsItsLevels(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/k/t-shirts/men'));

        $route = \array_values(\iterator_to_array($collection))[0];

        self::assertSame(CategoryPageController::class, $route->getDefault('_controller'));
        self::assertSame('mens_t_shirts', $route->getDefault(ShopRouteDefaults::CODE));
    }

    public function testAnAddressWithoutMarkerNeverReachesTheShop(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/impressum'));

        self::assertCount(0, $collection);

        // Der häufigste Fall überhaupt — und er darf nichts kosten.
        self::assertSame([], $this->shop->requestedUrls());
    }

    public function testAMarkerInTheMiddleIsNoShopAddress(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/impressum/p/winter-cap'));

        self::assertCount(0, $collection);

        // Sonst wäre dieselbe Ware unter beliebig vielen Adressen erreichbar.
        self::assertSame([], $this->shop->requestedUrls());
    }

    public function testAnUnknownSlugStaysUnrouted(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/p/gibt-es-nicht'));

        self::assertCount(0, $collection);

        // Drei statt einer Anfrage: Erst der ganze Slug als Produkt, dann
        // versucht #21 ihn zusätzlich als Variantenadresse — Präfix
        // "gibt-es", dann "gibt". Keiner davon ist ein Produkt, also bleibt
        // die Adresse ungültig.
        self::assertCount(3, $this->shop->requestedUrls());
    }

    public function testAVariantAddressNeverDeliveredBeforeStillResolves(): void
    {
        // Der eigentliche Grund für #21s Rückweg: Eine Variantenadresse, die
        // Sulu noch nie selbst ausgeliefert und deshalb nie gemerkt hat —
        // etwa weil eine Suchmaschine sie aus einer früheren Sitzung noch
        // kennt, oder weil der Cache geleert wurde. Ohne diesen Weg wäre die
        // Adresse ein waschechter 404, obwohl es Produkt und Ausführung im
        // Shop weiterhin gibt.
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/p/winter-cap-l'));

        self::assertCount(1, $collection);

        $route = \array_values(\iterator_to_array($collection))[0];

        self::assertSame(ProductPageController::class, $route->getDefault('_controller'));
        self::assertSame('CAP_1', $route->getDefault(ShopRouteDefaults::CODE));
        self::assertSame('CAP_1-l', $route->getDefault(ShopRouteDefaults::VARIANT_CODE));
    }

    public function testALongerPrefixThatIsNoRealProductIsNotMistakenForOne(): void
    {
        // "winter-cap-l-x" könnte in Segmente zerlegt theoretisch zu
        // "winter-cap" + "l-x" passen — aber "l-x" ist kein Anhängsel einer
        // echten Ausführung von CAP_1. Das Produkt existiert, die Adresse
        // trotzdem nicht.
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/p/winter-cap-l-x'));

        self::assertCount(0, $collection);
    }

    public function testAnUnconfiguredWebspaceIsIgnored(): void
    {
        $request = $this->request('/p/winter-cap');
        $request->attributes->set('webspace', 'fremder-webspace');

        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($request));
        self::assertSame([], $this->shop->requestedUrls());
    }

    private function request(string $path): Request
    {
        $request = Request::create('https://example.com' . $path);
        $request->setLocale('de');
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', $path);

        return $request;
    }

    public function testADisturbedShopEndsInServiceUnavailableAndNotInAFourOhFour(): void
    {
        // Käme hier eine leere Sammlung zurück, zeigte Sulu seine 404-Seite —
        // und erklärte damit jede Shop-Adresse für ungültig, solange die
        // Störung dauert (#20).
        $this->shop->onPath('channels', fn (): MockResponse => $this->shop->serverError());

        $this->expectException(ServiceUnavailableHttpException::class);

        $this->loader()->getRouteCollectionForRequest($this->request('/p/winter-cap'));
    }

    public function testAnAddressWithoutMarkerSurvivesADisturbedShop(): void
    {
        // Redaktionelle Seiten haben mit dem Shop nichts zu tun. Ohne
        // Marker-Segment wird er gar nicht erst gefragt — auch nicht, wenn er
        // gerade steht.
        $this->shop->onPath('channels', fn (): MockResponse => $this->shop->serverError());

        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($this->request('/impressum')));
        self::assertSame([], $this->shop->requestedUrls());
    }

    private function loader(): ShopRouteLoader
    {
        $this->shop->onPath('products-by-slug/winter-cap', fn (): MockResponse => $this->shop->item([
            'code' => 'CAP_1', 'name' => 'Wintermütze', 'slug' => 'winter-cap',
            'options' => ['/api/v2/shop/product-options/size'],
        ]));
        $this->shop->onPath('products-by-slug/gibt-es-nicht', fn (): MockResponse => $this->shop->notFound());
        $this->shop->onPath('taxons-by-slug/t-shirts/men', fn (): MockResponse => $this->shop->item([
            'code' => 'mens_t_shirts', 'name' => 'Herren', 'slug' => 't-shirts/men', 'children' => [],
        ]));

        // Zwei Ausführungen von CAP_1, für #21: "S" bleibt bei der Vorsilbe
        // "winter-cap-s", "L" bei "winter-cap-l".
        $this->shop->onPath('product-variants', fn (): MockResponse => $this->shop->collection([
            [
                'code' => 'CAP_1-s', 'name' => 'S', 'inStock' => true, 'price' => 1000,
                'optionValues' => ['/api/v2/shop/product-options/size/values/size_s'],
            ],
            [
                'code' => 'CAP_1-l', 'name' => 'L', 'inStock' => false, 'price' => 1200,
                'optionValues' => ['/api/v2/shop/product-options/size/values/size_l'],
            ],
        ]));
        $this->shop->productOptions(
            ['size' => 'Grösse'],
            ['size_s' => ['size', 'S'], 'size_l' => ['size', 'L']],
        );

        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL);
        $catalog = new CachedCatalogClient($client, new ArrayAdapter());
        $config = new ShopRouteConfig($this->channels());

        return new ShopRouteLoader(
            new ShopRequestContext(),
            $config,
            new ShopPathParser($config),
            new ShopContextResolver($this->channels(), new ChannelProvider($client, new ArrayAdapter())),
            new ProductRepository($catalog, new ProductMapper()),
            new TaxonRepository($catalog, new TaxonMapper()),
            new ProductOptionRepository($catalog),
            new VariantSlugGenerator(),
        );
    }

    /**
     * @return array<string, array{channel_code: string, locales: array<string, string>, routes: array<string, mixed>}>
     */
    private function channels(): array
    {
        return [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE', 'en' => 'en_US'],
                'routes' => [
                    'product' => ['de' => 'p'],
                    'category' => ['de' => 'k'],
                ],
            ],
        ];
    }
}
