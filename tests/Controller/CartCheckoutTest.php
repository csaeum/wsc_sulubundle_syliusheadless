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
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Cart\CartTokenStorage;
use WSC\SuluSyliusHeadlessBundle\Cart\CheckoutHandover;
use WSC\SuluSyliusHeadlessBundle\Cart\HandoverSigner;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Controller\CartActionController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartPageController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Übergabe an die Kasse (#30): signierter Aufruf, Weiterleitung, Fehlerfälle ohne Datenverlust.
 */
#[CoversClass(CheckoutHandover::class)]
#[CoversClass(HandoverSigner::class)]
#[CoversClass(CartActionController::class)]
#[CoversClass(CartPageController::class)]
final class CartCheckoutTest extends TestCase
{
    use CartControllerFixtures;

    private const string SECRET = 'a-test-secret-that-is-long-enough-123';
    private const string HANDOVER_URL = 'https://shop.example.com/wsc/sulu/handover/KEY_FROM_SHOP';

    private MockClock $clock;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->setUpShop();
        $this->storeToken();
        $this->clock = new MockClock('2026-11-14 12:00:00 UTC');
    }

    public function testAnAcceptedHandoverRedirectsTheBrowserToTheShop(): void
    {
        $this->shopIssues(self::HANDOVER_URL);

        $response = $this->checkout();

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertSame(self::HANDOVER_URL, $response->headers->get('Location'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function testTheCallIsSignedExactlyAsSyliusChecksIt(): void
    {
        $captured = ['method' => '', 'url' => '', 'options' => []];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse(\json_encode(['url' => self::HANDOVER_URL], \JSON_THROW_ON_ERROR), ['http_code' => 201]);
        });

        $this->checkout($client);

        self::assertSame('POST', $captured['method']);
        self::assertSame('https://shop.example.com/wsc/sulu/handover', $captured['url']);
        $body = (string) $captured['options']['body'];
        self::assertSame(['cartToken' => self::TOKEN, 'channelCode' => 'FASHION_WEB'], \json_decode($body, true));

        $timestamp = (int) $this->header($captured['options'], 'x-wsc-timestamp');
        self::assertSame($this->clock->now()->getTimestamp(), $timestamp);

        // Independent recomputation of the Sylius-side canonical string.
        $expected = \hash_hmac('sha256', \implode("\n", [(string) $timestamp, 'POST', '/wsc/sulu/handover', \hash('sha256', $body)]), self::SECRET);
        self::assertSame($expected, $this->header($captured['options'], 'x-wsc-signature'));
        self::assertSame(0, $captured['options']['max_redirects']);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function header(array $options, string $name): string
    {
        $headers = $options['normalized_headers'] ?? [];
        self::assertIsArray($headers);
        $line = $headers[$name][0] ?? '';
        self::assertIsString($line);

        return \trim(\substr($line, \strpos($line, ':') + 1));
    }

    public function testTheJsonWayReturnsTheTargetInsteadOfRedirecting(): void
    {
        $this->shopIssues(self::HANDOVER_URL);

        $response = $this->checkout(headers: ['Accept' => 'application/json']);
        $data = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertIsArray($data);
        self::assertTrue($data['ok']);
        self::assertSame(self::HANDOVER_URL, $data['redirect']);
    }

    public function testWithoutACartNothingIsAskedOfTheShop(): void
    {
        $this->session->remove('wsc_sylius_headless.cart_token.FASHION_WEB');
        $this->shopIssues(self::HANDOVER_URL);

        $response = $this->checkout();

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertSame('/de/warenkorb', $response->headers->get('Location'));
        self::assertSame(['Ihr Warenkorb ist leer.'], $this->session->getFlashBag()->get('wsc_sylius_cart_error'));
        self::assertSame(0, $this->shop->countCalls('wsc/sulu/handover'));
    }

    public function testAVanishedCartIsForgottenAndExplained(): void
    {
        $this->shop->onPath('wsc/sulu/handover', static fn (): MockResponse => new MockResponse('{"error":"cart_unavailable"}', ['http_code' => 404]));

        $response = $this->checkout();

        self::assertSame('/de/warenkorb', $response->headers->get('Location'));
        self::assertStringContainsString('nicht mehr verfügbar', $this->session->getFlashBag()->get('wsc_sylius_cart_error')[0] ?? '');
        self::assertNull($this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
    }

    public function testARejectedSignatureKeepsTheCartAndSaysTheCheckoutIsUnavailable(): void
    {
        $this->shop->onPath('wsc/sulu/handover', static fn (): MockResponse => new MockResponse('{"error":"unauthorized"}', ['http_code' => 401]));

        $response = $this->checkout(headers: ['Accept' => 'application/json']);
        $data = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertIsArray($data);
        self::assertFalse($data['ok']);
        self::assertStringContainsString('Warenkorb bleibt erhalten', $data['message']);
        // The visitor keeps the cart, and the reason (secret/clock) stays in the log only.
        self::assertSame(self::TOKEN, $this->session->get('wsc_sylius_headless.cart_token.FASHION_WEB'));
        self::assertStringNotContainsString('401', $data['message']);
        self::assertNotEmpty($this->logged);
    }

    public function testAnUnreachableShopIsReportedWithoutLeakingAnything(): void
    {
        $this->shop->onPath('wsc/sulu/handover', static fn (): MockResponse => new MockResponse('', ['error' => 'connection refused']));

        $response = $this->checkout(headers: ['Accept' => 'application/json']);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertStringContainsString('Warenkorb bleibt erhalten', (string) $response->getContent());
    }

    public function testAnAddressOnAForeignHostIsNeverFollowed(): void
    {
        foreach (['https://evil.example.net/wsc/sulu/handover/K', 'https://shop.example.com.evil.net/x', '//evil.example.net/x', 'javascript:alert(1)'] as $url) {
            $this->shopIssues($url);

            $response = $this->checkout(headers: ['Accept' => 'application/json']);

            self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode(), $url);
            self::assertStringNotContainsString('evil', (string) $response->getContent());
        }
    }

    public function testAnAnswerWithoutAnAddressIsRefused(): void
    {
        $this->shop->onPath('wsc/sulu/handover', static fn (): MockResponse => new MockResponse('{"nope":1}', ['http_code' => 201]));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->checkout(headers: ['Accept' => 'application/json'])->getStatusCode());
    }

    public function testWithoutASharedSecretThereIsNoHandoverAndNoCall(): void
    {
        $this->shopIssues(self::HANDOVER_URL);

        $response = $this->checkout(secret: null, headers: ['Accept' => 'application/json']);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame(0, $this->shop->countCalls('wsc/sulu/handover'));
    }

    public function testAShortSecretCountsAsNotConfigured(): void
    {
        self::assertFalse($this->handover(secret: 'short')->isConfigured());
        self::assertFalse($this->handover(secret: null)->isConfigured());
        self::assertTrue($this->handover()->isConfigured());
    }

    public function testNeitherTokenNorKeyReachTheLog(): void
    {
        $this->shop->onPath('wsc/sulu/handover', static fn (): MockResponse => new MockResponse('{}', ['http_code' => 500]));

        $this->checkout();

        $log = \implode("\n", $this->logged);
        self::assertNotSame('', $log);
        self::assertStringNotContainsString(self::TOKEN, $log);
        self::assertStringNotContainsString(self::SECRET, $log);
    }

    public function testTheCartPageOffersTheCheckoutWhenConfigured(): void
    {
        $this->shop->onPath('orders/' . self::TOKEN, fn (): MockResponse => $this->shop->item($this->order([
            ['id' => 1, 'variant' => 'cap', 'name' => 'Cap', 'quantity' => 2, 'unit' => 1500],
        ])));

        $html = (string) $this->page()->getContent();

        self::assertStringContainsString('action="/de/warenkorb/checkout"', $html);
        self::assertStringContainsString('Weiter zur Kasse</button>', $html);
    }

    public function testTheCartPageShowsNoButtonWithoutAHandover(): void
    {
        $this->shop->onPath('orders/' . self::TOKEN, fn (): MockResponse => $this->shop->item($this->order([
            ['id' => 1, 'variant' => 'cap', 'name' => 'Cap', 'quantity' => 2, 'unit' => 1500],
        ])));

        $html = (string) $this->page(secret: null)->getContent();

        self::assertStringNotContainsString('/warenkorb/checkout', $html);
        self::assertStringContainsString('aria-disabled="true"', $html);
    }

    public function testAFailedReturnFromShopShowsAHintAndKeepsTheCart(): void
    {
        $this->shop->onPath('orders/' . self::TOKEN, fn (): MockResponse => $this->shop->item($this->order([
            ['id' => 1, 'variant' => 'cap', 'name' => 'Cap', 'quantity' => 2, 'unit' => 1500],
        ])));

        $html = (string) $this->page(query: ['wsc_handover' => 'failed'])->getContent();

        self::assertStringContainsString('Übergabe an die Kasse hat nicht geklappt', $html);
        self::assertStringContainsString('Cap', $html);
    }

    private function shopIssues(string $url): void
    {
        $this->shop->onPath('wsc/sulu/handover', static fn (): MockResponse => new MockResponse(
            \json_encode(['url' => $url], \JSON_THROW_ON_ERROR),
            ['http_code' => 201],
        ));
    }

    private function handover(
        ?\Symfony\Contracts\HttpClient\HttpClientInterface $client = null,
        ?string $secret = self::SECRET,
    ): CheckoutHandover {
        $stack = new RequestStack();
        $request = new Request();
        $request->setSession($this->session);
        $stack->push($request);

        $logger = new class ($this) extends AbstractLogger {
            public function __construct(private readonly CartCheckoutTest $test)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->test->record((string) $message . ' ' . \json_encode($context, \JSON_THROW_ON_ERROR));
            }
        };

        return new CheckoutHandover(
            $client ?? $this->shop->httpClient(),
            new CartTokenStorage($stack),
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            $this->clock,
            $secret,
            '/wsc/sulu/handover',
            5.0,
            $logger,
        );
    }

    public function record(string $line): void
    {
        $this->logged[] = $line;
    }

    /**
     * @param array<string, string> $headers
     */
    private function checkout(
        ?\Symfony\Contracts\HttpClient\HttpClientInterface $client = null,
        ?string $secret = self::SECRET,
        array $headers = [],
    ): Response {
        $controller = new CartActionController(
            new ShopRequestContext(),
            $this->contextResolver(),
            $this->carts(),
            $this->urls(),
            $this->twig(),
            handover: $this->handover($client, $secret),
        );

        return $controller($this->post('/warenkorb/checkout', [], $headers), 'checkout');
    }

    /**
     * @param array<string, string> $query
     */
    private function page(?string $secret = self::SECRET, array $query = []): Response
    {
        $controller = new CartPageController(
            new ShopRequestContext(),
            $this->contextResolver(),
            $this->carts(),
            $this->urls(),
            $this->twig(),
            handover: $this->handover(null, $secret),
        );

        $request = $this->get('/warenkorb');
        $request->query->add($query);

        return $controller($request);
    }
}
