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
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Client\PaginatedResult;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiServerException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiTimeoutException;

/**
 * Prüft den API-Client gegen einen Mock-HTTP-Client.
 *
 * Läuft ohne laufenden Sylius-Shop. Die Antwortformate sind den echten
 * Antworten von Sylius 2.2.9 mit API Platform 4 nachgebildet.
 */
#[CoversClass(SyliusApiClient::class)]
#[CoversClass(PaginatedResult::class)]
final class SyliusApiClientTest extends TestCase
{
    private const string BASE_URL = 'https://shop.example.com/api/v2/shop';

    public function testGetBuildsTheUrlWithoutDoubledSlashes(): void
    {
        $client = $this->createClient(new MockResponse('{"code":"cap"}'), $capturedUrl);

        // Führender Schrägstrich im Pfad und Basis-URL mit Schrägstrich am Ende.
        $client->get('/products/cap');

        self::assertSame(self::BASE_URL . '/products/cap', $capturedUrl);
    }

    public function testCollectionReadsTotalItemsAndNextPage(): void
    {
        $response = new MockResponse(\json_encode([
            'hydra:totalItems' => 87,
            'hydra:member' => [['code' => 'cap'], ['code' => 'mug']],
            'hydra:view' => [
                'hydra:next' => '/api/v2/shop/products?itemsPerPage=2&page=3',
                'hydra:last' => '/api/v2/shop/products?itemsPerPage=2&page=44',
            ],
        ], \JSON_THROW_ON_ERROR));

        $result = $this->createClient($response, $url)->getCollection('products');

        self::assertCount(2, $result);
        self::assertSame(87, $result->totalItems);
        self::assertSame(3, $result->nextPage);
        self::assertTrue($result->hasNextPage());
        self::assertSame('cap', $result->items[0]['code']);
    }

    public function testCollectionWithoutViewHasNoNextPage(): void
    {
        $response = new MockResponse(\json_encode([
            'hydra:totalItems' => 2,
            'hydra:member' => [['code' => 'cap'], ['code' => 'mug']],
        ], \JSON_THROW_ON_ERROR));

        $result = $this->createClient($response, $url)->getCollection('taxons');

        self::assertFalse($result->hasNextPage());
        self::assertNull($result->nextPage);
    }

    public function testNotFoundCarriesThePathAndTheShopMessage(): void
    {
        $response = new MockResponse(
            \json_encode(['status' => 404, 'detail' => 'Not Found'], \JSON_THROW_ON_ERROR),
            ['http_code' => 404],
        );
        $client = $this->createClient($response, $url);

        try {
            $client->get('products/gibt-es-nicht');
            self::fail('Erwartet wurde eine SyliusApiNotFoundException.');
        } catch (SyliusApiNotFoundException $exception) {
            self::assertSame('products/gibt-es-nicht', $exception->path);
            self::assertStringContainsString('products/gibt-es-nicht', $exception->getMessage());
            self::assertStringContainsString('Not Found', $exception->getMessage());
        }
    }

    public function testServerErrorCarriesTheStatusCode(): void
    {
        $response = new MockResponse(
            \json_encode(['status' => 500, 'hydra:description' => 'Kaputt'], \JSON_THROW_ON_ERROR),
            ['http_code' => 500],
        );
        $client = $this->createClient($response, $url);

        try {
            $client->get('products');
            self::fail('Erwartet wurde eine SyliusApiServerException.');
        } catch (SyliusApiServerException $exception) {
            self::assertSame(500, $exception->statusCode);
            self::assertStringContainsString('Kaputt', $exception->getMessage());
        }
    }

    public function testUnreachableShopBecomesTimeoutException(): void
    {
        $client = new SyliusApiClient(
            new MockHttpClient(static fn (): never => throw new TimeoutException('Zeit abgelaufen')),
            self::BASE_URL,
        );

        $this->expectException(SyliusApiTimeoutException::class);
        $this->expectExceptionMessageMatches('/nicht erreichbar/');

        $client->get('products');
    }

    public function testPatchUsesMergePatchContentType(): void
    {
        $captured = null;
        $client = new SyliusApiClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
                $captured = $options;

                return new MockResponse('{"tokenValue":"abc"}');
            }),
            self::BASE_URL,
        );

        $client->patch('orders/abc', ['couponCode' => 'SOMMER']);

        self::assertIsArray($captured);
        self::assertContains('Content-Type: application/merge-patch+json', $captured['headers']);
    }

    public function testLocaleIsSentAsQueryAndHeader(): void
    {
        $captured = null;
        $capturedUrl = null;
        $client = new SyliusApiClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured, &$capturedUrl): MockResponse {
                $captured = $options;
                $capturedUrl = $url;

                return new MockResponse('{"hydra:member":[]}');
            }),
            self::BASE_URL,
        );

        $client->getCollection('products', [], 'de_DE');

        self::assertIsArray($captured);
        self::assertStringContainsString('localeCode=de_DE', (string) $capturedUrl);
        self::assertContains('Accept-Language: de_DE', $captured['headers']);
        self::assertContains('Accept: application/ld+json', $captured['headers']);
    }

    public function testInvalidJsonBecomesApiException(): void
    {
        $client = $this->createClient(new MockResponse('<html>kein JSON</html>'), $url);

        $this->expectException(SyliusApiException::class);
        $this->expectExceptionMessageMatches('/kein gültiges JSON/');

        $client->get('products');
    }

    public function testEmptyResponseIsReturnedAsEmptyArray(): void
    {
        $client = $this->createClient(new MockResponse('', ['http_code' => 204]), $url);

        self::assertSame([], $client->delete('orders/abc/items/1'));
    }

    private function createClient(MockResponse $response, ?string &$capturedUrl): SyliusApiClient
    {
        return new SyliusApiClient(
            new MockHttpClient(static function (string $method, string $url) use ($response, &$capturedUrl): MockResponse {
                $capturedUrl = $url;

                return $response;
            }),
            self::BASE_URL . '/',
        );
    }
}
