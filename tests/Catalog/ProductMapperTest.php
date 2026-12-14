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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductAttribute;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductImage;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Prüft die Abbildung der API-Antworten auf die eigenen Objekte.
 *
 * Arbeitet mit **echten, gespeicherten Antworten** aus dem Testshop
 * (tests/Fixtures), damit die Tests nicht gegen eine ausgedachte Struktur
 * laufen.
 */
#[CoversClass(ProductMapper::class)]
#[CoversClass(Product::class)]
#[CoversClass(ProductVariant::class)]
#[CoversClass(Price::class)]
#[CoversClass(ProductImage::class)]
#[CoversClass(OptionValueReference::class)]
#[CoversClass(ProductAttribute::class)]
final class ProductMapperTest extends TestCase
{
    private ProductMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new ProductMapper();
    }

    public function testProductWithManyVariantsIsMappedCompletely(): void
    {
        $product = $this->mapper->mapProduct($this->fixture('product-with-variants'), 'USD');

        self::assertSame('Beach_Bonfire_Beauty', $product->code);
        self::assertNotSame('', $product->name);
        self::assertNotSame('', $product->slug);
        self::assertNotSame('', $product->description);
        self::assertNotNull($product->mainTaxonCode);

        // Bild: die API liefert eine vollständige URL, sie wird nicht gebaut.
        $image = $product->mainImage();
        self::assertInstanceOf(ProductImage::class, $image);
        self::assertStringStartsWith('http', $image->url);

        // Standardvariante liefert Preis und Verfügbarkeit ohne Zusatzaufruf.
        self::assertInstanceOf(ProductVariant::class, $product->defaultVariant);
        self::assertInstanceOf(Price::class, $product->displayPrice());
        self::assertSame('USD', $product->displayPrice()->currencyCode);

        // Varianten sind noch nicht geladen — das muss unterscheidbar bleiben.
        self::assertFalse($product->hasLoadedVariants());
        self::assertSame([], $product->variants());
    }

    public function testVariantsFromTheCollectionAreMappedWithOptions(): void
    {
        $collection = $this->fixture('variants-collection');
        $variants = $this->mapper->mapVariants($collection['hydra:member'], 'USD');

        self::assertCount(15, $variants, 'Das Beispielprodukt hat 15 Varianten.');

        $first = $variants[0];
        self::assertSame('S Petite', $first->name);
        self::assertTrue($first->inStock);
        self::assertInstanceOf(Price::class, $first->price);
        self::assertSame('USD', $first->price->currencyCode);

        // Zwei Optionsgruppen, aus den Adressen geparst.
        self::assertCount(2, $first->optionValues);
        self::assertSame('dress_size', $first->optionValues[0]->optionCode);
        self::assertSame('dress_s', $first->optionValues[0]->valueCode);
        self::assertSame('dress_s', $first->valueCodeFor('dress_size'));
        self::assertNull($first->valueCodeFor('gibt_es_nicht'));
    }

    public function testProductWithVariantsKnowsItsStock(): void
    {
        $product = $this->mapper->mapProduct($this->fixture('product-with-variants'), 'USD');
        $variants = $this->mapper->mapVariants($this->fixture('variants-collection')['hydra:member'], 'USD');

        $withVariants = $product->withVariants($variants);

        self::assertTrue($withVariants->hasLoadedVariants());
        self::assertCount(15, $withVariants->variants());
        self::assertTrue($withVariants->isInStock());
    }

    public function testSimpleProductWithoutOptionsIsMapped(): void
    {
        $product = $this->mapper->mapProduct($this->fixture('product-simple'), 'EUR');

        self::assertSame('Adventurous_Aurora_Cap', $product->code);
        self::assertInstanceOf(Price::class, $product->displayPrice());
        self::assertSame('EUR', $product->displayPrice()->currencyCode);
        self::assertTrue($product->isInStock());
    }

    public function testMissingFieldsDoNotBreakTheMapping(): void
    {
        // Ein im Shop unvollständig gepflegtes Produkt ist der Normalfall.
        $product = $this->mapper->mapProduct(['code' => 'nur-der-code'], 'EUR');

        self::assertSame('nur-der-code', $product->code);
        self::assertSame('', $product->name);
        self::assertSame('', $product->slug);
        self::assertSame('', $product->description);
        self::assertNull($product->averageRating);
        self::assertNull($product->mainTaxonCode);
        self::assertSame([], $product->images);
        self::assertNull($product->mainImage());
        self::assertNull($product->defaultVariant);
        self::assertNull($product->displayPrice());
        self::assertFalse($product->isInStock());
    }

    public function testImagePathsWithAScriptingSchemeAreDropped(): void
    {
        $product = $this->mapper->mapProduct([
            'code' => 'bilder',
            'images' => [
                ['path' => 'javascript:alert(1)', 'type' => 'main'],
                ['path' => '  DATA:text/html;base64,AAAA', 'type' => 'main'],
                ['path' => 'ab/cd/bild.jpg', 'type' => 'main'],
            ],
        ], 'EUR');

        self::assertCount(1, $product->images);
        self::assertSame('ab/cd/bild.jpg', $product->images[0]->url);
    }

    public function testUnexpectedTypesAreIgnoredInsteadOfFailing(): void
    {
        $product = $this->mapper->mapProduct([
            'code' => 'seltsam',
            'name' => ['unerwartet' => 'ein Array'],
            'images' => 'kein Array',
            'averageRating' => 'keine Zahl',
            'defaultVariantData' => 'auch kein Array',
        ], 'EUR');

        self::assertSame('', $product->name);
        self::assertSame([], $product->images);
        self::assertNull($product->averageRating);
        self::assertNull($product->defaultVariant);
    }

    public function testProductWithoutCodeIsRejected(): void
    {
        $this->expectException(SyliusApiException::class);
        $this->expectExceptionMessageMatches('/ohne "code"/');

        $this->mapper->mapProduct(['name' => 'Hat keinen Code'], 'EUR');
    }

    public function testTheOptionsOfAProductAreKeptInTheShopsOrder(): void
    {
        $product = $this->mapper->mapProduct($this->fixture('product-with-variants'), 'USD');

        // Die Reihenfolge entscheidet, wonach zuerst gefragt wird — aus den
        // Varianten liesse sie sich nicht ableiten.
        self::assertSame(['dress_size', 'dress_height'], $product->optionCodes);
        self::assertTrue($product->hasOptions());
    }

    public function testAProductWithoutOptionsSaysSo(): void
    {
        $product = $this->mapper->mapProduct(['code' => 'CAP_1'], 'EUR');

        self::assertSame([], $product->optionCodes);
        self::assertFalse($product->hasOptions());
    }

    public function testAttributesAreMappedWithNameAndValue(): void
    {
        $attributes = $this->mapper->mapAttributes([
            ['code' => 'material', 'name' => 'Material', 'value' => '100% Baumwolle', 'type' => 'text'],
            ['code' => 'reduction', 'name' => 'Rabatt', 'value' => 0.1, 'type' => 'percent'],
            ['code' => 'colors', 'name' => 'Farben', 'value' => ['rot', 'blau'], 'type' => 'select'],
            ['name' => 'Ohne Code'],
            'keine Angabe',
        ]);

        self::assertCount(3, $attributes);
        self::assertSame('Material', $attributes[0]->label());
        self::assertSame('100% Baumwolle', $attributes[0]->displayValue());

        // Der Shop liefert den Anteil, nicht die Prozentzahl.
        self::assertSame('10 %', $attributes[1]->displayValue());

        self::assertSame('rot, blau', $attributes[2]->displayValue());
    }

    public function testAnAttributeWithoutNameFallsBackToItsCode(): void
    {
        $attributes = $this->mapper->mapAttributes([['code' => 'material', 'value' => 'Wolle']]);

        self::assertSame('material', $attributes[0]->label());
    }

    public function testReducedPriceIsRecognised(): void
    {
        $variant = $this->mapper->mapVariant([
            'code' => 'v1',
            'price' => 800,
            'originalPrice' => 1000,
        ], 'EUR');

        self::assertTrue($variant->isReduced());
        self::assertSame(8.0, $variant->price?->toDecimal());
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        $content = \file_get_contents(__DIR__ . '/../Fixtures/' . $name . '.json');
        self::assertIsString($content);

        /** @var array<string, mixed> $decoded */
        $decoded = \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
