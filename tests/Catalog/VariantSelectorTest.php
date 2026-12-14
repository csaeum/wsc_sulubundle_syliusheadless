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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSelector;

/**
 * Prüft, welche Ausführung eine Produktseite zeigt.
 *
 * Der Grundsatz dieser Klasse ist, dass es **immer** eine Antwort gibt: Eine
 * halbe oder erfundene Auswahl darf eine Seite nicht zerstören — solche
 * Adressen entstehen im Alltag durch Verweise und Werbeanhängsel.
 */
#[CoversClass(VariantSelector::class)]
final class VariantSelectorTest extends TestCase
{
    private VariantSelector $selector;

    protected function setUp(): void
    {
        $this->selector = new VariantSelector();
    }

    public function testAFullChoiceHitsItsVariant(): void
    {
        $variant = $this->selector->select($this->dress(), [
            'dress_size' => 'dress_m',
            'dress_height' => 'dress_height_tall',
        ]);

        self::assertNotNull($variant);
        self::assertSame('M-tall', $variant->code);
    }

    public function testAHalfChoiceTakesTheFirstMatchingVariant(): void
    {
        // „Grösse M", Länge noch offen: Die Seite zeigt eine Ausführung, statt
        // die Auswahl zu verweigern.
        $variant = $this->selector->select($this->dress(), ['dress_size' => 'dress_m']);

        self::assertNotNull($variant);
        self::assertSame('M-petite', $variant->code);
    }

    public function testAnUnknownValueFallsBackToTheDefault(): void
    {
        $variant = $this->selector->select($this->dress(), ['dress_size' => 'gibt-es-nicht']);

        self::assertNotNull($variant);
        self::assertSame('S-petite', $variant->code);
    }

    public function testWithoutAChoiceTheShopsDefaultWins(): void
    {
        $variant = $this->selector->select($this->dress());

        self::assertNotNull($variant);
        self::assertSame('S-petite', $variant->code);

        // Zurückgegeben wird die vollständige Variante aus der Liste, nicht
        // die knappe Fassung aus `defaultVariantData` — nur sie kennt ihre
        // Optionswerte, und die braucht das Formular.
        self::assertNotSame([], $variant->optionValues);
    }

    public function testAProductWithoutLoadedVariantsStillHasAPrice(): void
    {
        $product = new Product('CAP_1', 'Wintermütze', 'winter-cap', defaultVariant: new ProductVariant(
            'CAP_1-one',
            'Einheitsgrösse',
            true,
            new Price(1000, 'EUR'),
        ));

        $variant = $this->selector->select($product);

        self::assertNotNull($variant);
        self::assertSame('CAP_1-one', $variant->code);
    }

    public function testTheChoiceOfAVariantIsReadableAgain(): void
    {
        $variant = $this->selector->select($this->dress(), [
            'dress_size' => 'dress_m',
            'dress_height' => 'dress_height_tall',
        ]);

        self::assertSame(
            ['dress_size' => 'dress_m', 'dress_height' => 'dress_height_tall'],
            $this->selector->valuesOf($variant),
        );

        self::assertSame([], $this->selector->valuesOf(null));
    }

    /**
     * Ein Kleid mit zwei Auswahlgruppen — der Fall, der im Testshop real
     * vorkommt (`Beach_Bonfire_Beauty`).
     */
    private function dress(): Product
    {
        $variants = [];

        foreach (['S' => 'dress_s', 'M' => 'dress_m'] as $size => $sizeCode) {
            foreach (['petite', 'tall'] as $height) {
                $variants[] = new ProductVariant(
                    $size . '-' . $height,
                    $size . ' ' . $height,
                    true,
                    new Price(9900, 'EUR'),
                    null,
                    [
                        new OptionValueReference('dress_size', $sizeCode),
                        new OptionValueReference('dress_height', 'dress_height_' . $height),
                    ],
                );
            }
        }

        $product = new Product(
            'DRESS_1',
            'Sommerkleid',
            'sommerkleid',
            defaultVariant: new ProductVariant('S-petite', 'S petite', true, new Price(9900, 'EUR')),
            optionCodes: ['dress_size', 'dress_height'],
        );

        return $product->withVariants($variants);
    }
}
