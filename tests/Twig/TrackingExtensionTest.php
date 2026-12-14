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
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Webspace;
use WSC\SuluSyliusHeadlessBundle\Cart\Cart;
use WSC\SuluSyliusHeadlessBundle\Cart\CartItem;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;
use WSC\SuluSyliusHeadlessBundle\Tracking\ProductCodeResolver;
use WSC\SuluSyliusHeadlessBundle\Tracking\ShopTracker;
use WSC\SuluSyliusHeadlessBundle\Twig\TrackingExtension;

/**
 * Prüft die walkerOS-Funktionen (#68): ohne walkeros-Bundle leer, mit ihm die richtigen Werte
 * (Beträge in Einheiten, Produkt-Code als `id`, Kategorie-Name), und nie ein Seitenabbruch.
 */
#[CoversClass(TrackingExtension::class)]
#[CoversClass(ShopTracker::class)]
#[CoversClass(ProductCodeResolver::class)]
final class TrackingExtensionTest extends TestCase
{
    private ShopApiMock $shop;

    private FakeWalker $walker;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
        $this->walker = new FakeWalker();
        $this->shop->onPath('channels', fn () => $this->shop->collection([[
            'code' => 'FASHION_WEB',
            'baseCurrency' => '/api/v2/shop/currencies/EUR',
            'defaultLocale' => '/api/v2/shop/locales/de_DE',
            'locales' => ['/api/v2/shop/locales/de_DE'],
        ]]));
        $this->shop->onPath('taxons/caps', fn () => $this->shop->item(['code' => 'caps', 'name' => 'Mützen', 'slug' => 'caps']));
        $this->shop->onPath('product-variants/cap-v1', fn () => $this->shop->item([
            'code' => 'cap-v1',
            'product' => '/api/v2/shop/products/cap',
        ]));
    }

    private function extension(?FakeWalker $walker = null): TrackingExtension
    {
        $webspace = new Webspace();
        $webspace->setKey('website');
        $localization = new Localization();
        $localization->setLanguage('de');
        $analyzer = $this->createStub(RequestAnalyzerInterface::class);
        $analyzer->method('getWebspace')->willReturn($webspace);
        $analyzer->method('getCurrentLocalization')->willReturn($localization);

        return null === $walker
            ? TrackingExtensionFactory::inactive()
            : TrackingExtensionFactory::withWalker($walker, $this->shop, $analyzer);
    }

    private function product(): Product
    {
        return new Product(code: 'cap', name: 'Mütze', mainTaxonCode: 'caps');
    }

    public function testEveryFunctionIsEmptyWithoutTheWalkerBundle(): void
    {
        $extension = $this->extension();
        $cart = new Cart('t', 'de_DE', new Price(11990, 'EUR'), new Price(11990, 'EUR'));
        $variant = new ProductVariant('cap-v1', price: new Price(11990, 'EUR'));

        self::assertSame('', $extension->globals('product'));
        self::assertSame('', $extension->productView($this->product(), $variant));
        self::assertSame('', $extension->listView('Mützen'));
        self::assertSame('', $extension->productClick($this->product(), 1));
        self::assertSame('', $extension->cartAdd($this->product(), $variant));
        self::assertSame('', $extension->cartView($cart));
        self::assertSame('', $extension->checkout($cart));
    }

    public function testProductViewCarriesIdNamePriceInUnitsAndTheCategoryName(): void
    {
        $html = $this->extension($this->walker)->productView(
            $this->product(),
            new ProductVariant('cap-v1', price: new Price(11990, 'EUR')),
        );

        $call = $this->walker->entities[0];
        self::assertSame('product', $call['entity']);
        self::assertSame('product_view', $call['event']);
        self::assertSame('cap', $call['data']['id']);
        self::assertSame('cap-v1', $call['data']['variant']);
        self::assertSame('Mützen', $call['data']['category']);
        // 11990 Cent sind 119.9 — nie 11990.
        self::assertSame(119.9, $call['data']['price']);
        self::assertSame('EUR', $call['data']['currency']);
        self::assertSame('load:view', $this->walker->actions[0]['action']);
        self::assertStringContainsString('data-elbaction="load:view"', $html);
    }

    public function testWithoutAChosenVariantThereIsNoVariantAndNoPrice(): void
    {
        $this->extension($this->walker)->productView($this->product());

        self::assertNull($this->walker->entities[0]['data']['variant']);
        self::assertNull($this->walker->entities[0]['data']['price']);
    }

    public function testOddAmountsAreNeverRoundedWrong(): void
    {
        $this->extension($this->walker)->productClick(new Product(code: 'x', name: 'X'), 3);
        $this->extension($this->walker)->cartView(new Cart('t', 'de_DE', new Price(1999, 'EUR'), new Price(1999, 'EUR')));

        self::assertSame(3, $this->walker->entities[0]['data']['position']);
        self::assertSame(19.99, $this->walker->entities[1]['data']['value']);
    }

    public function testListViewAndProductClickUseTheirSwitches(): void
    {
        $extension = $this->extension($this->walker);
        $extension->listView('Mützen');
        $extension->productClick($this->product(), 2);

        self::assertSame(['list_view', 'product_click'], \array_column($this->walker->entities, 'event'));
        self::assertSame('Mützen', $this->walker->entities[0]['data']['name']);
        self::assertSame(['load:view', 'click'], \array_column($this->walker->actions, 'action'));
    }

    public function testCartAddStartsWithQuantityOne(): void
    {
        $this->extension($this->walker)->cartAdd($this->product(), new ProductVariant('cap-v1', price: new Price(500, 'EUR')));

        self::assertSame(1, $this->walker->entities[0]['data']['quantity']);
        self::assertSame('cart_add', $this->walker->entities[0]['event']);
        self::assertSame('submit:add', $this->walker->actions[0]['action']);
    }

    public function testRemovingAPositionNamesTheProductCodeFoundThroughTheVariant(): void
    {
        $item = new CartItem(7, 'cap-v1', 'Mütze', '', 2, new Price(2500, 'EUR'), new Price(2500, 'EUR'), new Price(5000, 'EUR'), new Price(5000, 'EUR'));

        $this->extension($this->walker)->cartRemove($item);

        $data = $this->walker->entities[0]['data'];
        self::assertSame('cap', $data['id']);
        self::assertSame('cap-v1', $data['variant']);
        self::assertSame(2, $data['quantity']);
        self::assertSame(25.0, $data['price']);
        self::assertSame('cart_remove', $this->walker->entities[0]['event']);
    }

    public function testCartViewAndCheckoutCarryValueAndCurrencyOnly(): void
    {
        $extension = $this->extension($this->walker);
        $cart = new Cart('GEHEIMER-TOKEN', 'de_DE', new Price(11990, 'EUR'), new Price(13000, 'EUR'), couponCode: 'SOMMER');

        $extension->cartView($cart);
        $extension->checkout($cart);

        self::assertSame(['value' => 119.9, 'currency' => 'EUR'], $this->walker->entities[0]['data']);
        self::assertSame(['cart_view', 'checkout_begin'], \array_column($this->walker->entities, 'event'));
        // Kein Token, kein Gutschein-Text, nichts Persönliches im Attribut.
        self::assertStringNotContainsString('GEHEIMER-TOKEN', \json_encode($this->walker->entities, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('SOMMER', \json_encode($this->walker->entities, \JSON_THROW_ON_ERROR));
    }

    public function testAMissingCartYieldsAnEventWithoutValues(): void
    {
        $this->extension($this->walker)->cartView(null);

        self::assertSame([], $this->walker->entities[0]['data']);
    }

    public function testAFailingWalkerNeverBreaksThePage(): void
    {
        $this->walker->throw = true;

        self::assertSame('', $this->extension($this->walker)->productView($this->product()));
    }

    public function testAnUnknownCategoryLeavesTheEventWithoutCategoryInsteadOfDroppingIt(): void
    {
        $this->shop->onPath('taxons/caps', fn () => $this->shop->notFound());

        $html = $this->extension($this->walker)->productView($this->product());

        self::assertNotSame('', $html);
        self::assertNull($this->walker->entities[0]['data']['category']);
    }

    public function testPagetypeIsOnlyOutputWhenGiven(): void
    {
        $extension = $this->extension($this->walker);

        self::assertSame('', $extension->globals(null));
        self::assertStringContainsString('pagetype', $extension->globals('cart'));
        self::assertStringContainsString('cart', $extension->globals('cart'));
    }
}
