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
 * Der Zustand einer Suche: Begriff und die Seite je Ergebnisgruppe.
 *
 * Wie bei der Kategorieseite steht der Zustand vollständig in der Adresse und
 * nirgendwo sonst. Eine Trefferliste ist damit teilbar, über den Zurück-Knopf
 * erreichbar und morgen noch dieselbe.
 *
 * **Zwei Seitenzahlen, weil es zwei Gruppen gibt.** Produkte und Inhalte
 * blättern unabhängig voneinander; eine gemeinsame Seitenzahl würde beim
 * Weiterblättern in den Produkten stillschweigend auch die Inhalte verschieben.
 *
 * Bewusst **nicht** {@see \WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQuery}:
 * Sortierung und Kategoriefilter haben in einer Suche nichts zu suchen — die
 * Reihenfolge ist die Relevanz, und die lässt sich nicht umstellen, ohne das
 * Ergebnis zu entwerten. Geteilt wird stattdessen die Rechenarbeit, über
 * {@see \WSC\SuluSyliusHeadlessBundle\Catalog\Listing\Pagination}.
 */
final readonly class SearchQuery
{
    /**
     * Namen der Adresszusätze. `q` ist die gewohnte Schreibweise für einen
     * Suchbegriff; wer eine Suchadresse von Hand tippt, erwartet genau die.
     */
    public const string TERM_PARAMETER = 'q';
    public const string PRODUCT_PAGE_PARAMETER = 'page';
    public const string CONTENT_PAGE_PARAMETER = 'cpage';

    /**
     * Ab dieser Länge wird überhaupt gesucht.
     *
     * Ein einzelnes Zeichen ist keine Absicht, sondern ein Tastendruck: Die
     * Abfrage aus #58 verlangt alle Wörter der Eingabe und gleicht Tippfehler
     * aus — bei einem Zeichen bleibt davon eine Zufallsliste übrig.
     */
    public const int MINIMUM_TERM_LENGTH = 2;

    public function __construct(
        public string $term = '',
        public int $productPage = 1,
        public int $contentPage = 1,
    ) {
    }

    /**
     * Ist eine Eingabe da, mit der sich suchen lässt?
     */
    public function hasTerm(): bool
    {
        return \mb_strlen($this->term) >= self::MINIMUM_TERM_LENGTH;
    }

    /**
     * Wurde etwas eingegeben, das zu kurz zum Suchen ist?
     *
     * Ein eigener Zustand: „Bitte etwas mehr eingeben" ist eine andere
     * Auskunft als „nichts gefunden" — und eine andere als das leere
     * Suchfeld beim ersten Aufruf.
     */
    public function isTooShort(): bool
    {
        return '' !== $this->term && !$this->hasTerm();
    }

    /**
     * Die Seite, auf der diese Gruppe gerade steht.
     *
     * Über die Gruppe statt über zwei Eigenschaften: Damit kommen Searcher und
     * Seitennavigation ohne `if` je Gruppe aus — und eine dritte Gruppe wäre
     * eine Ergänzung im Enum, nicht eine Änderung an fünf Stellen.
     */
    public function pageFor(SearchGroup $group): int
    {
        return match ($group) {
            SearchGroup::Products => $this->productPage,
            SearchGroup::Content => $this->contentPage,
        };
    }

    public function withPageFor(SearchGroup $group, int $page): self
    {
        return match ($group) {
            SearchGroup::Products => $this->withProductPage($page),
            SearchGroup::Content => $this->withContentPage($page),
        };
    }

    public function withProductPage(int $page): self
    {
        return new self($this->term, \max(1, $page), $this->contentPage);
    }

    public function withContentPage(int $page): self
    {
        return new self($this->term, $this->productPage, \max(1, $page));
    }

    /**
     * Die Adresszusätze der Suchseite.
     *
     * Seite 1 erzeugt keinen Zusatz: Für dieselbe Ansicht soll es nur eine
     * Adresse geben. Der Begriff steht immer vorn — eine Suchadresse ist
     * lesbar, wenn das Wichtigste zuerst kommt.
     *
     * @return array<string, scalar>
     */
    public function toParameters(): array
    {
        $parameters = [];

        if ('' !== $this->term) {
            $parameters[self::TERM_PARAMETER] = $this->term;
        }

        if ($this->productPage > 1) {
            $parameters[self::PRODUCT_PAGE_PARAMETER] = $this->productPage;
        }

        if ($this->contentPage > 1) {
            $parameters[self::CONTENT_PAGE_PARAMETER] = $this->contentPage;
        }

        return $parameters;
    }
}
