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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Sitemap;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\WebsiteBundle\Sitemap\SitemapUrl;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\PortalInformation;
use Sulu\Component\Webspace\Webspace;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;
use WSC\SuluSyliusHeadlessBundle\Sitemap\ProductSitemapProvider;
use WSC\SuluSyliusHeadlessBundle\Sitemap\SitemapWebspaceResolver;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft die Produkt-Sitemap (#23): welche Produkte erscheinen, welche nicht,
 * wie die Blätterung über mehr als eine Seite hinweg rechnet — und, seit dem
 * gefundenen Regressionsfehler, dass ein mehrsprachiger Webspace jedes Produkt
 * mit dem **richtigen** Sprachpräfix und nicht doppelt meldet.
 */
#[CoversClass(ProductSitemapProvider::class)]
final class ProductSitemapProviderTest extends TestCase
{
    private const string HOST = 'sulu-bundles.ddev.site';

    /**
     * Wie im realen Testprojekt: `en` als Standardsprache ohne Präfix, `de`
     * mit `/de` — das genaue Muster, an dem der Doppel-Eintrag gefunden wurde.
     *
     * @var array<string, string>
     */
    private const array PREFIXES = ['en' => '', 'de' => '/de'];

    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testIndexableProductsAppearOnceInEachConfiguredLanguageWithTheCorrectPrefix(): void
    {
        $provider = $this->provider(['cap', 'scarf'], overrides: []);

        $urls = $provider->build(1, 'https', self::HOST);

        // Zuerst die Standardsprache ohne Präfix, dann `de` mit `/de` —
        // dieselbe Reihenfolge, in der die Kanal-Konfiguration die Sprachen
        // nennt. Vor dem Fix stand hier jede Adresse zusätzlich ein zweites
        // Mal, unverändert und ohne Präfix (#23-Regression).
        self::assertSame([
            'https://sulu-bundles.ddev.site/p/cap',
            'https://sulu-bundles.ddev.site/p/scarf',
            'https://sulu-bundles.ddev.site/de/p/cap',
            'https://sulu-bundles.ddev.site/de/p/scarf',
        ], \array_map(static fn (SitemapUrl $url): string => $url->getLoc(), $urls));

        self::assertSame(['en', 'en', 'de', 'de'], \array_map(static fn (SitemapUrl $url): string => $url->getLocale(), $urls));
    }

    public function testAProductOverriddenToNoindexIsExcludedInEveryLanguage(): void
    {
        $provider = $this->provider(['cap', 'scarf'], overrides: ['cap' => 'noindex,nofollow']);

        $urls = $provider->build(1, 'https', self::HOST);

        self::assertSame([
            'https://sulu-bundles.ddev.site/p/scarf',
            'https://sulu-bundles.ddev.site/de/p/scarf',
        ], \array_map(static fn (SitemapUrl $url): string => $url->getLoc(), $urls));
    }

    public function testAnUnknownHostYieldsNeitherEntriesNorPages(): void
    {
        $provider = $this->provider(['cap'], overrides: []);

        self::assertSame([], $provider->build(1, 'https', 'fremd.example.com'));
        self::assertSame(0, $provider->getMaxPage('https', 'fremd.example.com'));
    }

    public function testAWebspaceWithoutAMatchingPortalForAHostIsSkippedWithoutError(): void
    {
        // Das Portal kennt den Webspace, aber nicht für diesen Host — etwa
        // eine Fehlkonfiguration. Der Eintrag entfällt, die Sitemap bricht
        // nicht ab (siehe ShopAbsoluteUrlResolver::resolve()).
        $provider = $this->provider(['cap'], overrides: [], prefixes: []);

        self::assertSame([], $provider->build(1, 'https', self::HOST));
    }

    public function testPaginationSplitsProductsAcrossPages(): void
    {
        // Fünf Produkte, aber nur Platz für zwei je Sitemap-Seite — dieselbe
        // Blättergrenze, die im Betrieb bei 50000 läge (#23). Einsprachig,
        // damit die Blätterung selbst im Mittelpunkt bleibt.
        $codes = ['a', 'b', 'c', 'd', 'e'];
        $provider = $this->provider($codes, overrides: [], pageSize: 2, prefixes: ['en' => ''], locales: ['en' => 'en_US']);

        self::assertSame(3, $provider->getMaxPage('https', self::HOST));

        $page1 = $provider->build(1, 'https', self::HOST);
        $page2 = $provider->build(2, 'https', self::HOST);
        $page3 = $provider->build(3, 'https', self::HOST);

        self::assertSame(['/a', '/b'], $this->slugsOf($page1));
        self::assertSame(['/c', '/d'], $this->slugsOf($page2));
        self::assertSame(['/e'], $this->slugsOf($page3));
    }

    /**
     * @param list<SitemapUrl> $urls
     *
     * @return list<string>
     */
    private function slugsOf(array $urls): array
    {
        return \array_map(
            static fn (SitemapUrl $url): string => '/' . \substr($url->getLoc(), (int) \strrpos($url->getLoc(), '/') + 1),
            $urls,
        );
    }

    /**
     * @param list<string>          $codes
     * @param array<string, string> $overrides Code => Robots-Wert
     * @param array<string, string> $prefixes  Sulu-Locale => Adresspräfix, wie Sulus Portal es lieferte
     * @param array<string, string> $locales   Sulu-Locale => Sylius-Locale
     */
    private function provider(
        array $codes,
        array $overrides,
        int $pageSize = 50000,
        string $host = self::HOST,
        array $prefixes = self::PREFIXES,
        array $locales = ['en' => 'en_US', 'de' => 'de_DE'],
    ): ProductSitemapProvider {
        $this->shop->onPath('products', function (string $url) use ($codes): MockResponse {
            $query = [];
            \parse_str((string) \parse_url($url, \PHP_URL_QUERY), $query);
            $page = isset($query['page']) ? (int) $query['page'] : 1;
            $itemsPerPage = isset($query['itemsPerPage']) ? (int) $query['itemsPerPage'] : 24;

            $offset = ($page - 1) * $itemsPerPage;
            $slice = \array_slice($codes, $offset, $itemsPerPage);
            $hasNext = ($offset + $itemsPerPage) < \count($codes);

            $payload = [
                'hydra:totalItems' => \count($codes),
                'hydra:member' => \array_map(
                    static fn (string $code): array => ['code' => $code, 'name' => $code, 'slug' => $code],
                    $slice,
                ),
            ];

            if ($hasNext) {
                $payload['hydra:view'] = ['hydra:next' => '/api/v2/shop/products?page=' . ($page + 1)];
            }

            return $this->shop->item($payload);
        });

        foreach ($codes as $code) {
            $value = $overrides[$code] ?? null;
            $this->shop->onPath(
                'products/' . $code . '/attributes',
                fn (): MockResponse => $this->shop->collection(null === $value ? [] : [
                    ['code' => RobotsResolver::ATTRIBUTE_CODE, 'name' => 'Robots', 'value' => $value, 'type' => 'text'],
                ]),
            );
        }

        $catalog = new CachedCatalogClient(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        );
        $products = new ProductRepository($catalog, new ProductMapper());
        $channels = $this->channels($locales);
        $routeConfig = new ShopRouteConfig($channels);
        $webspaceManager = $this->webspaceManager($host, $prefixes);

        return new ProductSitemapProvider(
            new SitemapWebspaceResolver($webspaceManager, $routeConfig, 'test'),
            new ShopContextResolver(
                $channels,
                new ChannelProvider(new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL), new ArrayAdapter()),
            ),
            $products,
            $routeConfig,
            new RobotsResolver(),
            new ShopAbsoluteUrlResolver($webspaceManager, new ShopPathParser($routeConfig)),
            $pageSize,
        );
    }

    /**
     * Bildet nach, was {@see \Sulu\Component\Webspace\Manager\WebspaceManager::findUrlByResourceLocator()}
     * live liefert: eine Adresse mit dem Präfix der jeweiligen Sprache, oder
     * `null`, wenn Host oder Sprache dem Portal unbekannt sind.
     *
     * @param array<string, string> $prefixes Sulu-Locale => Adresspräfix
     */
    private function webspaceManager(string $host, array $prefixes): WebspaceManagerInterface
    {
        $webspace = new Webspace();
        $webspace->setKey('website');

        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('findPortalInformationsByHostIncludingSubdomains')->willReturnCallback(
            static fn (string $requestedHost): array => $host === $requestedHost
                ? [new PortalInformation(1, $webspace)]
                : [],
        );
        $webspaceManager->method('findUrlByResourceLocator')->willReturnCallback(
            static function (
                ?string $resourceLocator,
                ?string $environment,
                string $locale,
                ?string $webspaceKey,
                ?string $requestedHost,
                ?string $scheme,
            ) use ($host, $prefixes): ?string {
                if ($requestedHost !== $host || !isset($prefixes[$locale])) {
                    return null;
                }

                return $scheme . '://' . $host . $prefixes[$locale] . $resourceLocator;
            },
        );

        return $webspaceManager;
    }

    /**
     * @param array<string, string> $locales
     *
     * @return array<string, array{channel_code: string, locales: array<string, string>, routes: array<string, mixed>}>
     */
    private function channels(array $locales): array
    {
        return [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => $locales,
                'routes' => [
                    'product' => \array_fill_keys(\array_keys($locales), 'p'),
                    'category' => \array_fill_keys(\array_keys($locales), 'k'),
                ],
            ],
        ];
    }
}
