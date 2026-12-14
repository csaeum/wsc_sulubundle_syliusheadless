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

namespace WSC\SuluSyliusHeadlessBundle\Tests\PriceBasis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cart\HandoverSigner;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\PriceBasis\PriceBasisClient;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

#[CoversClass(PriceBasisClient::class)]
final class PriceBasisClientTest extends TestCase
{
    private const SECRET = 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
    private const PATH = '/wsc/sulu/price-basis/FASHION_WEB/CAP_1';

    /** @var list<array{method: string, url: string, headers: array<string, string>}> */
    private array $calls = [];

    /** @var list<MockResponse> */
    private array $answers = [];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-06 12:00:00 UTC');
        $this->calls = [];
        $this->answers = [];
    }

    public function testOnlyVariantsWithTaxOnTopAreReported(): void
    {
        $this->answers = [$this->basis([
            'CAP_1-s' => ['taxCategory' => 'other', 'rate' => 0.2, 'includedInPrice' => false],
            'CAP_1-t' => ['taxCategory' => 'clothing', 'rate' => 0.07, 'includedInPrice' => true],
            'CAP_1-u' => ['taxCategory' => null, 'rate' => null, 'includedInPrice' => null],
        ])];

        self::assertSame(['CAP_1-s'], $this->client()->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1'));
    }

    public function testTheCallIsSignedOverThePathAndGoesToTheShopHost(): void
    {
        $this->answers = [$this->basis([])];

        $this->client()->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1');

        $timestamp = $this->clock->now()->getTimestamp();
        self::assertSame('https://shop.example.com' . self::PATH, $this->calls[0]['url']);
        self::assertSame(
            (new HandoverSigner(self::SECRET))->sign('GET', self::PATH, '', $timestamp),
            $this->header('x-wsc-signature'),
        );
        self::assertSame((string) $timestamp, $this->header('x-wsc-timestamp'));
    }

    public function testRepeatedCallsAreServedFromTheCache(): void
    {
        $this->answers = [$this->basis(['CAP_1-s' => ['includedInPrice' => false]])];
        $client = $this->client();

        $client->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1');
        $client->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1');

        self::assertCount(1, $this->calls);
    }

    public function testAFailureGivesNoHintAndIsRememberedBriefly(): void
    {
        $this->answers = [new MockResponse('', ['http_code' => 503])];
        $client = $this->client();

        self::assertSame([], $client->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1'));
        self::assertSame([], $client->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1'));
        self::assertCount(1, $this->calls, 'Ein gestörter Shop wird nicht bei jedem Seitenaufruf gefragt.');
    }

    public function testAnUnusableAnswerGivesNoHint(): void
    {
        $this->answers = [new MockResponse('kein json')];

        self::assertSame([], $this->client()->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1'));
    }

    public function testWithoutASecretOrWithUnsafeCodesNothingIsAsked(): void
    {
        self::assertSame([], $this->client(secret: null)->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1'));
        self::assertSame([], $this->client(secret: 'too-short')->variantsWithTaxOnTop('FASHION_WEB', 'CAP_1'));
        self::assertSame([], $this->client()->variantsWithTaxOnTop('../etc', 'CAP_1'));
        self::assertSame([], $this->client()->variantsWithTaxOnTop('FASHION_WEB', 'a/b'));
        self::assertSame([], $this->calls);
    }

    /**
     * @param array<string, array<string, mixed>> $variants
     */
    private function basis(array $variants): MockResponse
    {
        return new MockResponse(\json_encode(['variants' => $variants], \JSON_THROW_ON_ERROR));
    }

    private function header(string $name): ?string
    {
        return $this->calls[0]['headers'][$name] ?? null;
    }

    private function client(?string $secret = self::SECRET): PriceBasisClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = [];

            foreach ((array) ($options['headers'] ?? []) as $line) {
                if (\is_string($line) && \str_contains($line, ':')) {
                    [$name, $value] = \explode(':', $line, 2);
                    $headers[\strtolower(\trim($name))] = \trim($value);
                }
            }

            $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers];

            return \array_shift($this->answers) ?? $this->basis([]);
        });

        return new PriceBasisClient(
            $http,
            new SyliusApiClient($http, ShopApiMock::BASE_URL),
            new ArrayAdapter(),
            $this->clock,
            $secret,
        );
    }
}
