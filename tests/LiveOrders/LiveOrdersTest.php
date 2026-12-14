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

namespace WSC\SuluSyliusHeadlessBundle\Tests\LiveOrders;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use WSC\SuluSyliusHeadlessBundle\Cart\HandoverSigner;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Controller\LiveOrdersController;
use WSC\SuluSyliusHeadlessBundle\LiveOrders\LiveOrder;
use WSC\SuluSyliusHeadlessBundle\LiveOrders\RecentOrdersClient;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

#[CoversClass(LiveOrder::class)]
#[CoversClass(RecentOrdersClient::class)]
#[CoversClass(LiveOrdersController::class)]
final class LiveOrdersTest extends TestCase
{
    private const SECRET = 'a-test-secret-that-is-long-enough-123';

    /** @var list<array{method: string, url: string, headers: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<MockResponse> */
    private array $answers = [];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-15 12:00:00 UTC');
        $this->calls = [];
        $this->answers = [];
    }

    public function testOnlyTheFiveAnonymizedValuesAreTakenOver(): void
    {
        $order = LiveOrder::fromArray([
            'city' => 'Hamburg',
            'product' => 'Cap',
            'image' => 'https://shop.example/a.webp',
            'age' => ['unit' => 'hours', 'value' => 2],
            'customerName' => 'Erika Mustermann',
            'number' => '000000123',
        ]);

        self::assertNotNull($order);
        self::assertSame(['city', 'product', 'imageUrl', 'ageUnit', 'ageValue'], \array_keys(\get_object_vars($order)));
        self::assertStringNotContainsString('Erika', \serialize($order));
        self::assertStringNotContainsString('000000123', \serialize($order));
    }

    public function testUnusableEntriesAreDropped(): void
    {
        self::assertNull(LiveOrder::fromArray('x'));
        self::assertNull(LiveOrder::fromArray(['city' => '', 'product' => 'P', 'age' => ['unit' => 'hours', 'value' => 1]]));
        self::assertNull(LiveOrder::fromArray(['city' => 'A', 'product' => 'P', 'age' => ['unit' => 'weeks', 'value' => 1]]));
        self::assertNull(LiveOrder::fromArray(['city' => 'A', 'product' => 'P', 'age' => ['unit' => 'hours', 'value' => 0]]));
        self::assertNull(LiveOrder::fromArray(['city' => 'A', 'product' => 'P']));
    }

    public function testAnImageWithADangerousSchemeIsDiscarded(): void
    {
        $order = LiveOrder::fromArray(['city' => 'A', 'product' => 'P', 'image' => 'javascript:alert(1)', 'age' => ['unit' => 'hours', 'value' => 1]]);

        self::assertNotNull($order);
        self::assertNull($order->imageUrl);
    }

    public function testTheCallIsSignedAndGoesToTheShopHostNotTheApiPath(): void
    {
        $this->answers = [$this->orders()];

        $result = $this->client()->recent('FASHION_WEB');

        self::assertCount(1, $result);
        self::assertSame('GET', $this->calls[0]['method']);
        self::assertSame('https://shop.example.com/wsc/sulu/recent-orders/FASHION_WEB', $this->calls[0]['url']);

        $timestamp = $this->clock->now()->getTimestamp();
        self::assertSame(
            (new HandoverSigner(self::SECRET))->sign('GET', '/wsc/sulu/recent-orders/FASHION_WEB', '', $timestamp),
            $this->header('x-wsc-signature'),
        );
        self::assertSame((string) $timestamp, $this->header('x-wsc-timestamp'));
    }

    public function testRepeatedCallsAreServedFromTheCache(): void
    {
        $this->answers = [$this->orders()];
        $client = $this->client();

        $client->recent('FASHION_WEB');
        $client->recent('FASHION_WEB');
        $client->recent('FASHION_WEB');

        self::assertCount(1, $this->calls);
    }

    public function testAFailureGivesAnEmptyListAndIsRememberedBriefly(): void
    {
        $this->answers = [new MockResponse('', ['http_code' => 503])];
        $client = $this->client();

        self::assertSame([], $client->recent('FASHION_WEB'));
        self::assertSame([], $client->recent('FASHION_WEB'));
        self::assertCount(1, $this->calls, 'A failing shop is not asked on every page view.');
    }

    public function testWithoutASecretNothingIsAsked(): void
    {
        self::assertSame([], $this->client(secret: null)->recent('FASHION_WEB'));
        self::assertSame([], $this->client(secret: 'too-short')->recent('FASHION_WEB'));
        self::assertSame([], $this->client()->recent('../etc'));
        self::assertSame([], $this->calls);
    }

    public function testTheFragmentIsGermanForGermanAndContainsOnlyEscapedText(): void
    {
        $this->answers = [new MockResponse((string) \json_encode(['orders' => [[
            'city' => '<script>x</script>', 'product' => 'Cap & Co', 'image' => null, 'age' => ['unit' => 'minutes', 'value' => 15],
        ]]]))];

        $response = ($this->controller())($this->request(['locale' => 'de']));
        $html = (string) $response->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Jemand aus', $html);
        self::assertStringContainsString('vor etwa 15 Minuten', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('Cap &amp; Co', $html);
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    public function testOtherLocalesGetEnglish(): void
    {
        $this->answers = [$this->orders()];

        self::assertStringContainsString('Someone from', (string) ($this->controller())($this->request(['locale' => 'en']))->getContent());
    }

    public function testTheImageCanBeSwitchedOff(): void
    {
        $this->answers = [$this->orders()];

        self::assertStringNotContainsString('<img', (string) ($this->controller())($this->request(['image' => '0']))->getContent());
    }

    public function testNoOrdersMeanNoContentSoTheWidgetStaysInvisible(): void
    {
        $this->answers = [new MockResponse('{"orders":[]}')];

        self::assertSame(204, ($this->controller())($this->request([]))->getStatusCode());
    }

    public function testTheDemoModeNeedsNoShopAndIsNeverCachedPublicly(): void
    {
        $response = ($this->controller(demo: true))($this->request([]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Musterstadt', (string) $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame([], $this->calls);
    }

    public function testAnUnknownWebspaceIsRejected(): void
    {
        self::assertSame(400, ($this->controller())($this->request(['webspace' => 'nope']))->getStatusCode());
    }

    private function orders(): MockResponse
    {
        return new MockResponse((string) \json_encode(['orders' => [[
            'city' => 'Hamburg', 'product' => 'Aurora Cap', 'image' => 'https://shop.example.com/a.webp', 'age' => ['unit' => 'hours', 'value' => 2],
        ]]]));
    }

    private function header(string $name): ?string
    {
        foreach ($this->calls[0]['headers'] as $key => $value) {
            if (\strtolower((string) $key) === $name) {
                return \is_array($value) ? (string) $value[0] : (string) $value;
            }
        }

        return null;
    }

    private function client(?string $secret = self::SECRET): RecentOrdersClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $this->headersOf($options)];

            return \array_shift($this->answers) ?? new MockResponse('{"orders":[]}');
        });

        return new RecentOrdersClient(
            $http,
            new SyliusApiClient($http, ShopApiMock::BASE_URL),
            new ArrayAdapter(),
            $this->clock,
            $secret,
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function headersOf(array $options): array
    {
        $headers = [];

        foreach ((array) ($options['headers'] ?? []) as $line) {
            if (\is_string($line) && \str_contains($line, ':')) {
                [$name, $value] = \explode(':', $line, 2);
                $headers[\trim($name)] = \trim($value);
            }
        }

        return $headers;
    }

    private function controller(bool $demo = false): LiveOrdersController
    {
        $channels = [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE', 'en' => 'en_US'],
                'routes' => ['product' => ['de' => 'p', 'en' => 'p'], 'category' => ['de' => 'k', 'en' => 'k']],
            ],
        ];
        $api = new SyliusApiClient((new ShopApiMock())->httpClient(), ShopApiMock::BASE_URL);
        $twig = new Environment(new FilesystemLoader([__DIR__ . '/../../templates'], __DIR__ . '/../..'));
        $loader = $twig->getLoader();

        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(__DIR__ . '/../../templates', 'WSCSuluSyliusHeadless');
        }

        return new LiveOrdersController(
            new ShopContextResolver($channels, new ChannelProvider($api, new ArrayAdapter())),
            new ShopRouteConfig($channels),
            $this->client(),
            $twig,
            $demo,
            60,
        );
    }

    /**
     * @param array<string, string> $query
     */
    private function request(array $query): Request
    {
        return Request::create('https://example.com/_wsc/live-orders', 'GET', $query + ['webspace' => 'website', 'locale' => 'de']);
    }
}
