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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOption;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOptionValue;

/**
 * Liest die Auswahlgruppen eines Produkts samt ihrer Werte.
 *
 * Die Shop-API filtert beide Listen nach dem Produkt (`?productCode=`, #56):
 * `/product-options` liefert die Gruppen mit Namen, `/product-option-values`
 * alle Werte mit Namen, und jeder Wert nennt seine Gruppe (`option`). Das sind
 * **zwei** Anfragen, gleich wie viele Gruppen und Werte ein Produkt hat. Vorher
 * kostete jede Gruppe und jeder Wert eine eigene.
 *
 * Danach kommt alles aus dem Katalog-Zwischenspeicher. Angezeigt werden nur die
 * Werte, die in den Varianten dieses Produkts wirklich vorkommen — die Antwort
 * enthält alle Werte der Gruppe, auch die, für die es keine Variante gibt.
 *
 * `hydra:search` gilt je Endpunkt: Den Filter nennt jeder Endpunkt für sich.
 */
final readonly class ProductOptionRepository
{
    private const string OPTIONS_PATH = 'product-options';

    private const string VALUES_PATH = 'product-option-values';

    /**
     * Obergrenze für das Blättern, damit eine fehlerhafte Antwort nicht endlos weiterverweist.
     */
    private const int MAX_PAGES = 20;

    public function __construct(
        private CachedCatalogClient $catalog,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Die Auswahlgruppen eines Produkts, in der Reihenfolge des Shops.
     *
     * Braucht die geladenen Varianten: Aus ihnen ergibt sich, welche Werte
     * überhaupt angeboten werden.
     *
     * @return list<ProductOption>
     */
    public function findForProduct(Product $product, CatalogCacheContext $context): array
    {
        if (!$product->hasOptions() || !$product->hasLoadedVariants()) {
            return [];
        }

        $names = $this->groupNames($product->code, $context);
        $values = $this->valueNames($product->code, $context);
        $options = [];

        foreach ($product->optionCodes as $optionCode) {
            $usedCodes = $this->usedValueCodes($product, $optionCode);

            if ([] === $usedCodes) {
                continue;
            }

            if (!isset($names[$optionCode])) {
                // Die Gruppe gibt es nicht mehr. Die Seite soll deshalb nicht
                // scheitern — sie zeigt dann eine Auswahl weniger.
                $this->logger->notice(
                    'Auswahlgruppe "{code}" ist im Shop nicht mehr vorhanden.',
                    ['code' => $optionCode],
                );

                continue;
            }

            $option = new ProductOption($optionCode, $names[$optionCode], $this->valuesOf($optionCode, $usedCodes, $values));

            if ($option->hasValues()) {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * @param list<string>                                              $usedCodes
     * @param array<string, array{option: string, name: string}> $values
     *
     * @return list<ProductOptionValue>
     */
    private function valuesOf(string $optionCode, array $usedCodes, array $values): array
    {
        $result = [];

        foreach ($usedCodes as $valueCode) {
            $value = $values[$valueCode] ?? null;

            // Ein Wert, den die Antwort nicht (mehr) kennt oder der zu einer anderen Gruppe gehört, entfällt.
            if (null === $value || $value['option'] !== $optionCode) {
                continue;
            }

            $result[] = new ProductOptionValue($valueCode, $value['name']);
        }

        return $result;
    }

    /**
     * Gruppen-Code zu Name, aus einem Aufruf.
     *
     * @return array<string, string>
     */
    private function groupNames(string $productCode, CatalogCacheContext $context): array
    {
        $names = [];

        foreach ($this->members(self::OPTIONS_PATH, $productCode, $context) as $member) {
            if (\is_string($member['code'] ?? null)) {
                $names[$member['code']] = \is_string($member['name'] ?? null) ? $member['name'] : '';
            }
        }

        return $names;
    }

    /**
     * Wert-Code zu Gruppe und Name, aus einem Aufruf.
     *
     * @return array<string, array{option: string, name: string}>
     */
    private function valueNames(string $productCode, CatalogCacheContext $context): array
    {
        $values = [];

        foreach ($this->members(self::VALUES_PATH, $productCode, $context) as $member) {
            if (!\is_string($member['code'] ?? null) || !\is_string($member['option'] ?? null)) {
                continue;
            }

            $segments = \explode('/', \trim($member['option'], '/'));

            $values[$member['code']] = [
                'option' => (string) \end($segments),
                'name' => \is_string($member['value'] ?? null) ? $member['value'] : '',
            ];
        }

        return $values;
    }

    /**
     * Alle Einträge einer produktbezogenen Liste, über alle Seiten.
     *
     * @return list<array<string, mixed>>
     */
    private function members(string $path, string $productCode, CatalogCacheContext $context): array
    {
        $members = [];
        $page = 1;

        do {
            $result = $this->catalog->getCollection($path, $context, ['productCode' => $productCode, 'page' => $page]);
            \array_push($members, ...$result->items);
            $page = $result->nextPage;
        } while (null !== $page && $page <= self::MAX_PAGES);

        return $members;
    }

    /**
     * Die Werte dieser Gruppe, die in den Varianten vorkommen — in der
     * Reihenfolge ihres ersten Auftretens, damit S vor M vor L bleibt.
     *
     * @return list<string>
     */
    private function usedValueCodes(Product $product, string $optionCode): array
    {
        $codes = [];

        foreach ($product->variants() as $variant) {
            $valueCode = $variant->valueCodeFor($optionCode);

            if (null !== $valueCode && !\in_array($valueCode, $codes, true)) {
                $codes[] = $valueCode;
            }
        }

        return $codes;
    }
}
