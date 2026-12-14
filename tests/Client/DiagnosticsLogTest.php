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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Client;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiServerException;

/**
 * Prüft Debug-Modus und Diagnose der API-Aufrufe (#36): langsame Aufrufe und Serverfehler stehen
 * immer im Log, alles andere nur mit Schalter; Treffer sind von Aufrufen unterscheidbar; kein
 * Warenkorb-Token im Log.
 */
#[CoversClass(SyliusApiClient::class)]
#[CoversClass(CachedCatalogClient::class)]
final class DiagnosticsLogTest extends TestCase
{
    private const string BASE_URL = 'https://shop.example.com/api/v2/shop';

    private function logger(): RecordingLogger
    {
        return new RecordingLogger();
    }

    private function client(RecordingLogger $logger, bool $debug, float $slowMs = 1000.0, int $status = 200, float $delaySeconds = 0.0): SyliusApiClient
    {
        $http = new MockHttpClient(static function () use ($status, $delaySeconds): MockResponse {
            if ($delaySeconds > 0.0) {
                \usleep((int) ($delaySeconds * 1_000_000));
            }

            return new MockResponse('{}', ['http_code' => $status]);
        });

        return new SyliusApiClient($http, self::BASE_URL, 5.0, 10.0, $logger, $debug, $slowMs);
    }

    public function testNothingIsLoggedForAFastCallWithoutDebug(): void
    {
        $logger = $this->logger();
        $this->client($logger, false)->get('products');

        self::assertSame([], $logger->records);
    }

    public function testEveryCallIsLoggedWithDebug(): void
    {
        $logger = $this->logger();
        $this->client($logger, true)->get('products');

        self::assertCount(1, $logger->records);
        self::assertSame('debug', $logger->records[0]['level']);
        self::assertSame(200, $logger->records[0]['context']['status']);
        self::assertArrayHasKey('duration_ms', $logger->records[0]['context']);
    }

    public function testASlowCallIsAWarningEvenWithoutDebug(): void
    {
        $logger = $this->logger();
        // Schwelle 1 ms, Antwort braucht 20 ms.
        $this->client($logger, false, 1.0, 200, 0.02)->get('products');

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertStringContainsString('langsam', $logger->records[0]['message']);
    }

    public function testAServerErrorIsAnErrorEvenWithoutDebug(): void
    {
        $logger = $this->logger();

        try {
            $this->client($logger, false, 1000.0, 503)->get('products');
            self::fail('Erwartet: SyliusApiServerException');
        } catch (SyliusApiServerException) {
            // Erwartet.
        }

        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame(503, $logger->records[0]['context']['status']);
    }

    public function testTheCartTokenNeverReachesTheLog(): void
    {
        $logger = $this->logger();
        $this->client($logger, true)->get('orders/SECRET-TOKEN-123/items');

        self::assertNotSame([], $logger->records);
        self::assertStringNotContainsString('SECRET-TOKEN-123', \json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    public function testCacheHitAndMissAreToldApartInTheLog(): void
    {
        $logger = $this->logger();
        $catalog = new CachedCatalogClient($this->client($logger, true), new ArrayAdapter(), 3600, true, $logger, true);
        $context = new CatalogCacheContext('X', 'en_US', 'USD');

        $catalog->get('products', $context);
        $catalog->get('products', $context);

        $caches = \array_values(\array_filter(\array_map(
            static fn (array $record) => $record['context']['cache'] ?? null,
            $logger->records,
        )));

        self::assertSame(['miss', 'hit'], $caches);
        // Der Treffer löst keinen API-Aufruf aus: ein API-Eintrag, nicht zwei.
        self::assertCount(1, \array_filter($logger->records, static fn (array $r) => isset($r['context']['status'])));
    }

    public function testCacheStaysSilentWithoutDebug(): void
    {
        $logger = $this->logger();
        $catalog = new CachedCatalogClient($this->client($logger, false), new ArrayAdapter(), 3600, true, $logger, false);
        $context = new CatalogCacheContext('X', 'en_US', 'USD');

        $catalog->get('products', $context);
        $catalog->get('products', $context);

        self::assertSame([], $logger->records);
    }
}
