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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Catalog\Model;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;

/**
 * Die eine Umrechnung von Cent in Einheiten (#26, Grundlage für #68).
 */
#[CoversClass(Price::class)]
final class PriceTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string}>
     */
    public static function amounts(): iterable
    {
        yield 'der Fall aus #68' => [11990, '119.90'];
        yield 'glatte Einheit' => [100, '1.00'];
        yield 'nur Cent' => [5, '0.05'];
        yield 'zehn Cent' => [10, '0.10'];
        yield 'null' => [0, '0.00'];
        yield 'krummer Betrag' => [1999, '19.99'];
        yield 'tausender, ohne Trennzeichen' => [123456789, '1234567.89'];
        yield 'negativ (Rabatt)' => [-250, '-2.50'];
        yield 'negativ unter einer Einheit' => [-5, '-0.05'];
    }

    #[DataProvider('amounts')]
    public function testDecimalStringHasAPointAndTwoDecimals(int $amount, string $expected): void
    {
        self::assertSame($expected, (new Price($amount, 'EUR'))->toDecimalString());
    }

    public function testDecimalStringIsIndependentOfTheLocale(): void
    {
        $previous = \setlocale(\LC_NUMERIC, '0');
        \setlocale(\LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'German');

        try {
            self::assertSame('119.90', (new Price(11990, 'EUR'))->toDecimalString());
        } finally {
            \setlocale(\LC_NUMERIC, $previous ?: 'C');
        }
    }

    public function testToDecimalIsDerivedFromTheSameConversion(): void
    {
        self::assertSame(119.9, (new Price(11990, 'EUR'))->toDecimal());
        self::assertSame(0.05, (new Price(5, 'EUR'))->toDecimal());
    }
}
