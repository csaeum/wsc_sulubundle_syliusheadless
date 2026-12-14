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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\OptionValueReference;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOption;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOptionValue;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSlugGenerator;

/**
 * Prüft das Adress-Anhängsel einer Ausführung.
 *
 * Der wichtigste Fall ist der reale: "BMW Leder | Oregon" hat drei
 * Farbvarianten, und Sylius nennt sie hier "BMW Leder | Oregon blau" — der
 * volle Produktname steckt im Variantennamen. Eine Adresse aus diesem Namen
 * verdoppelte den Produkt-Slug (`bmw-leder-oregon-bmw-leder-oregon-blau`).
 * Der Generator arbeitet deshalb mit den Optionswerten, nicht mit dem Namen.
 */
#[CoversClass(VariantSlugGenerator::class)]
final class VariantSlugGeneratorTest extends TestCase
{
    public function testTheProductNameInTheVariantNameDoesNotDoubleUp(): void
    {
        $variant = new ProductVariant(
            'BMW_Oregon-blau',
            'BMW Leder | Oregon blau',
            optionValues: [new OptionValueReference('Farben_BMW_Oregon', 'blau')],
        );

        $options = [
            new ProductOption('Farben_BMW_Oregon', 'Farben BMW Leder | Oregon', [
                new ProductOptionValue('blau', 'blau'),
                new ProductOptionValue('beige', 'beige'),
                new ProductOptionValue('schwarz', 'schwarz'),
            ]),
        ];

        self::assertSame('blau', new VariantSlugGenerator()->generate($variant, $options));
    }

    public function testTwoOptionsJoinInTheirOrder(): void
    {
        $variant = new ProductVariant('Beach_Bonfire_Beauty-variant-0', 'S Petite', optionValues: [
            new OptionValueReference('dress_size', 'dress_s'),
            new OptionValueReference('dress_height', 'dress_height_petite'),
        ]);

        $options = [
            new ProductOption('dress_size', 'Size', [new ProductOptionValue('dress_s', 'S')]),
            new ProductOption('dress_height', 'Height', [new ProductOptionValue('dress_height_petite', 'Petite')]),
        ];

        self::assertSame('s-petite', new VariantSlugGenerator()->generate($variant, $options));
    }

    public function testAMissingLabelGivesUpRatherThanBuildAHalfAddress(): void
    {
        // Die Auswahlgruppe gibt es im Shop nicht mehr — derselbe Fall, in dem
        // ProductOptionRepository die Gruppe wegliess (#17).
        $variant = new ProductVariant('CAP_1-variant-0', optionValues: [
            new OptionValueReference('color', 'red'),
        ]);

        self::assertNull(new VariantSlugGenerator()->generate($variant, []));
    }

    public function testAVariantWithoutOptionsNeedsNoAddress(): void
    {
        // Ein Produkt ohne Auswahl hat nur eine Ausführung — die eine
        // Produktadresse reicht dafür bereits.
        $variant = new ProductVariant('CAP_1');

        self::assertNull(new VariantSlugGenerator()->generate($variant, []));
    }
}
