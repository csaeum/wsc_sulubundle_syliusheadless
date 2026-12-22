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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use Sulu\Route\Domain\Model\Route;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQueryFactory;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\VariantListingBuilder;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductOptionRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSelector;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSlugGenerator;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Controller\CategoryPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\ShopPageController;
use WSC\SuluSyliusHeadlessBundle\PriceBasis\PriceBasisClient;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteRegistrar;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultUrls;
use WSC\SuluSyliusHeadlessBundle\Seo\HreflangResolver;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;
use WSC\SuluSyliusHeadlessBundle\Twig\ShopUrlExtension;

/**
 * Prüft, was eine Shop-Seite beim Aufruf tut.
 *
 * Drei Ausgänge sind möglich, und alle drei sind hier festgehalten: ausliefern,
 * dauerhaft umleiten, oder 404 — Letzteres genau dann, wenn der Shop den Code
 * nicht mehr kennt.
 */
#[CoversClass(ShopPageController::class)]
#[CoversClass(ProductPageController::class)]
#[CoversClass(CategoryPageController::class)]
final class ShopPageControllerTest extends TestCase
{
    private ShopApiMock $shop;

    /** @var list<Route> */
    private array $written = [];

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
        $this->written = [];
    }

    public function testProductPageShowsTheProduct(): void
    {
        $response = ($this->productController())($this->request('/p/winter-cap'), 'CAP_1');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Wintermütze', (string) $response->getContent());
    }

    public function testTheDeliveredAddressIsWrittenDown(): void
    {
        ($this->productController())($this->request('/p/winter-cap'), 'CAP_1');

        // Zwei Zeilen: die Produktadresse selbst, und die der Ausführung, die
        // ohne eigene Auswahl angezeigt wird (#21) — die Standardvariante "S".
        self::assertCount(2, $this->written);
        self::assertSame('/p/winter-cap', $this->written[0]->getSlug());
        self::assertSame('CAP_1', $this->written[0]->getResourceId());
        self::assertSame('/p/winter-cap-s', $this->written[1]->getSlug());
        self::assertSame('CAP_1::CAP_1-s', $this->written[1]->getResourceId());
    }

    public function testAnOutdatedAddressRedirectsPermanently(): void
    {
        // Der Shop führt den Artikel inzwischen unter einem anderen Slug.
        $response = ($this->productController())($this->request('/p/alte-adresse'), 'CAP_1');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode());
        self::assertSame('/de/p/winter-cap', $response->getTargetUrl());
    }

    public function testTheChosenOptionDecidesWhichVariantIsShown(): void
    {
        $response = ($this->productController())(
            $this->request('/p/winter-cap', ['option' => ['size' => 'size_l']]),
            'CAP_1',
        );

        $content = (string) $response->getContent();

        self::assertStringContainsString('<p class="price">1200</p>', $content);
        self::assertStringContainsString('<p class="stock">nein</p>', $content);
    }

    public function testWithoutAChoiceTheDefaultVariantIsShown(): void
    {
        $content = (string) ($this->productController())($this->request('/p/winter-cap'), 'CAP_1')->getContent();

        self::assertStringContainsString('<p class="price">1000</p>', $content);
    }

    public function testAnUnknownOptionValueDoesNotBreakThePage(): void
    {
        // Solche Adressen entstehen im Alltag durch Verweise und Werbeanhängsel.
        $response = ($this->productController())(
            $this->request('/p/winter-cap', ['option' => ['size' => 'gibt-es-nicht']]),
            'CAP_1',
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('<p class="price">1000</p>', (string) $response->getContent());
    }

    public function testTheOptionsAndAttributesReachTheTemplate(): void
    {
        $content = (string) ($this->productController())($this->request('/p/winter-cap'), 'CAP_1')->getContent();

        self::assertStringContainsString('Grösse', $content);
        self::assertStringContainsString('<label>S</label>', $content);
        self::assertStringContainsString('<label>L</label>', $content);
        self::assertStringContainsString('<dt>Material</dt><dd>Wolle</dd>', $content);
    }

    public function testARemovedProductIsGone(): void
    {
        $this->expectException(NotFoundHttpException::class);

        ($this->productController())($this->request('/p/winter-cap'), 'WEG');
    }

    public function testCategoryPageListsItsProducts(): void
    {
        $response = ($this->categoryController())($this->request('/k/category/caps'), 'caps');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Caps', (string) $response->getContent());
        self::assertStringContainsString('Wintermütze', (string) $response->getContent());
    }

    public function testTheChosenSortingReachesTheShop(): void
    {
        ($this->categoryController())($this->request('/k/category/caps', ['sort' => 'price-desc']), 'caps');

        self::assertStringContainsString('order[price]=desc', $this->productRequestUrl());
    }

    public function testThePriceRangeReachesTheShopInCentsAndTheFormShowsIt(): void
    {
        $response = ($this->categoryController(priceFilter: true))(
            $this->request('/k/category/caps', ['price_from' => '20', 'price_to' => '49,90']),
            'caps',
        );

        $url = $this->productRequestUrl();
        $html = (string) $response->getContent();

        self::assertStringContainsString('price[gte]=2000', $url);
        self::assertStringContainsString('price[lte]=4990', $url);
        self::assertStringContainsString('class="price" data-from="20" data-to="49.90"', $html);
        // „Zurücksetzen" führt auf dieselbe Kategorie ohne Preis.
        self::assertStringContainsString('<a class="reset">/de/k/category/caps</a>', $html);
    }

    public function testWithoutThePriceFilterOfTheShopNeitherTheFormNorTheParameterAppears(): void
    {
        // Sylius übergeht einen unbekannten Parameter stillschweigend und zeigt alle Produkte:
        // Eine Bedienung, die nichts tut, wäre schlimmer als keine.
        $response = ($this->categoryController())(
            $this->request('/k/category/caps', ['price_from' => '20']),
            'caps',
        );

        self::assertStringNotContainsString('price[', $this->productRequestUrl());
        self::assertStringNotContainsString('class="price"', (string) $response->getContent());
    }

    public function testThePriceFormIsOfferedWithoutAnyRangeToo(): void
    {
        $html = (string) ($this->categoryController(priceFilter: true))($this->request('/k/category/caps'), 'caps')->getContent();

        self::assertStringContainsString('class="price" data-from="" data-to=""', $html);
        self::assertStringNotContainsString('class="reset"', $html);
    }

    public function testAnUnknownSortingFallsBackToTheShopsOwnOrder(): void
    {
        ($this->categoryController())($this->request('/k/category/caps', ['sort' => 'zufall']), 'caps');

        self::assertStringNotContainsString('order[', $this->productRequestUrl());
    }

    public function testAChosenSubcategoryReplacesTheCategoryFilter(): void
    {
        ($this->categoryController())(
            $this->request('/k/category/caps', ['taxon' => ['simple_caps']]),
            'caps',
        );

        self::assertStringContainsString('productTaxons.taxon.code[0]=simple_caps', $this->productRequestUrl());
    }

    public function testAForeignSubcategoryIsIgnored(): void
    {
        // Sonst zeigte /k/caps?taxon[]=jeans Jeans unter der Überschrift "Caps".
        ($this->categoryController())(
            $this->request('/k/category/caps', ['taxon' => ['jeans']]),
            'caps',
        );

        self::assertStringContainsString('productTaxons.taxon.code[0]=caps', $this->productRequestUrl());
    }

    public function testAnImpossiblePageNumberNeverReachesTheShop(): void
    {
        // Die Shop-API beantwortet page=0 mit HTTP 400, nicht mit 404.
        ($this->categoryController())($this->request('/k/category/caps', ['page' => '0']), 'caps');

        self::assertStringContainsString('page=1', $this->productRequestUrl());
    }

    public function testAPageBeyondTheLastIsGone(): void
    {
        $this->expectException(NotFoundHttpException::class);

        ($this->categoryController(totalItems: 5, itemsPerPage: 24))(
            $this->request('/k/category/caps', ['page' => '2']),
            'caps',
        );
    }

    public function testAnEmptyCategoryStillHasAFirstPage(): void
    {
        $response = ($this->categoryController(totalItems: 0))($this->request('/k/category/caps'), 'caps');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testWithoutAWebspaceThereIsNoPage(): void
    {
        $request = $this->request('/p/winter-cap');
        $request->attributes->remove('webspace');

        $this->expectException(NotFoundHttpException::class);

        ($this->productController())($request, 'CAP_1');
    }

    /**
     * @param array<string, mixed> $query
     */
    private function request(string $path, array $query = []): Request
    {
        $request = Request::create('https://example.com' . $path, 'GET', $query);
        $request->setLocale('de');
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', $path);

        return $request;
    }

    private function productController(): ProductPageController
    {
        $this->shop->onPath('products/CAP_1', fn (): MockResponse => $this->shop->item([
            'code' => 'CAP_1', 'name' => 'Wintermütze', 'slug' => 'winter-cap',
            'options' => ['/api/v2/shop/product-options/size'],
            'defaultVariant' => '/api/v2/shop/product-variants/CAP_1-s',
            'defaultVariantData' => [
                '@id' => '/api/v2/shop/product-variants/CAP_1-s',
                'name' => 'S', 'inStock' => true, 'price' => 1000,
            ],
        ]));
        $this->shop->onPath('products/WEG', fn (): MockResponse => $this->shop->notFound());

        // Zwei Ausführungen, damit sich eine Auswahl überhaupt auswirken kann.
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
        $this->shop->onPath('products/CAP_1/attributes', fn (): MockResponse => $this->shop->collection([
            ['code' => 'material', 'name' => 'Material', 'value' => 'Wolle', 'type' => 'text'],
        ]));
        $this->shop->onPath('products/WEG/attributes', fn (): MockResponse => $this->shop->collection([]));

        return new ProductPageController(
            new ShopRequestContext(),
            $this->contextResolver(),
            $this->registrar(),
            $this->urls(),
            $this->twig(),
            new NullLogger(),
            new ProductRepository($this->catalog(), new ProductMapper()),
            new ProductOptionRepository($this->catalog()),
            new VariantSelector(),
            new VariantSlugGenerator(),
            new ShopRouteConfig($this->channels()),
            new RobotsResolver(),
            $this->hreflang(),
            $this->priceBasis(),
        );
    }

    private function categoryController(int $totalItems = 1, int $itemsPerPage = 24, bool $priceFilter = false): CategoryPageController
    {
        $this->shop->onPath('taxons/caps', fn (): MockResponse => $this->shop->item([
            'code' => 'caps', 'name' => 'Caps', 'slug' => 'category/caps',
            'children' => [
                '/api/v2/shop/taxons/simple_caps',
                '/api/v2/shop/taxons/caps_with_pompons',
            ],
        ]));
        $this->shop->onPath('taxons/simple_caps', fn (): MockResponse => $this->shop->item([
            'code' => 'simple_caps', 'name' => 'Schlichte Mützen', 'slug' => 'category/caps/simple',
        ]));
        $this->shop->onPath('taxons/caps_with_pompons', fn (): MockResponse => $this->shop->item([
            'code' => 'caps_with_pompons', 'name' => 'Mit Bommel', 'slug' => 'category/caps/bommel',
        ]));
        $this->shop->onPath('products', fn (): MockResponse => $this->shop->item([
            'hydra:totalItems' => $totalItems,
            'hydra:member' => [['code' => 'CAP_1', 'name' => 'Wintermütze', 'slug' => 'winter-cap']],
            // Das Sylius-Bundle meldet den Preisfilter hier an (#12); ohne es fehlen die beiden Einträge.
            'hydra:search' => ['hydra:mapping' => $priceFilter
                ? [['variable' => 'order[price]'], ['variable' => 'price[gte]'], ['variable' => 'price[lte]']]
                : [['variable' => 'order[price]']]],
        ]));

        return new CategoryPageController(
            new ShopRequestContext(),
            $this->contextResolver(),
            $this->registrar(),
            $this->urls(),
            $this->twig(),
            new NullLogger(),
            new TaxonRepository($this->catalog(), new TaxonMapper()),
            new ProductRepository($this->catalog(), new ProductMapper()),
            new VariantListingBuilder(new ProductRepository($this->catalog(), new ProductMapper())),
            new ListingQueryFactory(),
            new ShopRouteConfig($this->channels()),
            new RobotsResolver(),
            $this->hreflang(),
            $itemsPerPage,
        );
    }

    /**
     * Ohne eigene Aussage über Hreflang genügt ein Anbieter, der zu keiner
     * Sprache eine Adresse findet — der Regelfall ("Alternates" leer) ist in
     * {@see \WSC\SuluSyliusHeadlessBundle\Tests\Seo\HreflangResolverTest}
     * bereits geprüft.
     */
    private function hreflang(): HreflangResolver
    {
        $routeConfig = new ShopRouteConfig($this->channels());
        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('findUrlByResourceLocator')->willReturn(null);

        return new HreflangResolver(
            $routeConfig,
            $this->contextResolver(),
            new ShopAbsoluteUrlResolver($webspaceManager, new ShopPathParser($routeConfig)),
            new ProductRepository($this->catalog(), new ProductMapper()),
            new TaxonRepository($this->catalog(), new TaxonMapper()),
        );
    }

    /**
     * Die Adresse, mit der die Produktliste geholt wurde.
     */
    private function productRequestUrl(): string
    {
        $found = null;

        // Die letzte: Davor fragt die Seite mit einem Produkt, ob die Shop-API den Preisfilter kennt (#3).
        foreach ($this->shop->requestedUrls() as $url) {
            if (\str_contains($url, '/products?')) {
                $found = \urldecode($url);
            }
        }

        return $found ?? self::fail('Es wurde keine Produktliste abgefragt.');
    }

    public function testADisturbedShopAnswersWithServiceUnavailableAndNotWithNotFound(): void
    {
        // Der teuerste Fehler, den es hier zu machen gibt: Ein Ausfall als 404
        // auszugeben lädt Suchmaschinen ein, den halben Katalog auszutragen,
        // weil der Shop fünf Minuten stand.
        $this->shop->onPath('channels', fn (): MockResponse => $this->shop->serverError());

        try {
            ($this->productController())($this->request('/p/winter-cap'), 'CAP_1');
            self::fail('Eine Störung des Shops muss eine Ausnahme erzeugen.');
        } catch (ServiceUnavailableHttpException $exception) {
            self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $exception->getStatusCode());
            self::assertSame(120, $exception->getHeaders()['Retry-After'] ?? null);
        }
    }

    public function testAnUnreachableShopAnswersWithServiceUnavailable(): void
    {
        $this->shop->onPath('channels', static fn (): MockResponse => throw new TransportException('Failed to connect'));

        $this->expectException(ServiceUnavailableHttpException::class);

        ($this->categoryController())($this->request('/k/caps'), 'caps');
    }

    public function testARemovedProductStillAnswersWithNotFound(): void
    {
        // Die Gegenprobe: Der Shop antwortet und kennt den Code nicht — dann
        // **ist** die Seite weg, und 404 ist richtig.
        $this->shop->onPath('products/WEG', fn (): MockResponse => $this->shop->notFound());

        $this->expectException(NotFoundHttpException::class);

        ($this->productController())($this->request('/p/weg'), 'WEG');
    }

    private function catalog(): CachedCatalogClient
    {
        return new CachedCatalogClient(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        );
    }

    private function contextResolver(): ShopContextResolver
    {
        return new ShopContextResolver(
            $this->channels(),
            new ChannelProvider(
                new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
                new ArrayAdapter(),
            ),
        );
    }

    private function registrar(): ShopRouteRegistrar
    {
        $routes = $this->createStub(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturn(null);
        $routes->method('add')->willReturnCallback(function (Route $route): void {
            $this->written[] = $route;
        });

        return new ShopRouteRegistrar($routes, $this->createStub(\Doctrine\ORM\EntityManagerInterface::class));
    }

    private function urls(): ShopUrlGenerator
    {
        $config = new ShopRouteConfig($this->channels());

        $routeGenerator = $this->createStub(RouteGeneratorInterface::class);
        $routeGenerator->method('generate')->willReturnCallback(
            static fn (string $slug, ?string $locale = null): string => '/' . $locale . $slug,
        );

        return new ShopUrlGenerator(new ShopPathParser($config), $routeGenerator);
    }

    private function twig(): Environment
    {
        $twig = new Environment(new ArrayLoader([
            '@WSCSuluSyliusHeadless/pages/product.html.twig' =>
                '<h1>{{ product.name }}</h1>'
                . '<p class="price">{{ variant.price.amount }}</p>'
                . '<p class="stock">{{ variant.inStock ? "ja" : "nein" }}</p>'
                . '{% for o in options %}<fieldset>{{ o.label }}'
                . '{% for v in o.values %}<label>{{ v.label }}</label>{% endfor %}</fieldset>{% endfor %}'
                . '{% for a in attributes %}<dt>{{ a.label }}</dt><dd>{{ a.displayValue }}</dd>{% endfor %}',
            '@WSCSuluSyliusHeadless/pages/category.html.twig' =>
                '<h1>{{ taxon.name }}</h1>'
                . '<p class="total">{{ total }}</p>'
                . '<p class="pages">{{ pagination.lastPage }}</p>'
                . '{% for c in subcategories %}<a class="sub">{{ c.name }}</a>{% endfor %}'
                . '{% for p in products %}<li>{{ p.name }}</li>{% endfor %}'
                . '<a class="next">{{ wsc_sylius_listing_url(pageUrl, listing.withPage(2)) }}</a>'
                . '{% if priceFilter %}<form class="price" data-from="{{ listing.priceFromInput }}" data-to="{{ listing.priceToInput }}" data-currency="{{ currencyCode }}"></form>{% endif %}'
                . '{% if priceFilter and listing.hasPriceRange %}<a class="reset">{{ wsc_sylius_listing_url(pageUrl, listing.withoutPriceRange) }}</a>{% endif %}',
        ]));

        $urls = $this->urls();
        $twig->addExtension(new ShopUrlExtension($urls, new SearchResultUrls($urls)));

        return $twig;
    }

    /**
     * @return array<string, array{channel_code: string, locales: array<string, string>, routes: array<string, mixed>}>
     */
    private function channels(): array
    {
        return [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE'],
                'routes' => [
                    'product' => ['de' => 'p'],
                    'category' => ['de' => 'k'],
                ],
            ],
        ];
    }

    /**
     * Ohne Geheimnis fragt der Client den Shop nie: Die Seite zeigt dann den Preis ohne Zusatz.
     */
    private function priceBasis(): PriceBasisClient
    {
        return new PriceBasisClient(
            new MockHttpClient(),
            new SyliusApiClient(new MockHttpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
            new MockClock('2026-12-06 12:00:00 UTC'),
            null,
        );
    }
}
