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

namespace WSC\SuluSyliusHeadlessBundle\Routing;

use WSC\SuluSyliusHeadlessBundle\Seo\RobotsDirective;

/**
 * Beantwortet, wie die Adressen eines Webspace aufgebaut sind.
 *
 * Die Werte stehen bei den Channels, weil sie dieselbe Einheit beschreiben:
 * ein Webspace mit seinem Shop und seinen Sprachen. Fehlt der Abschnitt
 * `routes`, gelten die Standard-Marker — eine bestehende Konfiguration bleibt
 * damit gültig.
 */
final readonly class ShopRouteConfig
{
    /**
     * Ohne Angabe gelten die englischen Kurzformen. `k` für Kategorie ist
     * eine deutsche Vorliebe und gehört deshalb in die Konfiguration, nicht
     * in den Standard eines Bundles, das auch anderswo laufen soll.
     */
    public const string DEFAULT_PRODUCT_MARKER = 'p';
    public const string DEFAULT_CATEGORY_MARKER = 'c';

    /**
     * Der Pfad der Suchseite, wenn nichts anderes hinterlegt ist.
     *
     * Anders als Produkt und Kategorie trägt die Suche **kein** Marker-Segment:
     * Sie ist eine einzelne Seite, keine Art von Seiten. Der Wert ist deshalb
     * der vollständige Slug innerhalb des Webspace, nicht dessen erstes
     * Segment — `suche`, `shop/suche` und `search` sind gleichermassen möglich.
     */
    public const string DEFAULT_SEARCH_SLUG = 'search';

    /**
     * Der Pfad der Warenkorbseite, wenn nichts anderes hinterlegt ist (#26).
     *
     * Wie die Suche eine einzelne Seite, kein Marker-Segment: der vollständige
     * Slug innerhalb des Webspace.
     */
    public const string DEFAULT_CART_SLUG = 'cart';

    /**
     * Die Aktionen unter der Warenkorbseite (`/warenkorb/add` …). Wie bei der
     * Sofortsuche bewusst nicht einstellbar: Es sind Schnittstellen der eigenen
     * Formulare, keine sichtbaren Adressen.
     */
    public const string CART_ADD = 'add';
    public const string CART_UPDATE = 'update';
    public const string CART_REMOVE = 'remove';
    /** Gutschein einlösen und wieder herausnehmen (#29). */
    public const string CART_COUPON = 'coupon';
    public const string CART_COUPON_REMOVE = 'coupon-remove';
    public const string CART_CHECKOUT = 'checkout';
    public const array CART_ACTIONS = [
        self::CART_ADD,
        self::CART_UPDATE,
        self::CART_REMOVE,
        self::CART_COUPON,
        self::CART_COUPON_REMOVE,
        self::CART_CHECKOUT,
    ];

    /**
     * Der Mini-Warenkorb (#27): ein lesender Abruf unter der Warenkorbseite, den nur das
     * eigene Skript aufruft. Keine Aktion (GET, ändert nichts) und deshalb nicht in
     * `CART_ACTIONS`, die ausschliesslich POST annehmen.
     */
    public const string CART_MINI = 'mini';

    /**
     * Die Dankesseite nach dem Kauf (#31): ein lesender Abruf unter der Warenkorbseite, auf den Sylius
     * nach dem Checkout zurückleitet.
     */
    public const string CART_THANKS = 'thanks';

    /**
     * Das Segment, das die Sofortsuche unter der Suchseite anhängt (#60).
     *
     * Bewusst **nicht** einstellbar: Es ist keine sichtbare Adresse, sondern
     * eine Schnittstelle, die nur das eigene Skript aufruft. Jeder Schalter
     * mehr wäre eine Stelle, an der Skript und Server auseinanderlaufen.
     */
    public const string SUGGEST_SEGMENT = 'suggest';

    /**
     * @param array<string, array<string, mixed>> $channels Zuordnung Webspace zu Channel, Sprachen und Adressen
     */
    public function __construct(
        private array $channels,
    ) {
    }

    /**
     * Das Marker-Segment einer Art in dieser Sprache, etwa `p` oder `k`.
     *
     * `Variant` teilt sich das Segment mit `Product` (#21) — eine Ausführung
     * ist keine eigene Adressart, sondern eine zweite Adresse desselben
     * Produkts. Ein eigener Konfigurationsschlüssel dafür wäre ein Ort, an
     * dem beide Marker versehentlich auseinanderlaufen könnten.
     */
    public function marker(string $webspaceKey, string $suluLocale, ShopResourceType $type): string
    {
        [$key, $default] = match ($type) {
            ShopResourceType::Product, ShopResourceType::Variant => ['product', self::DEFAULT_PRODUCT_MARKER],
            ShopResourceType::Taxon => ['category', self::DEFAULT_CATEGORY_MARKER],
        };

        $configured = $this->routes($webspaceKey)[$key][$suluLocale] ?? null;

        return \is_string($configured) && '' !== $configured ? $configured : $default;
    }

    /**
     * Die Art zu einem Segment — oder null, wenn es keiner ist.
     *
     * Bei einem geteilten Marker gewinnt `Product`: Ohne bereits gemerkte
     * Adresse lässt sich einem Segment allein nicht ansehen, ob es ein
     * Produkt- oder ein Variantenslug ist — siehe {@see ShopResourceType}.
     */
    public function typeForMarker(string $webspaceKey, string $suluLocale, string $segment): ?ShopResourceType
    {
        foreach (ShopResourceType::cases() as $type) {
            if ($this->marker($webspaceKey, $suluLocale, $type) === $segment) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Der Slug der Suchseite in dieser Sprache, ohne führenden Schrägstrich.
     */
    public function searchSlug(string $webspaceKey, string $suluLocale): string
    {
        $configured = $this->routes($webspaceKey)['search'][$suluLocale] ?? null;

        if (!\is_string($configured)) {
            return self::DEFAULT_SEARCH_SLUG;
        }

        $configured = \trim($configured, '/');

        return '' !== $configured ? $configured : self::DEFAULT_SEARCH_SLUG;
    }

    /**
     * Der Slug der Warenkorbseite in dieser Sprache, ohne führenden Schrägstrich.
     */
    public function cartSlug(string $webspaceKey, string $suluLocale): string
    {
        $configured = $this->routes($webspaceKey)['cart'][$suluLocale] ?? null;

        if (!\is_string($configured)) {
            return self::DEFAULT_CART_SLUG;
        }

        $configured = \trim($configured, '/');

        return '' !== $configured ? $configured : self::DEFAULT_CART_SLUG;
    }

    public function knowsWebspace(string $webspaceKey): bool
    {
        return isset($this->channels[$webspaceKey]);
    }

    /**
     * Die globale Voreinstellung des Robots-Meta-Tags dieses Webspace (#22),
     * oder `null`, wenn keine hinterlegt oder der Wert unbekannt ist.
     */
    public function robotsDefault(string $webspaceKey): ?RobotsDirective
    {
        return RobotsDirective::fromValue($this->channels[$webspaceKey]['robots_default'] ?? null);
    }

    /**
     * Die Sulu-Sprachen dieses Webspace, zugeordnet auf ihre Sylius-Locale.
     *
     * Dieselbe Zuordnung, aus der auch {@see ShopContextResolver} den
     * Sylius-Kontext bildet (#23) — ein zweiter Ort dafür wäre ein Ort, an
     * dem eine neue Sprache vergessen werden könnte.
     *
     * @return array<string, string> Sulu-Locale => Sylius-Locale
     */
    public function locales(string $webspaceKey): array
    {
        $locales = $this->channels[$webspaceKey]['locales'] ?? [];

        return \is_array($locales) ? $locales : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function routes(string $webspaceKey): array
    {
        $routes = $this->channels[$webspaceKey]['routes'] ?? [];

        return \is_array($routes) ? $routes : [];
    }
}
