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

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;

/**
 * Bestimmt, welche Ausführung eines Produkts gezeigt wird.
 *
 * Getrennt vom Controller, weil hier die eigentliche Entscheidung fällt und
 * sie ohne HTTP prüfbar sein soll.
 *
 * Grundsatz: **Es gibt immer eine Antwort.** Eine unvollständige Auswahl
 * („Grösse S", Länge noch offen) trifft die erste dazu passende Variante, eine
 * unbekannte wird übergangen. Eine Produktseite, die wegen eines fremden
 * Adresszusatzes mit einem Fehler abbricht, wäre das schlechtere Verhalten —
 * solche Adressen entstehen im Alltag durch Verweise und Werbeanhängsel.
 */
final readonly class VariantSelector
{
    /**
     * @param array<string, string> $chosenValues Optionscode zu gewähltem Wertecode
     */
    public function select(Product $product, array $chosenValues = []): ?ProductVariant
    {
        $variants = $product->variants();

        if ([] === $variants) {
            return $product->defaultVariant;
        }

        if ([] === $chosenValues) {
            return $this->fallback($product);
        }

        $best = null;
        $bestMatches = 0;

        foreach ($variants as $variant) {
            $matches = $this->countMatches($variant, $chosenValues);

            // Eine vollständige Übereinstimmung beendet die Suche sofort.
            if ($matches === \count($chosenValues)) {
                return $variant;
            }

            if ($matches > $bestMatches) {
                $best = $variant;
                $bestMatches = $matches;
            }
        }

        return $best ?? $this->fallback($product);
    }

    /**
     * Die Auswahl, die zu einer Variante gehört — damit das Formular nach dem
     * Aufbau die richtigen Felder angehakt zeigt.
     *
     * @return array<string, string>
     */
    public function valuesOf(?ProductVariant $variant): array
    {
        if (null === $variant) {
            return [];
        }

        $values = [];

        foreach ($variant->optionValues as $optionValue) {
            $values[$optionValue->optionCode] = $optionValue->valueCode;
        }

        return $values;
    }

    /**
     * @param array<string, string> $chosenValues
     */
    private function countMatches(ProductVariant $variant, array $chosenValues): int
    {
        $matches = 0;

        foreach ($chosenValues as $optionCode => $valueCode) {
            if ($variant->valueCodeFor($optionCode) === $valueCode) {
                ++$matches;
            }
        }

        return $matches;
    }

    /**
     * Ohne Auswahl gilt die Standardvariante des Shops; kennt die Seite sie
     * nicht, die erste angebotene.
     */
    private function fallback(Product $product): ?ProductVariant
    {
        $default = $product->defaultVariant;

        if (null !== $default) {
            foreach ($product->variants() as $variant) {
                if ($variant->code === $default->code) {
                    return $variant;
                }
            }
        }

        return $product->variants()[0] ?? $default;
    }
}
