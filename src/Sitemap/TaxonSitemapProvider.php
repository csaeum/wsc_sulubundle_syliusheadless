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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;

/**
 * Meldet alle indexierbaren Kategorieseiten an die Sitemap (#23).
 *
 * Gemeint ist immer die **unveränderte** Ansicht einer Kategorie — dieselbe
 * Ebene, die {@see RobotsResolver::forListing()} mit `$narrowed = false`
 * entscheidet. Eine gefilterte oder umsortierte Ansicht ist grundsätzlich
 * `noindex,follow` (#22) und bekommt deshalb nie einen eigenen Eintrag; sonst
 * stünde dieselbe Kategorie mehrfach in der Sitemap.
 *
 * Der ganze Kategoriebaum eines Kontexts entsteht über
 * {@see TaxonRepository::findTree()} ohnehin in einem Zug — die Shop-API
 * kennt keinen Weg, nur einen Ausschnitt davon zu laden. "Blättern" bedeutet
 * hier deshalb: den vollständigen, bereits geladenen Baum in Stücke von
 * {@see SitemapProviderInterface::PAGE_SIZE} zu schneiden, nicht weniger zu
 * laden. Bei einer Kategoriestruktur in der Grössenordnung üblicher Shops ist
 * das unbedenklich — anders als beim Produktbestand in
 * {@see ProductSitemapProvider}.
 *
 * Nicht extends readonly: siehe {@see ProductSitemapProvider}.
 *
 * Die Adresse entsteht über {@see ShopAbsoluteUrlResolver}, aus demselben
 * Grund wie in {@see ProductSitemapProvider}.
 */
final class TaxonSitemapProvider extends AbstractSitemapProvider
{
    public const string ALIAS = 'wsc_sylius_taxons';

    public function __construct(
        private readonly SitemapWebspaceResolver $webspaces,
        private readonly ShopContextResolver $contextResolver,
        private readonly TaxonRepository $taxons,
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
        $entries = $this->allTaxons($host);
        $slice = \array_slice($entries, ($page - 1) * $this->pageSize, $this->pageSize);

        $urls = [];
        $globalDefaults = [];

        foreach ($slice as $entry) {
            $webspaceKey = $entry['webspaceKey'];
            $globalDefaults[$webspaceKey] ??= $this->routeConfig->robotsDefault($webspaceKey);
            $directive = $this->robots->forListing(false, $globalDefaults[$webspaceKey]);

            if (!$directive->isIndexable()) {
                continue;
            }

            $loc = $this->urls->resolve(
                ShopResourceType::Taxon,
                $entry['taxon']->slug,
                $webspaceKey,
                $entry['suluLocale'],
                $host,
                $scheme,
            );

            if (null === $loc) {
                // Kein Portal für diese Kombination — Fehlkonfiguration, kein
                // Grund, die ganze Seite der Sitemap abzubrechen.
                continue;
            }

            $urls[] = new SitemapUrl($loc, $entry['suluLocale'], null);
        }

        return $urls;
    }

    /**
     * @param string $scheme
     * @param string $host
     */
    public function getMaxPage($scheme, $host): int
    {
        $total = \count($this->allTaxons($host));

        if (0 === $total && [] === $this->webspaces->resolve($host)) {
            return 0;
        }

        return \max(1, (int) \ceil($total / $this->pageSize));
    }

    public function getAlias(): string
    {
        return self::ALIAS;
    }

    /**
     * Der gesamte Kategoriebaum aller passenden Webspaces und Sprachen, als
     * flache Liste in fester Reihenfolge — die Grundlage, aus der {@see build()}
     * nur seine Seite ausschneidet.
     *
     * @return list<array{webspaceKey: string, suluLocale: string, taxon: Taxon}>
     */
    private function allTaxons(string $host): array
    {
        $entries = [];

        foreach ($this->webspaces->resolve($host) as $tuple) {
            $context = $this->contextResolver->resolveForLocale($tuple['suluLocale'], $tuple['webspaceKey']);

            foreach ($this->taxons->findTree($context) as $root) {
                foreach ($root->flatten() as $taxon) {
                    $entries[] = [
                        'webspaceKey' => $tuple['webspaceKey'],
                        'suluLocale' => $tuple['suluLocale'],
                        'taxon' => $taxon,
                    ];
                }
            }
        }

        return $entries;
    }
}
