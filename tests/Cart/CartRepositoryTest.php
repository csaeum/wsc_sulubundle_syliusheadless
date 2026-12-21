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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Cart;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Cart\Cart;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Cart\CartTokenStorage;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiServerException;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Warenkorb anlegen, in der Session halten, wiederherstellen (#25).
 */
#[CoversClass(CartRepository::class)]
#[CoversClass(CartTokenStorage::class)]
#[CoversClass(Cart::class)]
final class CartRepositoryTest extends TestCase
{
    private const string TOKEN = 'Efphnrzy0M08KzevTyNwx9zcwpgkwJ9D_FkjV~Wb';

    private ShopApiMock $shop;
    private Session $session;
    private CartRepository $repository;
    private CartTokenStorage $storage;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $logged;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        $stack = new RequestStack();
        $stack->push($request);
        $this->storage = new CartTokenStorage($stack);

        $this->logged = new \ArrayObject();
        $logger = new class ($this->logged) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $sink */
            public function __construct(private readonly \ArrayObject $sink)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->sink[] = $message . ' ' . \json_encode($context);
            }
        };

        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL, logger: $logger);
        $this->repository = new CartRepository($client, $this->storage, $logger);
    }

    public function testFindCreatesNothingWithoutToken(): void
    {
        self::assertNull($this->repository->find($this->context()));
        self::assertSame(0, $this->shop->countCalls('orders'));
    }

    public function testGetOrCreateCreatesCartAndKeepsTokenInSession(): void
    {
        $this->shop->onPath('orders', fn () => $this->shop->item($this->order()));

        $cart = $this->repository->getOrCreate($this->context());

        self::assertSame(self::TOKEN, $cart->tokenValue);
        self::assertTrue($cart->isEmpty());
        self::assertSame(self::TOKEN, $this->storage->get('FASHION_WEB'));
    }

    public function testExistingCartIsRestoredWithoutCreatingANewOne(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order(['items' => [['id' => 1, 'variant' => '/api/v2/shop/product-variants/CAP-1', 'quantity' => 1]], 'total' => 1250])));

        $cart = $this->repository->getOrCreate($this->context());

        self::assertSame(1, $cart->positionCount());
        self::assertSame(1250, $cart->total->amount);
        self::assertSame('USD', $cart->total->currencyCode);
        self::assertSame(1, $this->shop->countCalls('orders'), 'Kein zweiter Warenkorb darf entstehen.');
    }

    public function testTaxOnTopIsTakenFromTheShopAndNeverCalculated(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order([
            'items' => [
                ['id' => 1, 'variant' => '/api/v2/shop/product-variants/CAP-1', 'quantity' => 2, 'unitPrice' => 6445, 'subtotal' => 12890, 'total' => 15468],
                ['id' => 2, 'variant' => '/api/v2/shop/product-variants/TEE-1', 'quantity' => 1, 'unitPrice' => 7609, 'subtotal' => 7609, 'total' => 7609],
            ],
            'itemsTotal' => 23077,
            'taxExcludedTotal' => 2578,
            'taxIncludedTotal' => 498,
        ])));

        $cart = $this->repository->getOrCreate($this->context());

        self::assertTrue($cart->hasTaxOnTop());
        self::assertSame(2578, $cart->taxExcludedTotal?->amount);
        self::assertSame(498, $cart->taxIncludedTotal?->amount);
        self::assertTrue($cart->items[0]->hasTaxOnTop(), 'Kappe: Steuer wird aufgeschlagen.');
        self::assertFalse($cart->items[1]->hasTaxOnTop(), 'T-Shirt: Steuer steckt im Preis.');
    }

    public function testNoTaxOnTopWhenTheShopReportsNone(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order(['taxExcludedTotal' => 0, 'taxIncludedTotal' => 1045])));

        self::assertFalse($this->repository->getOrCreate($this->context())->hasTaxOnTop());
    }

    public function testUnknownTokenIsDiscardedAndFindReturnsNull(): void
    {
        $this->storage->set('FASHION_WEB', 'abgelaufen');

        self::assertNull($this->repository->find($this->context()));
        self::assertNull($this->storage->get('FASHION_WEB'));
    }

    public function testUnknownTokenLeadsToANewEmptyCartInsteadOfAnError(): void
    {
        $this->storage->set('FASHION_WEB', 'abgelaufen');
        $this->shop->onPath('orders', fn () => $this->shop->item($this->order()));

        $cart = $this->repository->getOrCreate($this->context());

        self::assertSame(self::TOKEN, $cart->tokenValue);
        self::assertSame(self::TOKEN, $this->storage->get('FASHION_WEB'));
    }

    public function testForbiddenCartIsDiscardedAndFindReturnsNull(): void
    {
        // Sylius antwortet auf Token mit "~" am Ende (und auf unbekannte) mit 403 statt 404.
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->serverError(403));

        self::assertNull($this->repository->find($this->context()));
        self::assertNull($this->storage->get('FASHION_WEB'));
    }

    public function testForbiddenCartLeadsToANewCartInsteadOfAPermanentError(): void
    {
        $this->storage->set('FASHION_WEB', 'Abcdefghijklmnopqrstuvwxyz0123456789ABCD~');
        $this->shop->onPath('orders/Abcdefghijklmnopqrstuvwxyz0123456789ABCD~', fn () => $this->shop->serverError(403));
        $this->shop->onPath('orders', fn () => $this->shop->item($this->order()));

        $cart = $this->repository->getOrCreate($this->context());

        self::assertSame(self::TOKEN, $cart->tokenValue);
        self::assertSame(self::TOKEN, $this->storage->get('FASHION_WEB'));
    }

    public function testOtherClientErrorsOnTheCartLookupKeepTheToken(): void
    {
        foreach ([401, 422, 503] as $status) {
            $this->storage->set('FASHION_WEB', self::TOKEN);
            $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->serverError($status));

            try {
                $this->repository->find($this->context());
                self::fail(\sprintf('Status %d muss als Ausnahme ankommen.', $status));
            } catch (SyliusApiServerException) {
            }

            self::assertSame(self::TOKEN, $this->storage->get('FASHION_WEB'), \sprintf('Status %d darf den Token nicht verwerfen.', $status));
        }
    }

    public function testForbiddenWriteKeepsTheTokenAndThrows(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order()));
        $this->shop->onPath('orders/' . self::TOKEN . '/items', fn () => $this->shop->serverError(403));

        try {
            $this->repository->addItem($this->context(), 'CAP-1', 1);
            self::fail('Ein 403 auf einem Schreibpfad bleibt eine Ausnahme.');
        } catch (SyliusApiServerException $exception) {
            self::assertSame(403, $exception->statusCode);
        }

        self::assertSame(self::TOKEN, $this->storage->get('FASHION_WEB'));
    }

    public function testCartWithAnUnreadableTokenIsReplacedRightAway(): void
    {
        $tokens = ['Aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa~', 'Bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb~', self::TOKEN];
        $this->shop->onPath('orders', function () use (&$tokens): \Symfony\Component\HttpClient\Response\MockResponse {
            return $this->shop->item($this->order(['tokenValue' => \array_shift($tokens)]));
        });

        $cart = $this->repository->getOrCreate($this->context());

        self::assertSame(self::TOKEN, $cart->tokenValue);
        self::assertSame(self::TOKEN, $this->storage->get('FASHION_WEB'));
        self::assertSame(3, $this->shop->countCalls('orders'));
    }

    public function testCreateGivesUpAfterThreeUnreadableTokensAndWarnsWithoutTheToken(): void
    {
        $unreadable = 'Zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz~';
        $this->shop->onPath('orders', fn () => $this->shop->item($this->order(['tokenValue' => $unreadable])));

        $cart = $this->repository->getOrCreate($this->context());

        self::assertSame($unreadable, $cart->tokenValue);
        self::assertSame(3, $this->shop->countCalls('orders'));
        foreach ($this->logged as $line) {
            self::assertStringNotContainsString($unreadable, $line);
        }
        self::assertNotEmpty(\array_filter(
            $this->logged->getArrayCopy(),
            static fn (string $line): bool => \str_contains($line, 'nicht lesbaren'),
        ));
    }

    public function testCartThatIsNoLongerOpenIsDiscarded(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order(['state' => 'new'])));

        self::assertNull($this->repository->find($this->context()));
        self::assertNull($this->storage->get('FASHION_WEB'));
    }

    public function testShopOutageKeepsTheToken(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->serverError());

        try {
            $this->repository->find($this->context());
            self::fail('Ein Shop-Ausfall muss als Ausnahme ankommen.');
        } catch (SyliusApiServerException) {
        }

        self::assertSame(self::TOKEN, $this->storage->get('FASHION_WEB'));
    }

    public function testTokensAreKeptSeparatelyPerChannel(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);

        self::assertNull($this->storage->get('FASHION_AT'));
    }

    public function testWithoutSessionNothingIsStoredAndNothingBreaks(): void
    {
        $storage = new CartTokenStorage(new RequestStack());
        $storage->set('FASHION_WEB', self::TOKEN);

        self::assertNull($storage->get('FASHION_WEB'));
    }

    public function testTokenNeverAppearsInLogs(): void
    {
        $this->storage->set('FASHION_WEB', self::TOKEN);
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->item($this->order()));
        $this->repository->find($this->context());

        // Auch der Fehlerweg: Die Ausnahme-Meldung landet in Logs und Fehlerseiten.
        $this->shop->onPath('orders/' . self::TOKEN, fn () => $this->shop->serverError());
        try {
            $this->repository->find($this->context());
        } catch (SyliusApiServerException $exception) {
            $this->logged[] = $exception->getMessage() . ' ' . $exception->path;
        }

        self::assertGreaterThan(0, \count($this->logged));
        foreach ($this->logged as $line) {
            self::assertStringNotContainsString(self::TOKEN, $line);
        }
    }

    public function testATransportErrorDoesNotCarryTheTokenEither(): void
    {
        // Die Meldung des Transports nennt die vollständige Adresse; sie landet in Logs und Fehlerseiten.
        $client = new SyliusApiClient(
            new \Symfony\Component\HttpClient\MockHttpClient(static function (string $method, string $url): never {
                throw new \Symfony\Component\HttpClient\Exception\TransportException('Could not resolve host for "' . $url . '".');
            }),
            ShopApiMock::BASE_URL,
        );

        try {
            $client->get('orders/' . self::TOKEN);
            self::fail('Ein Transportfehler muss als Ausnahme ankommen.');
        } catch (\WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiTimeoutException $exception) {
            $everything = $exception->getMessage();
            for ($previous = $exception->getPrevious(); null !== $previous; $previous = $previous->getPrevious()) {
                $everything .= $previous->getMessage();
            }

            self::assertStringContainsString('orders/{token}', $everything);
            self::assertStringNotContainsString(self::TOKEN, $everything);
        }
    }

    public function testRedactTextMasksATokenInsideAFullUrl(): void
    {
        self::assertSame(
            'GET "https://shop.example.com/api/v2/shop/orders/{token}/items/7"',
            SyliusApiClient::redactText('GET "https://shop.example.com/api/v2/shop/orders/abc~_1/items/7"'),
        );
    }

    public function testRedactPathMasksOnlyTheToken(): void
    {
        self::assertSame('orders/{token}', SyliusApiClient::redactPath('orders/abc~_-123'));
        self::assertSame('/orders/{token}/items/7', SyliusApiClient::redactPath('/orders/abc/items/7'));
        self::assertSame('orders', SyliusApiClient::redactPath('orders'));
        self::assertSame('products/cap', SyliusApiClient::redactPath('products/cap'));
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD');
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function order(array $overrides = []): array
    {
        return \array_merge([
            'tokenValue' => self::TOKEN,
            'state' => 'cart',
            'localeCode' => 'en_US',
            'currencyCode' => 'USD',
            'items' => [],
            'itemsTotal' => 0,
            'total' => 0,
        ], $overrides);
    }
}
