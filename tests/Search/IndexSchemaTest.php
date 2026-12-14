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
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\SearchGroup;

/**
 * Prüft Aufbau und Abfrage des Index, ohne laufenden OpenSearch.
 *
 * Die Zusicherungen hängen an den Entscheidungen aus #58: deutscher Analyzer,
 * Name vor Beschreibung, Tippfehlertoleranz. Sie sollen brechen, wenn jemand
 * eine davon still zurücknimmt.
 */
#[CoversClass(IndexSchema::class)]
#[CoversClass(DocumentType::class)]
final class IndexSchemaTest extends TestCase
{
    public function testAnalyzerFollowsTheLocale(): void
    {
        $schema = new IndexSchema(['de' => 'german', 'en' => 'english']);

        self::assertSame('german', $schema->analyzerFor('de'));
        self::assertSame('english', $schema->analyzerFor('en'));
    }

    public function testUnknownLocaleFallsBackToTheNeutralAnalyzer(): void
    {
        // Lieber weniger Treffer als falsche: Ein Analyzer der falschen
        // Sprache stellt Wortstämme auf, die es in der Sprache nicht gibt.
        self::assertSame('standard', (new IndexSchema())->analyzerFor('fr'));
    }

    public function testMappingUsesTheAnalyzerOnEveryTextField(): void
    {
        $definition = (new IndexSchema(['de' => 'german']))->definitionFor('de');
        $properties = $definition['mappings']['properties'];

        foreach (['title', 'teaser', 'body', 'categories'] as $field) {
            self::assertSame('text', $properties[$field]['type'], $field);
            self::assertSame('german', $properties[$field]['analyzer'], $field);
        }
    }

    public function testMappingRejectsUnknownFields(): void
    {
        // Ohne "strict" legt OpenSearch ein Feld einfach an — ein Tippfehler
        // im Indexer fiele dann erst auf, wenn die Suche nichts findet.
        self::assertSame('strict', (new IndexSchema())->definitionFor('de')['mappings']['dynamic']);
    }

    public function testKeywordFieldsAreNotAnalyzedAndUrlsAreNotSearchable(): void
    {
        $properties = (new IndexSchema())->definitionFor('de')['mappings']['properties'];

        self::assertSame('keyword', $properties['type']['type']);
        self::assertSame('keyword', $properties['reference']['type']);
        self::assertSame('keyword', $properties['code']['type']);
        self::assertSame('date', $properties['indexedAt']['type']);

        foreach (['slug', 'imageUrl'] as $field) {
            self::assertFalse($properties[$field]['index'], $field);
        }

        // Es gibt **keine** fertige Adresse im Index: Produkte wie Inhalte
        // liefern nur einen Slug, das Präfix kommt erst zur Anzeige dazu. Zwei
        // Felder für dieselbe Sache wären eine Doppelung.
        self::assertArrayNotHasKey('url', $properties);
    }

    public function testSingleNodeSetupWithoutReplicas(): void
    {
        // Eine Kopie liesse sich auf einem Knoten nirgends ablegen; der Index
        // bliebe dauerhaft "yellow".
        self::assertSame(0, (new IndexSchema())->definitionFor('de')['settings']['index']['number_of_replicas']);
    }

    public function testQueryIsFuzzyAndWeightsTheNameHighest(): void
    {
        $query = (new IndexSchema())->queryFor('blaue jeans');
        $match = $query['multi_match'];

        self::assertSame('blaue jeans', $match['query']);
        self::assertSame('AUTO', $match['fuzziness']);
        // Alle Wörter müssen vorkommen, sonst entscheidet die Relevanz über
        // Dinge, die mit der Suche nichts zu tun haben.
        self::assertSame('and', $match['operator']);
        self::assertSame(['title^5', 'teaser^2', 'categories^2', 'body'], $match['fields']);
    }

    public function testTheGroupIsAFilterAndDoesNotChangeTheRanking(): void
    {
        $query = (new IndexSchema())->queryFor('jeans', SearchGroup::Products);

        self::assertSame([['terms' => ['type' => ['product']]]], $query['bool']['filter']);
        self::assertSame('jeans', $query['bool']['must'][0]['multi_match']['query']);
    }

    public function testContentMeansPagesAndArticlesTogether(): void
    {
        // Für die Suchende ist beides „eine Seite dieser Website"; dass Sulu
        // sie verschieden verwaltet, ist eine Frage der Redaktion.
        $query = (new IndexSchema())->queryFor('handverlesen', SearchGroup::Content);

        self::assertSame([['terms' => ['type' => ['page', 'article']]]], $query['bool']['filter']);
    }

    public function testTheSearchBodyLeavesOutTheLongTextAndAsksForAnExcerpt(): void
    {
        $body = (new IndexSchema())->searchBody('jeans', SearchGroup::Content, 24, 12);

        self::assertSame(24, $body['from']);
        self::assertSame(12, $body['size']);
        self::assertSame(['excludes' => ['body']], $body['_source']);

        // Ohne Auszeichnung: Sonst müsste das Template Inhalt aus dem Index als
        // HTML ausgeben.
        self::assertSame([''], $body['highlight']['pre_tags']);
        self::assertSame(0, $body['highlight']['fields']['body']['no_match_size']);
    }

    public function testANegativeOffsetNeverReachesTheIndex(): void
    {
        // OpenSearch beantwortet ein negatives `from` mit einem Fehler; die
        // Seitenzahl kommt aber aus der Adresse.
        $body = (new IndexSchema())->searchBody('jeans', SearchGroup::Products, -5, 12);

        self::assertSame(0, $body['from']);
    }

    public function testDocumentIdCarriesTheTypeSoReferencesCannotCollide(): void
    {
        self::assertSame('product:winter-cap', DocumentType::Product->documentId('winter-cap'));
        self::assertSame('page:winter-cap', DocumentType::Page->documentId('winter-cap'));
    }
}
