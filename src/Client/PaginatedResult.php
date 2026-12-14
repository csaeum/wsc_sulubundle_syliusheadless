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

namespace WSC\SuluSyliusHeadlessBundle\Client;

/**
 * Eine Seite einer Listenantwort der Shop-API.
 *
 * Die API liefert Listen als JSON-LD mit `hydra:member`, `hydra:totalItems` und
 * `hydra:view`. Diese Klasse wertet das an genau einer Stelle aus, damit nicht
 * jeder Aufrufer die Hydra-Struktur selbst auseinandernehmen muss.
 *
 * @template-implements \IteratorAggregate<int, array<string, mixed>>
 */
final readonly class PaginatedResult implements \IteratorAggregate, \Countable
{
    /**
     * @param list<array<string, mixed>> $items      die Einträge dieser Seite
     * @param int                        $totalItems Gesamtzahl über alle Seiten
     * @param int|null                   $nextPage   nächste Seitennummer, null beim Ende
     */
    public function __construct(
        public array $items,
        public int $totalItems,
        public ?int $nextPage = null,
    ) {
    }

    /**
     * Baut das Ergebnis aus einer dekodierten JSON-LD-Antwort.
     *
     * Fehlen die Hydra-Felder, wird die Antwort als einzelne vollständige Seite
     * behandelt — das ist verlässlicher, als eine leere Liste zu liefern.
     *
     * @param array<string, mixed> $response
     */
    public static function fromHydraResponse(array $response): self
    {
        /** @var list<array<string, mixed>> $members */
        $members = \is_array($response['hydra:member'] ?? null) ? \array_values($response['hydra:member']) : [];

        $total = \is_int($response['hydra:totalItems'] ?? null)
            ? $response['hydra:totalItems']
            : \count($members);

        return new self($members, $total, self::extractNextPage($response));
    }

    /**
     * @return \Traversable<int, array<string, mixed>>
     */
    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->items);
    }

    public function count(): int
    {
        return \count($this->items);
    }

    public function hasNextPage(): bool
    {
        return null !== $this->nextPage;
    }

    /**
     * Liest die Nummer der nächsten Seite aus `hydra:view.hydra:next`.
     *
     * Die API liefert dort eine vollständige URL wie
     * `/api/v2/shop/products?itemsPerPage=2&page=3`; gebraucht wird nur die Seitenzahl.
     *
     * @param array<string, mixed> $response
     */
    private static function extractNextPage(array $response): ?int
    {
        $view = $response['hydra:view'] ?? null;
        if (!\is_array($view) || !\is_string($view['hydra:next'] ?? null)) {
            return null;
        }

        $query = \parse_url($view['hydra:next'], \PHP_URL_QUERY);
        if (!\is_string($query)) {
            return null;
        }

        \parse_str($query, $parameters);
        $page = $parameters['page'] ?? null;

        return \is_numeric($page) ? (int) $page : null;
    }
}
