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

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Bildet Taxon-Antworten der Shop-API auf {@see Taxon} ab.
 *
 * Gleicher Grundsatz wie beim {@see ProductMapper}: Ausser dem Code bekommt
 * jedes Feld einen sinnvollen Standardwert. Die Unterkategorien werden hier nur
 * als Codes gelesen — sie aufzulösen ist Sache des {@see TaxonRepository},
 * denn dafür braucht es weitere Aufrufe.
 */
final readonly class TaxonMapper
{
    use ApiResponseReader;

    /**
     * @param array<string, mixed> $data
     */
    public function mapTaxon(array $data): Taxon
    {
        $code = $this->readString($data, 'code');

        if ('' === $code) {
            // Ohne Code lässt sich die Kategorie weder nachladen noch als
            // Filter auf Produkte anwenden.
            throw new SyliusApiException('Taxon-Antwort ohne "code" ist nicht verwendbar.');
        }

        return new Taxon(
            $code,
            $this->readString($data, 'name'),
            $this->readString($data, 'slug'),
            $this->readString($data, 'description'),
            $this->mapImages($data['images'] ?? null),
            $this->mapChildCodes($data['children'] ?? null),
            null,
            true === ($data['variantListing'] ?? null),
        );
    }

    /**
     * Bildet eine Liste von Taxons ab, etwa die Einträge einer Sammelantwort.
     *
     * Die Einträge stammen aus einer fremden Antwort, deshalb ist der Typ
     * bewusst offen: Was kein Array ist, wird übergangen statt zu scheitern.
     *
     * @param array<int, mixed> $entries
     *
     * @return list<Taxon>
     */
    public function mapTaxons(array $entries): array
    {
        $taxons = [];

        foreach ($entries as $entry) {
            if (\is_array($entry)) {
                $taxons[] = $this->mapTaxon($entry);
            }
        }

        return $taxons;
    }

    /**
     * Liest die Codes der Unterkategorien aus deren Adressen.
     *
     * Die Reihenfolge der API bleibt erhalten; sie entspricht der Pflege im
     * Shop und wird bewusst nicht nachsortiert.
     *
     * @return list<string>
     */
    private function mapChildCodes(mixed $children): array
    {
        if (!\is_array($children)) {
            return [];
        }

        $codes = [];

        foreach ($children as $child) {
            // Die Sammelantwort liefert Adressen; sollte eine spätere
            // API-Fassung die Kinder einbetten, steht der Code im Objekt.
            $code = \is_array($child)
                ? $this->readString($child, 'code')
                : $this->extractCodeFromIri($child);

            if (null !== $code && '' !== $code) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
