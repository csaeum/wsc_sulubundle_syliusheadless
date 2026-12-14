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
use Sulu\Article\Domain\Model\ArticleDimensionContentInterface;
use Sulu\Article\Domain\Model\ArticleInterface;
use Sulu\Article\Domain\Repository\ArticleRepositoryInterface;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Domain\Model\ContentRichEntityInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Page\Domain\Model\PageDimensionContentInterface;
use Sulu\Page\Domain\Model\PageInterface;
use Sulu\Page\Domain\Repository\PageRepositoryInterface;
use Sulu\Route\Domain\Model\Route;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ContentDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ContentIndexer;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;

/**
 * Prüft den Durchlauf über Seiten und Artikel — ohne Datenbank.
 *
 * Sulus Repositories und der ContentManager sind Attrappen; geschrieben wird
 * gegen einen Mock-OpenSearch.
 */
#[CoversClass(ContentIndexer::class)]
final class ContentIndexerTest extends TestCase
{
    private const string INDEX = 'wsc_search_website_de_1';

    /** @var array<string, PageDimensionContentInterface|ArticleDimensionContentInterface> */
    private array $contents = [];

    protected function setUp(): void
    {
        $this->contents = [];
    }

    public function testPublishedPagesBecomeDocuments(): void
    {
        $search = $this->searchMock();
        $pages = [$this->page('uuid-1', 'Über uns'), $this->page('uuid-2', 'Kontakt')];

        $written = $this->indexer($search, $pages)->index(self::INDEX, $this->target());

        self::assertSame(2, $written);
        self::assertSame(['page:uuid-1', 'page:uuid-2'], $this->writtenIds($search));
    }

    public function testOnlyTheLiveStageOfTheTargetWebspaceIsRequested(): void
    {
        $repository = $this->createMock(PageRepositoryInterface::class);
        $repository->expects(self::atLeastOnce())
            ->method('findBy')
            ->with(self::callback(static function (array $filters): bool {
                self::assertSame('live', $filters['stage']);
                self::assertSame('de', $filters['locale']);
                self::assertSame('website', $filters['webspaceKey']);

                return true;
            }))
            ->willReturn([]);

        $this->indexerWithRepository($this->searchMock(), $repository)->index(self::INDEX, $this->target());
    }

    public function testAPageMarkedNoIndexStaysOut(): void
    {
        // Wer im Admin "nicht indexieren" setzt, meint auch die eigene Suche.
        $search = $this->searchMock();
        $pages = [$this->page('uuid-1', 'Sichtbar'), $this->page('uuid-2', 'Versteckt', noIndex: true)];

        $written = $this->indexer($search, $pages)->index(self::INDEX, $this->target());

        self::assertSame(1, $written);
        self::assertSame(['page:uuid-1'], $this->writtenIds($search));
    }

    public function testAPageWithoutARouteStaysOut(): void
    {
        // Ein Treffer ohne Adresse wäre einer, den niemand anklicken kann.
        $search = $this->searchMock();
        $pages = [$this->page('uuid-1', 'Ohne Adresse', slug: null)];

        self::assertSame(0, $this->indexer($search, $pages)->index(self::INDEX, $this->target()));
    }

    public function testArticlesAreIndexedWithTheirOwnType(): void
    {
        $search = $this->searchMock();
        $articles = [$this->article('art-1', 'Neues aus der Werkstatt', mainWebspace: 'website')];

        $written = $this->indexer($search, [], $articles)->index(self::INDEX, $this->target());

        self::assertSame(1, $written);
        self::assertSame(['article:art-1'], $this->writtenIds($search));
    }

    public function testAnArticleOfAnotherWebspaceStaysOut(): void
    {
        $search = $this->searchMock();
        $articles = [
            $this->article('art-1', 'Fremd', mainWebspace: 'anderer-webspace'),
            // Ohne Zuordnung gilt ein Artikel überall — so führt Sulu es selbst.
            $this->article('art-2', 'Überall', mainWebspace: null),
        ];

        $this->indexer($search, [], $articles)->index(self::INDEX, $this->target());

        self::assertSame(['article:art-2'], $this->writtenIds($search));
    }

    public function testWithoutTheArticleBundleOnlyPagesAreIndexed(): void
    {
        // Fehlt das Article-Bundle, ist das Repository null — der Lauf darf
        // deshalb nicht scheitern.
        $search = $this->searchMock();

        $written = $this->indexer($search, [$this->page('uuid-1', 'Seite')], null)->index(
            self::INDEX,
            $this->target(),
        );

        self::assertSame(1, $written);
    }

