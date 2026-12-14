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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search\Page;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\Page\Searcher;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchHit;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQuery;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultGroup;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResults;
use WSC\SuluSyliusHeadlessBundle\Search\SearchGroup;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;

/**
 * Prüft die Abfrage gegen den Index — ohne laufenden Index.
 *
 * Zwei Dinge stehen hier im Mittelpunkt: **was abgeschickt wird** (Alias,
 * Filter, Ausschnitt der Seite) und **was aus der Antwort wird**. Beides lässt
 * sich gegen gespeicherte Antworten prüfen; ein laufender OpenSearch wäre dafür
 * kein Gewinn, sondern eine Abhängigkeit (#58).
 */
#[CoversClass(Searcher::class)]
#[CoversClass(SearchResults::class)]
#[CoversClass(SearchResultGroup::class)]
#[CoversClass(SearchHit::class)]
#[CoversClass(SearchGroup::class)]
final class SearcherTest extends TestCase
{
    private OpenSearchMock $index;

    protected function setUp(): void
    {
        $this->index = new OpenSearchMock();
    }

    public function testProductsAndContentArriveInSeparateGroups(): void
    {
        $this->answerWith(
            products: [$this->product('CAP_1', 'Wintermütze', 'winter-cap')],
            content: [$this->page('uuid-1', 'Über uns', 'ueber-uns')],
        );

        $results = $this->searcher()->search(new SearchQuery('jeans'), 'website', 'de');

        $products = $results->products();
        $content = $results->content();

        self::assertNotNull($products);
        self::assertNotNull($content);
        self::assertSame('Wintermütze', $products->hits[0]->title);
        self::assertSame('Über uns', $content->hits[0]->title);
        self::assertTrue($products->hits[0]->isProduct());
        self::assertFalse($content->hits[0]->isProduct());
    }

    public function testTheSearchGoesThroughTheAliasNotAVersionedIndex(): void
    {
        // Während eines Neuaufbaus zeigt der Alias auf den alten, vollständigen
        // Stand. Über den Index mit Zeitstempel zu suchen hiesse, mitten im
        // Aufbau eine halb gefüllte Liste zu zeigen.
        $this->answerWith();

        $this->searcher()->search(new SearchQuery('jeans'), 'website', 'de');

        self::assertSame(
            ['POST /wsc_search_website_de/_search', 'POST /wsc_search_website_de/_search'],
            $this->index->calls(),
        );
    }

    public function testEachGroupAsksForItsOwnPage(): void
    {
        $this->answerWith();

        $this->searcher()->search(new SearchQuery('jeans', 2, 4), 'website', 'de');

        $bodies = $this->sentBodies();

        self::assertSame(12, $bodies[0]['from']);
        self::assertSame(36, $bodies[1]['from']);
        self::assertSame(12, $bodies[0]['size']);
    }

    public function testTheGroupIsAFilterAndNotACondition(): void
    {
        $this->answerWith();

        $this->searcher()->search(new SearchQuery('jeans'), 'website', 'de');

        $bodies = $this->sentBodies();

        /** @var array<string, mixed> $query */
        $query = $bodies[0]['query'];
        /** @var array<string, mixed> $bool */
        $bool = $query['bool'];

        // Als Filter bewertet OpenSearch die Art nicht mit — die Rangfolge
        // innerhalb der Gruppe bleibt die der Relevanz.
        self::assertSame([['terms' => ['type' => ['product']]]], $bool['filter']);

        /** @var array<string, mixed> $contentQuery */
        $contentQuery = $bodies[1]['query'];
        /** @var array<string, mixed> $contentBool */
        $contentBool = $contentQuery['bool'];

        // Seiten und Artikel liegen zusammen in einer Gruppe.
        self::assertSame([['terms' => ['type' => ['page', 'article']]]], $contentBool['filter']);
    }

    public function testTheTotalCountIsTheWholeResultNotThePage(): void
    {
        // Die Zahl geht als Trefferzahl ins Tracking (#68) — sie muss die
        // ganze Menge meinen, nicht die sichtbare Seite.
        $this->answerWith(
            products: [$this->product('CAP_1', 'Wintermütze', 'winter-cap')],
            productTotal: 87,
        );

        $results = $this->searcher()->search(new SearchQuery('jeans'), 'website', 'de');
        $products = $results->products();

        self::assertNotNull($products);
        self::assertSame(87, $products->totalHits);
        self::assertSame(8, $products->pagination->lastPage());
        self::assertSame(87, $results->totalHits);
    }

    public function testWithoutATeaserTheExcerptFromTheTextTakesItsPlace(): void
    {
        $this->answerWith(content: [[
            '_score' => 1.0,
            '_source' => [
                'type' => 'page',
                'reference' => 'uuid-1',
                'title' => 'Handverlesen',
                'slug' => 'handverlesen',
            ],
            'highlight' => ['body' => ['  … unsere handverlesene Auswahl an Stoffen …  ']],
        ]]);

        $content = $this->searcher()->search(new SearchQuery('handverlesen'), 'website', 'de')->content();

        self::assertNotNull($content);
        self::assertSame('… unsere handverlesene Auswahl an Stoffen …', $content->hits[0]->teaser);
    }

