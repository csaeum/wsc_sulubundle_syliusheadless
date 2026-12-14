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
 * Eine Kategorie des Shops, möglicherweise mit ihrem Unterbaum.
 *
 * Die Shop-API nennt die Unterkategorien nur als Adressen. `childCodes` trägt
 * deshalb immer, was es an Kindern gibt; `children` trägt sie erst, wenn sie
 * nachgeladen wurden. Beides getrennt zu halten ist kein Selbstzweck: Ein
 * Template muss "hat keine Unterkategorien" von "Unterkategorien noch nicht
 * geladen" unterscheiden können, sonst verschwindet ein halber Navigationsbaum
 * lautlos.
 *
 * Bilder kommen in derselben Form wie bei Produkten; deshalb dasselbe
 * Datenobjekt. Sollten später weitere Entitäten Bilder tragen, ist ein
 * neutralerer Name dafür die naheliegende Aufräumarbeit.
 */
final readonly class Taxon
{
    /**
     * @param list<ProductImage> $images
     * @param list<string>       $childCodes Codes der Unterkategorien, aus den Adressen gelesen
     * @param list<Taxon>|null   $children   null, solange der Unterbaum nicht geladen wurde
     * @param bool               $variantListing zeigt die Kategorieseite Varianten statt Hauptartikel (#43)
     */
    public function __construct(
        public string $code,
        public string $name = '',
        public string $slug = '',
        public string $description = '',
        public array $images = [],
        public array $childCodes = [],
        public ?array $children = null,
        public bool $variantListing = false,
    ) {
    }

    /**
     * Gibt es Unterkategorien? Beantwortbar ohne Nachladen.
     */
    public function hasChildren(): bool
    {
        return [] !== $this->childCodes;
    }

    public function hasLoadedChildren(): bool
    {
        return null !== $this->children;
    }

    /**
     * @return list<Taxon>
     */
    public function children(): array
    {
        return $this->children ?? [];
    }

    /**
     * Neue Fassung mit geladenem Unterbaum.
     *
     * @param list<Taxon> $children
     */
    public function withChildren(array $children): self
    {
        return new self(
            $this->code,
            $this->name,
            $this->slug,
            $this->description,
            $this->images,
            $this->childCodes,
            $children,
            $this->variantListing,
        );
    }

    /**
     * Sucht eine Kategorie in diesem Baum, einschliesslich dieser selbst.
     *
     * Gedacht für den Fall, dass der Baum ohnehin schon geladen ist — etwa in
     * der Navigation. Wer eine einzelne Kategorie braucht, holt sie über das
     * Repository, statt den Baum dafür aufzubauen.
     */
    public function findByCode(string $code): ?self
    {
        if ($code === $this->code) {
            return $this;
        }

        foreach ($this->children() as $child) {
            $found = $child->findByCode($code);

            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Der Baum als flache Liste, diese Kategorie zuerst, dann die Kinder in
     * ihrer Reihenfolge. Für Auswahlfelder und die Sitemap.
     *
     * @return list<Taxon>
     */
    public function flatten(): array
    {
        $flat = [$this];

        foreach ($this->children() as $child) {
            foreach ($child->flatten() as $descendant) {
                $flat[] = $descendant;
            }
        }

        return $flat;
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
}
