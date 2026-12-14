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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;

/**
 * Liest die Kategoriestruktur des Shops und liefert sie als Baum.
 *
 * Die Shop-API kennt keinen Aufruf, der den ganzen Baum auf einmal liefert:
 * `/taxons` gibt nur die obersten Kategorien zurück, alles Weitere hängt als
 * Adresse daran. Der Baum entsteht deshalb durch Nachladen — vertretbar, weil
 * die Kategoriestruktur selten wechselt und über den Zwischenspeicher läuft.
 */
final readonly class TaxonRepository
{
    private const string TAXONS_PATH = 'taxons';

    /**
     * Auflösung eines Kategorie-Slugs. Der Slug ist hierarchisch und enthält
     * Schrägstriche (`t-shirts/men`); der Shop antwortet mit einer
     * Weiterleitung auf `taxons/{code}`.
     */
    private const string TAXONS_BY_SLUG_PATH = 'taxons-by-slug';

    /**
     * Ebenen, die {@see findTree()} ohne ausdrückliche Angabe lädt.
     *
     * Drei Ebenen decken übliche Shops ab. Die Grenze ist nicht nur eine Frage
     * der Menge: Sie sorgt dafür, dass der Aufbau auch dann endet, wenn die
     * Daten wider Erwarten im Kreis verweisen.
     */
    private const int DEFAULT_MAX_DEPTH = 3;

    /**
     * Obergrenze für eine Seite der obersten Kategorien. Mehr als 100
     * Hauptkategorien wären ungewöhnlich; die Grenze verhindert, dass eine
     * Fehlkonfiguration den Shop seitenweise leerliest.
     */
    private const int ROOT_ITEMS_PER_PAGE = 100;

    public function __construct(
        private CachedCatalogClient $catalog,
        private TaxonMapper $mapper,
    ) {
    }

    /**
     * Die obersten Kategorien, ohne Unterbau.
     *
     * @return list<Taxon>
     */
    public function findRootTaxons(CatalogCacheContext $context): array
    {
        $result = $this->catalog->getCollection(self::TAXONS_PATH, $context, [
            'itemsPerPage' => self::ROOT_ITEMS_PER_PAGE,
        ]);

        return $this->mapper->mapTaxons($result->items);
    }

    /**
     * Eine einzelne Kategorie über ihren Code.
     *
     * Eine im Shop entfernte Kategorie führt zu einer
     * {@see \WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException};
     * wie damit umzugehen ist, entscheidet der Aufrufer (#20).
     */
    public function findByCode(string $code, CatalogCacheContext $context): Taxon
    {
        return $this->mapper->mapTaxon(
            $this->catalog->get(self::TAXONS_PATH . '/' . $code, $context),
        );
    }

    /**
     * Eine einzelne Kategorie über ihren Slug in der Sprache des Kontexts.
     *
     * Wie bei den Produkten ist die Suche sprachgebunden. Bei Kategorien ist
     * das doppelt wichtig: Hier unterscheiden sich die Slugs je Sprache
     * tatsächlich, während Produktnamen in den Beispieldaten gleich lauten.
     */
    public function findBySlug(string $slug, CatalogCacheContext $context): Taxon
    {
        return $this->mapper->mapTaxon(
            $this->catalog->get(self::TAXONS_BY_SLUG_PATH . '/' . \ltrim($slug, '/'), $context),
        );
    }

    /**
     * Die unmittelbaren Unterkategorien, einzeln nachgeladen.
     *
     * Die Shop-API nennt sie am Elternteil nur als Adressen; für Name und Slug
     * braucht es je einen Aufruf. Über den Zwischenspeicher fällt das nur beim
     * ersten Mal an — und eine Kategorie mit Dutzenden direkten Kindern wäre
     * ohnehin ein Pflegeproblem, kein technisches.
     *
     * @return list<Taxon>
     */
    public function findChildren(Taxon $taxon, CatalogCacheContext $context): array
    {
        $children = [];

        foreach ($taxon->childCodes as $childCode) {
            $children[] = $this->findByCode($childCode, $context);
        }

        return $children;
    }

    /**
     * Der Kategoriebaum bis zur angegebenen Tiefe.
     *
     * Tiefe 1 sind die obersten Kategorien; bei jeder weiteren Ebene kommen
     * deren Kinder dazu. Was jenseits der Grenze liegt, bleibt ungeladen und
     * ist am Baum als solches erkennbar ({@see Taxon::hasLoadedChildren()}).
     *
     * @return list<Taxon>
     */
    public function findTree(CatalogCacheContext $context, int $maxDepth = self::DEFAULT_MAX_DEPTH): array
    {
        $tree = [];

        foreach ($this->findRootTaxons($context) as $root) {
            $tree[] = $this->loadBranch($root, $context, $maxDepth, []);
        }

        return $tree;
    }

    /**
     * Lädt den Unterbau einer Kategorie, solange Tiefe übrig ist.
     *
     * @param list<string> $ancestorCodes Codes auf dem Weg hierher
     */
    private function loadBranch(
        Taxon $taxon,
        CatalogCacheContext $context,
        int $remainingDepth,
        array $ancestorCodes,
    ): Taxon {
        if ($remainingDepth <= 1) {
            // Grenze erreicht: Die Kinder bleiben bewusst ungeladen, statt als
            // leere Liste zu erscheinen und damit zu behaupten, es gebe keine.
            return $taxon;
        }

        if (!$taxon->hasChildren()) {
            return $taxon->withChildren([]);
        }

        $ancestorCodes[] = $taxon->code;
        $children = [];

        foreach ($taxon->childCodes as $childCode) {
            // Ein Kind, das schon auf dem Weg hierher lag, würde den Aufbau im
            // Kreis führen. In gepflegten Daten kommt das nicht vor; die
            // Tiefengrenze fängt es ohnehin ab, hier endet es sofort.
            if (\in_array($childCode, $ancestorCodes, true)) {
                continue;
            }

            $children[] = $this->loadBranch(
                $this->findByCode($childCode, $context),
                $context,
                $remainingDepth - 1,
                $ancestorCodes,
            );
        }

        return $taxon->withChildren($children);
    }
}
