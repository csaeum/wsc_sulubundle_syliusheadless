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

namespace WSC\SuluSyliusHeadlessBundle\Catalog;

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\OptionValueReference;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductAttribute;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Bildet die Antworten der Shop-API auf die eigenen Datenobjekte ab.
 *
 * Grundsatz: Ein fehlendes Feld darf die Seite nicht zerstören. Alles ausser
 * dem Code bekommt einen sinnvollen Standardwert, denn ein unvollständig
 * gepflegtes Produkt ist im Alltag der Normalfall, kein Ausnahmezustand.
 */
final readonly class ProductMapper
{
    use ApiResponseReader;

    /**
     * Baut ein Produkt aus einer API-Antwort.
     *
     * @param array<string, mixed> $data
     */
    public function mapProduct(array $data, string $currencyCode): Product
    {
        $code = $this->readString($data, 'code');

        if ('' === $code) {
            // Ohne Code lässt sich das Produkt weder nachladen noch in den
            // Warenkorb legen — hier ist ein Standardwert keine Hilfe.
            throw new SyliusApiException('Produktantwort ohne "code" ist nicht verwendbar.');
        }

        return new Product(
            $code,
            $this->readString($data, 'name'),
            $this->readString($data, 'slug'),
            $this->readString($data, 'description'),
            $this->readString($data, 'shortDescription'),
            $this->readOptionalFloat($data, 'averageRating'),
            $this->extractCodeFromIri($data['mainTaxon'] ?? null),
            $this->mapImages($data['images'] ?? null),
            $this->mapDefaultVariant($data, $currencyCode),
            null,
            $this->mapOptionCodes($data['options'] ?? null),
        );
    }

    /**
     * Baut eine Variante aus einer API-Antwort.
     *
     * @param array<string, mixed> $data
     */
    public function mapVariant(array $data, string $currencyCode): ProductVariant
    {
        $code = $this->readString($data, 'code');

        if ('' === $code) {
            throw new SyliusApiException('Variantenantwort ohne "code" ist nicht verwendbar.');
        }

        return new ProductVariant(
            $code,
            $this->readString($data, 'name'),
            true === ($data['inStock'] ?? null),
            $this->mapPrice($data['price'] ?? null, $currencyCode),
            $this->mapPrice($data['originalPrice'] ?? null, $currencyCode),
            $this->mapOptionValues($data['optionValues'] ?? null),
        );
    }

    /**
     * Bildet eine Liste von Varianten ab.
     *
     * Die Einträge stammen aus einer fremden Antwort, deshalb ist der Typ
     * bewusst offen: Was kein Array ist, wird übergangen statt zu scheitern.
     *
     * @param array<int, mixed> $entries
     *
     * @return list<ProductVariant>
     */
    public function mapVariants(array $entries, string $currencyCode): array
    {
        $variants = [];

        foreach ($entries as $entry) {
            if (\is_array($entry)) {
                $variants[] = $this->mapVariant($entry, $currencyCode);
            }
        }

        return $variants;
    }

    /**
     * Bildet die Produktangaben ab.
     *
     * Der Wert kommt je nach Typ als Zeichenkette, Zahl oder Liste; hier wird
     * daraus eine Zeichenkette, denn angezeigt wird er ohnehin als Text. Die
     * Umrechnung eines Prozentwerts übernimmt das Modell.
     *
     * @param array<int, mixed> $entries
     *
     * @return list<ProductAttribute>
     */
    public function mapAttributes(array $entries): array
    {
        $attributes = [];

        foreach ($entries as $entry) {
            if (!\is_array($entry)) {
                continue;
            }

            $code = $this->readString($entry, 'code');

            if ('' === $code) {
                continue;
            }

            $attributes[] = new ProductAttribute(
                $code,
                $this->readString($entry, 'name'),
                $this->readAttributeValue($entry['value'] ?? null),
                $this->readString($entry, 'type'),
            );
        }

        return $attributes;
    }

    private function readAttributeValue(mixed $value): string
    {
        if (\is_array($value)) {
            // Auswahl-Attribute liefern mehrere Werte.
            return \implode(', ', \array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $value));
        }

        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * Die Standardvariante kommt als `defaultVariantData` eingebettet mit —
     * damit stehen Preis und Verfügbarkeit ohne zweiten Aufruf bereit.
     *
     * @param array<string, mixed> $data
     */
    private function mapDefaultVariant(array $data, string $currencyCode): ?ProductVariant
    {
        $variantData = $data['defaultVariantData'] ?? null;

        if (!\is_array($variantData)) {
            return null;
        }

        // Das eingebettete Objekt trägt keinen eigenen `code`; er steckt in der
        // Adresse unter `@id`.
        $code = $this->extractCodeFromIri($variantData['@id'] ?? null)
            ?? $this->extractCodeFromIri($data['defaultVariant'] ?? null);

        if (null === $code) {
            return null;
        }

        $variantData['code'] = $code;

        return $this->mapVariant($variantData, $currencyCode);
    }

    /**
     * Die Auswahlgruppen des Produkts, als Codes und in der Reihenfolge des
     * Shops. Aus den Varianten liesse sich diese Reihenfolge nicht ableiten.
     *
     * @return list<string>
     */
    private function mapOptionCodes(mixed $options): array
    {
        if (!\is_array($options)) {
            return [];
        }

        $codes = [];

        foreach ($options as $iri) {
            $code = $this->extractCodeFromIri($iri);

            if (null !== $code) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return list<OptionValueReference>
     */
    private function mapOptionValues(mixed $optionValues): array
    {
        if (!\is_array($optionValues)) {
            return [];
        }

        $mapped = [];

        foreach ($optionValues as $iri) {
            if (!\is_string($iri)) {
                continue;
            }

            // Form: /api/v2/shop/product-options/{optionCode}/values/{valueCode}
            if (1 === \preg_match('#/product-options/([^/]+)/values/([^/?]+)#', $iri, $matches)) {
                $mapped[] = new OptionValueReference($matches[1], $matches[2]);
            }
        }

        return $mapped;
    }

    private function mapPrice(mixed $amount, string $currencyCode): ?Price
    {
        return \is_int($amount) ? new Price($amount, $currencyCode) : null;
    }
}
