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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexUnavailableException;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;

/**
 * Prüft den Zugang zu OpenSearch gegen einen Mock-HTTP-Client.
 *
 * Läuft ohne laufenden Dienst. Die Antwortformate sind denen von OpenSearch
 * 3.8 nachgebildet.
 */
#[CoversClass(OpenSearchClient::class)]
final class OpenSearchClientTest extends TestCase
{
    public function testCreateIndexSendsTheDefinition(): void
    {
        $mock = (new OpenSearchMock())->on('PUT', '/wsc_search_website_de_1', ['acknowledged' => true]);

        $this->client($mock)->createIndex('wsc_search_website_de_1', ['mappings' => ['dynamic' => 'strict']]);

        self::assertSame(['PUT /wsc_search_website_de_1'], $mock->calls());
        self::assertSame(
            ['mappings' => ['dynamic' => 'strict']],
            $mock->lastBody('PUT', '/wsc_search_website_de_1'),
        );
    }

    public function testIndexExistsReadsTheStatusCode(): void
    {
        $mock = (new OpenSearchMock())->on('HEAD', '/vorhanden');

        self::assertTrue($this->client($mock)->indexExists('vorhanden'));
        self::assertFalse($this->client($mock)->indexExists('fehlt'));
    }

    public function testAliasWithoutIndicesIsNotAnError(): void
    {
        // Vor der ersten Einrichtung gibt es den Alias noch nicht. Das ist der
        // Normalfall und darf den Befehl nicht abbrechen.
        self::assertSame([], $this->client(new OpenSearchMock())->indicesForAlias('wsc_search_website_de'));
    }

    public function testAliasReturnsItsIndices(): void
    {
        $mock = (new OpenSearchMock())->on('GET', '/_alias/wsc_search_website_de', [
            'wsc_search_website_de_20260917120405' => ['aliases' => ['wsc_search_website_de' => []]],
        ]);

        self::assertSame(
            ['wsc_search_website_de_20260917120405'],
            $this->client($mock)->indicesForAlias('wsc_search_website_de'),
        );
    }

    public function testEmptyAliasActionsSendNothing(): void
    {
        $mock = new OpenSearchMock();

        $this->client($mock)->updateAliases([]);

        self::assertSame([], $mock->calls());
    }

    public function testBulkSendsLineDelimitedJsonWithItsOwnContentType(): void
    {
        $mock = (new OpenSearchMock())->on('POST', '/_bulk', ['errors' => false, 'items' => []]);

        $written = $this->client($mock)->bulkIndex('index_1', [
            'product:cap' => ['type' => 'product', 'title' => 'Winter Cap'],
            'page:uuid-1' => ['type' => 'page', 'title' => 'Über uns'],
        ]);

        self::assertSame(2, $written);

        $lines = \explode("\n", \rtrim($mock->lastRawBody('POST', '/_bulk'), "\n"));
        self::assertCount(4, $lines);
        self::assertSame('{"index":{"_index":"index_1","_id":"product:cap"}}', $lines[0]);
        self::assertSame('{"type":"product","title":"Winter Cap"}', $lines[1]);
        // Umlaute bleiben lesbar; OpenSearch erwartet UTF-8.
        self::assertSame('{"type":"page","title":"Über uns"}', $lines[3]);

        self::assertContains('content-type: application/x-ndjson', \array_map(
            \strtolower(...),
            $mock->lastHeaders('POST', '/_bulk'),
        ));
    }

    public function testRejectedDocumentIsReportedAlthoughTheStatusIsTwoHundred(): void
    {
        // Der Bulk-Endpunkt antwortet auch bei abgelehnten Dokumenten mit 200.
        // Wer nur den Statuscode prüft, hält einen halben Index für einen vollen.
        $mock = (new OpenSearchMock())->on('POST', '/_bulk', [
            'errors' => true,
            'items' => [[
                'index' => [
                    '_id' => 'product:cap',
                    'error' => [
                        'type' => 'strict_dynamic_mapping_exception',
                        'reason' => 'mapping set to strict, dynamic introduction of [preis] is not allowed',
                    ],
                ],
            ]],
        ]);

        $this->expectException(SearchIndexException::class);
        $this->expectExceptionMessage('product:cap');

        $this->client($mock)->bulkIndex('index_1', ['product:cap' => ['preis' => 1000]]);
    }

    public function testServerErrorCarriesTheReason(): void
    {
        $mock = (new OpenSearchMock())->on('PUT', '/kaputt', [
            'error' => ['type' => 'resource_already_exists_exception', 'reason' => 'index [kaputt] already exists'],
        ], 400);

        $this->expectException(SearchIndexException::class);
        $this->expectExceptionMessage('index [kaputt] already exists');

        $this->client($mock)->createIndex('kaputt', []);
    }

    public function testUnreachableServiceIsItsOwnException(): void
    {
        // Eigene Klasse, damit die Suchseite den Betriebszustand auffangen
        // kann, ohne jeden anderen Fehler mit zu verdecken (#19).
        $client = new OpenSearchClient(
            new MockHttpClient(static fn (): never => throw new TimeoutException('idle timeout')),
            OpenSearchMock::BASE_URL,
        );

        $this->expectException(SearchIndexUnavailableException::class);
        $this->expectExceptionMessage('idle timeout');

        $client->info();
    }

    public function testWithoutConfiguredAddressTheMessageNamesTheSetting(): void
    {
        $client = new OpenSearchClient(new MockHttpClient(), null);

        self::assertFalse($client->isConfigured());

        $this->expectException(SearchIndexUnavailableException::class);
        $this->expectExceptionMessage('wsc_sulu_sylius_headless.search.base_url');

        $client->indexExists('egal');
    }

    public function testSearchReturnsTheDecodedAnswer(): void
    {
        $mock = (new OpenSearchMock())->on('POST', '/wsc_search_website_de/_search', [
            'hits' => ['total' => ['value' => 1], 'hits' => [['_source' => ['title' => 'Jeans']]]],
        ]);

        $result = $this->client($mock)->search('wsc_search_website_de', ['query' => ['match_all' => new \stdClass()]]);

        self::assertSame(1, $result['hits']['total']['value']);
    }

    private function client(OpenSearchMock $mock): OpenSearchClient
    {
        return new OpenSearchClient($mock->httpClient(), OpenSearchMock::BASE_URL);
    }
}
