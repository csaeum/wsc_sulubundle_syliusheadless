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
 * Ein Produkt des Shops in der Form, die das Frontend braucht.
 *
 * Die Varianten werden nur auf Anforderung geladen: Für Listen genügen Preis
 * und Verfügbarkeit der Standardvariante, die die API ohne Zusatzaufruf
 * mitliefert.
 */
final readonly class Product
{
    /**
     * @param list<ProductImage>   $images
     * @param list<ProductVariant> $variants
     * @param list<string>         $optionCodes Auswahlgruppen in der Reihenfolge des Shops
     */
    public function __construct(
        public string $code,
        public string $name = '',
        public string $slug = '',
        public string $description = '',
        public string $shortDescription = '',
        public ?float $averageRating = null,
        public ?string $mainTaxonCode = null,
        public array $images = [],
        public ?ProductVariant $defaultVariant = null,
        public ?array $variants = null,
        public array $optionCodes = [],
    ) {
    }

    /**
     * Wird dieses Produkt überhaupt in Ausführungen angeboten?
     *
     * Ein Produkt ohne Optionen hat trotzdem eine Variante — die eine, die es
     * gibt. Die Produktseite soll dafür keine leere Auswahl zeigen.
     */
    public function hasOptions(): bool
    {
        return [] !== $this->optionCodes;
    }

    /**
     * Wurden die Varianten geladen?
     *
     * Wichtig für die Unterscheidung: "keine Varianten vorhanden" und "noch
     * nicht nachgeladen" dürfen im Template nicht gleich aussehen.
     */
    public function hasLoadedVariants(): bool
    {
        return null !== $this->variants;
    }

    /**
     * @return list<ProductVariant>
     */
    public function variants(): array
    {
        return $this->variants ?? [];
    }

    /**
     * Preis für die Anzeige in Listen: der der Standardvariante.
     */
    public function displayPrice(): ?Price
    {
        return $this->defaultVariant?->price;
    }

    public function isInStock(): bool
    {
        if ($this->hasLoadedVariants()) {
            foreach ($this->variants() as $variant) {
                if ($variant->inStock) {
                    return true;
                }
            }

            return false;
        }

        return $this->defaultVariant->inStock ?? false;
    }

    public function mainImage(): ?ProductImage
    {
        foreach ($this->images as $image) {
            if ($image->isMain()) {
                return $image;
            }
        }

        return $this->images[0] ?? null;
    }

    /**
     * Neue Fassung mit geladenen Varianten.
     *
     * @param list<ProductVariant> $variants
     */
    public function withVariants(array $variants): self
    {
        return new self(
            $this->code,
            $this->name,
            $this->slug,
            $this->description,
            $this->shortDescription,
            $this->averageRating,
            $this->mainTaxonCode,
            $this->images,
            $this->defaultVariant,
            $variants,
            $this->optionCodes,
        );
    }
}
