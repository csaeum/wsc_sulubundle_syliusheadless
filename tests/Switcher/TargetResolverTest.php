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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Switcher;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Route\Domain\Model\Route;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\CountryRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Switcher\CurrentPage;
use WSC\SuluSyliusHeadlessBundle\Switcher\DomainEntry;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetResolver;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetShop;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetShopFactory;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft die Zielseiten-Auflösung des Switchers (#33): dieselbe Seite im Ziel, wenn es sie gibt,
 * sonst die Startseite — nie ein Fehler, nie ein Ziel im Nichts.
 */
#[CoversClass(TargetResolver::class)]
#[CoversClass(TargetShopFactory::class)]
final class TargetResolverTest extends TestCase
{
    private const string HOST = 'sulu-bundles.ddev.site';

    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    private function entry(string $channel = 'FASHION_WEB', string $locale = 'de', string $webspace = 'website_at'): DomainEntry
    {
        return new DomainEntry('dach', 'at', $webspace, $locale, $channel, 'AT', 'Österreich');
    }

    private function product(string $code, ?string $slug): void
    {
        $this->shop->onPath('products/' . $code, fn (): MockResponse => null === $slug
            ? $this->shop->notFound()
            : $this->shop->item(['code' => $code, 'name' => $code, 'slug' => $slug]));
    }

    private function resolver(?RouteRepositoryInterface $routes = null, bool $withHome = true): TargetResolver
    {
        $channels = [
            'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE'], 'routes' => ['product' => ['de' => 'p'], 'category' => ['de' => 'k']]],
            'website_at' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE'], 'routes' => ['product' => ['de' => 'p'], 'category' => ['de' => 'k']]],
        ];
        $routeConfig = new ShopRouteConfig($channels);

        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('findUrlByResourceLocator')->willReturnCallback(
            static fn (?string $locator, ?string $env, string $locale, ?string $webspace, ?string $host, ?string $scheme): ?string => $withHome || '/' !== $locator
                ? $scheme . '://' . $host . '/' . $webspace . $locator
                : null,
        );

        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL);
        $cache = new ArrayAdapter();
        $catalog = new CachedCatalogClient($client, $cache);
        $default = new TargetShop(
            new ChannelProvider($client, $cache),
            new ProductRepository($catalog, new ProductMapper()),
            new TaxonRepository($catalog, new TaxonMapper()),
            new CountryRepository($catalog),
        );

        return new TargetResolver(
            new TargetShopFactory($default, ShopApiMock::BASE_URL, $this->shop->httpClient(), $cache, new ProductMapper(), new TaxonMapper()),
            new ShopAbsoluteUrlResolver($webspaceManager, new ShopPathParser($routeConfig)),
            $webspaceManager,
            $routes ?? $this->createStub(RouteRepositoryInterface::class),
            ['website' => ['locales' => ['de' => 'de_DE']], 'website_at' => ['locales' => ['de' => 'de_DE']]],
        );
    }

    public function testAProductLandsOnTheSameProductInTheTarget(): void
    {
        $this->product('cap', 'muetze');

        $target = $this->resolver()->resolve(
            $this->entry(),
            CurrentPage::shop(ShopResourceType::Product, 'cap'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertTrue($target->exact);
        self::assertSame('https://' . self::HOST . '/website_at/p/muetze', $target->url);
    }

    public function testATaxonLandsOnTheSameCategoryInTheTarget(): void
    {
        $this->shop->onPath('taxons/shirts', fn (): MockResponse => $this->shop->item(['code' => 'shirts', 'name' => 'Hemden', 'slug' => 'hemden']));

        $target = $this->resolver()->resolve(
            $this->entry(),
            CurrentPage::shop(ShopResourceType::Taxon, 'shirts'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertSame('https://' . self::HOST . '/website_at/k/hemden', $target->url);
        self::assertTrue($target->exact);
    }

    public function testAMissingCounterpartFallsBackToTheHomePage(): void
    {
        $this->product('cap', null);

        $target = $this->resolver()->resolve(
            $this->entry(),
            CurrentPage::shop(ShopResourceType::Product, 'cap'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertFalse($target->exact);
        self::assertSame('https://' . self::HOST . '/website_at/', $target->url);
    }

    public function testAnOutageInTheTargetShopFallsBackToTheHomePage(): void
    {
        $this->shop->onPath('products/cap', fn (): MockResponse => $this->shop->serverError());

        $target = $this->resolver()->resolve(
            $this->entry(),
            CurrentPage::shop(ShopResourceType::Product, 'cap'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertFalse($target->exact);
    }

    public function testAChannelMismatchFallsBackInsteadOfShowingTheWrongShop(): void
    {
        $this->product('cap', 'muetze');

        // Das Ziel erwartet "AT_WEB", die API antwortet mit "FASHION_WEB": falscher Hostname.
        $target = $this->resolver()->resolve(
            $this->entry('AT_WEB'),
            CurrentPage::shop(ShopResourceType::Product, 'cap'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertFalse($target->exact);
    }

    public function testALocaleWithoutAShopLocaleFallsBack(): void
    {
        $this->product('cap', 'muetze');

        $target = $this->resolver()->resolve(
            $this->entry(locale: 'fr'),
            CurrentPage::shop(ShopResourceType::Product, 'cap'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertFalse($target->exact);
    }

    public function testAnEditorialPageInTheSameWebspaceFindsItsTranslation(): void
    {
        $routes = $this->createMock(RouteRepositoryInterface::class);
        $routes->expects(self::once())->method('findOneBy')->with([
            'resourceKey' => 'pages',
            'resourceId' => 'uuid-1',
            'locale' => 'de',
            'webspace' => 'website',
        ])->willReturn(new Route('pages', 'uuid-1', 'de', '/ueber-uns', 'website'));

        $target = $this->resolver($routes)->resolve(
            $this->entry(webspace: 'website'),
            CurrentPage::editorial('pages', 'uuid-1'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertSame('https://' . self::HOST . '/website/ueber-uns', $target->url);
        self::assertTrue($target->exact);
    }

    public function testAnEditorialPageWithoutATranslationFallsBackToTheHomePage(): void
    {
        $routes = $this->createStub(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturn(null);

        $target = $this->resolver($routes)->resolve(
            $this->entry(webspace: 'website'),
            CurrentPage::editorial('pages', 'uuid-1'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertFalse($target->exact);
    }

    public function testAnEditorialPageInAnotherWebspaceHasNoMappingAndFallsBack(): void
    {
        $routes = $this->createMock(RouteRepositoryInterface::class);
        $routes->expects(self::never())->method('findOneBy');

        $target = $this->resolver($routes)->resolve(
            $this->entry(),
            CurrentPage::editorial('pages', 'uuid-1'),
            'website',
            self::HOST,
            'https',
        );

        self::assertNotNull($target);
        self::assertFalse($target->exact);
    }

    public function testAnUnknownPageLandsOnTheHomePage(): void
    {
        $target = $this->resolver()->resolve($this->entry(), CurrentPage::unknown(), 'website', self::HOST, 'https');

        self::assertNotNull($target);
        self::assertSame('https://' . self::HOST . '/website_at/', $target->url);
        self::assertFalse($target->exact);
    }

    public function testATargetWithoutAnyAddressIsLeftOut(): void
    {
        $target = $this->resolver(withHome: false)->resolve($this->entry(), CurrentPage::unknown(), 'website', self::HOST, 'https');

        self::assertNull($target);
    }

    public function testTheFactoryReusesTheDefaultShopAndBuildsOneForAForeignAddress(): void
    {
        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL);
        $cache = new ArrayAdapter();
        $catalog = new CachedCatalogClient($client, $cache);
        $default = new TargetShop(
            new ChannelProvider($client, $cache),
            new ProductRepository($catalog, new ProductMapper()),
            new TaxonRepository($catalog, new TaxonMapper()),
            new CountryRepository($catalog),
        );
        $factory = new TargetShopFactory($default, ShopApiMock::BASE_URL, $this->shop->httpClient(), $cache, new ProductMapper(), new TaxonMapper());

        $own = new DomainEntry('g', 'a', 'w', 'de', 'X', apiBaseUrl: 'https://at.shop.example.com/api/v2/shop/');

        self::assertSame($default, $factory->forEntry($this->entry()));
        self::assertSame($default, $factory->forEntry(new DomainEntry('g', 'a', 'w', 'de', 'X', apiBaseUrl: ShopApiMock::BASE_URL . '/')));
        self::assertNotSame($default, $factory->forEntry($own));
        self::assertSame($factory->forEntry($own), $factory->forEntry($own));
    }
}
