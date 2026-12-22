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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Catalog\Listing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingSort;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\VariantListingBuilder;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\OptionValueReference;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\VariantListingItem;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Die Kategorie auf Variantenebene: Trefferzahl, Blättern, Sortieren, Obergrenze (#43).
 */
#[CoversClass(VariantListingBuilder::class)]
#[CoversClass(VariantListingItem::class)]
final class VariantListingBuilderTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    public function testEveryVariantBecomesATileAndTheCountIsTheNumberOfVariants(): void
    {
        $page = $this->builder([$this->products(['a', 'b']), $this->variants(['a' => 3, 'b' => 2])])
            ->build($this->context(), [], ListingSort::Recommended, 1, 24);

        self::assertNotNull($page);
        self::assertSame(5, $page->totalItems);
        self::assertCount(5, $page->items);
        // Reihenfolge der Produkte, dann ihrer Varianten.
        self::assertSame(['a-1', 'a-2', 'a-3', 'b-1', 'b-2'], $this->codes($page->items));
        // Eine Abfrage der Produkte, eine gesammelte der Varianten.
        self::assertCount(2, $this->requestedUrls);
    }

    public function testPagingWorksOnVariantLevel(): void
    {
        $responses = fn (): array => [$this->products(['a', 'b']), $this->variants(['a' => 3, 'b' => 2])];

        $second = $this->builder($responses())->build($this->context(), [], ListingSort::Recommended, 2, 2);
        $third = $this->builder($responses())->build($this->context(), [], ListingSort::Recommended, 3, 2);

        self::assertNotNull($second);
        self::assertNotNull($third);
        self::assertSame(['a-3', 'b-1'], $this->codes($second->items));
        self::assertSame(['b-2'], $this->codes($third->items));
        self::assertSame(5, $third->totalItems);
    }

    public function testPriceSortRunsOnTheVariantAndKeepsEqualPricesInOrder(): void
    {
        $products = $this->products(['a']);
        $variants = $this->response(['hydra:totalItems' => 3, 'hydra:member' => [
            $this->variant('a', 'a-1', 3000),
            $this->variant('a', 'a-2', 1000),
            $this->variant('a', 'a-3', 1000),
        ]]);

        $page = $this->builder([$products, $variants])->build($this->context(), [], ListingSort::PriceAsc, 1, 24);

        self::assertNotNull($page);
        self::assertSame(['a-2', 'a-3', 'a-1'], $this->codes($page->items));
    }

    public function testThePriceRangeAppliesToTheVariantPriceWithBothLimitsIncluded(): void
    {
        $responses = fn (): array => [$this->products(['a', 'b']), $this->variants(['a' => 3, 'b' => 3])];

        // Preise je Produkt: 1000, 2000, 3000.
        $both = $this->builder($responses())->build($this->context(), [], ListingSort::Recommended, 1, 24, 2000, 3000);
        $from = $this->builder($responses())->build($this->context(), [], ListingSort::Recommended, 1, 24, 3000);
        $to = $this->builder($responses())->build($this->context(), [], ListingSort::Recommended, 1, 24, null, 1000);
        $none = $this->builder($responses())->build($this->context(), [], ListingSort::Recommended, 1, 24, 5000, 6000);

        self::assertNotNull($both);
        self::assertNotNull($from);
        self::assertNotNull($to);
        self::assertNotNull($none);
        self::assertSame(['a-2', 'a-3', 'b-2', 'b-3'], $this->codes($both->items));
        self::assertSame(4, $both->totalItems);
        self::assertSame(['a-3', 'b-3'], $this->codes($from->items));
        self::assertSame(['a-1', 'b-1'], $this->codes($to->items));
        self::assertSame([], $none->items);
        self::assertSame(0, $none->totalItems);
    }

    public function testThePriceRangeIsAppliedBeforePagingAndSorting(): void
    {
        $responses = [$this->products(['a', 'b']), $this->variants(['a' => 3, 'b' => 3])];

        $page = $this->builder($responses)->build($this->context(), [], ListingSort::PriceDesc, 2, 2, 2000, 3000);

        self::assertNotNull($page);
        // Treffer absteigend: a-3, b-3, a-2, b-2 — Seite 2 mit zwei je Seite.
        self::assertSame(['a-2', 'b-2'], $this->codes($page->items));
        self::assertSame(4, $page->totalItems);
    }

    public function testACategoryAboveTheLimitFallsBackInsteadOfShowingAHalfAnswer(): void
    {
        $tooMany = $this->response(['hydra:totalItems' => VariantListingBuilder::MAX_PRODUCTS + 1, 'hydra:member' => [['code' => 'a']]]);

        $page = $this->builder([$tooMany])->build($this->context(), [], ListingSort::Recommended, 1, 24);

        self::assertNull($page);
        self::assertCount(1, $this->requestedUrls, 'Varianten werden dann gar nicht erst geholt.');
    }

    public function testAProductWithoutVariantsContributesNoTile(): void
    {
        $page = $this->builder([$this->products(['a', 'b']), $this->variants(['a' => 1])])
            ->build($this->context(), [], ListingSort::Recommended, 1, 24);

        self::assertNotNull($page);
        self::assertSame(['a-1'], $this->codes($page->items));
    }

    public function testATileCarriesTitlePriceAndTheSelectionInTheProductAddressForm(): void
    {
        $item = new VariantListingItem(
            new Product('shirt', 'Shirt'),
            new ProductVariant('shirt-m-red', 'M Rot', true, null, null, [
                new OptionValueReference('size', 'm'),
                new OptionValueReference('color', 'red'),
            ]),
        );

        self::assertSame('Shirt – M Rot', $item->title());
        self::assertSame(['size' => 'm', 'color' => 'red'], $item->optionSelection());
    }

    public function testTheTitleDoesNotRepeatTheProductNameOrShowAnEmptyVariantName(): void
    {
        $product = new Product('shirt', 'Shirt');

        self::assertSame('Shirt', (new VariantListingItem($product, new ProductVariant('a', 'Shirt')))->title());
        self::assertSame('Shirt', (new VariantListingItem($product, new ProductVariant('b', '')))->title());
    }

    public function testTheTaxonFlagIsReadFromTheShopAnswer(): void
    {
        $mapper = new TaxonMapper();

        self::assertTrue($mapper->mapTaxon(['code' => 'caps', 'variantListing' => true])->variantListing);
        self::assertFalse($mapper->mapTaxon(['code' => 'caps', 'variantListing' => false])->variantListing);
        // Ein Shop ohne das Sylius-Bundle kennt das Feld nicht: Voreinstellung aus, kein Fehler.
        self::assertFalse($mapper->mapTaxon(['code' => 'caps'])->variantListing);
        self::assertFalse($mapper->mapTaxon(['code' => 'caps', 'variantListing' => 'yes'])->variantListing);
    }

    /**
     * @param list<string> $codes
     */
    private function products(array $codes): MockResponse
    {
        return $this->response([
            'hydra:totalItems' => \count($codes),
            'hydra:member' => \array_map(static fn (string $code): array => ['code' => $code, 'name' => \strtoupper($code)], $codes),
        ]);
    }

    /**
     * @param array<string, int> $perProduct
     */
    private function variants(array $perProduct): MockResponse
    {
        $members = [];

        foreach ($perProduct as $product => $count) {
            for ($i = 1; $i <= $count; ++$i) {
                $members[] = $this->variant($product, $product . '-' . $i, 1000 * $i);
            }
        }

        return $this->response(['hydra:totalItems' => \count($members), 'hydra:member' => $members]);
    }

    /**
     * @return array<string, mixed>
     */
    private function variant(string $product, string $code, int $price): array
    {
        return ['code' => $code, 'name' => $code, 'inStock' => true, 'price' => $price, 'product' => '/api/v2/shop/products/' . $product];
    }

    /**
     * @param list<VariantListingItem> $items
     *
     * @return list<string>
     */
    private function codes(array $items): array
    {
        return \array_map(static fn (VariantListingItem $item): string => $item->variant->code, $items);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function builder(array $responses): VariantListingBuilder
    {
        $this->requestedUrls = [];
        $index = 0;
        $client = new MockHttpClient(function (string $method, string $url) use ($responses, &$index): MockResponse {
            $this->requestedUrls[] = $url;

            return $responses[$index++] ?? new MockResponse('{}');
        });

        return new VariantListingBuilder(new ProductRepository(
            new CachedCatalogClient(new SyliusApiClient($client, 'https://shop.example.com/api/v2/shop'), new ArrayAdapter()),
            new ProductMapper(),
        ));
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
