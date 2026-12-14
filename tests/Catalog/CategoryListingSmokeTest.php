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
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQuery;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingSort;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductPage;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Prüft Filtern, Sortieren und Blättern gegen den echten Shop.
 *
 * Die Unit-Tests beweisen, dass die richtigen Parameter **abgeschickt** werden.
 * Hier steht, dass die Shop-API sie auch **auswertet** — der Unterschied ist
 * kein feiner: Sylius übergeht unbekannte Parameter stillschweigend und
 * antwortet mit der vollständigen Liste statt mit einem Fehler.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class CategoryListingSmokeTest extends TestCase
{
    private ProductRepository $repository;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $this->repository = new ProductRepository(
            new CachedCatalogClient(
                new SyliusApiClient(
                    HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
                    $baseUrl,
                ),
                new ArrayAdapter(),
            ),
            new ProductMapper(),
        );
    }

    public function testTheCategoryFilterIncludesTheSubtree(): void
    {
        // Die Produkte hängen ausschliesslich an den Kindern; gefunden werden
        // sie trotzdem über die Hauptkategorie. Darauf baut die ganze
        // Kategorieseite auf — fiele es weg, wäre `/k/t-shirts` leer.
        $parent = $this->find(new ListingQuery(), 't_shirts');
        $men = $this->find(new ListingQuery(1, taxonCodes: ['mens_t_shirts']), 't_shirts');
        $women = $this->find(new ListingQuery(1, taxonCodes: ['womens_t_shirts']), 't_shirts');

        self::assertGreaterThan(0, $men->totalItems);
        self::assertGreaterThan(0, $women->totalItems);
        self::assertSame($parent->totalItems, $men->totalItems + $women->totalItems);
    }

    public function testSeveralSubcategoriesAreCombinedWithOr(): void
    {
        $both = $this->find(
            new ListingQuery(1, taxonCodes: ['mens_t_shirts', 'womens_t_shirts']),
            't_shirts',
        );

        self::assertSame($this->find(new ListingQuery(), 't_shirts')->totalItems, $both->totalItems);
    }

    public function testSortingByPriceActuallyReorders(): void
    {
        $cheapest = $this->find(new ListingQuery(1, ListingSort::PriceAsc), 't_shirts');
        $priciest = $this->find(new ListingQuery(1, ListingSort::PriceDesc), 't_shirts');

        self::assertNotSame($cheapest->products[0]->code, $priciest->products[0]->code);
    }

    public function testSortingByNameIsAlphabetical(): void
    {
        $page = $this->find(new ListingQuery(1, ListingSort::NameAsc), 't_shirts');
        $names = \array_map(static fn (Product $product): string => $product->name, $page->products);
        $sorted = $names;
        \sort($sorted, \SORT_NATURAL | \SORT_FLAG_CASE);

        self::assertSame($sorted, $names);
    }

    public function testTheSecondPageShowsDifferentProducts(): void
    {
        $first = $this->find(new ListingQuery(1, ListingSort::NameAsc), 't_shirts', 5);
        $second = $this->find(new ListingQuery(2, ListingSort::NameAsc), 't_shirts', 5);

        self::assertCount(5, $first->products);
        self::assertSame([], \array_intersect(
            \array_map(static fn (Product $product): string => $product->code, $first->products),
            \array_map(static fn (Product $product): string => $product->code, $second->products),
        ));
    }

    public function testAPageBeyondTheEndAnswersEmptyInsteadOfFailing(): void
    {
        // Genau deshalb entscheidet der Controller selbst über den 404: Die
        // Shop-API meldet hier keinen Fehler.
        $page = $this->find(new ListingQuery(99), 't_shirts');

        self::assertSame([], $page->products);
        self::assertGreaterThan(0, $page->totalItems);
    }

    private function find(
        ListingQuery $query,
        string $taxonCode,
        int $itemsPerPage = 24,
    ): ProductPage {
        return $this->repository->findAll(
            new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD'),
            $query->page,
            $itemsPerPage,
            $query->apiParameters($taxonCode),
        );
    }
}
