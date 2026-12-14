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

/**
 * Aufbau des Suchindex und die Abfrage darauf — an einer Stelle.
 *
 * Beides gehört zusammen: Die Gewichtung der Felder ist nur sinnvoll, wenn die
 * Felder so analysiert werden, wie die Abfrage es annimmt. Stünde die Abfrage
 * anderswo, liesse sich das Mapping ändern, ohne dass es auffällt.
 *
 * **Warum ein Index je Sprache.** Der Analyzer steht im Mapping fest und ist
 * sprachgebunden. Ein gemeinsamer Index könnte deutsche Stammformen deshalb
 * nur für eine Sprache liefern — „blaue" fände „blau" dann je nach Sprache
 * oder eben nicht.
 *
 * **Warum die eingebauten Analyzer.** Am 2026-09-15 wurde gemessen, dass
 * `german` zusammen mit `fuzziness: AUTO` die Abnahmekriterien aus #58 trägt
 * (`jens` → Jeans, `blauh` → blau, `blaue`/`blauer` → blau). Ein selbst
 * zusammengesetzter Analyzer wäre ein unbelegtes Versprechen.
 */
final readonly class IndexSchema
{
    /**
     * Analyzer für Sprachen ohne eigene Zuordnung.
     *
     * Zerlegt und kleinschreibt, kennt aber keine Stammformen. Das ist die
     * ehrliche Grundstellung: lieber weniger Treffer als falsche.
     */
    public const string FALLBACK_ANALYZER = 'standard';

    /**
     * Feldgewichtung der Suche: Name weit vor Beschreibung.
     *
     * Der Name ist das, wonach gesucht wird; ein Treffer im Fliesstext ist ein
     * Hinweis, kein Volltreffer. `categories` liegt gleichauf mit dem Teaser,
     * damit „Herren" auch Produkte findet, die das Wort nur in ihrer Kategorie
     * tragen.
     *
     * @var list<string>
     */
    public const array SEARCH_FIELDS = ['title^5', 'teaser^2', 'categories^2', 'body'];

    /**
     * So viele Zeichen umfasst der Textausschnitt eines Treffers.
     *
     * Genug für einen Satz, wenig genug für eine Liste, die sich überfliegen
     * lässt.
     */
    private const int FRAGMENT_SIZE = 160;

    /**
     * @param array<string, string> $analyzers Sulu-Locale als Schlüssel, OpenSearch-Analyzer als Wert
     */
    public function __construct(private array $analyzers = [])
    {
    }

    public function analyzerFor(string $suluLocale): string
    {
        return $this->analyzers[$suluLocale] ?? self::FALLBACK_ANALYZER;
    }

    /**
     * Einstellungen und Mapping eines Index, wie sie an OpenSearch gehen.
     *
     * @return array{settings: array<string, mixed>, mappings: array<string, mixed>}
     */
    public function definitionFor(string $suluLocale): array
    {
        $analyzer = $this->analyzerFor($suluLocale);

        return [
            'settings' => [
                'index' => [
                    'number_of_shards' => 1,
                    // Ein-Knoten-Betrieb: Eine Kopie liesse sich nirgends
                    // ablegen, und der Index bliebe dauerhaft auf "yellow" —
                    // ein Zustand, in dem man den Fehler an der falschen
                    // Stelle sucht.
                    'number_of_replicas' => 0,
                ],
            ],
            'mappings' => [
                // Ein unbekanntes Feld soll den Indexlauf abbrechen, statt
                // stillschweigend ein neues Feld anzulegen. Sonst fällt ein
                // Tippfehler im Indexer erst auf, wenn die Suche nichts
                // findet.
                'dynamic' => 'strict',
                'properties' => [
                    'type' => ['type' => 'keyword'],
                    'reference' => ['type' => 'keyword'],
                    'code' => ['type' => 'keyword'],
                    // Der Slug, nicht die fertige Adresse — für Produkte wie
                    // für Inhalte. Beide liefern nur einen Slug; Sprach- und
                    // Portalpräfix kämen erst aus Sulus RouteGenerator, und der
                    // kennt auf der Konsole weder Host noch Präfix. Die Adresse
                    // entsteht deshalb zur Anzeige, anhand von `type`.
                    'slug' => ['type' => 'keyword', 'index' => false],
                    'title' => ['type' => 'text', 'analyzer' => $analyzer],
                    'teaser' => ['type' => 'text', 'analyzer' => $analyzer],
                    'body' => ['type' => 'text', 'analyzer' => $analyzer],
                    'categories' => ['type' => 'text', 'analyzer' => $analyzer],
                    // Wird angezeigt, nie durchsucht: Eine Adresse im
                    // Suchindex erzeugt nur Zufallstreffer, weil ihre
                    // Bestandteile wie Wörter aussehen.
                    'imageUrl' => ['type' => 'keyword', 'index' => false],
                    'indexedAt' => ['type' => 'date'],
                ],
            ],
        ];
    }

    /**
     * Die Abfrage zu einem Suchbegriff, wahlweise auf eine Gruppe eingegrenzt.
     *
     * `operator: and` verlangt alle Wörter der Eingabe — sonst spült ein
     * Allerweltswort die Trefferliste voll und die Relevanz entscheidet über
     * Dinge, die mit der Suche nichts zu tun haben. `fuzziness: AUTO` erlaubt
     * ab drei Zeichen eine Abweichung und ab sechs zwei; das deckt `jens` →
     * Jeans ab, ohne bei sehr kurzen Eingaben alles zu finden.
     *
     * @return array<string, mixed>
     */
    public function queryFor(string $term, ?SearchGroup $group = null): array
    {
        $match = [
            'multi_match' => [
                'query' => $term,
                'fields' => self::SEARCH_FIELDS,
                'type' => 'best_fields',
                'operator' => 'and',
                'fuzziness' => 'AUTO',
            ],
        ];

        if (null === $group) {
            return $match;
        }

        return [
            'bool' => [
                'must' => [$match],
                // Als Filter, nicht als Bedingung: Die Art soll die
                // Rangfolge innerhalb der Gruppe nicht verschieben.
                'filter' => [['terms' => ['type' => $group->typeValues()]]],
            ],
        ];
    }

    /**
     * Der vollständige Rumpf einer Suchanfrage — Abfrage, Ausschnitt, Seite.
     *
     * Zwei Entscheidungen stecken darin, und beide haben mit der Anzeige zu
     * tun:
     *
     * - **`body` kommt nicht zurück.** Der Fliesstext einer Landingpage kann
     *   sehr lang sein; gebraucht wird davon nur die getroffene Stelle. Die
     *   liefert `highlight` — und nur, wenn es wirklich einen Treffer im Text
     *   gab (`no_match_size: 0`).
     * - **Der Ausschnitt trägt keine Auszeichnung.** Mit `<em>` müsste das
     *   Template ihn als HTML ausgeben und damit Inhalt aus dem Index
     *   ungeprüft durchreichen. Ein Ausschnitt ohne Hervorhebung ist der
     *   kleine Preis dafür.
     *
     * @return array<string, mixed>
     */
    public function searchBody(string $term, SearchGroup $group, int $from, int $size): array
    {
        return [
            'query' => $this->queryFor($term, $group),
            'from' => \max(0, $from),
            'size' => \max(0, $size),
            '_source' => ['excludes' => ['body']],
            'highlight' => [
                'pre_tags' => [''],
                'post_tags' => [''],
                'fields' => [
                    'body' => [
                        'fragment_size' => self::FRAGMENT_SIZE,
                        'number_of_fragments' => 1,
                        'no_match_size' => 0,
                    ],
                ],
            ],
        ];
    }
}
