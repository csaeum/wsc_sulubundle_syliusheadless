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

namespace WSC\SuluSyliusHeadlessBundle\Search\Indexer;

use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;

/**
 * Ermittelt, in welchen Kategorien ein Produkt geführt wird.
 *
 * **Nicht über `productTaxons` am Produkt.** Die Shop-API nennt dort nur
 * Adressen (`/product-taxons/73`); jede Auflösung ist ein eigener Aufruf und
 * nennt den Taxon wiederum nur als Adresse. Gemessen am 2026-09-17: 164 ms je
 * Zuordnung, bei rund 174 Zuordnungen etwa 29 Sekunden — für eine Angabe, die
 * auch anders zu bekommen ist.
 *
 * Stattdessen andersherum: je Kategorie **eine** gefilterte Produktliste
 * (290 ms für 23 Treffer). Bei 11 Kategorien sind das rund 3 Sekunden. Der
 * Filter `productTaxons.taxon.code` arbeitet dabei auf dem **Unterbaum** — ein
 * Herren-T-Shirt bekommt dadurch auch „T-Shirts" zugeordnet. Das ist kein
 * Nebeneffekt, sondern erwünscht: Genau danach wird gesucht.
 */
final readonly class TaxonNameResolver
{
    /**
     * Der Filter der Shop-API, der den Unterbaum einschliesst.
     */
    private const string TAXON_FILTER = 'productTaxons.taxon.code';

    public function __construct(
        private TaxonRepository $taxons,
        private ProductRepository $products,
        private int $itemsPerPage = 100,
    ) {
    }

    /**
     * Zuordnung Produktcode zu Kategorienamen.
     *
     * @return array<string, list<string>>
     */
    public function resolve(CatalogCacheContext $context): array
    {
        $namesByProduct = [];

        foreach ($this->flatten($this->taxons->findTree($context)) as $code => $name) {
            foreach ($this->productCodesIn($code, $context) as $productCode) {
                if (!\in_array($name, $namesByProduct[$productCode] ?? [], true)) {
                    $namesByProduct[$productCode][] = $name;
                }
            }
        }

        return $namesByProduct;
    }

    /**
     * Alle Produktcodes einer Kategorie, über alle Seiten.
     *
     * @return list<string>
     */
    private function productCodesIn(string $taxonCode, CatalogCacheContext $context): array
    {
        $codes = [];
        $page = 1;

        do {
            $result = $this->products->findAll(
                $context,
                $page,
                $this->itemsPerPage,
                [self::TAXON_FILTER => $taxonCode],
            );

            foreach ($result->products as $product) {
                $codes[] = $product->code;
            }

            $page = $result->nextPage;
        } while (null !== $page);

        return $codes;
    }

    /**
     * Macht aus dem Baum eine flache Zuordnung Code zu Name.
     *
     * @param list<Taxon> $taxons
     *
     * @return array<string, string>
     */
    private function flatten(array $taxons): array
    {
        $flat = [];

        foreach ($taxons as $taxon) {
            if ('' !== $taxon->name) {
                $flat[$taxon->code] = $taxon->name;
            }

            foreach ($this->flatten($taxon->children()) as $code => $name) {
                $flat[$code] = $name;
            }
        }

        return $flat;
    }
}
