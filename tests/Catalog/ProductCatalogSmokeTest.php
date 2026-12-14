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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Catalog;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Prüft die Abbildung gegen den echten Shop.
 *
 * Die Unit-Tests arbeiten mit gespeicherten Antworten; dieser Test stellt
 * sicher, dass diese Aufzeichnungen nicht von der Wirklichkeit abgewichen sind
 * — etwa nach einem Sylius-Update.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class ProductCatalogSmokeTest extends TestCase
{
    private ProductRepository $repository;
    private TraceableHttpClient $httpClient;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $this->httpClient = new TraceableHttpClient(
            HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
        );

        $this->repository = new ProductRepository(
            new CachedCatalogClient(
                new SyliusApiClient($this->httpClient, $baseUrl),
                new ArrayAdapter(),
            ),
            new ProductMapper(),
        );
    }

    public function testRealProductWithVariantsIsMappedCompletely(): void
    {
        $product = $this->repository->findByCode('Beach_Bonfire_Beauty', $this->context(), withVariants: true);

        self::assertSame('Beach_Bonfire_Beauty', $product->code);
        self::assertNotSame('', $product->name);
        self::assertTrue($product->hasLoadedVariants());
        self::assertCount(15, $product->variants(), 'Das Produkt hat im Testbestand 15 Varianten.');

        // Genau zwei Aufrufe: Produkt und Variantenliste — kein N+1.
        self::assertCount(2, $this->httpClient->getTracedRequests());

        $variant = $product->variants()[0];
        self::assertInstanceOf(Price::class, $variant->price);
        self::assertGreaterThan(0, $variant->price->amount);
        self::assertSame('USD', $variant->price->currencyCode);
        self::assertCount(2, $variant->optionValues, 'Zwei Optionsgruppen: Grösse und Höhe.');
    }

    public function testListingIsMappedAndPaginated(): void
    {
        $page = $this->repository->findAll($this->context(), page: 1, itemsPerPage: 5);

        self::assertCount(5, $page);
        self::assertGreaterThan(5, $page->totalItems);
        self::assertTrue($page->hasNextPage());

        foreach ($page as $product) {
            self::assertNotSame('', $product->code);
            // Preis und Verfügbarkeit stehen ohne Variantenabruf bereit.
            self::assertInstanceOf(Price::class, $product->displayPrice());
        }

        // Eine Liste mit fünf Produkten darf genau einen Aufruf kosten.
        self::assertCount(1, $this->httpClient->getTracedRequests());
    }

    public function testMissingProductThrowsNotFound(): void
    {
        $this->expectException(SyliusApiNotFoundException::class);

        $this->repository->findByCode('dieses-produkt-gibt-es-nicht', $this->context());
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD');
    }
}
