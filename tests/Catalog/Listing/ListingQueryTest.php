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
use Symfony\Component\HttpFoundation\Request;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQuery;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQueryFactory;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingSort;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\PriceInput;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;

/**
 * Prüft, was aus den Adresszusätzen einer Kategorieseite wird.
 *
 * Die Adresse ist die einzige Quelle des Listenzustands — und alles, was von
 * dort kommt, ist erst einmal fremd. Deshalb steht hier vor allem, was **nicht**
 * durchgelassen wird.
 */
#[CoversClass(ListingQuery::class)]
#[CoversClass(ListingQueryFactory::class)]
#[CoversClass(ListingSort::class)]
#[CoversClass(PriceInput::class)]
final class ListingQueryTest extends TestCase
{
    public function testAnEmptyAddressYieldsTheDefaultView(): void
    {
        $query = $this->read([]);

        self::assertSame(1, $query->page);
        self::assertSame(ListingSort::Recommended, $query->sort);
        self::assertSame([], $query->taxonCodes);
        self::assertFalse($query->isNarrowed());
    }

    public function testAnImpossiblePageBecomesTheFirst(): void
    {
        // Die Shop-API antwortet auf page=0 mit HTTP 400 — das darf sie nie
        // zu sehen bekommen.
        self::assertSame(1, $this->read(['page' => '0'])->page);
        self::assertSame(1, $this->read(['page' => '-7'])->page);
        self::assertSame(1, $this->read(['page' => 'zwei'])->page);
        // InputBag::get() würde hier mit einer BadRequestException abbrechen.
        self::assertSame(1, $this->read(['page' => ['3']])->page);
        self::assertSame(ListingSort::Recommended, $this->read(['sort' => ['price']])->sort);
    }

    public function testAKnownPageSurvives(): void
    {
        self::assertSame(4, $this->read(['page' => '4'])->page);
    }

    public function testAnUnknownSortingFallsBack(): void
    {
        self::assertSame(ListingSort::Recommended, $this->read(['sort' => 'nach-farbe'])->sort);
        self::assertSame(ListingSort::PriceDesc, $this->read(['sort' => 'price-desc'])->sort);
    }

    public function testOnlyChildrenOfThisCategoryAreAccepted(): void
    {
        $query = $this->read(['taxon' => ['mens_t_shirts', 'jeans', 'mens_t_shirts']]);

        self::assertSame(['mens_t_shirts'], $query->taxonCodes);
    }

    public function testACategoryWithoutChildrenHasNoFilter(): void
    {
        $query = (new ListingQueryFactory())->fromRequest(
            $this->request(['taxon' => ['irgendwas']]),
            new Taxon('dresses'),
        );

        self::assertSame([], $query->taxonCodes);
    }

    public function testTogglingAddsAndRemovesTheSameCode(): void
    {
        $query = new ListingQuery(3);

        $chosen = $query->withTaxonToggled('mens_t_shirts');
        self::assertSame(['mens_t_shirts'], $chosen->taxonCodes);

        // Ein Filter verschiebt die Treffer; Seite 3 wäre danach eine andere.
        self::assertSame(1, $chosen->page);
        self::assertSame([], $chosen->withTaxonToggled('mens_t_shirts')->taxonCodes);
    }

    public function testChangingTheSortingStartsAtTheFirstPage(): void
    {
        self::assertSame(1, (new ListingQuery(5))->withSort(ListingSort::PriceAsc)->page);
    }

    public function testTheDefaultViewHasAnAddressWithoutExtras(): void
    {
        self::assertSame([], (new ListingQuery())->toParameters());
    }

    public function testEveryDeviationFromTheDefaultShowsInTheAddress(): void
    {
        $query = new ListingQuery(3, ListingSort::PriceAsc, ['mens_t_shirts']);

        self::assertSame([
            'sort' => 'price',
            'taxon' => ['mens_t_shirts'],
            'page' => 3,
        ], $query->toParameters());
    }

    public function testPagingAloneIsNotConsideredNarrowed(): void
    {
        // Seite 2 ist eigener Inhalt und gehört in den Index; eine gefilterte
        // Ansicht ist dagegen dieselbe Ware in anderer Anordnung.
        self::assertFalse((new ListingQuery(2))->isNarrowed());
        self::assertTrue((new ListingQuery(1, ListingSort::PriceAsc))->isNarrowed());
        self::assertTrue((new ListingQuery(1, ListingSort::Recommended, ['x']))->isNarrowed());
    }

