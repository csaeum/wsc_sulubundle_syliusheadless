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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductPage;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Prüft, wie das Repository die Shop-API anspricht.
 *
 * Die aufgerufenen Adressen werden mitgeschrieben: Gerade beim Variantenfilter
 * entscheidet die genaue Schreibweise darüber, ob 15 oder 537 Datensätze
 * zurückkommen.
 */
#[CoversClass(ProductRepository::class)]
#[CoversClass(ProductPage::class)]
final class ProductRepositoryTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        $this->requestedUrls = [];
    }

    public function testSingleProductIsFetchedWithOneCall(): void
    {
        $repository = $this->createRepository([
            $this->response(['code' => 'cap', 'name' => 'Eine Mütze']),
        ]);

        $product = $repository->findByCode('cap', $this->context());

        self::assertSame('Eine Mütze', $product->name);
        self::assertCount(1, $this->requestedUrls, 'Ohne Varianten genügt ein Aufruf.');
        self::assertStringContainsString('/products/cap', $this->requestedUrls[0]);
        self::assertFalse($product->hasLoadedVariants());
    }

    public function testVariantsAreLoadedOnDemandWithASecondCall(): void
    {
        $repository = $this->createRepository([
            $this->response(['code' => 'cap']),
            $this->response([
                'hydra:totalItems' => 2,
                'hydra:member' => [['code' => 'cap-s'], ['code' => 'cap-m']],
            ]),
        ]);

        $product = $repository->findByCode('cap', $this->context(), withVariants: true);

        self::assertTrue($product->hasLoadedVariants());
        self::assertCount(2, $product->variants());
        self::assertCount(2, $this->requestedUrls, 'Alle Varianten kommen in einem einzigen Aufruf.');
    }

    public function testAProductWithoutVariantsYieldsAnEmptyListNotAnError(): void
    {
        $repository = $this->createRepository([
            $this->response(['code' => 'ohne']),
            $this->response(['hydra:totalItems' => 0, 'hydra:member' => []]),
        ]);

        $product = $repository->findByCode('ohne', $this->context(), withVariants: true);

        self::assertTrue($product->hasLoadedVariants());
        self::assertSame([], $product->variants());
        self::assertCount(2, $this->requestedUrls);
    }

    public function testEveryVariantCarriesItsDataAndTheOptionOfEachValue(): void
    {
        $repository = $this->createRepository([
            $this->response([
                'hydra:totalItems' => 1,
                'hydra:member' => [[
                    'code' => 'dress-s-petite',
                    'name' => 'S Petite',
                    'inStock' => true,
                    'price' => 1500,
                    'originalPrice' => 2000,
                    'optionValues' => [
                        '/api/v2/shop/product-options/dress_size/values/dress_s',
                        '/api/v2/shop/product-options/dress_height/values/dress_height_petite',
                    ],
                ]],
            ]),
        ]);

        $variants = $repository->loadVariants('dress', $this->context());

        self::assertCount(1, $variants);
        self::assertSame('dress-s-petite', $variants[0]->code);
        self::assertSame('S Petite', $variants[0]->name);
        self::assertTrue($variants[0]->inStock);
        self::assertSame(1500, $variants[0]->price?->amount);
        self::assertSame('dress_s', $variants[0]->valueCodeFor('dress_size'));
        self::assertSame('dress_height_petite', $variants[0]->valueCodeFor('dress_height'));
    }

    public function testAListingLoadsTheVariantsOfAllProductsInOneCall(): void
    {
        $products = [];
        $variants = [];

        for ($i = 1; $i <= 24; ++$i) {
            $products[] = ['code' => 'p' . $i];
            $variants[] = ['code' => 'p' . $i . '-a', 'product' => '/api/v2/shop/products/p' . $i];
            $variants[] = ['code' => 'p' . $i . '-b', 'product' => '/api/v2/shop/products/p' . $i];
        }

        $repository = $this->createRepository([
            $this->response(['hydra:totalItems' => 24, 'hydra:member' => $products]),
            $this->response(['hydra:totalItems' => 48, 'hydra:member' => $variants]),
        ], listingVariants: true);

        $page = $repository->findListingPage($this->context());

        // Ein Aufruf für die Liste, einer für alle Varianten — nicht 24 weitere.
        self::assertCount(2, $this->requestedUrls);
        self::assertCount(24, $page->products);
        self::assertTrue($page->products[0]->hasLoadedVariants());
        self::assertSame(['p1-a', 'p1-b'], \array_map(
            static fn ($variant): string => $variant->code,
            $page->products[0]->variants(),
        ));
        self::assertSame('p24-b', $page->products[23]->variants()[1]->code);

        // Die Adressen stehen als Liste im Filter; mit Kommas würde die Shop-API ihn übergehen.
        $url = \urldecode($this->requestedUrls[1]);
        self::assertStringContainsString('product[0]=/api/v2/shop/products/p1', $url);
        self::assertStringContainsString('product[23]=/api/v2/shop/products/p24', $url);
        self::assertStringNotContainsString(',', \explode('?', $url)[1]);
    }

    public function testAListingProductWithoutVariantsGetsAnEmptyList(): void
    {
        $repository = $this->createRepository([
            $this->response(['hydra:totalItems' => 2, 'hydra:member' => [['code' => 'a'], ['code' => 'b']]]),
            $this->response(['hydra:totalItems' => 1, 'hydra:member' => [
                ['code' => 'a-1', 'product' => '/api/v2/shop/products/a'],
            ]]),
        ], listingVariants: true);

        $page = $repository->findListingPage($this->context());

        self::assertCount(1, $page->products[0]->variants());
        self::assertTrue($page->products[1]->hasLoadedVariants());
        self::assertSame([], $page->products[1]->variants());
    }

    public function testVariantsArePagedThroughWhenOnePageIsNotEnough(): void
    {
        $repository = $this->createRepository([
            $this->response(['hydra:totalItems' => 1, 'hydra:member' => [['code' => 'a']]]),
            $this->response([
                'hydra:totalItems' => 2,
                'hydra:member' => [['code' => 'a-1', 'product' => '/api/v2/shop/products/a']],
                'hydra:view' => ['hydra:next' => '/api/v2/shop/product-variants?page=2'],
            ]),
            $this->response(['hydra:totalItems' => 2, 'hydra:member' => [
                ['code' => 'a-2', 'product' => '/api/v2/shop/products/a'],
            ]]),
        ], listingVariants: true);

        $page = $repository->findListingPage($this->context());

        self::assertCount(3, $this->requestedUrls);
        self::assertStringContainsString('page=2', $this->requestedUrls[2]);
        self::assertCount(2, $page->products[0]->variants());
    }

    public function testSwitchedOffAListingBehavesAsBefore(): void
    {
        $repository = $this->createRepository([
            $this->response(['hydra:totalItems' => 1, 'hydra:member' => [['code' => 'a']]]),
        ]);

        $page = $repository->findListingPage($this->context());

        self::assertCount(1, $this->requestedUrls, 'Ohne die Einstellung gibt es keinen zusätzlichen Aufruf.');
        self::assertFalse($page->products[0]->hasLoadedVariants());
    }

    public function testAnEmptyListingAsksForNoVariants(): void
    {
        $repository = $this->createRepository([
            $this->response(['hydra:totalItems' => 0, 'hydra:member' => []]),
        ], listingVariants: true);

        $page = $repository->findListingPage($this->context());

        self::assertSame([], $page->products);
        self::assertCount(1, $this->requestedUrls);
    }

    public function testVariantFilterUsesTheFullIri(): void
    {
        $repository = $this->createRepository([
            $this->response(['hydra:member' => []]),
        ]);

        $repository->loadVariants('cap', $this->context());

        $url = $this->requestedUrls[0];

        // Mit dem blossen Code würde die Shop-API den Filter stillschweigend
        // übergehen und sämtliche Varianten des Shops liefern. Symfony kodiert
        // die Schrägstriche im Wert nicht — genau diese Form ist gegen den
        // echten Shop geprüft.
        self::assertStringContainsString('product=/api/v2/shop/products/cap', $url);
        self::assertStringContainsString('itemsPerPage=100', $url);
    }

    public function testListingKeepsPagination(): void
    {
        $repository = $this->createRepository([
            $this->response([
                'hydra:totalItems' => 87,
                'hydra:member' => [['code' => 'a'], ['code' => 'b']],
                'hydra:view' => ['hydra:next' => '/api/v2/shop/products?page=2'],
            ]),
        ]);

        $page = $repository->findAll($this->context(), page: 1, itemsPerPage: 2);

        self::assertCount(2, $page);
        self::assertSame(87, $page->totalItems);
        self::assertSame(2, $page->nextPage);
        self::assertTrue($page->hasNextPage());
        self::assertFalse($page->isEmpty());
        self::assertStringContainsString('itemsPerPage=2', $this->requestedUrls[0]);
    }

    public function testListingPassesAdditionalFilters(): void
    {
        $repository = $this->createRepository([$this->response(['hydra:member' => []])]);

        $repository->findAll($this->context(), filters: ['productTaxons.taxon.code' => 'caps']);

        self::assertStringContainsString('caps', $this->requestedUrls[0]);
    }

    public function testThePriceFilterIsRecognisedFromTheSearchDescription(): void
    {
        $repository = $this->createRepository([$this->response(['hydra:search' => ['hydra:mapping' => [
            ['variable' => 'order[price]'],
            ['variable' => 'price[gte]'],
            ['variable' => 'price[lte]'],
        ]]])]);

        self::assertTrue($repository->supportsPriceFilter($this->context()));
        self::assertStringContainsString('itemsPerPage=1', $this->requestedUrls[0]);
    }

    public function testWithoutThePriceFilterTheFormIsNotOffered(): void
    {
        // Ein Shop ohne das Sylius-Bundle kennt nur `order[price]`, nicht den Bereich.
        $without = $this->createRepository([$this->response(['hydra:search' => ['hydra:mapping' => [['variable' => 'order[price]']]]])]);
        $missing = $this->createRepository([$this->response(['hydra:member' => []])]);
        $broken = $this->createRepository([$this->response(['hydra:search' => ['hydra:mapping' => 'kaputt']])]);

        self::assertFalse($without->supportsPriceFilter($this->context()));
        self::assertFalse($missing->supportsPriceFilter($this->context()));
        self::assertFalse($broken->supportsPriceFilter($this->context()));
    }

    public function testAnUnreachableShopCountsAsNotSupportedInsteadOfFailingThePage(): void
    {
        $repository = $this->createRepository([new MockResponse('{}', ['http_code' => 503])]);

        self::assertFalse($repository->supportsPriceFilter($this->context()));
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function createRepository(array $responses, bool $listingVariants = false): ProductRepository
    {
        $index = 0;
        $httpClient = new MockHttpClient(function (string $method, string $url) use ($responses, &$index): MockResponse {
            $this->requestedUrls[] = $url;

            return $responses[$index++] ?? new MockResponse('{}');
        });

        return new ProductRepository(
            new CachedCatalogClient(
                new SyliusApiClient($httpClient, 'https://shop.example.com/api/v2/shop'),
                new ArrayAdapter(),
            ),
            new ProductMapper(),
            $listingVariants,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function response(array $payload): MockResponse
    {
        return new MockResponse(\json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD');
    }
}
