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

namespace WSC\SuluSyliusHeadlessBundle\Catalog\Listing;

use Psr\Log\LoggerInterface;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\VariantListingItem;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;

/**
 * Baut die Kategorieseite auf Variantenebene (#43).
 *
 * Die Shop-API filtert Varianten nicht nach Kategorie und sortiert nicht nach dem Namen oder
 * Preis der Variante. Deshalb werden hier **alle** Produkte der Kategorie geholt, ihre Varianten
 * gesammelt nachgeladen, im Speicher sortiert und dann geblättert. Das ist über den
 * Zwischenspeicher des Katalogs bezahlbar, solange die Kategorie überschaubar bleibt; bei mehr als
 * {@see MAX_PRODUCTS} Produkten gibt es **keine** halbe Antwort, sondern `null`: Der Aufrufer zeigt
 * dann die Hauptartikel, und das Protokoll nennt den Grund.
 */
final readonly class VariantListingBuilder
{
    /**
     * Obergrenze der Produkte einer Kategorie auf Variantenebene.
     */
    public const int MAX_PRODUCTS = 300;

    private const int FETCH_PAGE_SIZE = 100;

    public function __construct(
        private ProductRepository $products,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, scalar|array<int|string, scalar>> $filters Kategoriefilter und Produktreihenfolge
     */
    public function build(
        CatalogCacheContext $context,
        array $filters,
        ListingSort $sort,
        int $page,
        int $itemsPerPage,
        ?int $priceFrom = null,
        ?int $priceTo = null,
    ): ?VariantListingPage {
        $products = $this->allProducts($context, $filters);

        if (null === $products) {
            return null;
        }

        $items = [];

        foreach ($this->products->attachVariants($products, $context) as $product) {
            foreach ($product->variants() as $variant) {
                $items[] = new VariantListingItem($product, $variant);
            }
        }

        $items = $this->sorted($this->withinPriceRange($items, $priceFrom, $priceTo), $sort);

        return new VariantListingPage(
            \array_slice($items, \max(0, $page - 1) * $itemsPerPage, $itemsPerPage),
            \count($items),
        );
    }

    /**
     * @param array<string, scalar|array<int|string, scalar>> $filters
     *
     * @return list<\WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product>|null
     */
    private function allProducts(CatalogCacheContext $context, array $filters): ?array
    {
        $products = [];

        for ($page = 1; ; ++$page) {
            $result = $this->products->findAll($context, $page, self::FETCH_PAGE_SIZE, $filters);

            if ($result->totalItems > self::MAX_PRODUCTS) {
                $this->logger?->warning('Kategorie auf Variantenebene übersprungen: {total} Produkte, erlaubt sind {max}.', [
                    'total' => $result->totalItems,
                    'max' => self::MAX_PRODUCTS,
                ]);

                return null;
            }

            \array_push($products, ...$result->products);

            if (!$result->hasNextPage() || $page >= (int) \ceil(self::MAX_PRODUCTS / self::FETCH_PAGE_SIZE)) {
                return $products;
            }
        }
    }

    /**
     * Behält die Varianten, deren eigener Preis im Bereich liegt (Grenzen eingeschlossen).
     *
     * Auf Variantenebene gilt der Bereich für den Preis **der Kachel**, also den der Variante —
     * nicht für den Hauptartikel. Eine Variante ohne Preis fällt aus jedem Bereich.
     *
     * @param list<VariantListingItem> $items
     *
     * @return list<VariantListingItem>
     */
    private function withinPriceRange(array $items, ?int $from, ?int $to): array
    {
        if (null === $from && null === $to) {
            return $items;
        }

        return \array_values(\array_filter($items, static function (VariantListingItem $item) use ($from, $to): bool {
            $amount = $item->price()?->amount;

            return null !== $amount && (null === $from || $amount >= $from) && (null === $to || $amount <= $to);
        }));
    }

    /**
     * Empfohlen und Neuheiten behalten die Reihenfolge der Produkte aus der Shop-API;
     * Name und Preis rechnen auf der Variante. Gleiche Werte behalten ihre Reihenfolge.
     *
     * @param list<VariantListingItem> $items
     *
     * @return list<VariantListingItem>
     */
    private function sorted(array $items, ListingSort $sort): array
    {
        $keyed = [];

        foreach ($items as $index => $item) {
            $keyed[] = [$index, $item];
        }

        $compare = match ($sort) {
            ListingSort::NameAsc => static fn (VariantListingItem $a, VariantListingItem $b): int => \strcmp(\mb_strtolower($a->title()), \mb_strtolower($b->title())),
            ListingSort::NameDesc => static fn (VariantListingItem $a, VariantListingItem $b): int => \strcmp(\mb_strtolower($b->title()), \mb_strtolower($a->title())),
            ListingSort::PriceAsc => static fn (VariantListingItem $a, VariantListingItem $b): int => ($a->price()->amount ?? \PHP_INT_MAX) <=> ($b->price()->amount ?? \PHP_INT_MAX),
            ListingSort::PriceDesc => static fn (VariantListingItem $a, VariantListingItem $b): int => ($b->price()->amount ?? 0) <=> ($a->price()->amount ?? 0),
            default => null,
        };

        if (null === $compare) {
            return $items;
        }

        \usort($keyed, static fn (array $a, array $b): int => $compare($a[1], $b[1]) ?: $a[0] <=> $b[0]);

        return \array_map(static fn (array $pair): VariantListingItem => $pair[1], $keyed);
    }
}
