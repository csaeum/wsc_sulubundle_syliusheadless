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
 * Die Adresse, unter der eine Shop-Seite gerade ausgeliefert wird (#21).
 *
 * Für eine Produkt- oder Kategorieseite ist das immer ihre eine, eigene
 * Adresse. Eine Produktseite, die über die Adresse einer Ausführung
 * aufgerufen wurde, liefert stattdessen **deren** Adresse — sonst hielte
 * {@see \WSC\SuluSyliusHeadlessBundle\Controller\ShopPageController} die
 * Variantenadresse für einen veralteten Produkt-Slug und leitete sie weg.
 *
 * `$resourceId` ist, was {@see ShopRouteRegistrar} in Sulus Route-Tabelle
 * merkt — bei einer Variante die zusammengesetzte Zeichenkette aus
 * {@see ShopRouteDefaults::variantResourceId()}, sonst schlicht der Code.
 */
final readonly class ShopDeliveredAddress
{
    public function __construct(
        public ShopResourceType $type,
        public string $resourceId,
        public string $slug,
    ) {
    }
}
