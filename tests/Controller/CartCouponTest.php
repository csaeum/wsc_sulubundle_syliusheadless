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
use WSC\SuluSyliusHeadlessBundle\Cart\Cart;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Controller\CartActionController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartPageController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;

/**
 * Gutscheincodes im Warenkorb (#29): einlösen, ablehnen, entfernen, anzeigen.
 *
 * Die Antworten des Shops sind gegen den Testshop gemessen: `PUT orders/{token}` mit
 * `couponCode`, 422 `Coupon code is invalid` für jede Ursache, `promotionCoupon.code`
 * und ein negativer `orderPromotionTotal` (netto) bei Erfolg.
 */
#[CoversClass(CartActionController::class)]
#[CoversClass(CartRepository::class)]
#[CoversClass(Cart::class)]
final class CartCouponTest extends TestCase
{
    use CartControllerFixtures;

    private const array JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        $this->setUpShop();
        $this->storeToken();
    }

    public function testAValidCodeIsSentToTheShopAndChangesTheTotal(): void
    {
        $this->shopWithCoupon();

        $response = $this->act('coupon', ['code' => '  CHRISTMAS_SALE '], self::JSON + ['X-WSC-Fragment' => 'cart']);
        $data = $this->decode($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($data['ok']);
        self::assertSame('Der Gutschein wurde eingelöst.', $data['message']);
        // Der Code geht getrimmt an den Shop — als PUT, denn PATCH gibt es dort für den Warenkorb nicht.
        $put = $this->putCalls();
        self::assertCount(1, $put);
        self::assertSame(['couponCode' => 'CHRISTMAS_SALE'], \json_decode($put[0]['body'], true));
        // Die Zwischensumme ist die vom Shop gelieferte, bereits reduzierte.
        self::assertStringContainsString('CHRISTMAS_SALE', $data['html']);
        self::assertStringContainsString('Gutschein eingerechnet', $data['html']);
        self::assertStringContainsString('30,00 EUR', $data['html']);
    }

    public function testAnInvalidCodeGetsAnUnderstandableGermanMessage(): void
    {
        $this->shopWithCoupon(refuse: true);

        $response = $this->act('coupon', ['code' => 'NOPE123'], self::JSON);
        $data = $this->decode($response);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertFalse($data['ok']);
        self::assertStringContainsString('ungültig, abgelaufen', $data['message']);
        // Nicht die englische Rohmeldung des Shops mit Feldnamen.
        self::assertStringNotContainsString('couponCode', $data['message']);
        self::assertStringNotContainsString('Coupon code is invalid', $data['message']);
    }

    public function testWithoutAnArticleNothingIsSentAndNoCartIsCreated(): void
    {
        $this->session->remove('wsc_sylius_headless.cart_token.FASHION_WEB');

        $response = $this->act('coupon', ['code' => 'CHRISTMAS_SALE'], self::JSON);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('zuerst einen Artikel', $this->decode($response)['message']);
        self::assertSame(0, $this->shop->countCalls('orders'));
    }

    public function testAnEmptyOrAbsurdCodeNeverReachesTheShop(): void
    {
        $this->shopWithCoupon();

        foreach (['', '   ', \str_repeat('A', 101), "AB\x00CD"] as $code) {
            $response = $this->act('coupon', ['code' => $code], self::JSON);

            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            self::assertSame('Bitte geben Sie einen Gutscheincode ein.', $this->decode($response)['message']);
        }

        self::assertSame([], $this->putCalls());
    }

    public function testARemovedCodeIsSentAsNull(): void
    {
        $this->shopWithCoupon(applied: true);

        $response = $this->act('coupon-remove', [], self::JSON);
        $data = $this->decode($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Der Gutschein wurde entfernt.', $data['message']);
        $put = $this->putCalls();
        self::assertCount(1, $put);
        self::assertSame(['couponCode' => null], \json_decode($put[0]['body'], true));
    }

    public function testRemovingWithoutACodeChangesNothing(): void
    {
        $this->shopWithCoupon();

        $this->act('coupon-remove', [], self::JSON);

        self::assertSame([], $this->putCalls());
    }

    public function testTheCartPageOffersTheFormWithoutACodeAndTheRemovalWithOne(): void
    {
        $this->shopWithCoupon();
        $without = (string) $this->page()->getContent();

        self::assertStringContainsString('action="/de/warenkorb/coupon"', $without);
        self::assertStringContainsString('name="code"', $without);
        self::assertStringNotContainsString('Gutschein entfernen', $without);

        $this->setUpShop();
        $this->storeToken();
        $this->shopWithCoupon(applied: true);
        $with = (string) $this->page()->getContent();

        self::assertStringContainsString('action="/de/warenkorb/coupon-remove"', $with);
        self::assertStringContainsString('CHRISTMAS_SALE', $with);
        self::assertStringContainsString('Gutschein eingerechnet', $with);
        self::assertStringNotContainsString('name="code"', $with);
    }

    public function testWithoutTaxOnTopTheSavingIsTheShopsDiscount(): void
    {
        // Gemessen im Brutto-Kanal und bei Artikeln mit enthaltener Steuer: Ersparnis = |orderPromotionTotal| (#75).
        $this->shopWithCoupon(applied: true);

        $content = (string) $this->page()->getContent();

        self::assertStringContainsString('Gutschein eingerechnet: Sie sparen 10,00 EUR.', \preg_replace('/\s+/', ' ', $content) ?? '');
    }

    public function testWithTaxOnTopTheSavingIsNotNamedBecauseTheShopsDiscountIsNet(): void
    {
        // Gemessen (FASHION_WEB, Kappen mit aufgeschlagener Steuer): Rabatt −157,35 netto, Zwischensumme 540,13 → 356,48 brutto.
        // Beides nebeneinander zu nennen widerspräche sich; es bleibt beim Vermerk ohne Betrag.
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order(
            [['id' => 7, 'variant' => 'CAP-1', 'name' => 'Wintermütze', 'quantity' => 6, 'unit' => 6445]],
            [
                'promotionCoupon' => ['code' => 'CHRISTMAS_SALE'],
                'orderPromotionTotal' => -15735,
                'itemsTotal' => 35648,
                'taxExcludedTotal' => 5104,
                'taxIncludedTotal' => 329,
            ],
        )));

        $content = (string) $this->page()->getContent();

        self::assertStringContainsString('Gutschein eingerechnet', $content);
        self::assertStringNotContainsString('Sie sparen', $content);
        self::assertStringContainsString('data-wsc-sylius-cart-tax', $content);
    }

    public function testACodeTheShopKeepsButNoLongerAppliesIsSaidSo(): void
    {
        // Mindestmenge unterschritten: Der Shop behält den Code, rechnet aber keinen Rabatt (gemessen).
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order(
            [['id' => 7, 'variant' => 'CAP-1', 'name' => 'Wintermütze', 'quantity' => 2, 'unit' => 1999]],
            ['promotionCoupon' => ['code' => 'CHRISTMAS_SALE'], 'orderPromotionTotal' => 0],
        )));

        $content = (string) $this->page()->getContent();

        self::assertStringContainsString('data-wsc-sylius-cart-coupon-inactive', $content);
        self::assertStringContainsString('wirkt aber gerade nicht', $content);
        self::assertStringNotContainsString('Gutschein eingerechnet', $content);
    }

    public function testTheCartIsMappedWithCodeAndDiscount(): void
    {
        $this->shopWithCoupon(applied: true);

        $cart = $this->carts()->find($this->context());

        self::assertInstanceOf(Cart::class, $cart);
        self::assertSame('CHRISTMAS_SALE', $cart->couponCode);
        self::assertTrue($cart->couponIsEffective());
        self::assertSame(-1000, $cart->promotionTotal?->amount);
    }

    public function testTheCouponCodeIsNeverTheTokenAndTheTokenIsNeverInTheAnswer(): void
    {
        $this->shopWithCoupon();

        $response = $this->act('coupon', ['code' => 'CHRISTMAS_SALE'], self::JSON + ['X-WSC-Fragment' => 'cart']);

        self::assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
    }

    /**
     * Ein Warenkorb mit 2 Stück à 19,99 €; ein Rabatt macht daraus 30,00 €.
     */
    private function shopWithCoupon(bool $applied = false, bool $refuse = false): void
    {
        $items = [['id' => 7, 'variant' => 'CAP-1', 'name' => 'Wintermütze', 'quantity' => 2, 'unit' => 1999]];
        $discounted = $this->order($items, [
            'promotionCoupon' => ['code' => 'CHRISTMAS_SALE'],
            'orderPromotionTotal' => -1000,
            'itemsTotal' => 3000,
        ]);
        $plain = $this->order($items);

        $this->shop->onPath('orders/' . self::TOKEN, function (string $url, string $method = 'GET') use ($applied, $refuse, $discounted, $plain): MockResponse {
            if ('PUT' !== $method) {
                return $this->shop->item($applied ? $discounted : $plain);
            }
            if ($refuse) {
                return new MockResponse(
                    \json_encode(['detail' => 'couponCode: Coupon code is invalid.'], \JSON_THROW_ON_ERROR),
                    ['http_code' => 422],
                );
            }

            return $this->shop->item($applied ? $plain : $discounted);
        });
    }

    /**
     * @return list<array{method: string, url: string, body: string}>
     */
    private function putCalls(): array
    {
        return \array_values(\array_filter($this->shop->calls(), static fn (array $call): bool => 'PUT' === $call['method']));
    }

    private function context(): \WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext
    {
        return new \WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext('FASHION_WEB', 'de_DE', 'EUR');
    }

    private function page(): Response
    {
        $controller = new CartPageController(new ShopRequestContext(), $this->contextResolver(), $this->carts(), $this->urls(), $this->twig());

        return $controller($this->get('/warenkorb'));
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $headers
     */
    private function act(string $action, array $post, array $headers = []): Response
    {
        $controller = new CartActionController(new ShopRequestContext(), $this->contextResolver(), $this->carts(), $this->urls(), $this->twig());

        return $controller($this->post('/warenkorb/' . $action, $post, $headers), $action);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $data = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
