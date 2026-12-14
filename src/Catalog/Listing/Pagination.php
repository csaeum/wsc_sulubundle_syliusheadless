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

namespace WSC\SuluSyliusHeadlessBundle\Catalog\Listing;

/**
 * Rechnet aus Trefferzahl und Seitengrösse, was ein Pager anzeigen muss.
 *
 * Die letzte Seite wird gerechnet, nicht aus `hydra:last` der Antwort gelesen.
 * Das Ergebnis ist dasselbe, hängt aber nicht an einer weiteren Eigenheit der
 * Shop-API — und es gibt auch dann eine Antwort, wenn `hydra:view` fehlt.
 */
final readonly class Pagination
{
    /**
     * So viele Seiten stehen links und rechts der aktuellen im Pager.
     */
    private const int WINDOW = 2;

    public function __construct(
        public int $currentPage,
        public int $itemsPerPage,
        public int $totalItems,
    ) {
    }

    /**
     * Es gibt immer mindestens eine Seite — auch eine leere Kategorie hat eine.
     */
    public function lastPage(): int
    {
        if ($this->itemsPerPage < 1 || $this->totalItems < 1) {
            return 1;
        }

        return (int) \ceil($this->totalItems / $this->itemsPerPage);
    }

    public function hasPages(): bool
    {
        return $this->lastPage() > 1;
    }

    public function hasPrevious(): bool
    {
        return $this->currentPage > 1;
    }

    public function hasNext(): bool
    {
        return $this->currentPage < $this->lastPage();
    }

    public function previousPage(): ?int
    {
        return $this->hasPrevious() ? $this->currentPage - 1 : null;
    }

    public function nextPage(): ?int
    {
        return $this->hasNext() ? $this->currentPage + 1 : null;
    }

    /**
     * Liegt die aufgerufene Seite hinter der letzten?
     *
     * Die Shop-API antwortet dort mit 200 und leerer Liste. Ausgeliefert wäre
     * das eine unbegrenzte Menge leerer, indizierbarer Seiten — der Aufrufer
     * macht daraus deshalb einen 404.
     */
    public function isBeyondEnd(): bool
    {
        return $this->currentPage > $this->lastPage();
    }

    /**
     * Die Seitenzahlen des Pagers, `null` als Auslassung.
     *
     * Ergibt bei 18 Seiten und Seite 6: `[1, null, 4, 5, 6, 7, 8, null, 18]`.
     * Erste und letzte Seite sind immer erreichbar — sie sind die beiden, die
     * jemand tatsächlich sucht; ein Pager mit 18 Knöpfen ist auf dem Telefon
     * unbedienbar.
     *
     * @return list<int|null>
     */
    public function pageNumbers(): array
    {
        $last = $this->lastPage();
        $numbers = [];
        $previous = 0;

        for ($page = 1; $page <= $last; ++$page) {
            if (!$this->belongsInPager($page, $last)) {
                continue;
            }

            if ($page - $previous > 1) {
                $numbers[] = null;
            }

            $numbers[] = $page;
            $previous = $page;
        }

        return $numbers;
    }

    private function belongsInPager(int $page, int $last): bool
    {
        return 1 === $page
            || $page === $last
            || \abs($page - $this->currentPage) <= self::WINDOW;
    }
}
