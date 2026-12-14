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

namespace WSC\SuluSyliusHeadlessBundle\Switcher;

use WSC\SuluSyliusHeadlessBundle\Catalog\CountryRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;

/**
 * Der Lesezugang zu einem Shop-Channel: Channel-Abfrage plus Produkt-, Kategorie- und Länder-Nachschlag.
 *
 * Gebraucht, weil ein Ziel des Switchers einen **anderen** Channel haben kann als die laufende
 * Seite — und in Sylius entscheidet der Hostname der API-Adresse über den Channel, nicht die
 * Konfiguration. Das Gegenstück zu einem Artikel im Zielkanal lässt sich deshalb nur über dessen
 * eigene API-Adresse finden.
 */
final readonly class TargetShop
{
    public function __construct(
        public ChannelProvider $channels,
        public ProductRepository $products,
        public TaxonRepository $taxons,
        public CountryRepository $countries,
    ) {
    }
}
