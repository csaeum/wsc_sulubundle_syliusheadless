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
