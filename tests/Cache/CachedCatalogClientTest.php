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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiTimeoutException;

/**
 * Prüft den Zwischenspeicher der Katalogdaten.
 *
 * Arbeitet mit einem Zähler für die tatsächlichen HTTP-Aufrufe: Nur so lässt
 * sich belegen, dass ein zweiter Seitenaufruf den Shop nicht erneut behelligt.
 */
#[CoversClass(CachedCatalogClient::class)]
#[CoversClass(CatalogCacheContext::class)]
final class CachedCatalogClientTest extends TestCase
{
    private int $httpCalls = 0;

    protected function setUp(): void
    {
        $this->httpCalls = 0;
    }

    public function testSecondCallIsServedFromCache(): void
    {
        $client = $this->createCachedClient();
        $context = $this->context();

        $first = $client->get('products', $context);
        $second = $client->get('products', $context);

        self::assertSame($first, $second);
        self::assertSame(1, $this->httpCalls, 'Der zweite Aufruf darf den Shop nicht erneut ansprechen.');
    }

    public function testDifferentChannelUsesItsOwnEntry(): void
    {
        $client = $this->createCachedClient();

        $client->get('products', new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD'));
        $client->get('products', new CatalogCacheContext('WEB_EUR', 'en_US', 'USD'));

        // Ein anderer Channel bedeutet andere Preise — niemals denselben Eintrag.
        self::assertSame(2, $this->httpCalls);
    }

    public function testDifferentLocaleUsesItsOwnEntry(): void
    {
        $client = $this->createCachedClient();

        $client->get('products', new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD'));
        $client->get('products', new CatalogCacheContext('FASHION_WEB', 'de_DE', 'USD'));

        self::assertSame(2, $this->httpCalls);
    }

    public function testDifferentCurrencyUsesItsOwnEntry(): void
    {
        $client = $this->createCachedClient();

        $client->get('products', new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD'));
        $client->get('products', new CatalogCacheContext('FASHION_WEB', 'en_US', 'EUR'));

        self::assertSame(2, $this->httpCalls);
    }

    public function testQueryOrderDoesNotCreateASecondEntry(): void
    {
        $client = $this->createCachedClient();
        $context = $this->context();

        $client->get('products', $context, ['page' => 1, 'itemsPerPage' => 24]);
        $client->get('products', $context, ['itemsPerPage' => 24, 'page' => 1]);

        self::assertSame(1, $this->httpCalls, 'Dieselbe Abfrage in anderer Reihenfolge ist dieselbe Abfrage.');
    }

    public function testDifferentQueryCreatesItsOwnEntry(): void
    {
        $client = $this->createCachedClient();
        $context = $this->context();

        $client->get('products', $context, ['page' => 1]);
        $client->get('products', $context, ['page' => 2]);

        self::assertSame(2, $this->httpCalls);
    }

    public function testCartPathsAreRejected(): void
    {
        $client = $this->createCachedClient();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/nicht zwischengespeichert/');

        $client->get('orders/abc123', $this->context());
    }

    public function testDisabledCachePassesEveryCallThrough(): void
    {
        $client = $this->createCachedClient(enabled: false);
        $context = $this->context();

        $client->get('products', $context);
        $client->get('products', $context);

        self::assertSame(2, $this->httpCalls);
    }

    public function testCollectionIsCachedAndKeepsPagination(): void
    {
        $client = $this->createCachedClient(body: [
            'hydra:totalItems' => 87,
            'hydra:member' => [['code' => 'cap']],
            'hydra:view' => ['hydra:next' => '/api/v2/shop/products?page=2'],
        ]);
        $context = $this->context();

        $first = $client->getCollection('products', $context);
        $second = $client->getCollection('products', $context);

        self::assertSame(87, $first->totalItems);
        self::assertSame(2, $second->nextPage);
        self::assertSame(1, $this->httpCalls);
    }

    public function testUnreachableShopFailsInsteadOfServingStaleData(): void
    {
        // Kein Eintrag im Cache, Shop nicht erreichbar: Der Fehler muss durchschlagen.
        $client = new CachedCatalogClient(
            new SyliusApiClient(
                new MockHttpClient(static fn (): never => throw new TimeoutException('Zeit abgelaufen')),
                'https://shop.example.com/api/v2/shop',
            ),
            new ArrayAdapter(),
        );

        $this->expectException(SyliusApiTimeoutException::class);

        $client->get('products', $this->context());
    }

    public function testClearedCacheLeadsToAFreshCall(): void
    {
        $pool = new ArrayAdapter();
        $client = $this->createCachedClient(pool: $pool);
        $context = $this->context();

        $client->get('products', $context);
        $client->get('products', $context);
        self::assertSame(1, $this->httpCalls);

        // Das tut der Command wsc:sylius:cache:clear.
        $pool->clear();

        $client->get('products', $context);
        self::assertSame(2, $this->httpCalls, 'Nach dem Leeren muss wieder frisch geholt werden.');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createCachedClient(
        bool $enabled = true,
        ?ArrayAdapter $pool = null,
        array $body = ['code' => 'cap'],
    ): CachedCatalogClient {
        $httpClient = new MockHttpClient(function () use ($body): MockResponse {
            ++$this->httpCalls;

            return new MockResponse(\json_encode($body, \JSON_THROW_ON_ERROR));
        });

        return new CachedCatalogClient(
            new SyliusApiClient($httpClient, 'https://shop.example.com/api/v2/shop'),
            $pool ?? new ArrayAdapter(),
            3600,
            $enabled,
        );
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD');
    }
}
