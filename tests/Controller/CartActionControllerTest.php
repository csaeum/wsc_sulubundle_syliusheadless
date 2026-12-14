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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Controller\AbstractCartController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartActionController;
use WSC\SuluSyliusHeadlessBundle\Exception\CartRejectedException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;

/**
 * Hinzufügen, Menge ändern, Entfernen — ohne und mit JavaScript (#26).
 */
#[CoversClass(CartActionController::class)]
#[CoversClass(AbstractCartController::class)]
#[CoversClass(CartRejectedException::class)]
final class CartActionControllerTest extends TestCase
{
    use CartControllerFixtures;

    private const array JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        $this->setUpShop();
    }

    public function testAddingWithoutScriptRedirectsToTheCartAndKeepsANote(): void
    {
        $this->shopWithOneItem();

        $response = $this->act('add', ['variant' => 'CAP-1', 'quantity' => '2']);

        self::assertInstanceOf(RedirectResponse::class, $response);
        // 303, damit ein Neuladen die Aktion nicht wiederholt.
        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertSame('/de/warenkorb', $response->getTargetUrl());
        self::assertSame(['Der Artikel wurde in den Warenkorb gelegt.'], $this->session->getFlashBag()->get('wsc_sylius_cart_success'));
        self::assertSame(self::TOKEN, $this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
    }

    public function testAddingWithScriptAnswersWithJsonAndCounters(): void
    {
        $this->shopWithOneItem();

        $response = $this->act('add', ['variant' => 'CAP-1', 'quantity' => '2'], self::JSON);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $data = $this->decode($response);
        self::assertTrue($data['ok']);
        self::assertSame(1, $data['positionCount']);
        self::assertSame(2, $data['quantityTotal']);
        self::assertSame('/de/warenkorb', $data['cartUrl']);
    }

    public function testTheFragmentCarriesTheRenderedCartWhenAsked(): void
    {
        $this->shopWithOneItem();

        $data = $this->decode($this->act('add', ['variant' => 'CAP-1'], self::JSON + ['X-WSC-Fragment' => 'cart']));

        self::assertStringContainsString('Wintermütze', $data['html']);
        self::assertStringContainsString('action="/de/warenkorb/update"', $data['html']);
    }

    public function testTheShopRefusingAnAmountReachesTheVisitorAsANote(): void
    {
        $this->shop->onPath('orders', fn () => $this->shop->item($this->order()));
        $this->shop->onPath('orders/' . self::TOKEN . '/items', fn () => new \Symfony\Component\HttpClient\Response\MockResponse(
            \json_encode(['hydra:description' => 'Dieser Artikel ist nur noch 2 Mal verfügbar.'], \JSON_THROW_ON_ERROR),
            ['http_code' => 422],
        ));

        $response = $this->act('add', ['variant' => 'CAP-1', 'quantity' => '5'], self::JSON);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());

        $data = $this->decode($response);
        self::assertFalse($data['ok']);
        self::assertSame('Dieser Artikel ist nur noch 2 Mal verfügbar.', $data['message']);
    }

    public function testARefusalWithoutScriptBecomesAnErrorNote(): void
    {
        $this->shop->onPath('orders', fn () => $this->shop->item($this->order()));
        $this->shop->onPath('orders/' . self::TOKEN . '/items', fn () => new \Symfony\Component\HttpClient\Response\MockResponse(
            \json_encode(['hydra:description' => 'Die Variante gibt es nicht.'], \JSON_THROW_ON_ERROR),
            ['http_code' => 422],
        ));

        $response = $this->act('add', ['variant' => 'WEG']);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(['Die Variante gibt es nicht.'], $this->session->getFlashBag()->get('wsc_sylius_cart_error'));
    }

    public function testNoVariantMeansNoShopCall(): void
    {
        $data = $this->decode($this->act('add', ['quantity' => '1'], self::JSON));

        self::assertFalse($data['ok']);
        self::assertStringContainsString('Ausführung', $data['message']);
        self::assertSame(0, $this->shop->countCalls('orders'), 'Ohne Auswahl entsteht auch kein leerer Warenkorb.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badQuantities(): iterable
    {
        yield 'Text' => ['abc'];
        yield 'negativ' => ['-1'];
        yield 'Dezimal' => ['1.5'];
        yield 'zu gross' => ['10000'];
        yield 'zu lang' => ['123456'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badQuantities')]
    public function testAnInvalidAmountIsRefusedBeforeTheShopIsAsked(string $quantity): void
    {
        $data = $this->decode($this->act('add', ['variant' => 'CAP-1', 'quantity' => $quantity], self::JSON));

        self::assertFalse($data['ok']);
        self::assertStringContainsString('zwischen 1 und 9999', $data['message']);
        self::assertSame(0, $this->shop->countCalls('orders'));
    }

    public function testChangingTheAmountPatchesTheItem(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order([$this->item(7, 1)])));
        $this->shop->onPath('orders/' . self::TOKEN . '/items/7', fn () => $this->shop->item($this->order([$this->item(7, 3)])));

        $data = $this->decode($this->act('update', ['item' => '7', 'quantity' => '3'], self::JSON));

        self::assertTrue($data['ok']);
        self::assertSame(3, $data['quantityTotal']);
        self::assertSame('Die Menge wurde geändert.', $data['message']);
    }

    public function testAmountZeroOnUpdateRemovesTheItem(): void
    {
        $this->removableItem();

        $data = $this->decode($this->act('update', ['item' => '7', 'quantity' => '0'], self::JSON));

        self::assertTrue($data['ok']);
        self::assertSame(0, $data['positionCount']);
        self::assertSame('Die Position wurde entfernt.', $data['message']);
    }

    public function testUpdateWithoutAnAmountDoesNotGuess(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order([$this->item(7, 4)])));

        $data = $this->decode($this->act('update', ['item' => '7'], self::JSON));

        self::assertFalse($data['ok']);
        self::assertSame(0, $this->shop->countCalls('orders/' . self::TOKEN . '/items'));
    }

    public function testRemovingDeletesTheItem(): void
    {
        $this->removableItem();

        $data = $this->decode($this->act('remove', ['item' => '7'], self::JSON));

        self::assertTrue($data['ok']);
        self::assertSame(0, $data['positionCount']);
    }

    public function testRemovingAnItemThatIsAlreadyGoneIsNotAnError(): void
    {
        // Etwa nach einem zweiten Tab: Das Ziel „weg" ist erreicht, der Shop wird nicht gefragt.
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order()));

        $data = $this->decode($this->act('remove', ['item' => '99'], self::JSON));

        self::assertTrue($data['ok']);
        self::assertSame(0, $this->shop->countCalls('orders/' . self::TOKEN . '/items'));
    }

    public function testAMalformedItemIdNeverReachesTheShop(): void
    {
        $this->storeToken();

        foreach (['', 'abc', '0', '-3', '7/../x', '99999999999'] as $id) {
            $data = $this->decode($this->act('remove', ['item' => $id], self::JSON));

            self::assertFalse($data['ok'], 'Position "' . $id . '" muss abgelehnt werden.');
        }

        // Gelesen wird der Warenkorb für die Antwort, verändert wird nichts.
        self::assertSame(0, $this->shop->countCalls('orders/' . self::TOKEN . '/items'));
    }

    public function testACrossSiteRequestIsRefused(): void
    {
        $response = $this->act('add', ['variant' => 'CAP-1'], ['Sec-Fetch-Site' => 'cross-site']);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(0, $this->shop->countCalls('orders'));
    }

    public function testASameSiteRequestIsAccepted(): void
    {
        $this->shopWithOneItem();

        $response = $this->act('add', ['variant' => 'CAP-1'], self::JSON + ['Sec-Fetch-Site' => 'same-origin']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testAShopOutageIsSaidSoAndKeepsTheToken(): void
    {
        $this->storeToken();
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->serverError());

        $response = $this->act('add', ['variant' => 'CAP-1'], self::JSON);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertStringContainsString('nicht erreichbar', $this->decode($response)['message']);
        self::assertSame(self::TOKEN, $this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
    }

    public function testEveryAnswerIsKeptOutOfEveryCache(): void
    {
        $this->shopWithOneItem();

        foreach ([$this->act('add', ['variant' => 'CAP-1']), $this->act('add', ['variant' => 'CAP-1'], self::JSON)] as $response) {
            $cacheControl = (string) $response->headers->get('Cache-Control');

            self::assertStringContainsString('no-store', $cacheControl);
            self::assertStringContainsString('private', $cacheControl);
        }
    }

    public function testTheTokenIsNeverInTheAnswer(): void
    {
        $this->shopWithOneItem();

        $response = $this->act('add', ['variant' => 'CAP-1'], self::JSON + ['X-WSC-Fragment' => 'cart']);

        self::assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $headers
     */
    private function act(string $action, array $post, array $headers = []): Response
    {
        $controller = new CartActionController(
            new ShopRequestContext(),
            $this->contextResolver(),
            $this->carts(),
            $this->urls(),
            $this->twig(),
        );

        return $controller($this->post('/warenkorb/' . $action, $post, $headers), $action);
    }

    private function shopWithOneItem(): void
    {
        $this->shop->onPath('orders', fn () => $this->shop->item($this->order()));
        $this->shop->onPath('orders/' . self::TOKEN . '/items', fn () => $this->shop->item($this->order([$this->item(7, 2)])));
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order([$this->item(7, 2)])));
    }

    /**
     * Eine Position, die sich entfernen lässt: Nach dem DELETE liefert der Shop den Warenkorb ohne sie.
     */
    private function removableItem(): void
    {
        $this->storeToken();
        $state = new \ArrayObject(['deleted' => false]);
        $this->shop->onPath('orders/' . self::TOKEN, function () use ($state) {
            return $this->shop->item($this->order($state['deleted'] ? [] : [$this->item(7, 1)]));
        });
        $this->shop->onPath('orders/' . self::TOKEN . '/items/7', function () use ($state) {
            $state['deleted'] = true;

            return new \Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => 204]);
        });
    }

    /**
     * @return array{id: int, variant: string, name: string, quantity: int, unit: int}
     */
    private function item(int $id, int $quantity): array
    {
        return ['id' => $id, 'variant' => 'CAP-1', 'name' => 'Wintermütze', 'quantity' => $quantity, 'unit' => 1999];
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
