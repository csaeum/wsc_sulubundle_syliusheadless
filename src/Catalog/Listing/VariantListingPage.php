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

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\VariantListingItem;

/**
 * Eine Seite der Kategorie auf Variantenebene samt Gesamtzahl aller Varianten.
 */
final readonly class VariantListingPage
{
    /**
     * @param list<VariantListingItem> $items
     */
    public function __construct(
        public array $items,
        public int $totalItems,
    ) {
    }
}
