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
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\Webspace;
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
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
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;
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
use WSC\SuluSyliusHeadlessBundle\Tests\Twig\RecentlyViewedExtensionFactory;
use WSC\SuluSyliusHeadlessBundle\Tests\Twig\TrackingExtensionFactory;
use WSC\SuluSyliusHeadlessBundle\Twig\ShopUrlExtension;

/**
 * Prüft die Produktseite mit ihren **echten** Templates (#21).
 *
 * Anders als in {@see ShopPageControllerTest} kommt hier kein Attrappen-Template
 * zum Einsatz: Genau der Ausschnitt, der die Variantenadresse betrifft — das
 * Canonical-Tag und der Verlinken-Hinweis —, steht im echten `head`-Block und
 * im echten Inhalt. Ein Test gegen eine erfundene Vorlage wäre hier ein Test
 * über nichts.
 */
#[CoversClass(ProductPageController::class)]
final class ProductPageRenderTest extends TestCase
{
    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testTheCanonicalTagIgnoresTheChosenOption(): void
    {
        $response = ($this->controller())(
            $this->request('/p/winter-cap', ['option' => ['size' => 'size_l']]),
            'CAP_1',
        );

        $content = (string) $response->getContent();

        // Absolut, mit Schema und Host — und immer dieselbe Adresse, egal
        // welche Ausführung gerade gezeigt wird.
        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.com/de/p/winter-cap">',
            $content,
        );

