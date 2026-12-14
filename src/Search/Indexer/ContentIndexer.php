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

use Sulu\Article\Domain\Model\ArticleDimensionContentInterface;
use Sulu\Article\Domain\Model\ArticleInterface;
use Sulu\Article\Domain\Repository\ArticleRepositoryInterface;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Page\Domain\Model\PageDimensionContentInterface;
use Sulu\Page\Domain\Model\PageInterface;
use Sulu\Page\Domain\Repository\PageRepositoryInterface;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ContentDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;

/**
 * Schreibt die Sulu-Inhalte — Seiten und Artikel — in denselben Index wie die
 * Produkte.
 *
 * Aufgenommen wird nur, was öffentlich auffindbar sein soll: der Stand `live`
 * und keine Seite mit `seoNoIndex`. Wer im Admin „nicht indexieren" setzt,
 * meint die Suche; dass das für Suchmaschinen gilt, aber nicht für die eigene
 * Sitesuche, würde niemand erwarten. `seoHideInSitemap` bleibt dagegen
 * unbeachtet — das ist eine Aussage über die Sitemap.
 *
 * Artikel sind **optional**: Fehlt das Article-Bundle im Projekt, indexiert der
 * Lauf nur Seiten, statt beim Start zu scheitern.
 */
final readonly class ContentIndexer
{
    public function __construct(
        private PageRepositoryInterface $pages,
        private ContentManagerInterface $contentManager,
        private ContentDocumentFactory $documents,
        private OpenSearchClient $client,
        private ?ArticleRepositoryInterface $articles = null,
        private int $itemsPerPage = 50,
        private int $batchSize = 50,
    ) {
    }

    /**
     * @param \Closure(int): void|null $onProgress Zahl der bisher geschriebenen Dokumente
     *
     * @return int Zahl der geschriebenen Dokumente
     */
    public function index(string $index, SearchTarget $target, ?\Closure $onProgress = null): int
    {
        $indexedAt = new \DateTimeImmutable();
        $written = 0;
        $batch = [];

        foreach ($this->documentsFor($target, $indexedAt) as $id => $document) {
            $batch[$id] = $document;

            if (\count($batch) >= $this->batchSize) {
                $written += $this->client->bulkIndex($index, $batch);
                $batch = [];
                $onProgress?->__invoke($written);
            }
        }

        if ([] !== $batch) {
            $written += $this->client->bulkIndex($index, $batch);
            $onProgress?->__invoke($written);
        }

        $this->client->refresh($index);

        return $written;
    }

    /**
     * Das Dokument einer einzelnen Seite — für die Aktualisierung aus einem
     * Ereignis (#58, Schritt 5).
     *
     * **Die Seite wird ausdrücklich neu geladen**, statt die Entität aus dem
     * Ereignis zu benutzen: Ohne die Select-Gruppe der Website fehlt ihr die
     * Route, und das Dokument hätte keine Adresse. Beim Ausprobieren
     * verschwand die Seite dadurch lautlos aus dem Index, statt aktualisiert
     * zu werden.
     *
     * Gibt null zurück, wenn die Seite nicht (mehr) in den Index gehört: nicht
     * veröffentlicht, `seoNoIndex` oder ohne Route.
     *
     * @return array<string, mixed>|null
     */
    public function documentForPage(string $uuid, SearchTarget $target, ?\DateTimeImmutable $indexedAt = null): ?array
    {
        $page = $this->pages->findOneBy(
            [
                'uuid' => $uuid,
                'locale' => $target->suluLocale,
                'stage' => DimensionContentInterface::STAGE_LIVE,
            ],
            [PageRepositoryInterface::GROUP_SELECT_PAGE_WEBSITE => true],
        );

        if (null === $page) {
            return null;
        }

        return $this->documentFor(
            DocumentType::Page,
            $uuid,
            $this->resolvePage($page, $target),
            $indexedAt ?? new \DateTimeImmutable(),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function documentForArticle(string $uuid, SearchTarget $target, ?\DateTimeImmutable $indexedAt = null): ?array
    {
        $article = $this->articles?->findOneBy(
            [
                'uuid' => $uuid,
                'locale' => $target->suluLocale,
                'stage' => DimensionContentInterface::STAGE_LIVE,
            ],
            [ArticleRepositoryInterface::GROUP_SELECT_ARTICLE_WEBSITE => true],
        );

        if (null === $article) {
            return null;
        }

        $content = $this->resolveArticle($article, $target);

        if (!$this->belongsToWebspace($content, $target)) {
            return null;
        }

        return $this->documentFor(
            DocumentType::Article,
            $uuid,
            $content,
            $indexedAt ?? new \DateTimeImmutable(),
        );
    }

    /**
     * Alle Dokumente dieses Ziels, Seiten zuerst.
     *
     * @return \Generator<string, array<string, mixed>>
     */
    private function documentsFor(SearchTarget $target, \DateTimeImmutable $indexedAt): \Generator
    {
        foreach ($this->livePages($target) as $page) {
            $document = $this->documentFor(
                DocumentType::Page,
                $page->getUuid(),
                $this->resolvePage($page, $target),
                $indexedAt,
            );

            if (null !== $document) {
                yield $this->documents->documentId(DocumentType::Page, $page->getUuid()) => $document;
            }
        }

        foreach ($this->liveArticles($target) as $article) {
            $content = $this->resolveArticle($article, $target);

            if (!$this->belongsToWebspace($content, $target)) {
                continue;
            }

            $document = $this->documentFor(DocumentType::Article, $article->getUuid(), $content, $indexedAt);

            if (null !== $document) {
                yield $this->documents->documentId(DocumentType::Article, $article->getUuid()) => $document;
            }
        }
    }

    /**
     * Das Dokument zu einem Inhalt — oder null, wenn er nicht hineingehört.
     *
     * @return array<string, mixed>|null
     */
    private function documentFor(
        DocumentType $type,
        string $uuid,
        PageDimensionContentInterface|ArticleDimensionContentInterface $content,
        \DateTimeImmutable $indexedAt,
    ): ?array {
        if ($content->getSeoNoIndex()) {
            return null;
        }

        $document = $this->documents->create($type, $uuid, $content, $indexedAt);

        // Ohne Slug gäbe es einen Treffer, den niemand anklicken kann.
        return '' !== $document['slug'] ? $document : null;
    }

    /**
     * Die veröffentlichten Seiten dieses Webspace, seitenweise.
     *
     * @return \Generator<PageInterface>
     */
    private function livePages(SearchTarget $target): \Generator
    {
        $page = 1;

        do {
            $loaded = 0;

            foreach ($this->findPages($target, $page) as $entity) {
                ++$loaded;

                yield $entity;
            }

            ++$page;
        } while ($loaded === $this->itemsPerPage);
    }

    /**
     * @return iterable<PageInterface>
     */
    private function findPages(SearchTarget $target, int $page): iterable
    {
        // `webspaceKey` wertet das Repository aus (siehe `createQueryBuilder()`
        // in `Sulu\Page\Infrastructure\Doctrine\Repository\PageRepository`);
        // der Docblock von `findBy()` im Interface führt ihn nicht auf. Ohne
        // diesen Filter müssten alle Seiten aller Webspaces geladen und die
        // Hälfte wieder verworfen werden.
        return $this->pages->findBy(
            [
                'locale' => $target->suluLocale,
                'stage' => DimensionContentInterface::STAGE_LIVE,
                'webspaceKey' => $target->webspaceKey,
                'page' => $page,
                'limit' => $this->itemsPerPage,
            ],
            [],
            // Ohne diese Gruppe sind die Dimensionen nicht mitgeladen, und
            // `ContentManager::resolve()` bricht im Debug-Modus ab ("Dimension
            // contents must be eager-loaded"). Im Betrieb lädt es still nach —
            // eine Abfrage je Seite.
            [PageRepositoryInterface::GROUP_SELECT_PAGE_WEBSITE => true],
        );
    }

    /**
     * Die veröffentlichten Artikel, seitenweise — sofern es Artikel gibt.
     *
     * @return \Generator<ArticleInterface>
     */
    private function liveArticles(SearchTarget $target): \Generator
    {
        if (null === $this->articles) {
            return;
        }

        $page = 1;

        do {
            $loaded = 0;

            foreach ($this->articles->findBy(
                [
                    'locale' => $target->suluLocale,
                    'stage' => DimensionContentInterface::STAGE_LIVE,
                    'page' => $page,
                    'limit' => $this->itemsPerPage,
                ],
                [],
                [ArticleRepositoryInterface::GROUP_SELECT_ARTICLE_WEBSITE => true],
            ) as $entity) {
                ++$loaded;

                yield $entity;
            }

            ++$page;
        } while ($loaded === $this->itemsPerPage);
    }

    /**
     * Gehört dieser Artikel in den Index dieses Webspace?
     *
     * Artikel kennen anders als Seiten keinen Webspace-Filter im Repository;
     * sie tragen ihn am Inhalt. Ist keiner gesetzt, gilt der Artikel überall —
     * so führt Sulu es selbst.
     */
    private function belongsToWebspace(ArticleDimensionContentInterface $content, SearchTarget $target): bool
    {
        $mainWebspace = $content->getMainWebspace();

        return null === $mainWebspace || $mainWebspace === $target->webspaceKey;
    }

    /**
     * Der veröffentlichte Inhalt einer Seite in der Sprache des Ziels.
     *
     * Der genaue Typ ergibt sich aus Sulus Inhaltsmodell: `PageInterface`
     * bindet seine Dimension fest an `PageDimensionContentInterface`, eine
     * eigene Prüfung wäre also nur Zierde.
     */
    private function resolvePage(PageInterface $page, SearchTarget $target): PageDimensionContentInterface
    {
        return $this->contentManager->resolve($page, $this->dimensionAttributes($target));
    }

    private function resolveArticle(
        ArticleInterface $article,
        SearchTarget $target,
    ): ArticleDimensionContentInterface {
        return $this->contentManager->resolve($article, $this->dimensionAttributes($target));
    }

    /**
     * @return array<string, string>
     */
    private function dimensionAttributes(SearchTarget $target): array
    {
        return [
            'locale' => $target->suluLocale,
            'stage' => DimensionContentInterface::STAGE_LIVE,
        ];
    }
}
