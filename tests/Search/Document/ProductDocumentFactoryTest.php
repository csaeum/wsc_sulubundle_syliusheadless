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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductImage;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ProductDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;

/**
 * Prüft, was von einem Produkt im Index landet — und was nicht.
 */
#[CoversClass(ProductDocumentFactory::class)]
final class ProductDocumentFactoryTest extends TestCase
{
    private const string INDEXED_AT = '2026-09-17 12:04:05';

    public function testDocumentCarriesTextsSlugAndCategories(): void
    {
        $document = $this->create($this->product(), ['Herren', 'Hosen']);

        self::assertSame('product', $document['type']);
        self::assertSame('blaue-jeans-code', $document['reference']);
        self::assertSame('blaue-jeans-code', $document['code']);
        self::assertSame('blaue-jeans', $document['slug']);
        self::assertSame('Blaue Jeans für Herren', $document['title']);
        self::assertSame('Bequeme Hose', $document['teaser']);
        self::assertSame('Herren Hosen', $document['categories']);
        self::assertSame('https://shop.example.com/media/jeans.jpg', $document['imageUrl']);
        self::assertSame('2026-09-17T12:04:05+00:00', $document['indexedAt']);
    }

    public function testPriceAndStockNeverReachTheIndex(): void
    {
        // Beides ändert sich häufiger, als der Index gebaut wird. Ein Preis im
        // Index wäre früher oder später einer, den der Shop nicht bestätigt.
        $document = $this->create($this->product(), []);

        self::assertArrayNotHasKey('price', $document);
        self::assertArrayNotHasKey('inStock', $document);

        // Und kein Feld darf am Mapping vorbeigehen: `dynamic: strict` liesse
        // den ganzen Block scheitern, nicht nur dieses eine Feld.
        $mapped = \array_keys((new IndexSchema())->definitionFor('de')['mappings']['properties']);

        foreach (\array_keys($document) as $field) {
            self::assertContains($field, $mapped, $field);
        }
    }

    public function testMarkupIsStrippedFromTheDescription(): void
    {
        // Ungefiltert landeten "<p>" und "&amp;" als Wörter im Index.
        $product = new Product(
            code: 'x',
            description: "<p>Fester <strong>Denim</strong></p>\n<p>Hemd &amp; Hose</p>",
        );

        self::assertSame('Fester Denim Hemd & Hose', $this->create($product, [])['body']);
    }

    public function testWithoutAnImageTheFieldIsMissingInsteadOfEmpty(): void
    {
        // Eine leere Adresse wäre im Template nicht von einer zu unterscheiden,
        // die ins Leere zeigt.
        self::assertArrayNotHasKey('imageUrl', $this->create(new Product(code: 'x'), []));
    }

    public function testDocumentIdCarriesTheType(): void
    {
        self::assertSame(
            'product:blaue-jeans-code',
            (new ProductDocumentFactory())->documentId($this->product()),
        );
    }

    /**
     * @param list<string> $categoryNames
     *
     * @return array<string, mixed>
     */
    private function create(Product $product, array $categoryNames): array
    {
        return (new ProductDocumentFactory())->create(
            $product,
            $categoryNames,
            new \DateTimeImmutable(self::INDEXED_AT, new \DateTimeZone('UTC')),
        );
    }

    private function product(): Product
    {
        return new Product(
            code: 'blaue-jeans-code',
            name: 'Blaue Jeans für Herren',
            slug: 'blaue-jeans',
            description: 'Gerader Schnitt.',
            shortDescription: 'Bequeme Hose',
            images: [new ProductImage('https://shop.example.com/media/jeans.jpg', 'main')],
            defaultVariant: new ProductVariant('v1', inStock: true, price: new Price(4999, 'EUR')),
        );
    }
}
