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

namespace WSC\SuluSyliusHeadlessBundle\Seo;

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductAttribute;

/**
 * Entscheidet, welcher Robots-Wert auf einer Shop-Seite steht (#22).
 *
 * Das Ergebnis wird **immer** ausgegeben, auch wenn es `index,follow` ist:
 * Zwar gilt das ohne Tag ebenfalls als Voreinstellung, aber Suchmaschinen
 * lesen ein Fehlen nicht zuverlässig genug so, als hätte jemand das bewusst
 * entschieden. Ein ausgeschriebenes Tag lässt keinen Zweifel offen.
 *
 * Drei Ebenen wie im Shopware-Vorbild (`wsc_swplugin_aiseotools`, Modul 3),
 * mit einer bewussten Abweichung: Eine **Variante** hat in Sylius kein
 * eigenes Attribut, nur das Produkt. Die Ebene "Variante" bleibt deshalb ohne
 * eigene Datenquelle und erbt immer vom Hauptartikel — setzt jemand dort
 * ausdrücklich einen Wert, gilt er für die Produktseite **und** für alle
 * ihre Variantenadressen gleich, genau wie im Vorbild, wenn die Variante
 * selbst "erben" gewählt hat.
 *
 * Ohne Wert auf irgendeiner Ebene greift eine eingebaute Voreinstellung:
 * `index,follow` für den Hauptartikel, `noindex,follow` für eine
 * Variantenadresse — sie hat mit #21 ein Canonical auf den Hauptartikel und
 * soll trotzdem gefunden werden können. Eine Kategorieseite verhält sich
 * symmetrisch dazu, nur dass hier nicht das Attribut, sondern
 * {@see \WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQuery::isNarrowed()}
 * über die abweichende Ansicht entscheidet.
 */
final readonly class RobotsResolver
{
    /**
     * Code des Sylius-Produktattributs für die Ebene "Hauptartikel".
     *
     * Bewusst ein gewöhnliches Attribut, kein neues Feld: Ein Shop-Redakteur
     * legt es im Sylius-Admin selbst an (Auswahl mit genau diesen vier
     * Werten), ohne dass `wsc_syliusbundle_suluintegration` dafür Code
     * ändern muss. Fehlt das Attribut im Shop, ist die Ebene schlicht nie
     * gesetzt — kein Fehler, kein Sonderfall.
     */
    public const string ATTRIBUTE_CODE = 'wsc_seo_robots';

    public function forProduct(?RobotsDirective $override, ?RobotsDirective $globalDefault): RobotsDirective
    {
        return $override ?? $globalDefault ?? RobotsDirective::IndexFollow;
    }

    /**
     * `$override` ist hier derselbe Wert wie bei {@see self::forProduct()} —
     * die Ebene "Hauptartikel" gilt für beide Adressen gleich (siehe
     * Klassenkommentar).
     */
    public function forVariant(?RobotsDirective $override, ?RobotsDirective $globalDefault): RobotsDirective
    {
        return $override ?? $globalDefault ?? RobotsDirective::NoIndexFollow;
    }

    /**
     * Eine abweichende Ansicht (Filter, Sortierung) ist grundsätzlich
     * `noindex,follow` — das ist keine Konfigurationsfrage, sonst würde jede
     * Kombination aus Filter und Sortierung einen eigenen Indexeintrag mit
     * denselben Produkten erzeugen. Die unveränderte Ansicht folgt der
     * globalen Voreinstellung wie eine Produktseite.
     */
    public function forListing(bool $narrowed, ?RobotsDirective $globalDefault): RobotsDirective
    {
        return $narrowed ? RobotsDirective::NoIndexFollow : ($globalDefault ?? RobotsDirective::IndexFollow);
    }

    /**
     * Liest die Ebene "Hauptartikel" aus den bereits geladenen
     * Produktangaben — es entsteht dafür kein Zusatzaufruf an die Shop-API.
     *
     * @param list<ProductAttribute> $attributes
     */
    public function overrideFromAttributes(array $attributes): ?RobotsDirective
    {
        foreach ($attributes as $attribute) {
            if (self::ATTRIBUTE_CODE === $attribute->code) {
                return RobotsDirective::fromValue($attribute->value);
            }
        }

        return null;
    }
}
