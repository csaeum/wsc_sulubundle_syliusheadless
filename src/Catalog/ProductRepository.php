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

use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductAttribute;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Liest Produkte aus dem Shop und liefert sie als Objekte.
 *
 * Geht bewusst über den zwischenspeichernden Katalog-Zugang, nicht direkt über
 * den API-Client: Produktdaten sind Katalogdaten.
 */
final readonly class ProductRepository
{
    private const string PRODUCTS_PATH = 'products';
    private const string VARIANTS_PATH = 'product-variants';

    /**
     * Die Produktangaben hängen an einem eigenen Unterpfad; am Produkt selbst
     * gibt es kein Feld dafür.
     */
    private const string ATTRIBUTES_PATH = 'attributes';

    /**
     * Der Shop löst Slugs selbst auf: Der Aufruf antwortet mit einer
     * Weiterleitung auf `products/{code}`, der HTTP-Client folgt ihr.
     */
    private const string PRODUCTS_BY_SLUG_PATH = 'products-by-slug';

    /**
     * Varianten eines Listings kommen gesammelt in Seiten dieser Grösse. Gemessen:
     * 24 Produkte mit zusammen 140 Varianten passen in einen Aufruf.
     */
    private const int VARIANT_BATCH_SIZE = 200;

    /**
     * Obergrenze der Nachladeseiten je Listing; schützt vor einer endlosen Schleife,
     * falls die Shop-API keine Seitenfolge beendet.
     */
    private const int MAX_VARIANT_PAGES = 5;

    /**
     * So viele Produkte kommen in einen Variantenaufruf (Adresslänge, Antwortgrösse).
     */
    private const int VARIANT_PRODUCTS_PER_CALL = 40;

    public function __construct(
        private CachedCatalogClient $catalog,
        private ProductMapper $mapper,
        private bool $listingVariants = false,
    ) {
    }

    /**
     * Holt ein Produkt über seinen Code.
     *
     * Varianten werden nur auf Anforderung nachgeladen — Listen brauchen sie
     * nicht, weil Preis und Verfügbarkeit der Standardvariante mitgeliefert
     * werden.
     *
     * Ein im Shop entferntes Produkt führt zu einer
     * {@see \WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException};
     * wie damit umzugehen ist, entscheidet der Aufrufer (#20).
     */
    public function findByCode(string $code, CatalogCacheContext $context, bool $withVariants = false): Product
    {
        $product = $this->mapper->mapProduct(
            $this->catalog->get(self::PRODUCTS_PATH . '/' . $code, $context),
            $context->currencyCode,
        );

        if (!$withVariants) {
            return $product;
        }

        return $product->withVariants($this->loadVariants($code, $context));
    }

    /**
     * Holt ein Produkt über seinen Slug in der Sprache des Kontexts.
     *
     * Der Slug gehört zur Übersetzung, die Suche ist deshalb sprachgebunden:
     * Ein deutscher Slug wird in englischer Sprache **nicht** gefunden, sondern
     * mit einer {@see \WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException}
     * beantwortet. Das ist erwünscht — eine Seite soll nicht unter der Adresse
     * einer fremden Sprache erscheinen.
     *
     * Achtung: Beim Folgen der Weiterleitung fällt der Query-Parameter
     * `localeCode` weg, weil die Zieladresse keine Query trägt. Wirksam bleibt
     * `Accept-Language` — deshalb ist der Sprachwechsel hier an den Namen der
     * Antwort zu prüfen, nicht am Statuscode.
     */
    public function findBySlug(string $slug, CatalogCacheContext $context, bool $withVariants = false): Product
    {
        $product = $this->mapper->mapProduct(
            $this->catalog->get(self::PRODUCTS_BY_SLUG_PATH . '/' . $slug, $context),
            $context->currencyCode,
        );

        if (!$withVariants) {
            return $product;
        }

        return $product->withVariants($this->loadVariants($product->code, $context));
    }

    /**
     * Kennt die Shop-API den Preisfilter der Produktliste (#12)?
     *
     * Die Antwort steht in `hydra:search`: Nur wenn dort `price[gte]` genannt wird, wirkt der Filter.
     * Ohne ihn übergeht Sylius den Parameter stillschweigend — die Seite würde eine Bedienung anbieten,
     * die nichts tut, und eine falsche Trefferzahl zeigen. Deshalb wird gefragt statt angenommen.
     *
     * Die Abfrage ist ein Zwerg (ein Produkt) und kommt aus dem Katalog-Zwischenspeicher; ein Fehler
     * der Shop-API zählt als „nicht unterstützt", damit die Kategorieseite ohne Preisfeld weiterläuft.
     */
    public function supportsPriceFilter(CatalogCacheContext $context): bool
    {
        try {
            $response = $this->catalog->get(self::PRODUCTS_PATH, $context, ['itemsPerPage' => 1]);
        } catch (SyliusApiException) {
            return false;
        }

        $mapping = \is_array($response['hydra:search'] ?? null) ? ($response['hydra:search']['hydra:mapping'] ?? null) : null;

        if (!\is_array($mapping)) {
            return false;
        }

        foreach ($mapping as $entry) {
            if (\is_array($entry) && 'price[gte]' === ($entry['variable'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Holt eine Seite der Produktliste.
     *
     * @param array<string, scalar|array<int|string, scalar>> $filters zusätzliche Filter der Shop-API,
     *                                                                etwa `productTaxons.taxon.code`
     */
    public function findAll(
        CatalogCacheContext $context,
        int $page = 1,
        int $itemsPerPage = 24,
        array $filters = [],
    ): ProductPage {
        $result = $this->catalog->getCollection(
            self::PRODUCTS_PATH,
            $context,
            \array_merge($filters, ['page' => $page, 'itemsPerPage' => $itemsPerPage]),
        );

        $products = [];

        foreach ($result->items as $item) {
            $products[] = $this->mapper->mapProduct($item, $context->currencyCode);
        }

        return new ProductPage($products, $result->totalItems, $result->nextPage);
    }

    /**
     * Eine Seite der Produktliste für die Anzeige: wie {@see findAll()}, aber mit den
     * Varianten der Produkte, sofern das eingeschaltet ist (`catalog.listing_variants`).
     *
     * Die Varianten werden für **alle** Produkte der Seite zusammen nachgeladen, nicht
     * je Produkt einzeln. Ausgeschaltet verhält sich die Seite wie `findAll()`.
     *
     * @param array<string, scalar|array<int|string, scalar>> $filters
     */
    public function findListingPage(
        CatalogCacheContext $context,
        int $page = 1,
        int $itemsPerPage = 24,
        array $filters = [],
    ): ProductPage {
        $result = $this->findAll($context, $page, $itemsPerPage, $filters);

        if (!$this->listingVariants || [] === $result->products) {
            return $result;
        }

        return new ProductPage(
            $this->attachVariants($result->products, $context),
            $result->totalItems,
            $result->nextPage,
        );
    }

    /**
     * Ergänzt Produkte um ihre Varianten, gesammelt statt je Produkt (#42, #43).
     *
     * Produkte, die ihre Varianten schon tragen, bleiben unverändert.
     *
     * @param list<Product> $products
     *
     * @return list<Product>
     */
    public function attachVariants(array $products, CatalogCacheContext $context): array
    {
        $codes = [];

        foreach ($products as $product) {
            if (!$product->hasLoadedVariants()) {
                $codes[] = $product->code;
            }
        }

        if ([] === $codes) {
            return $products;
        }

        $variantsByProduct = $this->loadVariantsForProducts($codes, $context);
        $result = [];

        foreach ($products as $product) {
            $result[] = $product->hasLoadedVariants()
                ? $product
                : $product->withVariants($variantsByProduct[$product->code] ?? []);
        }

        return $result;
    }

    /**
     * Varianten mehrerer Produkte mit wenigen Aufrufen statt einem je Produkt.
     *
     * Der Filter erwartet die Adressen als **Liste** (`product[]=…`). Eine durch Kommas
     * getrennte Zeichenkette wird von der Shop-API stillschweigend übergangen und
     * liefert sämtliche Varianten des Shops. Reicht eine Seite nicht, wird
     * weitergeblättert, bis die Shop-API kein Ende mehr meldet.
     *
     * @param list<string> $productCodes
     *
     * @return array<string, list<ProductVariant>>
     */
    private function loadVariantsForProducts(array $productCodes, CatalogCacheContext $context): array
    {
        $rawByProduct = [];

        // Grosse Listen in Gruppen, damit die Adresse kurz und eine Antwortseite
        // ausreichend gross bleibt.
        foreach (\array_chunk($productCodes, self::VARIANT_PRODUCTS_PER_CALL) as $group) {
            $this->collectVariants($group, $context, $rawByProduct);
        }

        $variants = [];

        foreach ($rawByProduct as $code => $entries) {
            $variants[(string) $code] = $this->mapper->mapVariants($entries, $context->currencyCode);
        }

        return $variants;
    }

    /**
     * @param list<string>                          $productCodes
     * @param array<string, list<array<mixed>>>     $rawByProduct
     */
    private function collectVariants(array $productCodes, CatalogCacheContext $context, array &$rawByProduct): void
    {
        $iris = \array_map($this->productIri(...), $productCodes);

        for ($page = 1; $page <= self::MAX_VARIANT_PAGES; ++$page) {
            $result = $this->catalog->getCollection(self::VARIANTS_PATH, $context, [
                'product' => $iris,
                'itemsPerPage' => self::VARIANT_BATCH_SIZE,
                'page' => $page,
            ]);

            foreach ($result->items as $item) {
                $code = $this->productCodeFromIri($item['product'] ?? null);

                if ('' !== $code) {
                    $rawByProduct[$code][] = $item;
                }
            }

            if (null === $result->nextPage) {
                break;
            }
        }
    }

    private function productCodeFromIri(mixed $iri): string
    {
        if (!\is_string($iri) || '' === $iri) {
            return '';
        }

        return \substr($iri, (int) \strrpos($iri, '/') + 1);
    }

    /**
     * Die beschreibenden Angaben eines Produkts, etwa Material und Marke.
     *
     * Ein Aufruf genügt: Anders als bei den Auswahlgruppen liefert der Shop
     * hier Name, Wert und Typ bereits übersetzt mit.
     *
     * @return list<ProductAttribute>
     */
    public function findAttributes(string $code, CatalogCacheContext $context): array
    {
        $result = $this->catalog->getCollection(
            self::PRODUCTS_PATH . '/' . $code . '/' . self::ATTRIBUTES_PATH,
            $context,
        );

        return $this->mapper->mapAttributes($result->items);
    }

    /**
     * Lädt alle Varianten eines Produkts in einem einzigen Aufruf.
     *
     * Wichtig: Der Filter erwartet die vollständige Adresse des Produkts. Mit
     * dem blossen Code wird er von der Shop-API **stillschweigend übergangen**
     * und liefert sämtliche Varianten des Shops — ein Fehler, der sich nur an
     * der Menge der Daten bemerkbar macht.
     *
     * @return list<ProductVariant>
     */
    public function loadVariants(string $productCode, CatalogCacheContext $context): array
    {
        $result = $this->catalog->getCollection(self::VARIANTS_PATH, $context, [
            'product' => $this->productIri($productCode),
            // Ein Produkt mit mehr als 100 Varianten ist unwahrscheinlich; die
            // Grenze verhindert, dass eine Fehlkonfiguration den Shop leerliest.
            'itemsPerPage' => 100,
        ]);

        return $this->mapper->mapVariants($result->items, $context->currencyCode);
    }

    private function productIri(string $productCode): string
    {
        return '/api/v2/shop/' . self::PRODUCTS_PATH . '/' . $productCode;
    }
}