    public function testAMaintainedTeaserBeatsTheExcerpt(): void
    {
        $this->answerWith(content: [[
            '_score' => 1.0,
            '_source' => [
                'type' => 'page',
                'reference' => 'uuid-1',
                'title' => 'Über uns',
                'slug' => 'ueber-uns',
                'teaser' => 'Wer wir sind.',
            ],
            'highlight' => ['body' => ['irgendein Fundstück aus dem Fliesstext']],
        ]]);

        $content = $this->searcher()->search(new SearchQuery('uns'), 'website', 'de')->content();

        self::assertNotNull($content);
        self::assertSame('Wer wir sind.', $content->hits[0]->teaser);
    }

    public function testADocumentWithoutSlugIsNotShown(): void
    {
        // Ohne Slug gibt es keine Adresse; angezeigt wäre der Treffer ein
        // Verweis ins Leere.
        $this->answerWith(products: [[
            '_score' => 1.0,
            '_source' => ['type' => 'product', 'reference' => 'CAP_1', 'title' => 'Wintermütze'],
        ]]);

        $products = $this->searcher()->search(new SearchQuery('mütze'), 'website', 'de')->products();

        self::assertNotNull($products);
        self::assertSame([], $products->hits);
    }

    public function testAnUnknownTypeIsNotGuessed(): void
    {
        $this->answerWith(products: [[
            '_score' => 1.0,
            '_source' => ['type' => 'gutschein', 'reference' => 'X', 'title' => 'X', 'slug' => 'x'],
        ]]);

        $products = $this->searcher()->search(new SearchQuery('gutschein'), 'website', 'de')->products();

        self::assertNotNull($products);
        self::assertSame([], $products->hits);
    }

    public function testATooShortTermNeverReachesTheIndex(): void
    {
        $this->answerWith();

        $results = $this->searcher()->search(new SearchQuery('j'), 'website', 'de');

        self::assertTrue($results->isEmpty());
        self::assertSame([], $this->index->calls());
    }

    public function testAMissingIndexIsReportedAndNotSwallowed(): void
    {
        // Eine leere Trefferliste würde behaupten, es gäbe nichts — und wer das
        // glaubt, sucht kein zweites Mal.
        $this->expectException(SearchIndexException::class);

        $this->searcher()->search(new SearchQuery('jeans'), 'website', 'de');
    }

    public function testTheImageOfAProductComesAlong(): void
    {
        $this->answerWith(products: [$this->product('CAP_1', 'Wintermütze', 'winter-cap')]);

        $products = $this->searcher()->search(new SearchQuery('mütze'), 'website', 'de')->products();

        self::assertNotNull($products);
        self::assertSame('https://shop.example/cap.jpg', $products->hits[0]->imageUrl);
        self::assertSame(DocumentType::Product, $products->hits[0]->type);
    }

    /**
     * Legt fest, was der Index den beiden Gruppen antwortet.
     *
     * Unterschieden wird über den **Filter im Rumpf**, nicht über die
     * Reihenfolge der Anfragen: Welche Gruppe zuerst gefragt wird, ist eine
     * Frage der Umsetzung und soll die Tests nicht binden.
     *
     * @param list<array<string, mixed>> $products
     * @param list<array<string, mixed>> $content
     */
    private function answerWith(array $products = [], array $content = [], ?int $productTotal = null): void
    {
        $this->index->onBodyContaining('POST', '/wsc_search_website_de/_search', '["product"]', [
            'hits' => [
                'total' => ['value' => $productTotal ?? \count($products), 'relation' => 'eq'],
                'hits' => $products,
            ],
        ]);

        $this->index->onBodyContaining('POST', '/wsc_search_website_de/_search', '"article"', [
            'hits' => [
                'total' => ['value' => \count($content), 'relation' => 'eq'],
                'hits' => $content,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function product(string $code, string $title, string $slug): array
    {
        return [
            '_score' => 2.5,
            '_source' => [
                'type' => 'product',
                'reference' => $code,
                'code' => $code,
                'title' => $title,
                'slug' => $slug,
                'teaser' => 'Warm und weich.',
                'imageUrl' => 'https://shop.example/cap.jpg',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function page(string $uuid, string $title, string $slug): array
    {
        return [
            '_score' => 1.5,
            '_source' => [
                'type' => 'page',
                'reference' => $uuid,
                'title' => $title,
                'slug' => $slug,
                'teaser' => 'Eine Seite.',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sentBodies(): array
    {
        $bodies = [];

        foreach ($this->index->requests() as $request) {
            /** @var array<string, mixed> $decoded */
            $decoded = \json_decode($request['body'], true, 512, \JSON_THROW_ON_ERROR);
            $bodies[] = $decoded;
        }

        return $bodies;
    }

    private function searcher(): Searcher
    {
        return new Searcher(
            new OpenSearchClient($this->index->httpClient(), OpenSearchMock::BASE_URL),
            new IndexSchema(['de' => 'german']),
            new IndexNames(),
        );
    }
}
