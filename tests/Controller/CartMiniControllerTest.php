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
use WSC\SuluSyliusHeadlessBundle\Controller\CartMiniController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;

/**
 * Der Mini-Warenkorb (#27): aktuell, ohne anzulegen, ehrlich bei Ausfall, nie gecacht.
 */
#[CoversClass(CartMiniController::class)]
final class CartMiniControllerTest extends TestCase
{
    use CartControllerFixtures;

    protected function setUp(): void
    {
        $this->setUpShop();
    }

    public function testWithoutACartItIsEmptyAndCreatesNothing(): void
    {
        $response = $this->mini();
        $data = $this->json($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertTrue($data['ok']);
        self::assertSame(0, $data['quantityTotal']);
        self::assertNull($data['total']);
        self::assertSame(0, $this->shop->countCalls('orders'));
    }

    public function testItShowsCountAndTotalOfTheCart(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order([
            ['id' => 7, 'variant' => 'CAP-1', 'name' => 'Wintermütze', 'quantity' => 2, 'unit' => 1999],
            ['id' => 8, 'variant' => 'SCARF-1', 'name' => 'Schal', 'quantity' => 1, 'unit' => 2500],
        ])));

        $data = $this->json($this->mini());

        self::assertSame(2, $data['positionCount']);
        self::assertSame(3, $data['quantityTotal']);
        // Ein Betrag mit Punkt und ohne Tausendertrennung — wie ihn walkerOS erwartet (#68).
        self::assertSame('64.98', $data['total']);
        self::assertSame('EUR', $data['currencyCode']);
        self::assertStringContainsString('>3</span>', $data['html']);
        self::assertStringContainsString('64,98 EUR', $data['html']);
        self::assertSame('/de/warenkorb', $data['cartUrl']);
    }

    public function testAShopOutageIsAnUnavailableAnswerWithoutNumbers(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->serverError());

        $response = $this->mini();
        $data = $this->json($response);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertFalse($data['ok']);
        self::assertArrayNotHasKey('quantityTotal', $data);
    }

    public function testTheAnswerIsNeverCachedAndNeverCarriesTheToken(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order()));

        $response = $this->mini();
        $cacheControl = (string) $response->headers->get('Cache-Control');

        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
    }

    public function testTheEmbeddedPlaceholderHoldsNoCartState(): void
    {
        $html = $this->twig()->render('@WSCSuluSyliusHeadless/cart/mini.html.twig');

        // Dieses HTML darf im Seiten-Cache liegen: es ist für alle Besucher gleich.
        self::assertStringContainsString('data-url="/de/warenkorb/mini"', $html);
        self::assertStringContainsString('href="/de/warenkorb"', $html);
        self::assertStringNotContainsString('data-wsc-sylius-cart-count', $html);
    }

    private function mini(): Response
    {
        $controller = new CartMiniController(
            new ShopRequestContext(),
            $this->contextResolver(),
            $this->carts(),
            $this->urls(),
            $this->twig(),
        );

        return $controller($this->get('/warenkorb/mini'));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $data = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
