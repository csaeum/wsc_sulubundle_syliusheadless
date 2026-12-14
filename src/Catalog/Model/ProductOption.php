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
 * Eine Auswahlgruppe eines Produkts, etwa „Grösse" mit S bis XXL.
 *
 * Die Reihenfolge der Gruppen stammt vom Produkt selbst, nicht von den
 * Varianten: Ein Kleid wird nach Grösse **und** Länge ausgewählt, und in
 * welcher Reihenfolge danach gefragt wird, entscheidet der Shop.
 */
final readonly class ProductOption
{
    /**
     * @param list<ProductOptionValue> $values
     */
    public function __construct(
        public string $code,
        public string $name = '',
        public array $values = [],
    ) {
    }

    public function label(): string
    {
        return '' !== $this->name ? $this->name : $this->code;
    }

    public function hasValues(): bool
    {
        return [] !== $this->values;
    }
}
