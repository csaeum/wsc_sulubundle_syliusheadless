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

namespace WSC\SuluSyliusHeadlessBundle\Catalog\Listing;

use Symfony\Component\HttpFoundation\Request;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;

/**
 * Liest den Listenzustand aus einer Anfrage.
 *
 * Die eine Stelle, an der Adresszusätze zu Daten werden — und damit die eine
 * Stelle, an der geprüft wird. Nichts aus der Adresse erreicht die Shop-API
 * ungeprüft:
 *
 * - Die Seite wird auf mindestens 1 geklemmt. Die Shop-API beantwortet
 *   `page=0`, `page=-1` und `page=abc` mit **HTTP 400**, nicht mit 404 — ohne
 *   diese Zeile würde `/k/jeans?page=0` zu einem Serverfehler.
 * - Die Sortierung muss eine bekannte sein, sonst gilt die Standardreihenfolge.
 * - Eine Unterkategorie muss ein **Kind der aufgerufenen Kategorie** sein.
 *   Sonst zeigte `/k/caps?taxon[]=jeans` Jeans unter der Überschrift „Caps".
 *
 * Gelesen wird durchweg über `all()`, nie über `get()`: `InputBag::get()` wirft
 * bei einem Array-Wert eine `BadRequestException`, `/k/jeans?page[]=3` endete
 * also mit HTTP 400 statt mit der ersten Seite. Ein Adresszusatz ist niemandes
 * Versprechen, und eine Kategorieseite darf an einem fremden Anhängsel nicht
 * scheitern.
 */
final readonly class ListingQueryFactory
{
    public function fromRequest(Request $request, Taxon $taxon): ListingQuery
    {
        $parameters = $request->query->all();

        return new ListingQuery(
            $this->readPage($parameters[ListingQuery::PAGE_PARAMETER] ?? null),
            ListingSort::fromValue($parameters[ListingQuery::SORT_PARAMETER] ?? null),
            $this->readTaxonCodes($parameters[ListingQuery::TAXON_PARAMETER] ?? null, $taxon),
        );
    }

    private function readPage(mixed $value): int
    {
        return \is_numeric($value) ? \max(1, (int) $value) : 1;
    }

    /**
     * @return list<string>
     */
    private function readTaxonCodes(mixed $value, Taxon $taxon): array
    {
        $allowed = $taxon->childCodes;

        if ([] === $allowed || !\is_array($value)) {
            return [];
        }

        $codes = [];

        foreach ($value as $code) {
            if (\is_string($code) && \in_array($code, $allowed, true) && !\in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
