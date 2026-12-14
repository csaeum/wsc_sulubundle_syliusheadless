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

namespace WSC\SuluSyliusHeadlessBundle\Sitemap;

use Sulu\Bundle\WebsiteBundle\Sitemap\AbstractSitemapProvider;
use Sulu\Bundle\WebsiteBundle\Sitemap\SitemapProviderInterface;
use Sulu\Bundle\WebsiteBundle\Sitemap\SitemapUrl;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;

/**
 * Meldet alle indexierbaren Produktseiten an die Sitemap (#23).
 *
 * Ein Produkt zählt hier immer als **Hauptartikel** — dieselbe Ebene, die
 * {@see RobotsResolver::forProduct()} für die Produktseite selbst
 * entscheidet, nicht die einer einzelnen Ausführung. Eine Ausführung ist keine
 * eigenständige Seite mit eigenem Inhalt (#21) und bekommt deshalb auch keinen
 * eigenen Sitemap-Eintrag.
 *
 * **Echte** Blätterung: Anders als Sulus eigene Anbieter (`PagesSitemapProvider`,
 * `ArticlesSitemapProvider`), die stets den ganzen Bestand laden, holt dieser
 * Anbieter über die Shop-API nur die Produkte, die die angefragte Seite
 * tatsächlich braucht. Das Robots-Attribut eines Produkts kostet dabei einen
 * Zusatzaufruf pro Produkt — vertretbar, weil er über den Katalog-Zwischenspeicher
 * läuft und nur einmal pro Zwischenspeicher-Lebensdauer wirklich anfällt.
 *
 * Nicht extends readonly: {@see AbstractSitemapProvider} aus Sulu ist selbst
 * keine `readonly`-Klasse, PHP verbietet das Mischen. Unveränderlich bleiben
 * die Abhängigkeiten trotzdem — jede einzeln als `readonly` markiert.
 *
 * Die Adresse entsteht über {@see ShopAbsoluteUrlResolver}: Der Anbieter
 * durchläuft für einen mehrsprachigen Webspace mehrere Sprachen desselben
 * Hosts (#23), und nur Sulus eigene Portalauflösung kennt das Sprachpräfix
 * jeder einzelnen — eine reine Zeichenkette wie bei einsprachigen Webspaces
 * würde dieselbe Adresse für jede Sprache liefern.
 */
final class ProductSitemapProvider extends AbstractSitemapProvider
{
    public const string ALIAS = 'wsc_sylius_products';

    /**
     * Blockgrösse gegen die Shop-API. Grösser als die Voreinstellung von
     * {@see ProductRepository::findAll()}, aus demselben Grund wie beim
     * Such-Indexierer: ein Aufruf soll spürbar mehr als eine Handvoll
     * Produkte bringen.
     */
    private const int ITEMS_PER_API_PAGE = 50;

    public function __construct(
        private readonly SitemapWebspaceResolver $webspaces,
        private readonly ShopContextResolver $contextResolver,
        private readonly ProductRepository $products,
        private readonly ShopRouteConfig $routeConfig,
        private readonly RobotsResolver $robots,
        private readonly ShopAbsoluteUrlResolver $urls,
        private readonly int $pageSize = SitemapProviderInterface::PAGE_SIZE,
    ) {
    }

    /**
     * @param int    $page
     * @param string $scheme
     * @param string $host
     *
     * @return list<SitemapUrl>
     */
    public function build($page, $scheme, $host): array
    {
        $tuples = $this->webspaces->resolve($host);

        if ([] === $tuples) {
            return [];
        }

        $start = ($page - 1) * $this->pageSize;
        $end = $start + $this->pageSize;

        $urls = [];
        $offset = 0;

        foreach ($tuples as $tuple) {
            $webspaceKey = $tuple['webspaceKey'];
            $suluLocale = $tuple['suluLocale'];
            $context = $this->contextResolver->resolveForLocale($suluLocale, $webspaceKey);
            $globalDefault = $this->routeConfig->robotsDefault($webspaceKey);

            $tupleTotal = $this->products->findAll($context, 1, 1)->totalItems;
            $localStart = \max(0, $start - $offset);
            $localEnd = \min($tupleTotal, $end - $offset);

            if ($localStart < $localEnd) {
                foreach ($this->productsBetween($context, $localStart, $localEnd) as $product) {
                    $override = $this->robots->overrideFromAttributes(
                        $this->products->findAttributes($product->code, $context),
                    );
                    $directive = $this->robots->forProduct($override, $globalDefault);

                    if (!$directive->isIndexable()) {
                        continue;
                    }

                    $loc = $this->urls->resolve(ShopResourceType::Product, $product->slug, $webspaceKey, $suluLocale, $host, $scheme);

                    if (null === $loc) {
                        // Kein Portal für diese Kombination aus Webspace, Sprache
                        // und Host — Fehlkonfiguration, kein Grund, die ganze
                        // Seite der Sitemap abzubrechen.
                        continue;
                    }

                    $urls[] = new SitemapUrl($loc, $suluLocale, null);
                }
            }

            $offset += $tupleTotal;
        }

        return $urls;
    }

    /**
     * @param string $scheme
     * @param string $host
     */
    public function getMaxPage($scheme, $host): int
    {
        $tuples = $this->webspaces->resolve($host);

        if ([] === $tuples) {
            return 0;
        }

        $total = 0;

        foreach ($tuples as $tuple) {
            $context = $this->contextResolver->resolveForLocale($tuple['suluLocale'], $tuple['webspaceKey']);
            $total += $this->products->findAll($context, 1, 1)->totalItems;
        }

        return \max(1, (int) \ceil($total / $this->pageSize));
    }

    public function getAlias(): string
    {
        return self::ALIAS;
    }

    /**
     * Holt nur die Produkte im Bereich `[$localStart, $localEnd)` der Liste
     * dieses Kontexts — nicht mehr, egal wie gross der restliche Katalog ist.
     *
     * @return iterable<Product>
     */
    private function productsBetween(
        CatalogCacheContext $context,
        int $localStart,
        int $localEnd,
    ): iterable {
        $apiPage = \intdiv($localStart, self::ITEMS_PER_API_PAGE) + 1;

        do {
            $result = $this->products->findAll($context, $apiPage, self::ITEMS_PER_API_PAGE);

            foreach ($result->products as $index => $product) {
                $ordinal = ($apiPage - 1) * self::ITEMS_PER_API_PAGE + $index;

                if ($ordinal < $localStart) {
                    continue;
                }

                if ($ordinal >= $localEnd) {
                    return;
                }

                yield $product;
            }

            $apiPage = $result->nextPage;
        } while (null !== $apiPage && ($apiPage - 1) * self::ITEMS_PER_API_PAGE < $localEnd);
    }
}
