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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Cache;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Prüft den Zwischenspeicher gegen den echten Shop und einen echten Cache-Pool.
 *
 * Die Unit-Tests arbeiten mit einem ArrayAdapter, der nichts serialisiert. Erst
 * hier zeigt sich, ob die Antworten des Shops den Weg durch einen Dateisystem-
 * Cache überstehen — und ob der zweite Aufruf wirklich ohne HTTP auskommt.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class CatalogCacheSmokeTest extends TestCase
{
    private string $cacheDirectory = '';

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $this->cacheDirectory = \sys_get_temp_dir() . '/wsc-catalog-cache-' . \uniqid();
    }

    protected function tearDown(): void
    {
        if ('' !== $this->cacheDirectory && \is_dir($this->cacheDirectory)) {
            (new FilesystemAdapter('', 0, $this->cacheDirectory))->clear();
        }
    }

    public function testRepeatedCallsHitTheShopOnlyOnce(): void
    {
        $httpClient = new TraceableHttpClient(
            HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
        );
        $pool = new FilesystemAdapter('', 0, $this->cacheDirectory);

        $client = new CachedCatalogClient(
            new SyliusApiClient($httpClient, (string) \getenv('SYLIUS_API_BASE_URL')),
            $pool,
        );
        $context = new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD');

        $first = $client->getCollection('products', $context, ['itemsPerPage' => 5]);
        self::assertCount(5, $first);
        self::assertCount(1, $httpClient->getTracedRequests());

        $second = $client->getCollection('products', $context, ['itemsPerPage' => 5]);

        // Echte Shop-Daten durch einen Dateisystem-Cache und zurück.
        self::assertSame($first->items, $second->items);
        self::assertSame($first->totalItems, $second->totalItems);
        self::assertCount(1, $httpClient->getTracedRequests(), 'Der zweite Aufruf darf den Shop nicht erreichen.');

        // Das tut der Command wsc:sylius:cache:clear.
        $pool->clear();

        $client->getCollection('products', $context, ['itemsPerPage' => 5]);
        self::assertCount(2, $httpClient->getTracedRequests(), 'Nach dem Leeren muss frisch geholt werden.');
    }
}
