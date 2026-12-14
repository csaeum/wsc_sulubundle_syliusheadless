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
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ProductDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;

/**
 * Schreibt alle Produkte des Shops in einen Index.
 *
 * Geschrieben wird in einen **ausdrücklich genannten** Index, nie in den Alias:
 * Der Aufrufer legt ihn vorher an und schaltet ihn erst nach dem Lauf scharf.
 * Bricht der Lauf ab, bleibt die Suche unverändert auf dem alten Stand, statt
 * auf einem halb gefüllten Index zu stehen.
 *
 * Die Texte stammen sämtlich aus der Listenantwort der Shop-API — `name`,
 * `slug`, `description`, `shortDescription` und `images` stehen dort bereits
 * drin. Ein Zusatzaufruf je Produkt ist deshalb nicht nötig.
 */
final readonly class ProductIndexer
{
    public function __construct(
        private ProductRepository $products,
        private TaxonNameResolver $categories,
        private ProductDocumentFactory $documents,
        private OpenSearchClient $client,
        private int $itemsPerPage = 50,
        private int $batchSize = 50,
    ) {
    }

    /**
     * Schreibt einzelne Produkte in einen bestehenden Index.
     *
     * Für die Meldung des Shops (#58, Schritt 5): Es kommen nur die Codes, die
     * sich geändert haben. Die Kategoriezuordnung wird trotzdem einmal komplett
     * geholt — sie ist der einzige Weg, an die Kategorienamen zu kommen, und
     * der Sender bündelt seine Meldungen.
     *
     * @param list<string> $codes
     *
     * @return list<string> Codes, die der Shop nicht mehr kennt
     */
    public function indexCodes(string $index, CatalogCacheContext $context, array $codes): array
    {
        if ([] === $codes) {
            return [];
        }

        $categoryNames = $this->categories->resolve($context);
        $indexedAt = new \DateTimeImmutable();
        $documents = [];
        $missing = [];

        foreach ($codes as $code) {
            try {
                $product = $this->products->findByCode($code, $context);
            } catch (SyliusApiNotFoundException) {
                // Im Shop entfernt: Der Aufrufer räumt das Dokument weg.
                $missing[] = $code;

                continue;
            }

            $documents[$this->documents->documentId($product)] = $this->documents->create(
                $product,
                $categoryNames[$product->code] ?? [],
                $indexedAt,
            );
        }

        if ([] !== $documents) {
            $this->client->bulkIndex($index, $documents);
            $this->client->refresh($index);
        }

        return $missing;
    }

    /**
     * @param \Closure(int, int): void|null $onProgress Zahl der geschriebenen Dokumente und Gesamtzahl
     *
     * @return int Zahl der geschriebenen Dokumente
     */
    public function index(string $index, CatalogCacheContext $context, ?\Closure $onProgress = null): int
    {
        // Einmal vorab: Ohne diese Zuordnung bräuchte jedes Produkt eigene
        // Aufrufe für seine Kategorien.
        $categoryNames = $this->categories->resolve($context);
        $indexedAt = new \DateTimeImmutable();

        $written = 0;
        $total = 0;
        $batch = [];
        $page = 1;

        do {
            $result = $this->products->findAll($context, $page, $this->itemsPerPage);
            $total = $result->totalItems;

            foreach ($result->products as $product) {
                $batch[$this->documents->documentId($product)] = $this->documents->create(
                    $product,
                    $categoryNames[$product->code] ?? [],
                    $indexedAt,
                );

                if (\count($batch) >= $this->batchSize) {
                    $written += $this->client->bulkIndex($index, $batch);
                    $batch = [];
                    $onProgress?->__invoke($written, $total);
                }
            }

            $page = $result->nextPage;
        } while (null !== $page);

        if ([] !== $batch) {
            $written += $this->client->bulkIndex($index, $batch);
            $onProgress?->__invoke($written, $total);
        }

        // Ohne dieses Auffrischen fände eine Prüfung unmittelbar nach dem Lauf
        // nichts — OpenSearch macht Geschriebenes sonst erst verzögert sichtbar.
        $this->client->refresh($index);

        return $written;
    }
}
