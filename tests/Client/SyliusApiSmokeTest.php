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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Prüft gegen einen echten Sylius-Shop, dass die benutzten Endpunkte
 * tatsächlich so antworten, wie der Client es annimmt.
 *
 * Läuft nur, wenn die Umgebungsvariable `SYLIUS_API_BASE_URL` gesetzt ist —
 * ohne sie wird der Test übersprungen, damit CI und Entwicklung ohne Shop
 * auskommen:
 *
 *     SYLIUS_API_BASE_URL=https://sylius-shop.ddev.site/api/v2/shop vendor/bin/phpunit
 */
#[Group('smoke')]
#[CoversNothing]
final class SyliusApiSmokeTest extends TestCase
{
    private SyliusApiClient $client;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $this->client = new SyliusApiClient(
            // Der Testshop im DDEV nutzt ein selbst signiertes Zertifikat.
            HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
            $baseUrl,
        );
    }

    public function testProductsAreReachableAndPaginated(): void
    {
        $result = $this->client->getCollection('products', ['itemsPerPage' => 2]);

        self::assertGreaterThan(0, $result->totalItems);
        self::assertCount(2, $result);
        self::assertTrue($result->hasNextPage(), 'Bei mehr als zwei Produkten muss es eine nächste Seite geben.');
        self::assertArrayHasKey('code', $result->items[0]);
    }

    public function testSingleProductIsReachableByCode(): void
    {
        $code = $this->client->getCollection('products', ['itemsPerPage' => 1])->items[0]['code'];
        self::assertIsString($code);

        $product = $this->client->get('products/' . $code);

        self::assertSame($code, $product['code']);
        self::assertArrayHasKey('variants', $product);
    }

    public function testTaxonsAreReachable(): void
    {
        $result = $this->client->getCollection('taxons');

        self::assertGreaterThan(0, $result->totalItems);
        self::assertArrayHasKey('code', $result->items[0]);
    }

    public function testMissingProductThrowsNotFound(): void
    {
        $this->expectException(SyliusApiNotFoundException::class);

        $this->client->get('products/dieses-produkt-gibt-es-nicht');
    }

    public function testCartCanBeCreatedAndFilled(): void
    {
        $cart = $this->client->post('orders', ['localeCode' => 'en_US']);
        self::assertArrayHasKey('tokenValue', $cart);
        $token = $cart['tokenValue'];
        self::assertIsString($token);

        $product = $this->client->get(
            'products/' . $this->client->getCollection('products', ['itemsPerPage' => 1])->items[0]['code'],
        );
        $variant = $product['variants'][0];
        self::assertIsString($variant);

        $filled = $this->client->post('orders/' . $token . '/items', [
            'productVariant' => $variant,
            'quantity' => 2,
        ]);

        self::assertCount(1, $filled['items']);
        self::assertGreaterThan(0, $filled['total']);
    }

    public function testCartItemQuantityCanBeChangedViaPatch(): void
    {
        $token = $this->client->post('orders', ['localeCode' => 'en_US'])['tokenValue'];
        self::assertIsString($token);

        $variant = $this->client->get(
            'products/' . $this->client->getCollection('products', ['itemsPerPage' => 1])->items[0]['code'],
        )['variants'][0];
        self::assertIsString($variant);

        $itemId = $this->client->post('orders/' . $token . '/items', [
            'productVariant' => $variant,
            'quantity' => 1,
        ])['items'][0]['id'];

        $updated = $this->client->patch('orders/' . $token . '/items/' . $itemId, ['quantity' => 3]);

        // Belegt zugleich, dass der Content-Type application/merge-patch+json stimmt:
        // Mit application/json antwortet Sylius mit 415 "content-type not supported".
        self::assertSame(3, $updated['items'][0]['quantity']);
    }
}
