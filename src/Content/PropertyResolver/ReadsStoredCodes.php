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

namespace WSC\SuluSyliusHeadlessBundle\Content\PropertyResolver;

/**
 * Liest eine Liste von Codes aus einem gespeicherten Feldwert.
 *
 * Der Wert kommt aus der Datenbank und kann aus einer früheren Fassung der
 * Vorlage stammen. Was keine nicht-leere Zeichenkette ist, wird übergangen
 * statt zu scheitern — eine alte Seite darf am neuen Feldtyp nicht zerbrechen.
 */
trait ReadsStoredCodes
{
    /**
     * @return list<string>
     */
    private function readCodes(mixed $data): array
    {
        if (!\is_array($data) || !\array_is_list($data)) {
            return [];
        }

        $codes = [];

        foreach ($data as $entry) {
            if (\is_string($entry) && '' !== $entry) {
                $codes[] = $entry;
            }
        }

        return $codes;
    }
}
