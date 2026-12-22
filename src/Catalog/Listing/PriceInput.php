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

/**
 * Wandelt Preisangaben der Adresse in Cent und zurück.
 *
 * Die Adresse und das Formular tragen Währungseinheiten (`20` oder `19.99`),
 * die Shop-API und {@see ListingQuery} Cent. Gerechnet wird mit Zeichenketten,
 * nicht mit Kommazahlen, damit `19.99` nie `1998` ergibt.
 */
final class PriceInput
{
    private const string PATTERN = '/^(\d{1,9})(?:\.(\d{1,2}))?$/';

    private function __construct()
    {
    }

    /**
     * Liest eine Eingabe als Cent; `null` für alles, was kein Preis ist (leer, negativ, Text, Liste).
     *
     * Ein Komma gilt wie ein Punkt, weil die Eingabe von Hand kommt.
     */
    public static function parse(mixed $value): ?int
    {
        if (!\is_string($value)) {
            return null;
        }

        if (1 !== \preg_match(self::PATTERN, \str_replace(',', '.', \trim($value)), $matches)) {
            return null;
        }

        return (int) $matches[1] * 100 + (int) \str_pad($matches[2] ?? '', 2, '0');
    }

    /**
     * Cent als kürzeste Schreibweise: `2000` ist `20`, `1999` ist `19.99`, `1990` ist `19.90`.
     */
    public static function format(int $cents): string
    {
        $cents = \max(0, $cents);

        return 0 === $cents % 100
            ? (string) \intdiv($cents, 100)
            : \sprintf('%d.%02d', \intdiv($cents, 100), $cents % 100);
    }
}
