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

use WSC\SuluSyliusHeadlessBundle\Search\SearchGroup;

/**
 * Das Ergebnis einer Suche: beide Gruppen und ihre Summe.
 *
 * Die Summe ist nicht nur Anzeige: Sie geht als Trefferzahl in das
 * `search view`-Ereignis von walkerOS (#68). Eine Suche ohne Treffer ist
 * die wertvollste Auskunft, die eine Website über ihr Sortiment bekommt —
 * deshalb muss die Zahl stimmen und nicht nur die der gerade sichtbaren Seite.
 */
final readonly class SearchResults
{
    /**
     * @param array<string, SearchResultGroup> $groups Gruppenwert als Schlüssel
     */
    private function __construct(
        public array $groups,
        public int $totalHits,
    ) {
    }

    /**
     * @param list<SearchResultGroup> $groups
     */
    public static function of(array $groups): self
    {
        $byKey = [];
        $total = 0;

        foreach ($groups as $group) {
            $byKey[$group->group->value] = $group;
            $total += $group->totalHits;
        }

        return new self($byKey, $total);
    }

    public function group(SearchGroup $group): ?SearchResultGroup
    {
        return $this->groups[$group->value] ?? null;
    }

    public function products(): ?SearchResultGroup
    {
        return $this->group(SearchGroup::Products);
    }

    public function content(): ?SearchResultGroup
    {
        return $this->group(SearchGroup::Content);
    }

    public function isEmpty(): bool
    {
        return 0 === $this->totalHits;
    }
}
