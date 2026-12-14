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

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductImage;

/**
 * Gemeinsame Lesehilfen für Antworten der Shop-API.
 *
 * Produkte und Taxons teilen sich dieselben Bausteine: Zeichenketten, die
 * fehlen dürfen, Adressen, aus denen ein Code zu gewinnen ist, und Bildlisten
 * in identischer Form. Diese Stellen liegen deshalb hier und nicht doppelt in
 * beiden Mappern.
 */
trait ApiResponseReader
{
    /**
     * Liest ein Feld als Zeichenkette; alles andere gilt als nicht gesetzt.
     *
     * @param array<string, mixed> $data
     */
    private function readString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return \is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function readOptionalFloat(array $data, string $key): ?float
    {
        $value = $data[$key] ?? null;

        return \is_int($value) || \is_float($value) ? (float) $value : null;
    }

    /**
     * Liest den letzten Abschnitt einer Adresse, etwa den Code aus
     * `/api/v2/shop/taxons/caps_with_pompons`.
     */
    private function extractCodeFromIri(mixed $iri): ?string
    {
        if (!\is_string($iri) || '' === $iri) {
            return null;
        }

        $segments = \explode('/', \trim($iri, '/'));
        $last = \end($segments);

        return '' !== $last ? $last : null;
    }

    /**
     * Bildet eine Bildliste ab. Produkte und Taxons liefern dieselbe Form:
     * `path` trägt die fertige URL, `type` die Rolle des Bildes.
     *
     * @return list<ProductImage>
     */
    private function mapImages(mixed $images): array
    {
        if (!\is_array($images)) {
            return [];
        }

        $mapped = [];

        foreach ($images as $image) {
            if (!\is_array($image)) {
                continue;
            }

            $url = $this->readString($image, 'path');

            // Ein Bildpfad wird als Verweis ausgegeben; Schemata, die Skript ausführen
            // oder Daten einbetten, haben dort nichts zu suchen.
            if ('' !== $url && 1 !== \preg_match('/^\s*(?:javascript|data|vbscript):/i', $url)) {
                $mapped[] = new ProductImage($url, $this->readString($image, 'type'));
            }
        }

        return $mapped;
    }
}
