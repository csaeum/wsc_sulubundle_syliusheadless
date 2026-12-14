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
use Symfony\Component\HttpFoundation\Request;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQuery;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQueryFactory;

/**
 * Prüft, was aus der Adresse einer Suchseite wird.
 *
 * Ein Suchfeld nimmt entgegen, was jemand eintippt — diese Klasse ist die
 * Stelle, an der daraus etwas wird, mit dem sich arbeiten lässt.
 */
#[CoversClass(SearchQueryFactory::class)]
final class SearchQueryFactoryTest extends TestCase
{
    public function testAnAddressWithoutParametersIsAnEmptySearch(): void
    {
        $query = $this->read('/suche');

        self::assertSame('', $query->term);
        self::assertSame(1, $query->productPage);
        self::assertSame(1, $query->contentPage);
    }

    public function testTheTermIsTrimmedAndCollapsed(): void
    {
        self::assertSame('blaue jeans', $this->read('/suche?q=' . \rawurlencode("  blaue \n\t jeans  "))->term);
    }

    public function testControlCharactersDisappearWithoutSplittingTheWord(): void
    {
        // Ersetzte man sie durch ein Leerzeichen, bliebe „jea ns" übrig — zwei
        // Wörter, die es nicht gibt, und die Abfrage verlangt jedes davon.
        self::assertSame('jeans', $this->read('/suche?q=' . \rawurlencode("jea\x00ns"))->term);
    }

    public function testALineBreakStaysASeparator(): void
    {
        self::assertSame('blaue jeans', $this->read('/suche?q=' . \rawurlencode("blaue\njeans"))->term);
    }

    public function testAVeryLongTermIsCutInsteadOfPassedOn(): void
    {
        $query = $this->read('/suche?q=' . \str_repeat('a', 500));

        self::assertSame(128, \mb_strlen($query->term));
    }

    public function testAnArrayParameterDoesNotBreakThePage(): void
    {
        // InputBag::get() würde hier mit HTTP 400 abbrechen; gelesen wird
        // deshalb über all(). Dieselbe Stolperfalle wie bei der Kategorieseite.
        $query = $this->read('/suche?q[]=jeans&page[]=2');

        self::assertSame('', $query->term);
        self::assertSame(1, $query->productPage);
    }

    public function testPageNumbersAreClampedToOne(): void
    {
        $query = $this->read('/suche?q=jeans&page=0&cpage=abc');

        self::assertSame(1, $query->productPage);
        self::assertSame(1, $query->contentPage);
    }

    public function testBothGroupsKeepTheirOwnPage(): void
    {
        $query = $this->read('/suche?q=jeans&page=3&cpage=2');

        self::assertSame(3, $query->productPage);
        self::assertSame(2, $query->contentPage);
    }

    private function read(string $uri): SearchQuery
    {
        return (new SearchQueryFactory())->fromRequest(Request::create('https://example.com' . $uri));
    }
}
