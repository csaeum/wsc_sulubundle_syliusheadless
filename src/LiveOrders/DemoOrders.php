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

namespace WSC\SuluSyliusHeadlessBundle\LiveOrders;

/**
 * Erfundene Beispieldaten für den Testmodus (#47): Das Widget lässt sich einrichten, ohne dass es
 * Bestellungen gibt und ohne den Shop zu fragen. Orte und Produkte sind frei erfunden.
 */
final class DemoOrders
{
    /**
     * @return list<LiveOrder>
     */
    public static function all(): array
    {
        return [
            new LiveOrder('Musterstadt', 'Beispiel-Kappe', null, 'minutes', 15),
            new LiveOrder('Beispielburg', 'Probe-T-Shirt', null, 'minutes', 45),
            new LiveOrder('Testdorf', 'Demo-Jeans', null, 'hours', 2),
        ];
    }
}
