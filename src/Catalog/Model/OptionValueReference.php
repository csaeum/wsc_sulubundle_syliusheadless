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
 * Verweis auf einen Optionswert einer Variante, etwa Grösse "S".
 *
 * Die API liefert dafür nur eine Adresse der Form
 * `/product-options/dress_size/values/dress_s`. Daraus werden hier die beiden
 * Codes gelesen. Die Anzeigenamen ("Grösse", "S") kosten je einen weiteren
 * Aufruf und kommen mit der Variantenauswahl auf der Produktseite (#17).
 */
final readonly class OptionValueReference
{
    public function __construct(
        public string $optionCode,
        public string $valueCode,
    ) {
    }
}
