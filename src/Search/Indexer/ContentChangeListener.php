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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sulu\Article\Domain\Event\ArticleRemovedEvent;
use Sulu\Article\Domain\Event\ArticleTranslationRemovedEvent;
use Sulu\Article\Domain\Event\ArticleWorkflowTransitionAppliedEvent;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Page\Domain\Event\PageRemovedEvent;
use Sulu\Page\Domain\Event\PageTranslationRemovedEvent;
use Sulu\Page\Domain\Event\PageWorkflowTransitionAppliedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;

/**
 * Hält die Sulu-Inhalte im Suchindex aktuell, sobald sich etwas ändert.
 *
 * Gelauscht wird auf die Ereignisse, die den **veröffentlichten** Stand
 * betreffen: die Workflow-Übergänge `publish` und `unpublish` sowie das Löschen
 * von Inhalten und Übersetzungen. Eine Änderung am Entwurf löst nichts aus — im
 * Index steht nur, was veröffentlicht ist.
 *
 * Was hier geschieht, darf den redaktionellen Betrieb nie aufhalten: Fehler
 * werden protokolliert, nicht weitergereicht. Der nächste Voll-Neuaufbau
 * (`wsc:sylius:search:reindex`) holt alles nach, was ein Ereignis verpasst hat —
 * und er bleibt deshalb auch bei laufender Ereignissteuerung das Sicherheitsnetz.
 */
final readonly class ContentChangeListener
{
    public function __construct(
        private ContentIndexer $indexer,
        private DocumentWriter $writer,
        private bool $enabled = true,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[AsEventListener]
    public function onPageWorkflowTransition(PageWorkflowTransitionAppliedEvent $event): void
    {
        $locale = $event->getResourceLocale();

        if (!$this->enabled || null === $locale) {
            return;
        }

        $page = $event->getPage();

        foreach ($this->writer->targetsFor($locale, $page->getWebspaceKey()) as $target) {
            match ($event->getWorkflowTransitionName()) {
                WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH => $this->publishPage($target, $event),
                WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH => $this->writer->remove(
                    $target,
                    DocumentType::Page->documentId($page->getUuid()),
                ),
                default => null,
            };
        }
    }

    #[AsEventListener]
    public function onPageTranslationRemoved(PageTranslationRemovedEvent $event): void
    {
        $this->removeEverywhere(
            DocumentType::Page->documentId($event->getPage()->getUuid()),
            $event->getResourceLocale(),
            $event->getPage()->getWebspaceKey(),
        );
    }

    #[AsEventListener]
    public function onPageRemoved(PageRemovedEvent $event): void
    {
        // Ohne Sprachangabe: Die Seite ist in allen Sprachen weg.
        $this->removeEverywhere(
            DocumentType::Page->documentId($event->getResourceId()),
            null,
            $event->getResourceWebspaceKey(),
        );
    }

    #[AsEventListener]
    public function onArticleWorkflowTransition(ArticleWorkflowTransitionAppliedEvent $event): void
    {
        $locale = $event->getResourceLocale();

        if (!$this->enabled || null === $locale) {
            return;
        }

        $article = $event->getArticle();

        // Artikel kennen keinen Webspace-Filter; das Ziel entscheidet der
        // Inhalt selbst, deshalb hier alle Webspaces dieser Sprache.
        foreach ($this->writer->targetsFor($locale) as $target) {
            match ($event->getWorkflowTransitionName()) {
                WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH => $this->publishArticle($target, $event),
                WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH => $this->writer->remove(
                    $target,
                    DocumentType::Article->documentId($article->getUuid()),
                ),
                default => null,
            };
        }
    }

    #[AsEventListener]
    public function onArticleTranslationRemoved(ArticleTranslationRemovedEvent $event): void
    {
        $this->removeEverywhere(
            DocumentType::Article->documentId($event->getArticle()->getUuid()),
            $event->getResourceLocale(),
        );
    }

    #[AsEventListener]
    public function onArticleRemoved(ArticleRemovedEvent $event): void
    {
        $this->removeEverywhere(DocumentType::Article->documentId($event->getResourceId()), null);
    }

    private function publishPage(SearchTarget $target, PageWorkflowTransitionAppliedEvent $event): void
    {
        $page = $event->getPage();
        $id = DocumentType::Page->documentId($page->getUuid());

        try {
            $document = $this->indexer->documentForPage($page->getUuid(), $target);
        } catch (\Throwable $exception) {
            $this->logFailure($id, $target, $exception);

            return;
        }

        // Kein Dokument heisst: gehört nicht mehr hinein (etwa `seoNoIndex`).
        // Ein zuvor vorhandener Eintrag muss dann weg.
        null !== $document
            ? $this->writer->write($target, $id, $document)
            : $this->writer->remove($target, $id);
    }

    private function publishArticle(SearchTarget $target, ArticleWorkflowTransitionAppliedEvent $event): void
    {
        $article = $event->getArticle();
        $id = DocumentType::Article->documentId($article->getUuid());

        try {
            $document = $this->indexer->documentForArticle($article->getUuid(), $target);
        } catch (\Throwable $exception) {
            $this->logFailure($id, $target, $exception);

            return;
        }

        null !== $document
            ? $this->writer->write($target, $id, $document)
            : $this->writer->remove($target, $id);
    }

    private function removeEverywhere(string $id, ?string $locale, ?string $webspaceKey = null): void
    {
        if (!$this->enabled) {
            return;
        }

        foreach ($this->writer->targetsFor($locale, $webspaceKey) as $target) {
            $this->writer->remove($target, $id);
        }
    }

    private function logFailure(string $id, SearchTarget $target, \Throwable $exception): void
    {
        // Auch ein unerwarteter Fehler beim Auflösen des Inhalts darf das
        // Veröffentlichen nicht kippen.
        $this->logger->error('Suchindex: {dokument} für {ziel} nicht aktualisiert: {grund}', [
            'dokument' => $id,
            'ziel' => $target->describe(),
            'grund' => $exception->getMessage(),
        ]);
    }
}
