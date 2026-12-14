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

namespace WSC\SuluSyliusHeadlessBundle\Catalog\Model;

/**
 * Ein Betrag mit seiner Währung.
 *
 * Die Shop-API liefert nur die Zahl in der kleinsten Einheit — die Währung
 * steht nirgends in der Antwort, sie ergibt sich aus dem Channel. Beides wird
 * hier zusammengehalten, damit im Template nie ein Betrag ohne Währung landet.
 */
final readonly class Price
{
    public function __construct(
        public int $amount,
        public string $currencyCode,
    ) {
    }

    /**
     * Betrag in der Hauptwährungseinheit als Zeichenkette mit Punkt, etwa `119.90`.
     *
     * **Die einzige Stelle, an der Cent in Einheiten umgerechnet werden.**
     * Templates, Admin und Tracking (#68) gehen alle hierüber; eine zweite
     * Umrechnung wäre ein Ort, an dem `11990` als Umsatz gemeldet wird.
     *
     * Rein ganzzahlig gerechnet und unabhängig von der Locale: weder ein
     * Dezimalkomma noch Rundungsreste einer Fliesskommazahl. Zwei Nachkommastellen
     * gelten für jede Währung des Shops (Sylius führt Beträge in Hundertsteln).
     */
    public function toDecimalString(): string
    {
        $absolute = \abs($this->amount);

        return \sprintf(
            '%s%d.%02d',
            $this->amount < 0 ? '-' : '',
            \intdiv($absolute, 100),
            $absolute % 100,
        );
    }

    /**
     * Betrag in der Hauptwährungseinheit, etwa 12.54 statt 1254.
     *
     * Nur für die Anzeige gedacht; gerechnet wird mit $amount. Leitet sich aus
     * {@see self::toDecimalString()} ab, damit es genau eine Umrechnung gibt.
     */
    public function toDecimal(): float
    {
        return (float) $this->toDecimalString();
    }

    public function isFree(): bool
    {
        return 0 === $this->amount;
    }
}
