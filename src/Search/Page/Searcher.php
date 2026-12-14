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

namespace WSC\SuluSyliusHeadlessBundle\Search\Page;

use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\Pagination;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexUnavailableException;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchGroup;

/**
 * Fragt den Index und macht aus der Antwort Treffer.
 *
 * **Eine Abfrage je Gruppe.** Produkte und Inhalte blättern unabhängig
 * voneinander, haben also eigene `from`- und `size`-Werte — in einer Abfrage
 * liesse sich das nur über Aggregationen nachbilden, mit demselben Ergebnis
 * und deutlich mehr Aufbau. Gesucht wird über den **Alias**, nie über einen
 * Index mit Zeitstempel: Während eines Neuaufbaus zeigt der Alias auf den
 * alten, vollständigen Stand (#58).
 *
 * Ein Ausfall wird hier **nicht** verschluckt. Anders als beim Schreiben in den
 * Index, wo ein Fehler protokolliert wird und der Betrieb weiterläuft, ist beim
 * Lesen der Fehler die einzige ehrliche Auskunft: Eine leere Trefferliste würde
 * behaupten, es gäbe nichts — und wer das glaubt, sucht kein zweites Mal.
 */
final readonly class Searcher
{
    public function __construct(
        private OpenSearchClient $client,
        private IndexSchema $schema,
        private IndexNames $names,
        private int $resultsPerPage = 12,
    ) {
    }

    /**
     * `$perGroup` überschreibt die Trefferzahl je Gruppe.
     *
     * Gebraucht von der Sofortsuche (#60): Im Overlay stehen wenige Treffer,
     * auf der Seite eine volle Liste. Dieselbe Abfrage, andere Menge — eine
     * zweite Suchlogik dafür wäre eine zweite Stelle, an der sich Gewichtung
     * und Filter auseinanderentwickeln.
     *
     * @throws SearchIndexException
     * @throws SearchIndexUnavailableException
     */
    public function search(
        SearchQuery $query,
        string $webspaceKey,
        string $suluLocale,
        ?int $perGroup = null,
    ): SearchResults {
        if (!$query->hasTerm()) {
            // Ohne Begriff wird nicht gesucht. Eine leere Abfrage fände alles
            // und wäre teuer — für eine Liste, die niemand sehen will.
            return SearchResults::of([]);
        }

        $alias = $this->names->alias($webspaceKey, $suluLocale);
        $groups = [];

        foreach (SearchGroup::all() as $group) {
            $groups[] = $this->searchGroup(
                $alias,
                $query->term,
                $group,
                $query->pageFor($group),
                $perGroup ?? $this->resultsPerPage,
            );
        }

        return SearchResults::of($groups);
    }

    /**
     * @throws SearchIndexException
     */
    private function searchGroup(
        string $alias,
        string $term,
        SearchGroup $group,
        int $page,
        int $perGroup,
    ): SearchResultGroup {
        $response = $this->client->search($alias, $this->schema->searchBody(
            $term,
            $group,
            ($page - 1) * $perGroup,
            $perGroup,
        ));

        $hits = $this->readHitList($response);
        $total = $this->readTotal($response);

        return new SearchResultGroup(
            $group,
            $this->readHits($hits),
            $total,
            new Pagination($page, $perGroup, $total),
        );
    }

    /**
     * Die Trefferzahl der Gesamtmenge, nicht die der ausgelieferten Seite.
     *
     * OpenSearch antwortet mit `{"total": {"value": 42, "relation": "eq"}}`.
     * Ab 10 000 Treffern steht dort `"gte"` — für die Anzeige ist das eine
     * Genauigkeit, die niemand braucht, und für die Seitenzahl reicht der Wert
     * allemal.
     *
     * @param array<string, mixed> $response
     */
    private function readTotal(array $response): int
    {
        $hits = $response['hits'] ?? null;
        $total = \is_array($hits) ? $hits['total'] ?? null : null;

        if (\is_array($total)) {
            $value = $total['value'] ?? null;

            return \is_int($value) ? $value : 0;
        }

        return \is_int($total) ? $total : 0;
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return list<array<string, mixed>>
     */
    private function readHitList(array $response): array
    {
        $hits = $response['hits'] ?? null;
        $list = \is_array($hits) ? $hits['hits'] ?? null : null;

        if (!\is_array($list)) {
            return [];
        }

        $found = [];

        foreach ($list as $hit) {
            if (\is_array($hit)) {
                /** @var array<string, mixed> $hit */
                $found[] = $hit;
            }
        }

        return $found;
    }

    /**
     * Macht aus den Rohtreffern anzeigbare.
     *
     * Was keine Art oder keinen Slug trägt, fällt heraus statt zu einer
     * Vermutung zu werden: Ein Produkt als Seite zu verlinken erzeugt eine
     * Adresse, die es nicht gibt — und eine Trefferliste, die ins Leere führt,
     * ist schlechter als eine, die einen Eintrag weniger zeigt. Der Fall
     * bedeutet ein kaputtes Dokument im Index; der nächste Neuaufbau räumt ihn
     * weg.
     *
     * @param list<array<string, mixed>> $hits
     *
     * @return list<SearchHit>
     */
    private function readHits(array $hits): array
    {
        $found = [];

        foreach ($hits as $hit) {
            $read = $this->readHit($hit);

            if (null !== $read) {
                $found[] = $read;
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $hit
     */
    private function readHit(array $hit): ?SearchHit
    {
        $source = \is_array($hit['_source'] ?? null) ? $hit['_source'] : [];

        /** @var array<string, mixed> $source */
        $type = DocumentType::tryFrom($this->readString($source, 'type'));
        $slug = $this->readString($source, 'slug');

        if (null === $type || '' === $slug) {
            return null;
        }

        $score = $hit['_score'] ?? null;

        return new SearchHit(
            $type,
            $this->readString($source, 'reference'),
            $this->readString($source, 'title'),
            $slug,
            $this->readTeaser($source, $hit),
            $this->readOptionalString($source, 'imageUrl'),
            \is_int($score) || \is_float($score) ? (float) $score : 0.0,
        );
    }

    /**
     * Der Text unter dem Titel.
     *
     * Erst der gepflegte Teaser — er ist die Auskunft, die jemand geschrieben
     * hat. Fehlt er, tritt der Ausschnitt aus dem Fliesstext an seine Stelle:
     * Ein Treffer mitten auf einer Landingpage ist ohne diesen Ausschnitt nicht
     * einzuordnen. Die Reihenfolge ist deshalb keine Feinheit, sondern der
     * Unterschied zwischen einer Trefferliste und einer Liste von Titeln.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $hit
     */
    private function readTeaser(array $source, array $hit): string
    {
        $teaser = $this->readString($source, 'teaser');

        if ('' !== $teaser) {
            return $teaser;
        }

        $highlight = $hit['highlight'] ?? null;
        $fragments = \is_array($highlight) ? $highlight['body'] ?? null : null;
        $fragment = \is_array($fragments) ? \reset($fragments) : null;

        return \is_string($fragment) ? \trim($fragment) : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function readString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return \is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function readOptionalString(array $data, string $key): ?string
    {
        $value = $this->readString($data, $key);

        return '' !== $value ? $value : null;
    }
}
