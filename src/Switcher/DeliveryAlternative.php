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

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ShippingCountry;

/**
 * Ein anderer Shop der Gruppe mit den Ländern, die der aktuelle Shop **nicht** beliefert (#34).
 */
final readonly class DeliveryAlternative
{
    /**
     * @param list<ShippingCountry> $countries nur Länder, die der aktuelle Shop nicht beliefert
     */
    public function __construct(
        public DomainEntry $entry,
        public string $url,
        public array $countries,
    ) {
    }
}
