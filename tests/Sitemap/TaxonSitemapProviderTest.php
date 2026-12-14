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
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;
use WSC\SuluSyliusHeadlessBundle\Sitemap\SitemapWebspaceResolver;
use WSC\SuluSyliusHeadlessBundle\Sitemap\TaxonSitemapProvider;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft die Kategorie-Sitemap (#23): unveränderte Ansichten je Wurzelkategorie,
 * die globale Robots-Voreinstellung, die Blätterung — und, seit dem gefundenen
 * Regressionsfehler, dass ein mehrsprachiger Webspace jede Kategorie mit dem
 * **richtigen** Sprachpräfix und nicht doppelt meldet.
 */
#[CoversClass(TaxonSitemapProvider::class)]
final class TaxonSitemapProviderTest extends TestCase
{
    private const string HOST = 'sulu-bundles.ddev.site';

    /**
     * Wie im realen Testprojekt: `en` als Standardsprache ohne Präfix, `de`
     * mit `/de`.
     *
     * @var array<string, string>
     */
    private const array PREFIXES = ['en' => '', 'de' => '/de'];

    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testIndexableTaxonsAppearOnceInEachConfiguredLanguageWithTheCorrectPrefix(): void
    {
        $provider = $this->provider(['men', 'women']);

        $urls = $provider->build(1, 'https', self::HOST);

        // Vor dem Fix stand hier jede Adresse zusätzlich ein zweites Mal,
        // unverändert und ohne Präfix (#23-Regression).
        self::assertSame([
            'https://sulu-bundles.ddev.site/k/men',
            'https://sulu-bundles.ddev.site/k/women',
            'https://sulu-bundles.ddev.site/de/k/men',
            'https://sulu-bundles.ddev.site/de/k/women',
        ], \array_map(static fn (SitemapUrl $url): string => $url->getLoc(), $urls));

        self::assertSame(['en', 'en', 'de', 'de'], \array_map(static fn (SitemapUrl $url): string => $url->getLocale(), $urls));
    }

    public function testAGlobalNoindexDefaultExcludesEveryTaxonInEveryLanguage(): void
    {
        // Die unveränderte Ansicht folgt der globalen Voreinstellung wie eine
        // Produktseite (#22) — nichts Kategoriespezifisches hier.
        $provider = $this->provider(['men', 'women'], robotsDefault: 'noindex,follow');

        self::assertSame([], $provider->build(1, 'https', self::HOST));
    }

    public function testAnUnknownHostYieldsNeitherEntriesNorPages(): void
    {
        $provider = $this->provider(['men']);

        self::assertSame([], $provider->build(1, 'https', 'fremd.example.com'));
        self::assertSame(0, $provider->getMaxPage('https', 'fremd.example.com'));
    }

    public function testAWebspaceWithoutAMatchingPortalForAHostIsSkippedWithoutError(): void
    {
        // Das Portal kennt den Webspace, aber liefert für keine der Sprachen
        // eine Adresse — etwa eine Fehlkonfiguration. Die Einträge entfallen,
        // die Sitemap bricht nicht ab (siehe ShopAbsoluteUrlResolver::resolve()).
        $provider = $this->provider(['men'], prefixes: []);

        self::assertSame([], $provider->build(1, 'https', self::HOST));
    }

    public function testPaginationSplitsTaxonsAcrossPages(): void
    {
        $codes = ['a', 'b', 'c', 'd', 'e'];
        $provider = $this->provider($codes, pageSize: 2, prefixes: ['en' => ''], locales: ['en' => 'en_US']);

        self::assertSame(3, $provider->getMaxPage('https', self::HOST));

        self::assertSame(['/a', '/b'], $this->slugsOf($provider->build(1, 'https', self::HOST)));
        self::assertSame(['/c', '/d'], $this->slugsOf($provider->build(2, 'https', self::HOST)));
        self::assertSame(['/e'], $this->slugsOf($provider->build(3, 'https', self::HOST)));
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
     * @param array<string, string> $prefixes Sulu-Locale => Adresspräfix, wie Sulus Portal es lieferte
     * @param array<string, string> $locales  Sulu-Locale => Sylius-Locale
     */
    private function provider(
        array $codes,
        ?string $robotsDefault = null,
        int $pageSize = 50000,
        string $host = self::HOST,
        array $prefixes = self::PREFIXES,
        array $locales = ['en' => 'en_US', 'de' => 'de_DE'],
    ): TaxonSitemapProvider {
        $this->shop->onPath('taxons', fn () => $this->shop->collection(\array_map(
            static fn (string $code): array => ['code' => $code, 'name' => $code, 'slug' => $code],
            $codes,
        )));

        $catalog = new CachedCatalogClient(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        );
        $taxons = new TaxonRepository($catalog, new TaxonMapper());
        $channels = $this->channels($locales, $robotsDefault);
        $routeConfig = new ShopRouteConfig($channels);
        $webspaceManager = $this->webspaceManager($host, $prefixes);

        return new TaxonSitemapProvider(
            new SitemapWebspaceResolver($webspaceManager, $routeConfig, 'test'),
            new ShopContextResolver(
                $channels,
                new ChannelProvider(new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL), new ArrayAdapter()),
            ),
            $taxons,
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
     * @return array<string, array{channel_code: string, locales: array<string, string>, routes: array<string, mixed>, robots_default?: string}>
     */
    private function channels(array $locales, ?string $robotsDefault): array
    {
        $channel = [
            'channel_code' => 'FASHION_WEB',
            'locales' => $locales,
            'routes' => [
                'product' => \array_fill_keys(\array_keys($locales), 'p'),
                'category' => \array_fill_keys(\array_keys($locales), 'k'),
            ],
        ];

        if (null !== $robotsDefault) {
            $channel['robots_default'] = $robotsDefault;
        }

        return ['website' => $channel];
    }
}