        // Der Verlinken-Hinweis dagegen zeigt genau die gewählte Ausführung.
        self::assertStringContainsString('href="/de/p/winter-cap-l"', $content);
        self::assertStringContainsString('Diese Ausführung verlinken', $content);
    }

    public function testTheProductPageMarksItselfForRecentlyViewedWithoutAnyServerState(): void
    {
        $response = ($this->controller())($this->request('/p/pure-cap'), 'CAP_2');
        $content = (string) $response->getContent();

        // Nur der Code, nur im Markup — der Server merkt sich nichts.
        self::assertStringContainsString('data-wsc-sylius-viewed="CAP_2"', $content);
        self::assertStringContainsString('window.wscSyliusRecent', $content);
        self::assertNull($response->headers->get('Set-Cookie'));
    }

    public function testAProductWithoutOptionsOffersNoPermalink(): void
    {
        $response = ($this->controller())($this->request('/p/pure-cap'), 'CAP_2');

        $content = (string) $response->getContent();

        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.com/de/p/pure-cap">',
            $content,
        );
        self::assertStringNotContainsString('Diese Ausführung verlinken', $content);
    }

    public function testAKnownVariantAddressIsDeliveredInPlace(): void
    {
        // So, wie Sulu es aus der Route-Tabelle heraus täte: dieselbe Anfrage,
        // nur mit dem zusätzlichen Adressteil der Ausführung.
        $response = ($this->controller())($this->request('/p/winter-cap-l'), 'CAP_1', 'CAP_1-l');

        self::assertNotInstanceOf(RedirectResponse::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = (string) $response->getContent();

        self::assertStringContainsString('checked>', $content);
        self::assertStringContainsString('data-wsc-sylius-stock', $content);
        self::assertStringContainsString('nicht verfügbar', $content);

        // Weiterhin die Adresse des Hauptartikels, nicht die eigene.
        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.com/de/p/winter-cap">',
            $content,
        );
    }

    public function testARemovedVariantIsGone(): void
    {
        $this->expectException(NotFoundHttpException::class);

        ($this->controller())($this->request('/p/winter-cap-xl'), 'CAP_1', 'CAP_1-xl');
    }

    public function testTheProductPageIsIndexFollowWithoutAnOverride(): void
    {
        // Ausgeschrieben, nicht dem Fehlen eines Tags überlassen (#22).
        $response = ($this->controller())($this->request('/p/winter-cap'), 'CAP_1');

        self::assertStringContainsString('<meta name="robots" content="index,follow">', (string) $response->getContent());
    }

    public function testTaxOnTopIsMarkedOnlyForTheVariantsTheShopNamesAndTheHintIsSwitchedByTheScript(): void
    {
        // Der Shop nennt nur CAP_1-l als „zzgl.": Die Seite zeigt für die gewählte Ausführung S keinen Zusatz,
        // legt ihn aber für L bereit, damit das Skript ihn bei der Auswahl einblenden kann (#75).
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(\json_encode([
            'variants' => [
                'CAP_1-s' => ['taxCategory' => 'clothing', 'rate' => 0.07, 'includedInPrice' => true],
                'CAP_1-l' => ['taxCategory' => 'other', 'rate' => 0.2, 'includedInPrice' => false],
            ],
        ], \JSON_THROW_ON_ERROR)));
        $this->priceBasis = new PriceBasisClient(
            $http,
            new SyliusApiClient($http, ShopApiMock::BASE_URL),
            new ArrayAdapter(),
            new MockClock('2026-12-06 12:00:00 UTC'),
            'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
        );

        $html = (string) ($this->controller())($this->request('/p/winter-cap'), 'CAP_1')->getContent();

        self::assertMatchesRegularExpression('/data-wsc-sylius-tax-on-top hidden>zzgl\. MwSt\./', $html);
        self::assertStringContainsString('"taxOnTop":true', $html);
        self::assertStringContainsString('"taxOnTop":false', $html);

        $html = (string) ($this->controller())($this->request('/p/winter-cap-l'), 'CAP_1', 'CAP_1-l')->getContent();

        self::assertMatchesRegularExpression('/data-wsc-sylius-tax-on-top>zzgl\. MwSt\./', $html);
    }

    public function testWithoutAnAnswerFromTheShopThePriceStandsWithoutAHint(): void
    {
        $html = (string) ($this->controller())($this->request('/p/winter-cap'), 'CAP_1')->getContent();

        self::assertMatchesRegularExpression('/data-wsc-sylius-tax-on-top hidden>/', $html);
        self::assertStringNotContainsString('"taxOnTop":true', $html);
    }

    public function testAVariantAddressIsNoIndexFollowByDefault(): void
    {
        // Sie hat mit #21 ein Canonical auf den Hauptartikel, soll aber
        // trotzdem gefunden werden können — die eingebaute Voreinstellung
        // von RobotsResolver::forVariant().
        $response = ($this->controller())($this->request('/p/winter-cap-l'), 'CAP_1', 'CAP_1-l');

        self::assertStringContainsString('<meta name="robots" content="noindex,follow">', (string) $response->getContent());
    }

    public function testAProductLevelOverrideAppliesToTheProductAndToEveryVariant(): void
    {
        $controller = $this->controller();

        // Im Shop-Admin als Produktangabe gepflegt (#22) — keine Änderung an
        // der Shop-API nötig, ein gewöhnliches Attribut genügt.
        $this->shop->onPath('products/CAP_1/attributes', fn (): MockResponse => $this->shop->collection([
            ['code' => 'wsc_seo_robots', 'name' => 'Robots', 'value' => 'index,nofollow', 'type' => 'text'],
        ]));

        $productPage = (string) $controller($this->request('/p/winter-cap'), 'CAP_1')->getContent();
        self::assertStringContainsString('<meta name="robots" content="index,nofollow">', $productPage);

        $variantPage = (string) $controller($this->request('/p/winter-cap-l'), 'CAP_1', 'CAP_1-l')->getContent();
        self::assertStringContainsString('<meta name="robots" content="index,nofollow">', $variantPage);
    }

    public function testARenamedVariantRedirectsItsOldAddressToTheNewOne(): void
    {
        // Der Controller muss stehen, bevor die Antwort umgestellt wird —
        // sonst registriert sein eigener Aufbau die ursprüngliche Antwort
        // erneut und überschreibt die hier gesetzte.
        $controller = $this->controller();

        // Im Shop heisst der Wert inzwischen "XL" statt "L" — dieselbe Lage
        // wie ein geänderter Produkt-Slug, nur bei der Ausführung. Die alte
        // Adresse "winter-cap-l" muss auf die neue "winter-cap-xl" zeigen,
        // nicht ins Leere laufen.
        $this->shop->productOptions(
            ['size' => 'Grösse'],
            ['size_s' => ['size', 'S'], 'size_l' => ['size', 'XL']],
        );

        $response = $controller($this->request('/p/winter-cap-l'), 'CAP_1', 'CAP_1-l');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode());
        self::assertSame('/de/p/winter-cap-xl', $response->getTargetUrl());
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

    private ?PriceBasisClient $priceBasis = null;

    private function controller(): ProductPageController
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
        $this->shop->onPath('products/CAP_2', fn (): MockResponse => $this->shop->item([
            // Ein Produkt ohne Optionen — die eine Adresse reicht, ein
            // Verlinken-Hinweis wäre hier redundant.
            'code' => 'CAP_2', 'name' => 'Reine Mütze', 'slug' => 'pure-cap',
            'defaultVariant' => '/api/v2/shop/product-variants/CAP_2-default',
            'defaultVariantData' => [
                '@id' => '/api/v2/shop/product-variants/CAP_2-default',
                'name' => 'Standard', 'inStock' => true, 'price' => 900,
            ],
        ]));

        $this->shop->onPath('product-variants', fn (string $url): MockResponse => match (true) {
            \str_contains($url, 'CAP_2') => $this->shop->collection([]),
            default => $this->shop->collection([
                [
                    'code' => 'CAP_1-s', 'name' => 'S', 'inStock' => true, 'price' => 1000,
                    'optionValues' => ['/api/v2/shop/product-options/size/values/size_s'],
                ],
                [
                    'code' => 'CAP_1-l', 'name' => 'L', 'inStock' => false, 'price' => 1200,
                    'optionValues' => ['/api/v2/shop/product-options/size/values/size_l'],
                ],
            ]),
        });
        $this->shop->productOptions(
            ['size' => 'Grösse'],
            ['size_s' => ['size', 'S'], 'size_l' => ['size', 'L']],
        );
        $this->shop->onPath('products/CAP_1/attributes', fn (): MockResponse => $this->shop->collection([]));
        $this->shop->onPath('products/CAP_2/attributes', fn (): MockResponse => $this->shop->collection([]));

        $catalog = new CachedCatalogClient(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        );

        return new ProductPageController(
            new ShopRequestContext(),
            new ShopContextResolver(
                $this->channels(),
                new ChannelProvider(new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL), new ArrayAdapter()),
            ),
            $this->registrar(),
            $this->urls(),
            $this->twig(),
            new NullLogger(),
            new ProductRepository($catalog, new ProductMapper()),
            new ProductOptionRepository($catalog),
            new VariantSelector(),
            new VariantSlugGenerator(),
            new ShopRouteConfig($this->channels()),
            new RobotsResolver(),
            $this->hreflang(),
            $this->priceBasis(),
        );
    }

    /**
     * Ohne eigene Aussage über Hreflang genügt ein Anbieter, der zu keiner
     * Sprache eine Adresse findet.
     */
    private function hreflang(): HreflangResolver
    {
        $routeConfig = new ShopRouteConfig($this->channels());
        $catalog = new CachedCatalogClient(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        );
        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('findUrlByResourceLocator')->willReturn(null);

        return new HreflangResolver(
            $routeConfig,
            new ShopContextResolver(
                $this->channels(),
                new ChannelProvider(new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL), new ArrayAdapter()),
            ),
            new ShopAbsoluteUrlResolver($webspaceManager, new ShopPathParser($routeConfig)),
            new ProductRepository($catalog, new ProductMapper()),
            new TaxonRepository($catalog, new TaxonMapper()),
        );
    }

    private function registrar(): ShopRouteRegistrar
    {
        // Was gemerkt wird, prüft ShopPageControllerTest bereits — hier geht
        // es um die Darstellung, deshalb genügt ein Stub, der nichts verwirft.
        $routes = $this->createStub(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturn(null);

        return new ShopRouteRegistrar($routes, $this->createStub(\Doctrine\ORM\EntityManagerInterface::class));
    }

    private function urls(): ShopUrlGenerator
    {
        $config = new ShopRouteConfig($this->channels());

        // Anders als der Stub in ShopPageControllerTest kennt dieser die
        // Referenzart: Nur so lässt sich prüfen, dass das Canonical-Tag
        // wirklich absolut ist und nicht bloss zufällig gleich aussieht.
        $routeGenerator = $this->createStub(RouteGeneratorInterface::class);
        $routeGenerator->method('generate')->willReturnCallback(
            static function (
                string $slug,
                ?string $locale = null,
                ?string $webspace = null,
                int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH,
            ): string {
                $path = '/' . $locale . $slug;

                return UrlGeneratorInterface::ABSOLUTE_URL === $referenceType
                    ? 'https://example.com' . $path
                    : $path;
            },
        );

        $webspace = new Webspace();
        $webspace->setKey('website');

        $analyzer = $this->createStub(RequestAnalyzerInterface::class);
        $analyzer->method('getWebspace')->willReturn($webspace);
        $analyzer->method('getCurrentLocalization')->willReturn(new Localization('de'));

        return new ShopUrlGenerator(new ShopPathParser($config), $routeGenerator, $analyzer);
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader([__DIR__ . '/../../templates'], __DIR__ . '/../..'));
        $urls = $this->urls();
        $twig->addExtension(new ShopUrlExtension($urls, new SearchResultUrls($urls)));
        $twig->addExtension(TrackingExtensionFactory::inactive());
        $twig->addExtension(RecentlyViewedExtensionFactory::enabled());

        $loader = $twig->getLoader();

        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(__DIR__ . '/../../templates', 'WSCSuluSyliusHeadless');
        }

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
        return $this->priceBasis ?? new PriceBasisClient(
            new MockHttpClient(),
            new SyliusApiClient(new MockHttpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
            new MockClock('2026-12-06 12:00:00 UTC'),
            null,
        );
    }
}
