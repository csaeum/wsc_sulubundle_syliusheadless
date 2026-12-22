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
use WSC\SuluSyliusHeadlessBundle\Cart\CartItem;
use WSC\SuluSyliusHeadlessBundle\Cart\CompletedOrder;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;
use WSC\SuluSyliusHeadlessBundle\Tracking\ShopTracker;
use WSC\SuluSyliusHeadlessBundle\Twig\TrackingExtension;

/**
 * Prüft das Ereignis `order complete` der Dankesseite (#15): Felder, Vorsatz der Nummer, Positionen mit
 * Produkt-Code, keine personenbezogenen Daten, und nie ein Seitenabbruch.
 */
#[CoversClass(TrackingExtension::class)]
#[CoversClass(ShopTracker::class)]
final class TrackingExtensionOrderCompleteTest extends TestCase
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
        $this->shop->onPath('product-variants/cap-v1', fn () => $this->shop->item([
            'code' => 'cap-v1',
            'product' => '/api/v2/shop/products/cap',
        ]));
    }

    private function extension(?FakeWalker $walker): TrackingExtension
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

    private function order(?string $coupon = null): CompletedOrder
    {
        $price = static fn (int $amount): Price => new Price($amount, 'EUR');

        return new CompletedOrder(
            number: '000000035',
            currencyCode: 'EUR',
            itemsTotal: $price(11990),
            shippingTotal: $price(231),
            taxTotal: $price(1914),
            promotionTotal: $price(0),
            total: $price(12221),
            items: [
                new CartItem(1, 'cap-v1', 'Mütze', 'Rot', 2, $price(5995), $price(5995), $price(11990), $price(11990)),
            ],
            couponCode: $coupon,
        );
    }

    public function testWithoutTheWalkerBundleOrWithoutAnOrderNothingIsRendered(): void
    {
        self::assertSame('', $this->extension(null)->orderComplete($this->order()));
        self::assertSame('', $this->extension($this->walker)->orderComplete(null));
        self::assertSame([], $this->walker->entities);
    }

    public function testTheOrderIdCarriesThePrefixSoItIsNeverPureDigits(): void
    {
        $html = $this->extension($this->walker)->orderComplete($this->order());

        $call = $this->walker->entities[0];
        self::assertSame('order', $call['entity']);
        self::assertSame('order_complete', $call['event']);
        self::assertSame('SO-000000035', $call['data']['id']);
        self::assertSame([['action' => 'load:complete', 'event' => 'order_complete']], $this->walker->actions);
        self::assertStringStartsWith('<div hidden ', $html);
    }

    public function testAmountsAreUnitsWithADotAndTheCouponIsTheCodeOnly(): void
    {
        $this->extension($this->walker)->orderComplete($this->order('SOMMER10'));

        $data = $this->walker->entities[0]['data'];
        self::assertSame(122.21, $data['value']);
        self::assertSame(19.14, $data['tax']);
        self::assertSame(2.31, $data['shipping']);
        self::assertSame('EUR', $data['currency']);
        self::assertSame('SOMMER10', $data['coupon']);
    }

    public function testEachItemIsAProductWithTheProductCodeAndTheVariantCode(): void
    {
        $html = $this->extension($this->walker)->orderComplete($this->order());

        $item = $this->walker->entities[1];
        self::assertSame('product', $item['entity']);
        self::assertSame('cap', $item['data']['id']);
        self::assertSame('cap-v1', $item['data']['variant']);
        self::assertSame('Mütze', $item['data']['name']);
        self::assertSame(2, $item['data']['quantity']);
        // Positionssumme 11990 Cent bei Menge 2: Einzelpreis 59.95.
        self::assertSame(59.95, $item['data']['price']);
        self::assertStringContainsString('<span ', $html);
        self::assertStringEndsWith('</div>', $html);
    }

    public function testNoPersonalDataEndsUpInTheEvent(): void
    {
        $this->extension($this->walker)->orderComplete($this->order());

        foreach ($this->walker->entities as $call) {
            foreach (['email', 'name_first', 'firstName', 'lastName', 'address', 'phone', 'customer'] as $field) {
                self::assertArrayNotHasKey($field, $call['data']);
            }
        }
    }

    public function testAFailingWalkerNeverBreaksThePage(): void
    {
        $this->walker->throw = true;

        self::assertSame('', $this->extension($this->walker)->orderComplete($this->order()));
    }
}
