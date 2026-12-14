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
use Symfony\Component\HttpFoundation\Request;
use WSC\SuluSyliusHeadlessBundle\Controller\CartActionController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartMiniController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\OrderCompleteController;
use WSC\SuluSyliusHeadlessBundle\Routing\CartRouteDefaults;
use WSC\SuluSyliusHeadlessBundle\Routing\CartRouteLoader;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;

/**
 * Wann aus einer Adresse die Warenkorbseite oder eine ihrer Aktionen wird (#26).
 */
#[CoversClass(CartRouteLoader::class)]
#[CoversClass(CartRouteDefaults::class)]
#[CoversClass(ShopPathParser::class)]
final class CartRouteLoaderTest extends TestCase
{
    public function testTheConfiguredAddressIsTheCartPageForGetOnly(): void
    {
        $route = $this->loader()->getRouteCollectionForRequest($this->request('/warenkorb'))->get(CartRouteDefaults::PAGE_ROUTE_NAME);

        self::assertNotNull($route);
        self::assertSame(CartPageController::class, $route->getDefault('_controller'));
        self::assertSame(['GET'], $route->getMethods());
    }

    public function testEachActionSitsUnderThePageAndAcceptsPostOnly(): void
    {
        foreach (ShopRouteConfig::CART_ACTIONS as $action) {
            $collection = $this->loader()->getRouteCollectionForRequest($this->request('/warenkorb/' . $action));
            $route = $collection->get(CartRouteDefaults::ACTION_ROUTE_NAME);

            self::assertNotNull($route, $action);
            self::assertSame(CartActionController::class, $route->getDefault('_controller'));
            self::assertSame($action, $route->getDefault('action'));
            self::assertSame(['POST'], $route->getMethods());
            self::assertNull($collection->get(CartRouteDefaults::PAGE_ROUTE_NAME));
        }
    }

    public function testTheMiniCartSitsUnderThePageAndAcceptsGetOnly(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/warenkorb/mini'));
        $route = $collection->get(CartRouteDefaults::MINI_ROUTE_NAME);

        self::assertNotNull($route);
        self::assertSame(CartMiniController::class, $route->getDefault('_controller'));
        self::assertSame(['GET'], $route->getMethods());
        self::assertNull($collection->get(CartRouteDefaults::ACTION_ROUTE_NAME));
    }

    public function testTheThankYouPageSitsUnderThePageAndAcceptsGetOnly(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/warenkorb/thanks'));
        $route = $collection->get(CartRouteDefaults::THANKS_ROUTE_NAME);

        self::assertNotNull($route);
        self::assertSame(OrderCompleteController::class, $route->getDefault('_controller'));
        self::assertSame(['GET'], $route->getMethods());
        self::assertNull($collection->get(CartRouteDefaults::ACTION_ROUTE_NAME));
    }

    public function testTheActionsFollowTheConfiguredSlug(): void
    {
        self::assertCount(1, $this->loader()->getRouteCollectionForRequest($this->request('/cart/add', 'en')));
        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($this->request('/warenkorb/add', 'en')));
    }

    public function testWithoutConfigurationTheDefaultSlugApplies(): void
    {
        $loader = $this->loader(['website' => ['channel_code' => 'FASHION_WEB']]);

        self::assertCount(1, $loader->getRouteCollectionForRequest($this->request('/cart')));
        self::assertCount(1, $loader->getRouteCollectionForRequest($this->request('/cart/remove')));
    }

    public function testAnyOtherAddressIsLeftAlone(): void
    {
        foreach (['/impressum', '/warenkorb/clear', '/warenkorb/add/mehr', '/warenkorb-alt', '/warenkorb/'] as $path) {
            // Der letzte Fall ist die Seite selbst mit Schrägstrich und zählt mit.
            $expected = '/warenkorb/' === $path ? 1 : 0;

            self::assertCount($expected, $this->loader()->getRouteCollectionForRequest($this->request($path)), $path);
        }
    }

    public function testAnUnknownWebspaceAndARequestWithoutOneAreLeftAlone(): void
    {
        $request = $this->request('/warenkorb');
        $request->attributes->set('webspace', 'fremd');

        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($request));
        self::assertCount(0, $this->loader()->getRouteCollectionForRequest(Request::create('https://example.com/warenkorb')));
    }

    /**
     * @param array<string, array<string, mixed>>|null $channels
     */
    private function loader(?array $channels = null): CartRouteLoader
    {
        $config = new ShopRouteConfig($channels ?? [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE', 'en' => 'en_US'],
                'routes' => ['cart' => ['de' => 'warenkorb', 'en' => 'cart']],
            ],
        ]);

        return new CartRouteLoader(new ShopRequestContext(), $config, new ShopPathParser($config));
    }

    private function request(string $path, string $locale = 'de'): Request
    {
        $request = Request::create('https://example.com' . $path);
        $request->setLocale($locale);
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', $path);

        return $request;
    }
}
