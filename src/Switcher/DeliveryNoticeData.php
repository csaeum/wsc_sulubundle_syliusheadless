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
 * Der Lieferländer-Hinweis am Warenkorb (#34): wohin dieser Shop liefert und wer sonst beliefert.
 */
final readonly class DeliveryNoticeData
{
    /**
     * @param list<ShippingCountry>    $ownCountries Länder des aktuellen Shops
     * @param list<DeliveryAlternative> $alternatives andere Shops der Gruppe, die mindestens ein weiteres Land beliefern
     */
    public function __construct(
        public DomainEntry $current,
        public array $ownCountries,
        public array $alternatives,
    ) {
    }
}
