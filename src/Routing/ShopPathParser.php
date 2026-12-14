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

/**
 * Zerlegt eine angefragte Adresse in Art und Slug.
 *
 * Shop-Adressen beginnen **immer** mit ihrem Marker-Segment und liegen damit
 * an der Wurzel des Webspace: `/p/winter-cap`, `/k/t-shirts/men`. Ein Produkt
 * hat dadurch genau eine Adresse, unabhängig davon, in welchen Kategorien es
 * geführt wird — und redaktionelle Seiten behalten ihren gewohnten Slug
 * (`/impressum`), weil sie nie mit einem Marker beginnen.
 *
 * Reine Zeichenketten-Arbeit: keine Datenbank, kein Shop. Das ist der
 * eigentliche Grund für die Marker — ein Pfad ohne Marker ist in einem Schritt
 * als „geht uns nichts an" erkannt, und ein Tippfehler in irgendeiner Adresse
 * kostet dadurch **keine** Anfrage.
 */
final readonly class ShopPathParser
{
    public function __construct(
        private ShopRouteConfig $config,
    ) {
    }

    /**
     * Gibt null zurück, wenn der Pfad keine Shop-Adresse sein kann.
     */
    public function parse(string $path, string $webspaceKey, string $suluLocale): ?ShopPath
    {
        $segments = \array_values(\array_filter(\explode('/', $path), static fn (string $s): bool => '' !== $s));

        if ([] === $segments) {
            return null;
        }

        $type = $this->config->typeForMarker($webspaceKey, $suluLocale, $segments[0]);

        if (null === $type) {
            return null;
        }

        $slug = \implode('/', \array_slice($segments, 1));

        if ('' === $slug) {
            // Ein Marker ohne Slug ist keine Seite, sondern eine halbe Adresse.
            return null;
        }

        return new ShopPath($type, $slug);
    }

    /**
     * Ist dieser Pfad die Suchseite dieses Webspace?
     *
     * Der Vergleich läuft über den **Slug**, also über den Pfad ohne Sprach-
     * und Portalpräfix. Ein Webspace mit `/de/` vorne fällt damit nicht aus
     * dem Raster.
     */
    public function isSearch(string $path, string $webspaceKey, string $suluLocale): bool
    {
        return \trim($path, '/') === $this->config->searchSlug($webspaceKey, $suluLocale);
    }

    /**
     * Der Pfad der Suchseite innerhalb des Webspace.
     */
    public function buildSearch(string $webspaceKey, string $suluLocale): string
    {
        return '/' . $this->config->searchSlug($webspaceKey, $suluLocale);
    }

    /**
     * Ist dieser Pfad der Vorschlags-Endpunkt der Sofortsuche?
     *
     * Er liegt als **Geschwister** unter der Suchseite (`/suche/suggest`) und
     * nicht als eigene Symfony-Route: Nur so löst Sulu Webspace und Sprache
     * aus der Adresse auf — dieselbe Auflösung, die auch die Seite benutzt.
     * Eine feste Route müsste den Webspace aus dem Hostnamen raten (#60).
     */
    public function isSuggest(string $path, string $webspaceKey, string $suluLocale): bool
    {
        return \trim($path, '/') === $this->config->searchSlug($webspaceKey, $suluLocale)
            . '/' . ShopRouteConfig::SUGGEST_SEGMENT;
    }

    public function buildSuggest(string $webspaceKey, string $suluLocale): string
    {
        return $this->buildSearch($webspaceKey, $suluLocale) . '/' . ShopRouteConfig::SUGGEST_SEGMENT;
    }

    public function isCart(string $path, string $webspaceKey, string $suluLocale): bool
    {
        return \trim($path, '/') === $this->config->cartSlug($webspaceKey, $suluLocale);
    }

    /**
     * Die Aktion, wenn dieser Pfad ein Geschwister der Warenkorbseite ist
     * (`add`, `update`, `remove`), sonst null.
     *
     * Wie die Sofortsuche liegen sie **unter** der Seite und nicht als feste
     * Symfony-Route: Nur so löst Sulu Webspace und Sprache aus der Adresse auf.
     */
    public function cartAction(string $path, string $webspaceKey, string $suluLocale): ?string
    {
        $prefix = $this->config->cartSlug($webspaceKey, $suluLocale) . '/';
        $path = \trim($path, '/');

        if (!\str_starts_with($path, $prefix)) {
            return null;
        }

        $action = \substr($path, \strlen($prefix));

        return \in_array($action, ShopRouteConfig::CART_ACTIONS, true) ? $action : null;
    }

    /**
     * Ob dieser Pfad der Mini-Warenkorb unter der Warenkorbseite ist (#27).
     */
    public function isCartMini(string $path, string $webspaceKey, string $suluLocale): bool
    {
        return \trim($path, '/') === \trim($this->buildCartMini($webspaceKey, $suluLocale), '/');
    }

    /**
     * Ob dieser Pfad die Dankesseite unter der Warenkorbseite ist (#31).
     */
    public function isCartThanks(string $path, string $webspaceKey, string $suluLocale): bool
    {
        return \trim($path, '/') === \trim($this->buildCartThanks($webspaceKey, $suluLocale), '/');
    }

    public function buildCartThanks(string $webspaceKey, string $suluLocale): string
    {
        return $this->buildCart($webspaceKey, $suluLocale) . '/' . ShopRouteConfig::CART_THANKS;
    }

    public function buildCartMini(string $webspaceKey, string $suluLocale): string
    {
        return $this->buildCart($webspaceKey, $suluLocale) . '/' . ShopRouteConfig::CART_MINI;
    }

    public function buildCart(string $webspaceKey, string $suluLocale): string
    {
        return '/' . $this->config->cartSlug($webspaceKey, $suluLocale);
    }

    public function buildCartAction(string $webspaceKey, string $suluLocale, string $action): string
    {
        return $this->buildCart($webspaceKey, $suluLocale) . '/' . $action;
    }

    /**
     * Setzt eine Adresse wieder zusammen.
     */
    public function build(string $webspaceKey, string $suluLocale, ShopResourceType $type, string $slug): string
    {
        return '/' . $this->config->marker($webspaceKey, $suluLocale, $type) . '/' . \trim($slug, '/');
    }
}
