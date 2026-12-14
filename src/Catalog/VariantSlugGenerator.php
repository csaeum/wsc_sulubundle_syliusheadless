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

namespace WSC\SuluSyliusHeadlessBundle\Catalog;

use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\String\Slugger\SluggerInterface;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOption;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;

/**
 * Bildet das Adress-Anhängsel einer Ausführung aus ihren Optionswerten (#21).
 *
 * Bewusst **nicht** aus {@see ProductVariant::$name}: Sylius setzt dort je
 * nach Shop entweder nur die gewählten Werte ("S Petite") oder den vollen
 * Produktnamen samt Wert ("BMW Leder | Oregon blau") — im zweiten Fall stünde
 * der Produktname doppelt in der Adresse
 * (`/p/bmw-leder-oregon-bmw-leder-oregon-blau`). Die Optionswerte selbst sind
 * dagegen immer nur der Wert allein, unabhängig vom Namensschema des Shops.
 *
 * Die Labels müssen bereits geladen sein — diese Klasse ruft den Shop nicht
 * selbst auf. Die Produktseite lädt sie ohnehin für die Auswahlbox (#17); ein
 * zweiter Aufruf allein für die Adresse wäre doppelte Arbeit.
 */
final readonly class VariantSlugGenerator
{
    public function __construct(
        private SluggerInterface $slugger = new AsciiSlugger(),
    ) {
    }

    /**
     * Null, wenn sich kein Anhängsel bilden lässt: ein Produkt ohne Optionen
     * braucht keine zweite Adresse, und ein Optionswert ohne geladenes Label
     * (die Gruppe existiert im Shop nicht mehr) darf keine halbe Adresse
     * erzeugen.
     *
     * @param list<ProductOption> $options in der Reihenfolge des Produkts
     */
    public function generate(ProductVariant $variant, array $options): ?string
    {
        if ([] === $variant->optionValues) {
            return null;
        }

        $slugs = [];

        foreach ($variant->optionValues as $reference) {
            $label = $this->labelFor($reference->optionCode, $reference->valueCode, $options);

            if (null === $label) {
                return null;
            }

            $slugs[] = \mb_strtolower((string) $this->slugger->slug($label));
        }

        return \implode('-', $slugs);
    }

    /**
     * @param list<ProductOption> $options
     */
    private function labelFor(string $optionCode, string $valueCode, array $options): ?string
    {
        foreach ($options as $option) {
            if ($option->code !== $optionCode) {
                continue;
            }

            foreach ($option->values as $value) {
                if ($value->code === $valueCode) {
                    return $value->label();
                }
            }
        }

        return null;
    }
}
