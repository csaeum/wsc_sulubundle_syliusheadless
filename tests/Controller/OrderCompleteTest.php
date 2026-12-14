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
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Cart\CompletedOrder;
use WSC\SuluSyliusHeadlessBundle\Controller\CartPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\OrderCompleteController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;

/**
 * Rückkehr aus dem Checkout (#31): Dankesseite, leerer Warenkorb, Bestelldaten ohne personenbezogene Angaben.
 *
 * Die Form der Bestellung ist gegen den Testshop gemessen (`PATCH orders/{token}/complete`):
 * `state: new`, `number`, `shippingTotal`, `taxTotal` — und zusätzlich Mailadresse und Adressen,
 * die hier bewusst nie ankommen dürfen.
 */
#[CoversClass(OrderCompleteController::class)]
#[CoversClass(CartRepository::class)]
#[CoversClass(CompletedOrder::class)]
final class OrderCompleteTest extends TestCase
{
    use CartControllerFixtures;

    private const string NUMBER = '000000021';

    protected function setUp(): void
    {
        $this->setUpShop();
        $this->storeToken();
    }

    public function testTheThankYouPageShowsTheOrderOfTheOwnToken(): void
    {
        $this->shopReturns($this->placed());

        $response = $this->thanks(['wsc_order' => self::NUMBER]);
        $html = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString(self::NUMBER, $html);
        self::assertStringContainsString('Vielen Dank für Ihre Bestellung', $html);
        self::assertStringContainsString('2 × Cap', $html);
        self::assertStringContainsString('157,10 USD', $html);
        self::assertStringContainsString('noindex', $html);
    }

