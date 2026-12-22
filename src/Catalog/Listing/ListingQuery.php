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
 * Der Zustand einer Produktliste: Seite, Sortierung, gewählte Unterkategorien, Preisbereich (#3).
 *
 * Dieser Zustand steht vollständig in der Adresse und nirgendwo sonst — nicht
 * in der Sitzung, nicht in einem Cookie. Nur so ist eine Ansicht teilbar, über
 * den Zurück-Knopf erreichbar und für Suchmaschinen auffindbar.
 *
 * Das Objekt ist unveränderlich; die `with…()`-Methoden liefern die Fassung für
 * einen Verweis. Ein Template baut damit jeden Knopf aus dem Zustand, den er
 * herstellen soll, statt Adressen selbst zusammenzusetzen.
 */
final readonly class ListingQuery
{
    /**
     * Namen der Adresszusätze. Sie stehen hier, weil sie an drei Stellen
     * gebraucht werden: beim Lesen, beim Schreiben und im Template.
     */
    public const string PAGE_PARAMETER = 'page';
    public const string SORT_PARAMETER = 'sort';
    public const string TAXON_PARAMETER = 'taxon';
    public const string PRICE_FROM_PARAMETER = 'price_from';
    public const string PRICE_TO_PARAMETER = 'price_to';

    /**
     * @param list<string> $taxonCodes gewählte Unterkategorien, leer heisst „alle"
     * @param int|null     $priceFrom  Untergrenze des Preises in Cent (einschliesslich), `null` heisst ohne
     * @param int|null     $priceTo    Obergrenze des Preises in Cent (einschliesslich), `null` heisst ohne
     */
    public function __construct(
        public int $page = 1,
        public ListingSort $sort = ListingSort::Recommended,
        public array $taxonCodes = [],
        public ?int $priceFrom = null,
        public ?int $priceTo = null,
    ) {
    }

    public function withPage(int $page): self
    {
        return new self(\max(1, $page), $this->sort, $this->taxonCodes, $this->priceFrom, $this->priceTo);
    }

    /**
     * Eine neue Sortierung beginnt wieder auf Seite 1.
     *
     * Alles andere führt in die Irre: Seite 4 einer nach Preis sortierten Liste
     * zeigt etwas völlig anderes als Seite 4 der vorherigen Reihenfolge.
     */
    public function withSort(ListingSort $sort): self
    {
        return new self(1, $sort, $this->taxonCodes, $this->priceFrom, $this->priceTo);
    }

    /**
     * Schaltet eine Unterkategorie an oder aus; ebenfalls zurück auf Seite 1.
     */
    public function withTaxonToggled(string $code): self
    {
        $codes = \in_array($code, $this->taxonCodes, true)
            ? \array_values(\array_filter($this->taxonCodes, static fn (string $c): bool => $c !== $code))
            : [...$this->taxonCodes, $code];

        return new self(1, $this->sort, $codes, $this->priceFrom, $this->priceTo);
    }

    /**
     * Ohne Filter — der Knopf „Alle".
     */
    public function withoutTaxons(): self
    {
        return new self(1, $this->sort, [], $this->priceFrom, $this->priceTo);
    }

    /**
     * Ein neuer Preisbereich beginnt wieder auf Seite 1 — wie jede andere Einengung.
     */
    public function withPriceRange(?int $from, ?int $to): self
    {
        return new self(1, $this->sort, $this->taxonCodes, $from, $to);
    }

    /**
     * Ohne Preisbereich — der Knopf „Zurücksetzen".
     */
    public function withoutPriceRange(): self
    {
        return $this->withPriceRange(null, null);
    }

    public function hasPriceRange(): bool
    {
        return null !== $this->priceFrom || null !== $this->priceTo;
    }

    /**
     * Die Untergrenze, wie sie ins Eingabefeld gehört (ganze Währungseinheiten, Cent nur wenn nötig).
     */
    public function priceFromInput(): string
    {
        return null === $this->priceFrom ? '' : PriceInput::format($this->priceFrom);
    }

    public function priceToInput(): string
    {
        return null === $this->priceTo ? '' : PriceInput::format($this->priceTo);
    }

    public function hasTaxon(string $code): bool
    {
        return \in_array($code, $this->taxonCodes, true);
    }

    public function hasTaxons(): bool
    {
        return [] !== $this->taxonCodes;
    }

    /**
     * Weicht die Ansicht vom Standard ab?
     *
     * Die Blätterei zählt hier **nicht** dazu: Seite 2 ist eigener Inhalt, eine
     * gefilterte oder umsortierte Ansicht dagegen enthält dieselben Produkte in
     * anderer Anordnung. Genau daran hängt im Template die Entscheidung über
     * `noindex`.
     */
    public function isNarrowed(): bool
    {
        return !$this->sort->isDefault() || $this->hasTaxons() || $this->hasPriceRange();
    }

    /**
     * Die Adresszusätze, wie sie an die Kategorie-Adresse gehängt werden.
     *
     * Was dem Standard entspricht, fehlt: Seite 1, Standardsortierung und ein
     * leerer Filter erzeugen eine Adresse **ohne** Zusatz. Sonst gäbe es für
     * dieselbe Ansicht mehrere Adressen — und damit für Suchmaschinen mehrere
     * Seiten mit gleichem Inhalt.
     *
     * @return array<string, scalar|list<string>>
     */
    public function toParameters(): array
    {
        $parameters = [];

        if (!$this->sort->isDefault()) {
            $parameters[self::SORT_PARAMETER] = $this->sort->value;
        }

        if ($this->hasTaxons()) {
            $parameters[self::TAXON_PARAMETER] = $this->taxonCodes;
        }

        if (null !== $this->priceFrom) {
            $parameters[self::PRICE_FROM_PARAMETER] = PriceInput::format($this->priceFrom);
        }

        if (null !== $this->priceTo) {
            $parameters[self::PRICE_TO_PARAMETER] = PriceInput::format($this->priceTo);
        }

        if ($this->page > 1) {
            $parameters[self::PAGE_PARAMETER] = $this->page;
        }

        return $parameters;
    }

    /**
     * Die Filter- und Sortierparameter für die Shop-API.
     *
     * `$fallbackTaxonCode` ist die Kategorie der Seite selbst. Ohne gewählte
     * Unterkategorie ist sie der Filter — und weil der Filter der Shop-API den
     * Unterbaum einschliesst, sind damit auch die Produkte der Kinder dabei.
     *
     * Der Preisbereich geht nur mit, wenn `$withPrice` gesetzt ist: Das Sylius-Bundle muss den Filter
     * kennen (#12), und auf Variantenebene (#43) wird der Bereich auf die Varianten angewendet,
     * nicht auf die Hauptartikel.
     *
     * @return array<string, scalar|array<int|string, scalar>>
     */
    public function apiParameters(string $fallbackTaxonCode, bool $withPrice = true): array
    {
        $codes = $this->hasTaxons() ? $this->taxonCodes : [$fallbackTaxonCode];

        $parameters = [
            // Mehrfach angegeben ist der Filter ODER-verknüpft; am laufenden
            // Shop gemessen (11 + 12 = 23).
            'productTaxons.taxon.code' => $codes,
            ...$this->sort->apiOrder(),
        ];

        if ($withPrice && null !== $this->priceFrom) {
            $parameters['price[gte]'] = $this->priceFrom;
        }

        if ($withPrice && null !== $this->priceTo) {
            $parameters['price[lte]'] = $this->priceTo;
        }

        return $parameters;
    }
}
