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
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;

/**
 * Prüft das Anlegen und Scharfschalten der Indizes.
 *
 * Wichtigste Zusicherung: Der Alias wird in **einer** Anfrage umgehängt. Zwei
 * Anfragen wären ein Zeitraum, in dem die Suche ins Leere zeigt.
 */
#[CoversClass(IndexManager::class)]
final class IndexManagerTest extends TestCase
{
    private const string ALIAS = 'wsc_search_website_de';

    public function testCreateUsesTheSchemaOfTheLocale(): void
    {
        $at = new \DateTimeImmutable('2026-09-17 12:04:05');
        $mock = (new OpenSearchMock())->on('PUT', '/' . self::ALIAS . '_20260917120405', ['acknowledged' => true]);

        $index = $this->manager($mock)->create($this->target(), $at);

        self::assertSame(self::ALIAS . '_20260917120405', $index);
        self::assertSame(
            'german',
            $mock->lastBody('PUT', '/' . $index)['mappings']['properties']['title']['analyzer'],
        );
    }

    public function testFirstPublishOnlyAddsTheAlias(): void
    {
        $mock = (new OpenSearchMock())->on('POST', '/_aliases', ['acknowledged' => true]);

        $replaced = $this->manager($mock)->publish($this->target(), self::ALIAS . '_1');

        self::assertSame([], $replaced);
        self::assertSame(
            [['add' => ['index' => self::ALIAS . '_1', 'alias' => self::ALIAS]]],
            $mock->lastBody('POST', '/_aliases')['actions'],
        );
    }

    public function testSwitchRemovesAndAddsInOneRequest(): void
    {
        $mock = $this->mockWithLiveIndex();

        $replaced = $this->manager($mock)->publish($this->target(), self::ALIAS . '_2');

        self::assertSame([self::ALIAS . '_1'], $replaced);
        self::assertSame(
            [
                ['add' => ['index' => self::ALIAS . '_2', 'alias' => self::ALIAS]],
                ['remove' => ['index' => self::ALIAS . '_1', 'alias' => self::ALIAS]],
            ],
            $mock->lastBody('POST', '/_aliases')['actions'],
        );
        // Der abgelöste Index wird entfernt: Er ist ein abgeleiteter
        // Zwischenspeicher und jederzeit neu aufbaubar.
        self::assertContains('DELETE /' . self::ALIAS . '_1', $mock->calls());
    }

    public function testReplacedIndexCanBeKept(): void
    {
        $mock = $this->mockWithLiveIndex();

        $this->manager($mock)->publish($this->target(), self::ALIAS . '_2', false);

        self::assertNotContains('DELETE /' . self::ALIAS . '_1', $mock->calls());
    }

    public function testRepublishingTheSameIndexDoesNotDeleteIt(): void
    {
        // Sonst löschte ein zweiter Aufruf genau den Index, der gerade live ist.
        $mock = $this->mockWithLiveIndex();

        $replaced = $this->manager($mock)->publish($this->target(), self::ALIAS . '_1');

        self::assertSame([], $replaced);
        self::assertNotContains('DELETE /' . self::ALIAS . '_1', $mock->calls());
    }

    public function testDropRemovesTheIndicesBehindTheAlias(): void
    {
        $mock = $this->mockWithLiveIndex();

        self::assertSame([self::ALIAS . '_1'], $this->manager($mock)->drop($this->target()));
        self::assertContains('DELETE /' . self::ALIAS . '_1', $mock->calls());
    }

    private function mockWithLiveIndex(): OpenSearchMock
    {
        return (new OpenSearchMock())
            ->on('GET', '/_alias/' . self::ALIAS, [self::ALIAS . '_1' => ['aliases' => [self::ALIAS => []]]])
            ->on('POST', '/_aliases', ['acknowledged' => true])
            ->on('DELETE', '/' . self::ALIAS . '_1', ['acknowledged' => true]);
    }

    private function manager(OpenSearchMock $mock): IndexManager
    {
        return new IndexManager(
            new OpenSearchClient($mock->httpClient(), OpenSearchMock::BASE_URL),
            new IndexSchema(['de' => 'german']),
            new IndexNames(),
        );
    }

    private function target(): SearchTarget
    {
        return new SearchTarget('website', 'de', 'de_DE');
    }
}
