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

namespace WSC\SuluSyliusHeadlessBundle\Search\Document;

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;

/**
 * Macht aus einem Produkt ein Dokument für den Suchindex.
 *
 * **Ohne Preise und ohne Verfügbarkeit.** Beides ändert sich häufiger als der
 * Index neu gebaut wird; im Index stünde deshalb früher oder später ein Preis,
 * den der Shop nicht mehr bestätigt. Zur Anzeige kommen sie live aus der API.
 *
 * Ebenfalls nicht im Dokument: die fertige Adresse. Gespeichert wird der Slug,
 * die Adresse entsteht zur Anzeige mit dem `ShopUrlGenerator` — dort liegt eine
 * Anfrage vor, und damit stimmen Sprach- und Portalpräfix.
 */
final readonly class ProductDocumentFactory
{
    public function documentId(Product $product): string
    {
        return DocumentType::Product->documentId($product->code);
    }

    /**
     * @param list<string> $categoryNames Namen der Kategorien, in denen das Produkt geführt wird
     *
     * @return array<string, mixed>
     */
    public function create(Product $product, array $categoryNames, \DateTimeImmutable $indexedAt): array
    {
        $document = [
            'type' => DocumentType::Product->value,
            'reference' => $product->code,
            'code' => $product->code,
            'slug' => $product->slug,
            'title' => $product->name,
            'teaser' => $this->plainText($product->shortDescription),
            'body' => $this->plainText($product->description),
            'categories' => \implode(' ', $categoryNames),
            'indexedAt' => $indexedAt->format(\DATE_ATOM),
        ];

        $image = $product->mainImage();

        // Fehlt das Bild, fehlt das Feld. Ein leerer Wert wäre im Template nicht
        // von einer Adresse zu unterscheiden, die ins Leere zeigt.
        if (null !== $image && '' !== $image->url) {
            $document['imageUrl'] = $image->url;
        }

        return $document;
    }

    /**
     * Beschreibungen dürfen in Sylius Auszeichnung enthalten.
     *
     * Ungefiltert landeten `<p>` und `&amp;` als Wörter im Index und tauchten
     * später in der Trefferliste auf.
     */
    private function plainText(string $value): string
    {
        $value = \strip_tags($value);
        $value = \html_entity_decode($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return \trim((string) \preg_replace('/\s+/u', ' ', $value));
    }
}
