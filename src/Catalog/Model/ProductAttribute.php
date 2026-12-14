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
 * Eine Produktangabe, etwa „Material: 100% Baumwolle".
 *
 * Attribute beschreiben das Produkt, sie machen es nicht auswählbar — dafür
 * sind Optionen da. Das ist mehr als eine Begriffsfrage: Die Shop-API kann
 * **nicht** nach Attributen filtern. Was filterbar sein soll, gehört im Shop
 * in eine Option oder eine Kategorie.
 */
final readonly class ProductAttribute
{
    /**
     * Zahlenwert zwischen 0 und 1, im Shop als Prozentangabe gepflegt.
     */
    public const string TYPE_PERCENT = 'percent';

    public function __construct(
        public string $code,
        public string $name = '',
        public string $value = '',
        public string $type = '',
    ) {
    }

    public function label(): string
    {
        return '' !== $this->name ? $this->name : $this->code;
    }

    /**
     * Der Wert in der Form, in der er vor einem Menschen bestehen kann.
     */
    public function displayValue(): string
    {
        if (self::TYPE_PERCENT !== $this->type || !\is_numeric($this->value)) {
            return $this->value;
        }

        return \rtrim(\rtrim(\number_format((float) $this->value * 100, 2, ',', '.'), '0'), ',') . ' %';
    }
}
