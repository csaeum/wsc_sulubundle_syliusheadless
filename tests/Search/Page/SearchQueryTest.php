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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search\Page;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQuery;

/**
 * Prüft den Zustand einer Suche — und vor allem, was **nicht** in der Adresse
 * landet.
 */
#[CoversClass(SearchQuery::class)]
final class SearchQueryTest extends TestCase
{
    public function testTheDefaultStateProducesNoParametersAtAll(): void
    {
        // Die nackte Suchseite hat genau eine Adresse.
        self::assertSame([], (new SearchQuery())->toParameters());
    }

    public function testTheTermIsTheFirstParameter(): void
    {
        $parameters = (new SearchQuery('jeans', 2, 3))->toParameters();

        self::assertSame(['q', 'page', 'cpage'], \array_keys($parameters));
        self::assertSame('jeans', $parameters['q']);
    }

    public function testTheFirstPageOfAGroupIsNotWrittenToTheAddress(): void
    {
        $parameters = (new SearchQuery('jeans', 1, 4))->toParameters();

        self::assertSame(['q' => 'jeans', 'cpage' => 4], $parameters);
    }

    public function testEachGroupPagesOnItsOwn(): void
    {
        $query = new SearchQuery('jeans', 2, 5);

        // Weiterblättern in den Produkten darf die Inhalte nicht verschieben —
        // sonst wandert der gelesene Absatz weg, während man Produkte
        // durchsieht.
        self::assertSame(5, $query->withProductPage(3)->contentPage);
        self::assertSame(2, $query->withContentPage(6)->productPage);
    }

    public function testAPageBelowOneIsClampedInsteadOfPassedOn(): void
    {
        self::assertSame(1, (new SearchQuery('jeans'))->withProductPage(0)->productPage);
        self::assertSame(1, (new SearchQuery('jeans'))->withContentPage(-7)->contentPage);
    }

    public function testASingleCharacterIsNotASearch(): void
    {
        $query = new SearchQuery('j');

        self::assertFalse($query->hasTerm());
        self::assertTrue($query->isTooShort());
    }

    public function testAnEmptyFieldIsNotTheSameAsATooShortEntry(): void
    {
        // Zwei Zustände, zwei Auskünfte: „Was suchen Sie?" gegen „Bitte etwas
        // mehr eingeben".
        $empty = new SearchQuery();

        self::assertFalse($empty->hasTerm());
        self::assertFalse($empty->isTooShort());
    }

    public function testTwoCharactersAreEnoughToSearch(): void
    {
        self::assertTrue((new SearchQuery('t5'))->hasTerm());
    }
}
