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

namespace WSC\SuluSyliusHeadlessBundle\Routing;

/**
 * Die Arten von Shop-Seiten und ihr Name in Sulus Route-Tabelle.
 *
 * Der Wert ist zugleich der `resourceKey`, unter dem Sulu die gemerkten
 * Adressen führt und den passenden DefaultsProvider findet.
 *
 * `Variant` teilt sich das Marker-Segment mit `Product` (#21): Eine Ausführung
 * hat keine eigene Kategorie von Adresse, sondern eine zweite, sprechende
 * Adresse desselben Produkts — `/p/beach-bonfire-beauty-s-petite` neben
 * `/p/beach-bonfire-beauty`. Deshalb steht `Variant` absichtlich **nach**
 * `Product`: {@see ShopRouteConfig::typeForMarker()} findet beim geteilten
 * Marker sonst je nach Deklarationsreihenfolge das falsche Element zuerst.
 */
enum ShopResourceType: string
{
    case Product = 'wsc_sylius_product';
    case Taxon = 'wsc_sylius_taxon';
    case Variant = 'wsc_sylius_variant';
}
