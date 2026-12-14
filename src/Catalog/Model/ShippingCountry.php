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
 * Ein Land, in das ein Shop-Channel liefert (#34).
 */
final readonly class ShippingCountry
{
    public function __construct(
        public string $code,
        public string $name,
    ) {
    }
}
