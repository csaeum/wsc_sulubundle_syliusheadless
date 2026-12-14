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
 * Eine kaufbare Ausführung eines Produkts.
 *
 * Der Name trägt bereits die lesbare Bezeichnung der Kombination, etwa
 * "S Petite"; die einzelnen Optionswerte stehen zusätzlich als Codes bereit.
 */
final readonly class ProductVariant
{
    /**
     * @param list<OptionValueReference> $optionValues
     */
    public function __construct(
        public string $code,
        public string $name = '',
        public bool $inStock = false,
        public ?Price $price = null,
        public ?Price $originalPrice = null,
        public array $optionValues = [],
    ) {
    }

    /**
     * Ist der Artikel gegenüber seinem ursprünglichen Preis herabgesetzt?
     */
    public function isReduced(): bool
    {
        return null !== $this->price
            && null !== $this->originalPrice
            && $this->originalPrice->amount > $this->price->amount;
    }

    /**
     * Optionswert zu einer Optionsgruppe, etwa "dress_size" -> "dress_s".
     */
    public function valueCodeFor(string $optionCode): ?string
    {
        foreach ($this->optionValues as $value) {
            if ($value->optionCode === $optionCode) {
                return $value->valueCode;
            }
        }

        return null;
    }
}
