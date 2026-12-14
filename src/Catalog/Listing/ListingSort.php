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
 * Die Sortierungen, die eine Produktliste anbieten darf.
 *
 * Nur diese fünf, weil die Shop-API nur diese auswertet. Was hier nicht steht,
 * würde als `order[…]` mitgeschickt und **stillschweigend übergangen** — die
 * Liste sähe unsortiert aus, ohne dass irgendwo ein Fehler auftauchte.
 *
 * {@see Recommended} setzt bewusst gar keine Sortierung: Ohne `order[…]` bleibt
 * die Reihenfolge des Shops erhalten, und die Adresse ohne Zusatz bleibt die
 * kanonische Fassung der Kategorie.
 */
enum ListingSort: string
{
    case Recommended = 'recommended';
    case NameAsc = 'name';
    case NameDesc = 'name-desc';
    case PriceAsc = 'price';
    case PriceDesc = 'price-desc';
    case Newest = 'newest';

    /**
     * Liest einen Wert aus der Adresse.
     *
     * Ein unbekannter Wert ist kein Fehler, sondern ein Anhängsel: Solche
     * Adressen entstehen im Alltag durch Verweise und Werbeparameter. Die Seite
     * fällt auf die Standardreihenfolge zurück, statt abzubrechen.
     */
    public static function fromValue(mixed $value): self
    {
        return \is_string($value) ? (self::tryFrom($value) ?? self::Recommended) : self::Recommended;
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }

    /**
     * Die Sortierparameter für die Shop-API.
     *
     * @return array<string, string>
     */
    public function apiOrder(): array
    {
        return match ($this) {
            self::Recommended => [],
            self::NameAsc => ['order[translation.name]' => 'asc'],
            self::NameDesc => ['order[translation.name]' => 'desc'],
            self::PriceAsc => ['order[price]' => 'asc'],
            self::PriceDesc => ['order[price]' => 'desc'],
            self::Newest => ['order[createdAt]' => 'desc'],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Recommended => 'Empfohlen',
            self::NameAsc => 'Name A–Z',
            self::NameDesc => 'Name Z–A',
            self::PriceAsc => 'Preis aufsteigend',
            self::PriceDesc => 'Preis absteigend',
            self::Newest => 'Neuheiten',
        };
    }

    public function isDefault(): bool
    {
        return self::Recommended === $this;
    }
}
