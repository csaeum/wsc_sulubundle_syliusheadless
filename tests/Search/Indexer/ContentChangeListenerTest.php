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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search\Indexer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Domain\Model\ContentRichEntityInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Page\Domain\Event\PageRemovedEvent;
use Sulu\Page\Domain\Event\PageTranslationRemovedEvent;
use Sulu\Page\Domain\Event\PageWorkflowTransitionAppliedEvent;
use Sulu\Page\Domain\Model\PageDimensionContentInterface;
use Sulu\Page\Domain\Model\PageInterface;
use Sulu\Page\Domain\Repository\PageRepositoryInterface;
use Sulu\Route\Domain\Model\Route;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ContentDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ContentChangeListener;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ContentIndexer;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\DocumentWriter;
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTargets;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;

/**
 * Prüft die laufende Aktualisierung aus Sulus Ereignissen.
 */
#[CoversClass(ContentChangeListener::class)]
final class ContentChangeListenerTest extends TestCase
{
    private const string ALIAS = 'wsc_search_website_de';

    private const string LIVE_INDEX = 'wsc_search_website_de_1';

    private const string UUID = 'uuid-1';

    private const string DOCUMENT_ID = 'page%3Auuid-1';

    private ?PageDimensionContentInterface $content = null;

    public function testPublishingWritesTheDocument(): void
    {
        $mock = $this->searchMock();

        $this->listener($mock)->onPageWorkflowTransition($this->transitionEvent(
            WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH,
        ));

        self::assertContains('PUT /' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, $mock->calls());
        self::assertSame('Über uns', $mock->lastBody('PUT', '/' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID)['title']);
    }

    public function testUnpublishingRemovesTheDocument(): void
    {
        $mock = $this->searchMock();

        $this->listener($mock)->onPageWorkflowTransition($this->transitionEvent(
            WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH,
        ));

        self::assertContains('DELETE /' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, $mock->calls());
    }

    public function testAnotherTransitionChangesNothing(): void
    {
        // Ein Entwurf ändert den veröffentlichten Stand nicht.
        $mock = $this->searchMock();

        $this->listener($mock)->onPageWorkflowTransition($this->transitionEvent(
            WorkflowInterface::WORKFLOW_TRANSITION_CREATE_DRAFT,
        ));

        self::assertSame([], \array_filter(
            $mock->calls(),
            static fn (string $call): bool => \str_contains($call, '_doc/'),
        ));
    }

    public function testAPageSetToNoIndexIsRemovedOnPublish(): void
    {
        // Sonst bliebe der alte Eintrag stehen, obwohl die Seite nicht mehr
        // gefunden werden soll.
        $mock = $this->searchMock();

        $this->listener($mock, noIndex: true)->onPageWorkflowTransition($this->transitionEvent(
            WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH,
        ));

        self::assertContains('DELETE /' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, $mock->calls());
    }

    public function testRemovingATranslationRemovesTheDocument(): void
    {
        $mock = $this->searchMock();

        $this->listener($mock)->onPageTranslationRemoved(
            new PageTranslationRemovedEvent($this->page(), 'de'),
        );

        self::assertContains('DELETE /' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, $mock->calls());
    }

    public function testRemovingThePageRemovesItInEveryLanguage(): void
    {
        $mock = $this->searchMock();
        $mock->on('GET', '/_alias/wsc_search_website_en', [
            'wsc_search_website_en_1' => ['aliases' => ['wsc_search_website_en' => []]],
        ]);
        $mock->on('DELETE', '/wsc_search_website_en_1/_doc/' . self::DOCUMENT_ID, ['result' => 'deleted']);

        $this->listener($mock)->onPageRemoved(new PageRemovedEvent(self::UUID, 'website', 'Über uns'));

        self::assertContains('DELETE /' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, $mock->calls());
        self::assertContains('DELETE /wsc_search_website_en_1/_doc/' . self::DOCUMENT_ID, $mock->calls());
    }

    public function testAPageThatIsNoLongerPublishedIsRemoved(): void
    {
        // Das Repository findet keinen veröffentlichten Stand — dann gehört
        // auch kein Dokument in den Index.
        $mock = $this->searchMock();
        $listener = $this->listener($mock, published: false);

        $listener->onPageWorkflowTransition($this->transitionEvent(
            WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH,
        ));

        self::assertContains('DELETE /' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, $mock->calls());
    }

    public function testSwitchedOffTheListenerStaysQuiet(): void
    {
        $mock = $this->searchMock();

        $this->listener($mock, enabled: false)->onPageWorkflowTransition($this->transitionEvent(
            WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH,
        ));

        self::assertSame([], $mock->calls());
    }

    private function transitionEvent(string $transition): PageWorkflowTransitionAppliedEvent
    {
        return new PageWorkflowTransitionAppliedEvent($this->page(), $transition, 'de');
    }

    private function page(): PageInterface
    {
        $page = $this->createStub(PageInterface::class);
        $page->method('getUuid')->willReturn(self::UUID);
        $page->method('getWebspaceKey')->willReturn('website');

        return $page;
    }

    private function searchMock(): OpenSearchMock
    {
        return (new OpenSearchMock())
            ->on('GET', '/_alias/' . self::ALIAS, [self::LIVE_INDEX => ['aliases' => [self::ALIAS => []]]])
            ->on('PUT', '/' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, ['result' => 'updated'])
            ->on('DELETE', '/' . self::LIVE_INDEX . '/_doc/' . self::DOCUMENT_ID, ['result' => 'deleted']);
    }

    private function listener(
        OpenSearchMock $mock,
        bool $enabled = true,
        bool $noIndex = false,
        bool $published = true,
    ): ContentChangeListener {
        $pages = $this->createStub(PageRepositoryInterface::class);
        $pages->method('findOneBy')->willReturn($published ? $this->page() : null);

        $content = $this->createStub(PageDimensionContentInterface::class);
        $content->method('getTitle')->willReturn('Über uns');
        $content->method('getExcerptDescription')->willReturn('Wer wir sind');
        $content->method('getTemplateData')->willReturn(['text' => 'Seit 2004 verkaufen wir Kleidung']);
        $content->method('getSeoNoIndex')->willReturn($noIndex);
        $content->method('getRoute')->willReturn(new Route('pages', self::UUID, 'de', '/ueber-uns', 'website'));
        $this->content = $content;

        $contentManager = $this->createStub(ContentManagerInterface::class);
        $contentManager->method('resolve')->willReturnCallback(
            fn (ContentRichEntityInterface $entity): DimensionContentInterface => $this->content
                ?? throw new \LogicException('Kein Inhalt vorbereitet.'),
        );

        $client = new OpenSearchClient($mock->httpClient(), OpenSearchMock::BASE_URL);
        $targets = new SearchTargets([
            'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE', 'en' => 'en_US']],
        ]);

        return new ContentChangeListener(
            new ContentIndexer(
                $pages,
                $contentManager,
                new ContentDocumentFactory(),
                $client,
            ),
            new DocumentWriter(
                $client,
                new IndexManager($client, new IndexSchema(['de' => 'german']), new IndexNames()),
                $targets,
            ),
            $enabled,
        );
    }
}
