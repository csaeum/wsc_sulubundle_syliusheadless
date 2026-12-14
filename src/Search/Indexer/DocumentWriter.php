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
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTargets;

/**
 * Schreibt und entfernt einzelne Dokumente im laufenden Betrieb.
 *
 * Geschrieben wird in den Index **hinter dem Alias** — also in den Stand, der
 * gerade ausgeliefert wird. Das ist bei einer Einzeländerung richtig so: Ein
 * frischer Index wäre leer, und bis zu seinem Ende fände die Suche nichts.
 *
 * **Ein Fehler am Index blockiert nie den Betrieb.** Ist OpenSearch nicht
 * erreichbar oder noch gar nicht eingerichtet, wird das protokolliert und die
 * Arbeit geht weiter. Der Index ist ein abgeleiteter Zwischenspeicher; ihn über
 * das Veröffentlichen einer Seite zu stellen, wäre verkehrt herum. Der nächste
 * Voll-Neuaufbau holt alles nach.
 */
final readonly class DocumentWriter
{
    public function __construct(
        private OpenSearchClient $client,
        private IndexManager $indexManager,
        private SearchTargets $targets,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Die Ziele zu einer Sulu-Sprache, wahlweise auf einen Webspace begrenzt.
     *
     * @return list<SearchTarget>
     */
    public function targetsFor(?string $suluLocale = null, ?string $webspaceKey = null): array
    {
        return \array_values(\array_filter(
            $this->targets->all(),
            static fn (SearchTarget $target): bool => (null === $suluLocale || $target->suluLocale === $suluLocale)
                && (null === $webspaceKey || $target->webspaceKey === $webspaceKey),
        ));
    }

    /**
     * @param array<string, mixed> $document
     */
    public function write(SearchTarget $target, string $id, array $document): bool
    {
        return $this->onLiveIndex(
            $target,
            function (string $index) use ($id, $document): void {
                $this->client->indexDocument($index, $id, $document);
            },
            'schreiben',
            $id,
        );
    }

    public function remove(SearchTarget $target, string $id): bool
    {
        return $this->onLiveIndex(
            $target,
            function (string $index) use ($id): void {
                $this->client->deleteDocument($index, $id);
            },
            'entfernen',
            $id,
        );
    }

    /**
     * Führt eine Änderung auf dem Index aus, auf den der Alias zeigt.
     *
     * @param \Closure(string): void $change
     */
    private function onLiveIndex(SearchTarget $target, \Closure $change, string $what, string $id): bool
    {
        if (!$this->client->isConfigured()) {
            return false;
        }

        try {
            $indices = $this->indexManager->liveIndices($target);

            if ([] === $indices) {
                $this->logger->info(
                    'Suchindex für {ziel} ist nicht eingerichtet; {was} von {dokument} übersprungen.',
                    ['ziel' => $target->describe(), 'was' => $what, 'dokument' => $id],
                );

                return false;
            }

            foreach ($indices as $index) {
                $change($index);
            }

            return true;
        } catch (SearchIndexException $exception) {
            // Bewusst gefangen: Der redaktionelle Betrieb darf an einer
            // ausgefallenen Suche nicht scheitern.
            $this->logger->error(
                'Suchindex: {was} von {dokument} für {ziel} fehlgeschlagen: {grund}',
                [
                    'was' => $what,
                    'dokument' => $id,
                    'ziel' => $target->describe(),
                    'grund' => $exception->getMessage(),
                ],
            );

            return false;
        }
    }
}
