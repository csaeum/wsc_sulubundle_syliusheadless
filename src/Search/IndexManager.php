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

namespace WSC\SuluSyliusHeadlessBundle\Search;

use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;

/**
 * Legt Indizes an und schaltet sie scharf.
 *
 * Die Trennung in {@see create()} und {@see publish()} ist der Kern des
 * lückenlosen Neuaufbaus: Anlegen, befüllen, erst dann den Alias umhängen. Der
 * Einrichtungsbefehl macht beides unmittelbar nacheinander, der Neuaufbau
 * (#58, Schritt 5) schiebt das Befüllen dazwischen — ohne dass er dafür etwas
 * anderes täte.
 */
final readonly class IndexManager
{
    public function __construct(
        private OpenSearchClient $client,
        private IndexSchema $schema,
        private IndexNames $names,
    ) {
    }

    public function aliasFor(SearchTarget $target): string
    {
        return $this->names->alias($target->webspaceKey, $target->suluLocale);
    }

    /**
     * Die Indizes, auf die die Suche dieses Ziels gerade zeigt.
     *
     * @return list<string>
     *
     * @throws SearchIndexException
     */
    public function liveIndices(SearchTarget $target): array
    {
        return $this->client->indicesForAlias($this->aliasFor($target));
    }

    /**
     * Legt einen neuen, leeren Index für dieses Ziel an.
     *
     * @return string Name des angelegten Index
     *
     * @throws SearchIndexException
     */
    public function create(SearchTarget $target, ?\DateTimeImmutable $at = null): string
    {
        $index = $this->names->versioned($target->webspaceKey, $target->suluLocale, $at);

        $this->client->createIndex($index, $this->schema->definitionFor($target->suluLocale));

        return $index;
    }

    /**
     * Lässt den Alias auf diesen Index zeigen.
     *
     * Das Umhängen geschieht in einer Anfrage; zwischen „alt weg" und „neu da"
     * liegt deshalb kein Zeitraum, in dem die Suche ins Leere zeigt.
     *
     * @return list<string> Die Indizes, die den Alias verloren haben
     *
     * @throws SearchIndexException
     */
    public function publish(SearchTarget $target, string $index, bool $deleteReplaced = true): array
    {
        $alias = $this->aliasFor($target);
        $replaced = \array_values(\array_filter(
            $this->client->indicesForAlias($alias),
            static fn (string $live): bool => $live !== $index,
        ));

        $actions = [['add' => ['index' => $index, 'alias' => $alias]]];

        foreach ($replaced as $live) {
            $actions[] = ['remove' => ['index' => $live, 'alias' => $alias]];
        }

        $this->client->updateAliases($actions);

        if ($deleteReplaced) {
            foreach ($replaced as $live) {
                $this->client->deleteIndex($live);
            }
        }

        return $replaced;
    }

    /**
     * Entfernt die Indizes hinter dem Alias.
     *
     * Bewusst über den Alias und nicht über ein Namensmuster: Ein Löschen mit
     * Platzhalter träfe auch Indizes, die jemand anders zu diesem Zweck
     * abgelegt hat. Verwaiste Indizes bleiben dadurch stehen — sichtbar in
     * `_cat/indices` und jederzeit von Hand zu entfernen.
     *
     * @return list<string> Die gelöschten Indizes
     *
     * @throws SearchIndexException
     */
    public function drop(SearchTarget $target): array
    {
        $indices = $this->liveIndices($target);

        foreach ($indices as $index) {
            $this->client->deleteIndex($index);
        }

        return $indices;
    }
}
