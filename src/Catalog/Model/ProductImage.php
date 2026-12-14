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
 * Ein Produktbild.
 *
 * Die API liefert bereits die vollständige URL; sie wird nicht zusammengebaut.
 */
final readonly class ProductImage
{
    public function __construct(
        public string $url,
        public string $type = '',
    ) {
    }

    public function isMain(): bool
    {
        return 'main' === $this->type;
    }
}