    public function testAfterThePurchaseTheCartIsEmpty(): void
    {
        $this->shopReturns($this->placed());

        $this->thanks(['wsc_order' => self::NUMBER]);

        self::assertNull($this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
        // The cart page now shows no cart, and it does not even ask the shop for one.
        $this->shop = new \WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock();
        $page = (new CartPageController(new ShopRequestContext(), $this->contextResolver(), $this->carts(), $this->urls(), $this->twig()))($this->get('/warenkorb'));
        self::assertStringContainsString('leer', \strtolower((string) $page->getContent()));
        self::assertSame(0, $this->shop->countCalls('orders/'));
    }

    public function testTheOrderIsDeliveredOnlyOnce(): void
    {
        $this->shopReturns($this->placed());

        self::assertStringContainsString(self::NUMBER, (string) $this->thanks(['wsc_order' => self::NUMBER])->getContent());

        $again = (string) $this->thanks(['wsc_order' => self::NUMBER])->getContent();

        // A reload must not report the same purchase a second time.
        self::assertStringNotContainsString('data-wsc-sylius-purchase', $again);
        self::assertStringContainsString('keine neue Bestellung', $again);
    }

    public function testThePurchaseDataCarriesNoPersonalData(): void
    {
        $this->shopReturns($this->placed());

        $html = (string) $this->thanks(['wsc_order' => self::NUMBER])->getContent();

        self::assertSame(1, \preg_match('#<script type="application/json" data-wsc-sylius-purchase>(.*?)</script>#s', $html, $match));
        $data = \json_decode($match[1], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(self::NUMBER, $data['transactionId']);
        self::assertSame('USD', $data['currency']);
        self::assertSame(157.10, $data['value']);
        self::assertSame(2.42, $data['shipping']);
        self::assertSame(25.78, $data['tax']);
        self::assertSame('CHRISTMAS_SALE', $data['coupon']);
        self::assertSame([['id' => 'cap', 'name' => 'Cap', 'variant' => 'Cap M', 'quantity' => 2, 'price' => 64.45]], $data['items']);

        foreach (['test@example.test', 'Testville', 'Teststr', 'Person', '12345', '"email"', 'billingAddress'] as $personal) {
            self::assertStringNotContainsString($personal, $html);
        }
    }

    public function testAProductNameCannotBreakOutOfTheJsonBlock(): void
    {
        $order = $this->placed();
        $order['items'][0]['productName'] = '</script><script>alert(1)</script> & "x"';
        $this->shopReturns($order);

        $html = (string) $this->thanks(['wsc_order' => self::NUMBER])->getContent();

        self::assertSame(1, \substr_count($html, '<script type="application/json" data-wsc-sylius-purchase>'));
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertSame(1, \preg_match('#data-wsc-sylius-purchase>(.*?)</script>#s', $html, $match));
        $data = \json_decode($match[1], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('</script><script>alert(1)</script> & "x"', $data['items'][0]['name']);
    }

    public function testAForeignNumberRevealsNothingAndKeepsTheToken(): void
    {
        $this->shopReturns($this->placed());

        $html = (string) $this->thanks(['wsc_order' => '000000999'])->getContent();

        self::assertStringContainsString('keine neue Bestellung', $html);
        self::assertStringNotContainsString(self::NUMBER, $html);
        self::assertSame(self::TOKEN, $this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
    }

    public function testAnImplausibleNumberIsIgnoredAndTheOwnOrderIsShown(): void
    {
        $this->shopReturns($this->placed());

        $html = (string) $this->thanks(['wsc_order' => '<script>'])->getContent();

        self::assertStringContainsString(self::NUMBER, $html);
    }

    public function testAnAbortKeepsTheOpenCartUntouched(): void
    {
        $this->shopReturns($this->order([['id' => 1, 'variant' => 'cap', 'name' => 'Cap', 'quantity' => 2, 'unit' => 6445]]));

        $html = (string) $this->thanks([])->getContent();

        self::assertStringContainsString('keine neue Bestellung', $html);
        self::assertSame(self::TOKEN, $this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
    }

    public function testACancelledOrderIsNoPurchase(): void
    {
        $this->shopReturns($this->placed(['state' => 'cancelled']));

        $html = (string) $this->thanks(['wsc_order' => self::NUMBER])->getContent();

        self::assertStringNotContainsString('data-wsc-sylius-purchase', $html);
        self::assertSame(self::TOKEN, $this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
    }

    public function testWithoutACartNothingIsAsked(): void
    {
        $this->session->remove('wsc_sylius_headless.cart_token.FASHION_WEB');
        $this->shopReturns($this->placed());

        $html = (string) $this->thanks(['wsc_order' => self::NUMBER])->getContent();

        self::assertStringContainsString('keine neue Bestellung', $html);
        self::assertSame(0, $this->shop->countCalls('orders/'));
    }

    public function testAnOutageKeepsTheTokenSoAReloadCanStillDeliver(): void
    {
        $this->shop->onPath('orders/' . self::TOKEN, static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));

        $response = $this->thanks(['wsc_order' => self::NUMBER]);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertStringContainsString('nicht verloren', (string) $response->getContent());
        self::assertSame(self::TOKEN, $this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
    }

    public function testThePageIsNeverCached(): void
    {
        $this->shopReturns($this->placed());

        $cacheControl = (string) $this->thanks(['wsc_order' => self::NUMBER])->headers->get('Cache-Control');

        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function placed(array $extra = []): array
    {
        return $this->order([
            ['id' => 145, 'variant' => 'cap', 'name' => 'Cap', 'quantity' => 2, 'unit' => 6445],
        ], [
            'state' => 'new',
            'number' => self::NUMBER,
            'currencyCode' => 'USD',
            'itemsTotal' => 15468,
            'total' => 15710,
            'shippingTotal' => 242,
            'taxTotal' => 2578,
            'orderPromotionTotal' => 0,
            'promotionCoupon' => ['code' => 'CHRISTMAS_SALE'],
            'checkoutState' => 'completed',
            // Personal data the shop returns with every placed order; it must never get through.
            'customer' => ['email' => 'test@example.test'],
            'billingAddress' => ['firstName' => 'Test', 'lastName' => 'Person', 'street' => 'Teststr. 1', 'city' => 'Testville', 'postcode' => '12345'],
            'shippingAddress' => ['firstName' => 'Test', 'lastName' => 'Person', 'street' => 'Teststr. 1', 'city' => 'Testville', 'postcode' => '12345'],
            ...$extra,
        ]);
    }

    /**
     * @param array<string, mixed> $order
     */
    private function shopReturns(array $order): void
    {
        $this->shop->onPath('orders/' . self::TOKEN, fn (): MockResponse => $this->shop->item($order));
    }

    /**
     * @param array<string, string> $query
     */
    private function thanks(array $query): Response
    {
        $controller = new OrderCompleteController(new ShopRequestContext(), $this->contextResolver(), $this->carts(), $this->urls(), $this->twig());
        $request = $this->get('/warenkorb/thanks');
        $request->query->add($query);

        return $controller($request);
    }
}
