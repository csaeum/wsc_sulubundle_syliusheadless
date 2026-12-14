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
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Manager\WebspaceCollection;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\Webspace;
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
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Switcher\DeliveryNotice;
use WSC\SuluSyliusHeadlessBundle\Switcher\DomainGroups;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetResolver;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetShop;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetShopFactory;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft den Lieferländer-Hinweis (#34): nur mit Alternative, die ein weiteres Land beliefert; der
 * aktuelle Shop steht nie in der Liste; ein stummer Shop kostet nur seinen Eintrag.
 */
#[CoversClass(DeliveryNotice::class)]
final class DeliveryNoticeTest extends TestCase
{
    private const string OTHER = 'https://at.shop.example.com/api/v2/shop';

    /**
     * @param array<string, list<string>> $countriesByHost Länder-Codes je Hostname des Shops
     */
    private function notice(array $countriesByHost, bool $otherDown = false, string $otherChannel = 'AT_WEB'): DeliveryNotice
    {
        $shop = new ShopApiMock();
        $shop->onPath('channels', function (string $url) use ($shop, $otherChannel) {
            return $shop->collection([[
                'code' => \str_contains($url, 'at.shop') ? $otherChannel : 'FASHION_WEB',
                'baseCurrency' => '/api/v2/shop/currencies/EUR',
                'defaultLocale' => '/api/v2/shop/locales/de_DE',
                'locales' => ['/api/v2/shop/locales/de_DE'],
            ]]);
        });
        $shop->onPath('countries', function (string $url) use ($shop, $countriesByHost, $otherDown): MockResponse {
            $host = (string) \parse_url($url, \PHP_URL_HOST);

            if ($otherDown && \str_contains($host, 'at.shop')) {
                return $shop->serverError();
            }

            return $shop->collection(\array_map(
                static fn (string $code): array => ['code' => $code, 'name' => $code . '-Land'],
                $countriesByHost[$host] ?? [],
            ));
        });

        $client = new SyliusApiClient($shop->httpClient(), ShopApiMock::BASE_URL);
        $cache = new ArrayAdapter();
        $catalog = new CachedCatalogClient($client, $cache);
        $default = new TargetShop(
            new ChannelProvider($client, $cache),
            new ProductRepository($catalog, new ProductMapper()),
            new TaxonRepository($catalog, new TaxonMapper()),
            new CountryRepository($catalog),
        );
        $factory = new TargetShopFactory($default, ShopApiMock::BASE_URL, $shop->httpClient(), $cache, new ProductMapper(), new TaxonMapper());

        $built = [];

        foreach (['shop_de' => 'de', 'shop_at' => 'de'] as $key => $locale) {
            $webspace = new Webspace();
            $webspace->setKey($key);
            $localization = new Localization();
            $localization->setLanguage($locale);
            $webspace->addLocalization($localization);
            $built[$key] = $webspace;
        }

        $manager = $this->createStub(WebspaceManagerInterface::class);
        $manager->method('getWebspaceCollection')->willReturn(new WebspaceCollection($built));
        $manager->method('findUrlByResourceLocator')->willReturnCallback(
            static fn (?string $locator, ?string $env, string $locale, ?string $webspace, ?string $host, ?string $scheme): string => $scheme . '://' . $host . '/' . $webspace . $locator,
        );

        $channels = [
            'shop_de' => ['locales' => ['de' => 'de_DE']],
            'shop_at' => ['locales' => ['de' => 'de_DE']],
        ];
        $groups = new DomainGroups(['dach' => ['entries' => [
            'de' => ['webspace' => 'shop_de', 'locale' => 'de', 'channel_code' => 'FASHION_WEB'],
            'at' => ['webspace' => 'shop_at', 'locale' => 'de', 'channel_code' => 'AT_WEB', 'api_base_url' => self::OTHER, 'label' => 'Österreich'],
        ]]], $manager);

        $resolver = new TargetResolver(
            $factory,
            new ShopAbsoluteUrlResolver($manager, new ShopPathParser(new ShopRouteConfig([]))),
            $manager,
            $this->createStub(RouteRepositoryInterface::class),
            $channels,
        );

        return new DeliveryNotice($groups, $factory, $resolver, $channels);
    }

    public function testTheNoticeListsOnlyTheCountriesTheCurrentShopDoesNotServe(): void
    {
        $notice = $this->notice(['shop.example.com' => ['DE', 'AT'], 'at.shop.example.com' => ['AT', 'CH', 'BE']])
            ->forPage('shop_de', 'de', 'shop.example.com', 'https');

        self::assertNotNull($notice);
        self::assertSame(['AT', 'DE'], \array_map(static fn ($c) => $c->code, $notice->ownCountries));
        self::assertCount(1, $notice->alternatives);
        self::assertSame('at', $notice->alternatives[0]->entry->id);
        // AT beliefert auch der aktuelle Shop und ist deshalb nicht aufgeführt.
        self::assertSame(['BE', 'CH'], \array_map(static fn ($c) => $c->code, $notice->alternatives[0]->countries));
        self::assertSame('https://shop.example.com/shop_at/', $notice->alternatives[0]->url);
    }

    public function testNoNoticeWhenTheAlternativeAddsNoCountry(): void
    {
        $notice = $this->notice(['shop.example.com' => ['DE', 'AT', 'CH'], 'at.shop.example.com' => ['AT', 'CH']])
            ->forPage('shop_de', 'de', 'shop.example.com', 'https');

        self::assertNull($notice);
    }

    public function testNoNoticeWithoutAGroupForThisPage(): void
    {
        $notice = $this->notice(['shop.example.com' => ['DE'], 'at.shop.example.com' => ['AT']])
            ->forPage('website', 'de', 'shop.example.com', 'https');

        self::assertNull($notice);
    }

    public function testAnAlternativeThatDoesNotAnswerIsLeftOutAndNeverBreaksThePage(): void
    {
        $notice = $this->notice(['shop.example.com' => ['DE'], 'at.shop.example.com' => ['AT']], otherDown: true)
            ->forPage('shop_de', 'de', 'shop.example.com', 'https');

        self::assertNull($notice);
    }

    public function testAnAlternativeWithTheWrongChannelIsLeftOut(): void
    {
        $notice = $this->notice(['shop.example.com' => ['DE'], 'at.shop.example.com' => ['AT']], otherChannel: 'ANDERER')
            ->forPage('shop_de', 'de', 'shop.example.com', 'https');

        self::assertNull($notice);
    }
}
