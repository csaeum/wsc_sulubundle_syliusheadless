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
use WSC\SuluSyliusHeadlessBundle\Search\SearchGroup;

/**
 * Ein Abschnitt der Trefferliste: die Treffer einer Gruppe samt ihrer Seite.
 *
 * Die Seitenrechnung kommt aus {@see Pagination} — derselben Klasse wie bei der
 * Kategorieseite. Eine zweite Rechenstelle für dieselbe Aufgabe wäre eine
 * Stelle, an der irgendwann eine andere Anzahl Seiten herauskommt.
 */
final readonly class SearchResultGroup
{
    /**
     * @param list<SearchHit> $hits
     */
    public function __construct(
        public SearchGroup $group,
        public array $hits,
        public int $totalHits,
        public Pagination $pagination,
    ) {
    }

    public function isEmpty(): bool
    {
        return 0 === $this->totalHits;
    }

    /**
     * Ist die aufgerufene Seite hinter der letzten?
     *
     * Anders als bei der Kategorieseite ist das **kein** 404: Die Suchseite
     * trägt `noindex`, es entstehen also keine leeren Seiten für eine
     * Suchmaschine — und wer mit einem alten Verweis auf Seite 9 landet, soll
     * weitersuchen können statt auf einer Fehlerseite zu stehen.
     */
    public function isBeyondEnd(): bool
    {
        return !$this->isEmpty() && $this->pagination->isBeyondEnd();
    }
}
