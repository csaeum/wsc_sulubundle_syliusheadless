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

namespace WSC\SuluSyliusHeadlessBundle\SmartContent;

use Sulu\Bundle\AdminBundle\SmartContent\Configuration\Builder;
use Sulu\Bundle\AdminBundle\SmartContent\Configuration\ProviderConfigurationInterface;
use Sulu\Bundle\AdminBundle\SmartContent\SmartContentProviderInterface;
use WSC\SuluSyliusHeadlessBundle\Admin\TaxonSelectionController;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Content\ResourceLoader\ProductResourceLoader;
use WSC\SuluSyliusHeadlessBundle\Context\ShopAvailability;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Liefert Produkte für den Produktlisten-Block.
 *
 * Damit bekommt der Block Sulus **eigene** Oberfläche: Kategorie als
 * Datenquelle, Sortierung, Anzahl — ohne dass dieses Bundle dafür eine Maske
 * bauen müsste. `enableDatasource()` hängt den Kategoriebaum aus #14 als
 * Auswahl daran; der Redakteur klickt eine Kategorie an, und die Produkte
 * ergeben sich.
 *
 * Geladen werden die Produkte anschliessend vom {@see ProductResourceLoader} —
 * derselbe Lader wie bei der manuellen Auswahl. Hier entstehen nur die Codes.
 */
final readonly class ProductSmartContentProvider implements SmartContentProviderInterface
{
    public const string TYPE = 'wsc_sylius_products';

    /**
     * Die Sortierungen, die die Shop-API laut ihrer eigenen Auskunft
     * (`hydra:search`) tatsächlich auswertet. Was nicht hier steht, würde
     * stillschweigend übergangen.
     */
    private const array SORT_COLUMNS = [
        'createdAt' => 'order[createdAt]',
        'price' => 'order[price]',
        'name' => 'order[translation.name]',
    ];

    public function __construct(
        private ProductRepository $products,
        private ShopContextResolver $contextResolver,
        private ShopAvailability $availability = new ShopAvailability(),
    ) {
    }

    /**
     * Bewusst **ohne** `enableTags()` und `enableCategories()`: Das sind Sulus
     * eigene Schlagwörter und Kategorien. Ein Produkt aus dem Shop kennt sie
     * nicht, die Filter wären wirkungslos — und ein Filter, der nichts tut, ist
     * schlimmer als keiner.
     *
     * Ebenso ohne `enablePagination()`: Blättern setzt `max_per_page` in der
     * Vorlage voraus, und dieser Wert verdrängt in Sulu die vom Redakteur
     * eingestellte Anzahl. Eine blätterbare Liste gehört auf die Kategorieseite
     * (#18), nicht in einen Inhaltsblock.
     */
    public function getConfiguration(): ProviderConfigurationInterface
    {
        return Builder::create()
            ->enableDatasource(
                TaxonSelectionController::RESOURCE_KEY,
                TaxonSelectionController::RESOURCE_KEY,
                'tree_table',
            )
            ->enableLimit()
            ->enablePresentAs()
            ->enableSorting([
                ['column' => 'createdAt', 'title' => 'wsc_sylius.sort_newest'],
                ['column' => 'price', 'title' => 'wsc_sylius.price'],
                ['column' => 'name', 'title' => 'wsc_sylius.sort_name'],
            ])
            ->getConfiguration();
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $params
     */
    public function countBy(array $filters, array $params = []): int
    {
        /** @var string $locale */
        $locale = $filters['locale'] ?? '';

        try {
            $context = $this->contextResolver->resolveForLocale($locale);

            // Eine Seite mit einem Eintrag genügt: Die Gesamtzahl steht in der
            // Antwort, die Einträge selbst werden hier nicht gebraucht.
            return $this->products->findAll($context, 1, 1, $this->buildFilters($filters))->totalItems;
        } catch (ShopContextException | SyliusApiException $exception) {
            // Steht der Shop, zählt der Block nichts — statt die Seite mit
            // einem Serverfehler abzubrechen (#20).
            $this->availability->markUnavailable($exception->getMessage());

            return 0;
        }
    }

    /**
     * @param array<string, mixed>  $filters
     * @param array<string, string> $sortBys
     * @param array<string, mixed>  $params
     *
     * @return array<array{id: string, title: string}>
     */
    public function findFlatBy(array $filters, array $sortBys, array $params = []): array
    {
        /** @var string $locale */
        $locale = $filters['locale'] ?? '';

        $limit = \is_int($filters['limit'] ?? null) && $filters['limit'] > 0 ? $filters['limit'] : 10;
        $offset = \is_int($filters['offset'] ?? null) && $filters['offset'] > 0 ? $filters['offset'] : 0;

        try {
            $context = $this->contextResolver->resolveForLocale($locale);

            $page = $this->products->findAll(
                $context,
                $this->pageFor($offset, $limit),
                $limit,
                [...$this->buildFilters($filters), ...$this->buildSorting($sortBys)],
            );
        } catch (ShopContextException | SyliusApiException $exception) {
            $this->availability->markUnavailable($exception->getMessage());

            return [];
        }

        return \array_map(
            static fn (Product $product): array => [
                'id' => $product->code,
                'title' => '' !== $product->name ? $product->name : $product->code,
            ],
            $page->products,
        );
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function getResourceLoaderKey(): string
    {
        return ProductResourceLoader::getKey();
    }

    /**
     * Die Kategorie wird zum einzigen Filter, den die Shop-API dafür kennt.
     *
     * **Der Filter schliesst den Unterbaum ein.** Am laufenden Shop gemessen:
     * Ein Produkt, das ausschliesslich an `mens_t_shirts` hängt, wird von
     * `productTaxons.taxon.code=t_shirts` gefunden; die vier Wurzelkategorien
     * ergeben zusammen genau den Katalog. Wer eine Hauptkategorie auswählt,
     * bekommt also auch die Produkte ihrer Unterkategorien.
     *
     * Entscheidung (Issue #4): Das bleibt so und wird im Admin benannt (`info_text` am Feld),
     * siehe `docs/architecture.md`.
     *
     * **`includeSubFolders` bleibt trotzdem unbeachtet** — der Schalter könnte
     * nur das Gegenteil versprechen (Unterkategorien *ausschliessen*), und das
     * kann die Shop-API nicht.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, scalar>
     */
    private function buildFilters(array $filters): array
    {
        $dataSource = $filters['dataSource'] ?? null;

        if (!\is_string($dataSource) || '' === $dataSource) {
            return [];
        }

        return ['productTaxons.taxon.code' => $dataSource];
    }

    /**
     * @param array<string, string> $sortBys
     *
     * @return array<string, scalar>
     */
    private function buildSorting(array $sortBys): array
    {
        $sorting = [];

        foreach ($sortBys as $column => $direction) {
            if (isset(self::SORT_COLUMNS[$column])) {
                $sorting[self::SORT_COLUMNS[$column]] = 'desc' === \strtolower($direction) ? 'desc' : 'asc';
            }
        }

        return $sorting;
    }

    /**
     * Rechnet den Versatz in eine Seitennummer um.
     *
     * Die Shop-API kennt nur Seiten. Bei Paginierung ist der Versatz stets ein
     * Vielfaches der Seitengrösse, die Umrechnung also genau; ein krummer Wert
     * wird abgerundet, damit lieber ein Eintrag doppelt erscheint als einer
     * verschwindet.
     */
    private function pageFor(int $offset, int $limit): int
    {
        return \intdiv($offset, $limit) + 1;
    }
}