    public function testWithoutAChoiceTheCategoryItselfIsTheFilter(): void
    {
        $parameters = (new ListingQuery())->apiParameters('caps');

        self::assertSame(['caps'], $parameters['productTaxons.taxon.code']);
        self::assertArrayNotHasKey('order[price]', $parameters);
    }

    public function testAChosenSubcategoryReplacesTheCategory(): void
    {
        $parameters = (new ListingQuery(1, ListingSort::PriceDesc, ['simple_caps']))->apiParameters('caps');

        self::assertSame(['simple_caps'], $parameters['productTaxons.taxon.code']);
        self::assertSame('desc', $parameters['order[price]']);
    }

    public function testTheRecommendedOrderSendsNoSorting(): void
    {
        self::assertSame([], ListingSort::Recommended->apiOrder());
    }

    public function testThePriceRangeIsReadInCurrencyUnitsAndKeptInCents(): void
    {
        $query = $this->read(['price_from' => '20', 'price_to' => '49,90']);

        self::assertSame(2000, $query->priceFrom);
        self::assertSame(4990, $query->priceTo);
        self::assertTrue($query->hasPriceRange());
        self::assertSame('20', $query->priceFromInput());
        self::assertSame('49.90', $query->priceToInput());
    }

    public function testASingleLimitLeavesTheOtherOpen(): void
    {
        $from = $this->read(['price_from' => '20']);
        $to = $this->read(['price_to' => '50']);

        self::assertSame([2000, null], [$from->priceFrom, $from->priceTo]);
        self::assertSame([null, 5000], [$to->priceFrom, $to->priceTo]);
        self::assertSame('', $from->priceToInput());
    }

    public function testGarbageInThePriceDropsOnlyThatLimit(): void
    {
        $query = $this->read(['price_from' => 'abc', 'price_to' => '50']);

        self::assertNull($query->priceFrom);
        self::assertSame(5000, $query->priceTo);
        // InputBag::get() würde bei einer Liste mit einer BadRequestException abbrechen.
        self::assertFalse($this->read(['price_from' => ['5'], 'price_to' => ['9']])->hasPriceRange());
        self::assertFalse($this->read(['price_from' => '', 'price_to' => ''])->hasPriceRange());
        self::assertFalse($this->read(['price_from' => '-5'])->hasPriceRange());
    }

    public function testAReversedRangeIsSwappedInsteadOfBeingRefusedByTheShop(): void
    {
        $query = $this->read(['price_from' => '50', 'price_to' => '20']);

        self::assertSame([2000, 5000], [$query->priceFrom, $query->priceTo]);
    }

    public function testThePriceRangeNarrowsTheViewAndShowsInTheAddress(): void
    {
        $query = $this->read(['price_from' => '20', 'price_to' => '49.90', 'page' => '3']);

        self::assertTrue($query->isNarrowed());
        self::assertSame(['price_from' => '20', 'price_to' => '49.90', 'page' => 3], $query->toParameters());
        self::assertSame([], $query->withoutPriceRange()->withPage(1)->toParameters());
    }

    public function testANewPriceRangeStartsAtThePageOneAndOtherChangesKeepIt(): void
    {
        $query = $this->read(['page' => '4', 'price_from' => '10']);

        self::assertSame(1, $query->withPriceRange(2000, null)->page);
        self::assertSame(2000, $query->withPriceRange(2000, null)->priceFrom);
        self::assertSame(1000, $query->withPage(2)->priceFrom);
        self::assertSame(1000, $query->withSort(ListingSort::PriceAsc)->priceFrom);
        self::assertSame(1000, $query->withTaxonToggled('mens_t_shirts')->priceFrom);
        self::assertSame(1000, $query->withoutTaxons()->priceFrom);
    }

    public function testThePriceRangeGoesToTheShopInCentsOnlyWhenAsked(): void
    {
        $query = $this->read(['price_from' => '20', 'price_to' => '50']);

        $with = $query->apiParameters('t_shirts');

        self::assertSame(2000, $with['price[gte]']);
        self::assertSame(5000, $with['price[lte]']);

        $without = $query->apiParameters('t_shirts', false);

        self::assertArrayNotHasKey('price[gte]', $without);
        self::assertArrayNotHasKey('price[lte]', $without);
        self::assertArrayNotHasKey('price[gte]', $this->read([])->apiParameters('t_shirts'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function read(array $parameters): ListingQuery
    {
        return (new ListingQueryFactory())->fromRequest(
            $this->request($parameters),
            new Taxon('t_shirts', childCodes: ['mens_t_shirts', 'womens_t_shirts']),
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function request(array $parameters): Request
    {
        return Request::create('https://example.com/k/t-shirts', 'GET', $parameters);
    }
}
