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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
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
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Switcher\DomainGroups;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetResolver;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetShop;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetShopFactory;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;
use WSC\SuluSyliusHeadlessBundle\Twig\DomainSwitcherExtension;

/**
 * Prüft die Twig-Seite des Switchers (#33): Flaggen-Filter und das Verhalten ohne Anfrage.
 */
#[CoversClass(DomainSwitcherExtension::class)]
final class DomainSwitcherExtensionTest extends TestCase
{
    private function extension(): DomainSwitcherExtension
    {
        $shop = new ShopApiMock();
        $client = new SyliusApiClient($shop->httpClient(), ShopApiMock::BASE_URL);
        $cache = new ArrayAdapter();
        $catalog = new CachedCatalogClient($client, $cache);
        $default = new TargetShop(
            new ChannelProvider($client, $cache),
            new ProductRepository($catalog, new ProductMapper()),
            new TaxonRepository($catalog, new TaxonMapper()),
            new CountryRepository($catalog),
        );
        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);

        $resolver = new TargetResolver(
            new TargetShopFactory($default, ShopApiMock::BASE_URL, $shop->httpClient(), $cache, new ProductMapper(), new TaxonMapper()),
            new ShopAbsoluteUrlResolver($webspaceManager, new ShopPathParser(new ShopRouteConfig([]))),
            $webspaceManager,
            $this->createStub(RouteRepositoryInterface::class),
            [],
        );

        return new DomainSwitcherExtension(
            new RequestStack(),
            new ShopRequestContext(),
            new DomainGroups([], $webspaceManager),
            $resolver,
        );
    }

    public function testFlagTurnsACountryCodeIntoAnEmoji(): void
    {
        $extension = $this->extension();

        self::assertSame('🇩🇪', $extension->flag('DE'));
        self::assertSame('🇦🇹', $extension->flag('at'));
    }

    public function testFlagIsEmptyForAnythingThatIsNoCountryCode(): void
    {
        $extension = $this->extension();

        self::assertSame('', $extension->flag(null));
        self::assertSame('', $extension->flag(''));
        self::assertSame('', $extension->flag('DEU'));
        self::assertSame('', $extension->flag('D1'));
    }

    public function testWithoutARequestNothingIsRenderedAndNoTargetsExist(): void
    {
        $extension = $this->extension();

        self::assertSame([], $extension->targets());
        self::assertSame('', $extension->render(new Environment(new ArrayLoader())));
    }
}