    public function testTheIndexIsRefreshed(): void
    {
        $search = $this->searchMock();

        $this->indexer($search, [$this->page('uuid-1', 'Seite')])->index(self::INDEX, $this->target());

        self::assertContains('POST /' . self::INDEX . '/_refresh', $search->calls());
    }

    /**
     * @return list<string>
     */
    private function writtenIds(OpenSearchMock $search): array
    {
        $ids = [];

        foreach ($search->requests() as $request) {
            if ('/_bulk' !== $request['path']) {
                continue;
            }

            foreach (\explode("\n", \trim($request['body'])) as $line) {
                $decoded = \json_decode($line, true, 512, \JSON_THROW_ON_ERROR);

                if (\is_array($decoded) && isset($decoded['index']['_id'])) {
                    $ids[] = (string) $decoded['index']['_id'];
                }
            }
        }

        return $ids;
    }

    private function page(string $uuid, string $title, bool $noIndex = false, ?string $slug = '/seite'): PageInterface
    {
        $content = $this->createStub(PageDimensionContentInterface::class);
        $content->method('getTitle')->willReturn($title);
        $content->method('getExcerptDescription')->willReturn('Teaser');
        $content->method('getTemplateData')->willReturn(['text' => 'Etwas Fliesstext']);
        $content->method('getSeoNoIndex')->willReturn($noIndex);
        $content->method('getRoute')->willReturn(
            null === $slug ? null : new Route('pages', $uuid, 'de', $slug, 'website'),
        );

        $page = $this->createStub(PageInterface::class);
        $page->method('getUuid')->willReturn($uuid);
        $this->contents[$uuid] = $content;

        return $page;
    }

    private function article(string $uuid, string $title, ?string $mainWebspace): ArticleInterface
    {
        $content = $this->createStub(ArticleDimensionContentInterface::class);
        $content->method('getTitle')->willReturn($title);
        $content->method('getExcerptDescription')->willReturn('Teaser');
        $content->method('getTemplateData')->willReturn([]);
        $content->method('getSeoNoIndex')->willReturn(false);
        $content->method('getMainWebspace')->willReturn($mainWebspace);
        $content->method('getRoute')->willReturn(new Route('articles', $uuid, 'de', '/blog/' . $uuid, null));

        $article = $this->createStub(ArticleInterface::class);
        $article->method('getUuid')->willReturn($uuid);
        $this->contents[$uuid] = $content;

        return $article;
    }

    /**
     * @param list<PageInterface>    $pages
     * @param list<ArticleInterface> $articles
     */
    private function indexer(OpenSearchMock $search, array $pages, ?array $articles = []): ContentIndexer
    {
        $pageRepository = $this->createStub(PageRepositoryInterface::class);
        // Erste Seite liefert alles, jede weitere nichts — so endet die
        // Blätterschleife.
        $pageRepository->method('findBy')->willReturnOnConsecutiveCalls($pages, []);

        $articleRepository = null;

        if (null !== $articles) {
            $articleRepository = $this->createStub(ArticleRepositoryInterface::class);
            $articleRepository->method('findBy')->willReturnOnConsecutiveCalls($articles, []);
        }

        return $this->build($search, $pageRepository, $articleRepository);
    }

    private function indexerWithRepository(OpenSearchMock $search, PageRepositoryInterface $pages): ContentIndexer
    {
        return $this->build($search, $pages, null);
    }

    private function build(
        OpenSearchMock $search,
        PageRepositoryInterface $pages,
        ?ArticleRepositoryInterface $articles,
    ): ContentIndexer {
        $contentManager = $this->createStub(ContentManagerInterface::class);
        $contentManager->method('resolve')->willReturnCallback(
            function (ContentRichEntityInterface $entity): DimensionContentInterface {
                $uuid = match (true) {
                    $entity instanceof PageInterface, $entity instanceof ArticleInterface => $entity->getUuid(),
                    default => throw new \LogicException('Unerwartete Entität im Test: ' . $entity::class),
                };

                return $this->contents[$uuid];
            },
        );

        return new ContentIndexer(
            $pages,
            $contentManager,
            new ContentDocumentFactory(),
            new OpenSearchClient($search->httpClient(), OpenSearchMock::BASE_URL),
            $articles,
        );
    }

    private function searchMock(): OpenSearchMock
    {
        return (new OpenSearchMock())
            ->on('POST', '/_bulk', ['errors' => false, 'items' => []])
            ->on('POST', '/' . self::INDEX . '/_refresh', ['_shards' => ['successful' => 1]]);
    }

    private function target(): SearchTarget
    {
        return new SearchTarget('website', 'de', 'de_DE');
    }
}
