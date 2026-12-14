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
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\DocumentWriter;
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTargets;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;

/**
 * Prüft das Schreiben einzelner Dokumente im laufenden Betrieb.
 *
 * Wichtigste Zusicherung: Ein Ausfall der Suche wirft nicht — sonst scheiterte
 * das Veröffentlichen einer Seite an einem abgeleiteten Zwischenspeicher.
 */
#[CoversClass(DocumentWriter::class)]
final class DocumentWriterTest extends TestCase
{
    private const string ALIAS = 'wsc_search_website_de';

    private const string LIVE_INDEX = 'wsc_search_website_de_1';

    public function testDocumentGoesIntoTheIndexBehindTheAlias(): void
    {
        // Nicht in einen frischen Index: Der wäre leer, und bis zu seinem Ende
        // fände die Suche nichts.
        $mock = $this->searchWithLiveIndex();

        self::assertTrue($this->writer($mock)->write($this->target(), 'page:uuid-1', ['title' => 'Über uns']));
        self::assertContains('PUT /' . self::LIVE_INDEX . '/_doc/page%3Auuid-1', $mock->calls());
    }

    public function testRemovalHitsTheSameIndex(): void
    {
        $mock = $this->searchWithLiveIndex();

        self::assertTrue($this->writer($mock)->remove($this->target(), 'page:uuid-1'));
        self::assertContains('DELETE /' . self::LIVE_INDEX . '/_doc/page%3Auuid-1', $mock->calls());
    }

    public function testWithoutAnIndexNothingHappensAndNothingBreaks(): void
    {
        // Solange die Suche nicht eingerichtet ist, gibt es nichts zu tun.
        $mock = new OpenSearchMock();

        self::assertFalse($this->writer($mock)->write($this->target(), 'page:uuid-1', []));
    }

    public function testAnUnreachableIndexDoesNotThrow(): void
    {
        $writer = new DocumentWriter(
            new OpenSearchClient(
                new MockHttpClient(static fn (): never => throw new TimeoutException('keine Verbindung')),
                OpenSearchMock::BASE_URL,
            ),
            $this->indexManager(new OpenSearchMock()),
            $this->targets(),
        );

        self::assertFalse($writer->write($this->target(), 'page:uuid-1', ['title' => 'Über uns']));
    }

    public function testTargetsCanBeNarrowedByLocaleAndWebspace(): void
    {
        $writer = $this->writer(new OpenSearchMock());

        self::assertCount(2, $writer->targetsFor());
        self::assertCount(1, $writer->targetsFor('de'));
        self::assertSame('website/de', $writer->targetsFor('de', 'website')[0]->describe());
        self::assertSame([], $writer->targetsFor('de', 'anderer'));
    }

    private function searchWithLiveIndex(): OpenSearchMock
    {
        return (new OpenSearchMock())
            ->on('GET', '/_alias/' . self::ALIAS, [self::LIVE_INDEX => ['aliases' => [self::ALIAS => []]]])
            ->on('PUT', '/' . self::LIVE_INDEX . '/_doc/page%3Auuid-1', ['result' => 'updated'])
            ->on('DELETE', '/' . self::LIVE_INDEX . '/_doc/page%3Auuid-1', ['result' => 'deleted']);
    }

    private function writer(OpenSearchMock $mock): DocumentWriter
    {
        return new DocumentWriter(
            new OpenSearchClient($mock->httpClient(), OpenSearchMock::BASE_URL),
            $this->indexManager($mock),
            $this->targets(),
        );
    }

    private function indexManager(OpenSearchMock $mock): IndexManager
    {
        return new IndexManager(
            new OpenSearchClient($mock->httpClient(), OpenSearchMock::BASE_URL),
            new IndexSchema(['de' => 'german']),
            new IndexNames(),
        );
    }

    private function targets(): SearchTargets
    {
        return new SearchTargets([
            'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE', 'en' => 'en_US']],
        ]);
    }

    private function target(): SearchTarget
    {
        return new SearchTarget('website', 'de', 'de_DE');
    }
}
