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
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Controller\CartPageController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;

/**
 * Die Warenkorbseite (#26): zeigt, ohne anzulegen; ehrlich bei Ausfall; nie gecacht.
 */
#[CoversClass(CartPageController::class)]
final class CartPageControllerTest extends TestCase
{
    use CartControllerFixtures;

    protected function setUp(): void
    {
        $this->setUpShop();
    }

    public function testWithoutACartThePageIsEmptyAndCreatesNothing(): void
    {
        $response = $this->page();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Ihr Warenkorb ist leer', (string) $response->getContent());
        // Wer die Seite nur ansieht, bekommt keinen Warenkorb im Shop.
        self::assertSame(0, $this->shop->countCalls('orders'));
    }

    public function testTheItemsAreShownWithAmountsAndTheirOwnForms(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order([
            ['id' => 7, 'variant' => 'CAP-1', 'name' => 'Wintermütze', 'quantity' => 2, 'unit' => 1999],
        ])));

        $content = (string) $this->page()->getContent();

        self::assertStringContainsString('Wintermütze', $content);
        self::assertStringContainsString('19,99 EUR', $content);
        self::assertStringContainsString('39,98 EUR', $content);
        self::assertStringContainsString('action="/de/warenkorb/update"', $content);
        self::assertStringContainsString('action="/de/warenkorb/remove"', $content);
        self::assertStringContainsString('name="item" value="7"', $content);
        self::assertStringContainsString('value="2"', $content);
    }

    public function testTheCheckoutButtonIsThereButHasNoTargetBeforeTheHandover(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order([
            ['id' => 7, 'variant' => 'CAP-1', 'name' => 'Wintermütze', 'quantity' => 1, 'unit' => 1999],
        ])));

        $content = (string) $this->page()->getContent();

        self::assertStringContainsString('Weiter zur Kasse', $content);
        self::assertStringContainsString('aria-disabled="true"', $content);
        self::assertStringContainsString('Versand und Steuern', $content);
    }

    public function testTheNotesOfTheLastActionAppearOnce(): void
    {
        $this->session->getFlashBag()->add('wsc_sylius_cart_success', 'Der Artikel wurde in den Warenkorb gelegt.');
        $this->session->getFlashBag()->add('wsc_sylius_cart_error', 'Dieser Artikel ist nur noch 2 Mal verfügbar.');

        $first = (string) $this->page()->getContent();
        $second = (string) $this->page()->getContent();

        self::assertStringContainsString('Der Artikel wurde in den Warenkorb gelegt.', $first);
        self::assertStringContainsString('nur noch 2 Mal verfügbar', $first);
        self::assertStringNotContainsString('wurde in den Warenkorb gelegt', $second);
    }

    public function testAShopOutageIsNotPresentedAsAnEmptyCart(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->serverError());

        $response = $this->page();
        $content = (string) $response->getContent();

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertStringContainsString('nicht verloren', $content);
        self::assertStringNotContainsString('Ihr Warenkorb ist leer', $content);
    }

    public function testThePageIsNeverCachedNorIndexed(): void
    {
        $response = $this->page();

        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('name="robots" content="noindex,nofollow"', (string) $response->getContent());
    }

    public function testTheTokenIsNeverInThePage(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order()));

        self::assertStringNotContainsString(self::TOKEN, (string) $this->page()->getContent());
    }

    private function page(): Response
    {
        $controller = new CartPageController(
            new ShopRequestContext(),
            $this->contextResolver(),
            $this->carts(),
            $this->urls(),
            $this->twig(),
        );

        return $controller($this->get('/warenkorb'));
    }
}
