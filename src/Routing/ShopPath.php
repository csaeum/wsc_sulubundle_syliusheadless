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
 * Eine zerlegte Shop-Adresse.
 *
 * `/p/winter-cap` wird zu Art `Product` und Slug `winter-cap`,
 * `/k/t-shirts/men` zu Art `Taxon` und Slug `t-shirts/men`.
 */
final readonly class ShopPath
{
    public function __construct(
        public ShopResourceType $type,
        public string $slug,
    ) {
    }
}
