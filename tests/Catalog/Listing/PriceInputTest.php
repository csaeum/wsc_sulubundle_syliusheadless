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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\PriceInput;

/**
 * Die Preisangabe aus der Adresse: Sie kommt von Hand und ist deshalb erst einmal fremd (#3).
 */
#[CoversClass(PriceInput::class)]
final class PriceInputTest extends TestCase
{
    #[DataProvider('validInputs')]
    public function testAValidInputBecomesCents(string $input, int $cents): void
    {
        self::assertSame($cents, PriceInput::parse($input));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function validInputs(): iterable
    {
        yield 'ganze Einheiten' => ['20', 2000];
        yield 'null' => ['0', 0];
        yield 'mit Punkt' => ['19.99', 1999];
        yield 'mit Komma' => ['19,99', 1999];
        yield 'eine Nachkommastelle' => ['19.5', 1950];
        yield 'mit Leerzeichen' => [' 20 ', 2000];
        yield 'führende Nullen' => ['007', 700];
        yield 'neun Stellen' => ['999999999', 99999999900];
    }

    #[DataProvider('invalidInputs')]
    public function testAnythingElseIsNotAPrice(mixed $input): void
    {
        self::assertNull(PriceInput::parse($input));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidInputs(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Leerzeichen' => ['  '];
        yield 'negativ' => ['-5'];
        yield 'Text' => ['abc'];
        yield 'drei Nachkommastellen' => ['1.999'];
        yield 'Tausenderpunkt' => ['1.000,50'];
        yield 'wissenschaftlich' => ['1e3'];
        yield 'zu lang' => ['1234567890'];
        yield 'Liste' => [['5']];
        yield 'Zahl statt Text' => [5];
        yield 'nichts' => [null];
    }

    public function testFormattingIsTheShortestSpelling(): void
    {
        self::assertSame('20', PriceInput::format(2000));
        self::assertSame('0', PriceInput::format(0));
        self::assertSame('19.99', PriceInput::format(1999));
        self::assertSame('19.90', PriceInput::format(1990));
        self::assertSame('0.05', PriceInput::format(5));
    }

    public function testParsingTheFormattedValueGivesTheSameCents(): void
    {
        foreach ([0, 5, 99, 100, 1990, 1999, 250000] as $cents) {
            self::assertSame($cents, PriceInput::parse(PriceInput::format($cents)));
        }
    }
}
