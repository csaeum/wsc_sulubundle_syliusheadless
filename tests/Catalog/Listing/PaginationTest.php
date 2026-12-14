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
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\Pagination;

/**
 * Prüft die Rechnung hinter dem Pager.
 */
#[CoversClass(Pagination::class)]
final class PaginationTest extends TestCase
{
    public function testAnUnevenRestStillGetsItsOwnPage(): void
    {
        // 30 Jeans zu 24 je Seite: die übrigen 6 dürfen nicht verschwinden.
        self::assertSame(2, (new Pagination(1, 24, 30))->lastPage());
    }

    public function testAFullLastPageIsNotFollowedByAnEmptyOne(): void
    {
        self::assertSame(2, (new Pagination(1, 24, 48))->lastPage());
    }

    public function testAnEmptyCategoryStillHasOnePage(): void
    {
        $pagination = new Pagination(1, 24, 0);

        self::assertSame(1, $pagination->lastPage());
        self::assertFalse($pagination->hasPages());
        self::assertFalse($pagination->isBeyondEnd());
    }

    public function testASinglePageNeedsNoPager(): void
    {
        $pagination = new Pagination(1, 24, 17);

        self::assertFalse($pagination->hasPages());
        self::assertFalse($pagination->hasPrevious());
        self::assertFalse($pagination->hasNext());
        self::assertNull($pagination->previousPage());
        self::assertNull($pagination->nextPage());
    }

    public function testTheNeighboursOfTheCurrentPage(): void
    {
        $pagination = new Pagination(3, 10, 100);

        self::assertTrue($pagination->hasPrevious());
        self::assertTrue($pagination->hasNext());
        self::assertSame(2, $pagination->previousPage());
        self::assertSame(4, $pagination->nextPage());
    }

    public function testAPageBehindTheLastIsRecognised(): void
    {
        self::assertTrue((new Pagination(99, 24, 30))->isBeyondEnd());
        self::assertFalse((new Pagination(2, 24, 30))->isBeyondEnd());
    }

    public function testAShortPagerShowsEveryPage(): void
    {
        self::assertSame([1, 2, 3], (new Pagination(1, 10, 30))->pageNumbers());
    }

    public function testALongPagerLeavesGaps(): void
    {
        self::assertSame(
            [1, null, 4, 5, 6, 7, 8, null, 18],
            (new Pagination(6, 10, 180))->pageNumbers(),
        );
    }

    public function testAtTheBeginningOnlyTheEndIsAbbreviated(): void
    {
        self::assertSame(
            [1, 2, 3, null, 18],
            (new Pagination(1, 10, 180))->pageNumbers(),
        );
    }

    public function testAtTheEndOnlyTheBeginningIsAbbreviated(): void
    {
        self::assertSame(
            [1, null, 16, 17, 18],
            (new Pagination(18, 10, 180))->pageNumbers(),
        );
    }

    public function testASenselessPageSizeDoesNotDivideByZero(): void
    {
        self::assertSame(1, (new Pagination(1, 0, 30))->lastPage());
    }
}
