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
 * Eine Kachel der Kategorieseite auf Variantenebene (#43): eine Variante samt ihrem Hauptartikel.
 *
 * Das Bild ist das des Hauptartikels — die Shop-API ordnet Bilder keiner Variante zu
 * (siehe `wsc_syliusbundle_suluintegration` #23).
 */
final readonly class VariantListingItem
{
    public function __construct(
        public Product $product,
        public ProductVariant $variant,
    ) {
    }

    /**
     * Name der Kachel: der des Hauptartikels, ergänzt um den der Variante, wo er sich unterscheidet.
     */
    public function title(): string
    {
        $variant = $this->variant->name;

        if ('' === $variant || $variant === $this->product->name) {
            return $this->product->name;
        }

        return $this->product->name . ' – ' . $variant;
    }

    public function price(): ?Price
    {
        return $this->variant->price ?? $this->product->displayPrice();
    }

    public function mainImage(): ?ProductImage
    {
        return $this->product->mainImage();
    }

    /**
     * Die Auswahl der Variante in der Form der Produktadresse: Optionsgruppe => Wert.
     *
     * @return array<string, string>
     */
    public function optionSelection(): array
    {
        $selection = [];

        foreach ($this->variant->optionValues as $value) {
            $selection[$value->optionCode] = $value->valueCode;
        }

        return $selection;
    }
}
