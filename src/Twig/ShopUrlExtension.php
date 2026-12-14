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

namespace WSC\SuluSyliusHeadlessBundle\Twig;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQuery;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\VariantListingItem;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchHit;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQuery;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultUrls;

/**
 * Stellt die Adressen der Shop-Seiten in Twig bereit.
 *
 * Damit kommt ein Template ohne Wissen über das Adressschema aus: Es übergibt
 * das Produkt, nicht dessen Slug. Ändert sich das Schema, ändert sich nichts
 * an den Templates — auch nicht an denen, die im Projekt überschrieben wurden.
 *
 * Die Hreflang-Alternativen (#24) stehen bewusst **nicht** hier: Sie brauchen
 * Host und Schema der laufenden Anfrage, die der Controller schon als
 * `Request $request` hat — ein zweiter Weg dorthin, über einen eigenen
 * `RequestStack`, wäre eine Stelle mehr, an der beide auseinanderlaufen
 * könnten. Die Adressen kommen deshalb, wie `robots`, als fertige
 * Template-Variable aus dem Controller.
 */
final class ShopUrlExtension extends AbstractExtension
{
    public function __construct(
        private readonly ShopUrlGenerator $urls,
        private readonly SearchResultUrls $resultUrls,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('wsc_sylius_product_url', $this->productUrl(...)),
            new TwigFunction('wsc_sylius_variant_url', $this->variantUrl(...)),
            new TwigFunction('wsc_sylius_taxon_url', $this->taxonUrl(...)),
            new TwigFunction('wsc_sylius_listing_url', $this->listingUrl(...)),
            new TwigFunction('wsc_sylius_search_url', $this->searchUrl(...)),
            new TwigFunction('wsc_sylius_search_result_url', $this->searchResultUrl(...)),
            new TwigFunction('wsc_sylius_search_suggest_url', $this->searchSuggestUrl(...)),
            new TwigFunction('wsc_sylius_cart_url', $this->cartUrl(...)),
            new TwigFunction('wsc_sylius_cart_action_url', $this->cartActionUrl(...)),
            new TwigFunction('wsc_sylius_cart_mini_url', $this->cartMiniUrl(...)),
        ];
    }

    /**
     * `$absolute` ist für das Canonical-Tag der Produktseite gedacht (#21):
     * Es steht mit Schema und Host im Quelltext, unabhängig davon, über
     * welche Adresse — die eigene oder die einer Ausführung — die Seite
     * gerade ausgeliefert wurde.
     */
    public function productUrl(Product $product, bool $absolute = false): string
    {
        return $this->urls->forProduct(
            $product,
            referenceType: $absolute ? UrlGeneratorInterface::ABSOLUTE_URL : UrlGeneratorInterface::ABSOLUTE_PATH,
        );
    }

    /**
     * Die Produktseite mit vorgewählter Variante, in der Form `?option[gruppe]=wert` (#43).
     *
     * Das ist dieselbe Seite wie die des Hauptartikels, mit anderer Auswahl; ihr Canonical zeigt
     * auf den Hauptartikel (#21). Ohne Optionen ist es die reine Produktadresse.
     */
    public function variantUrl(VariantListingItem $item): string
    {
        $url = $this->urls->forProduct($item->product);
        $selection = $item->optionSelection();

        if ([] === $selection) {
            return $url;
        }

        return $url . '?' . \http_build_query(['option' => $selection], '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * Die Warenkorbseite (#26).
     */
    public function cartUrl(): string
    {
        return $this->urls->forCart();
    }

    /**
     * Die Adresse des Mini-Warenkorbs (#27) — für das Skript im Kopfbereich.
     */
    public function cartMiniUrl(): string
    {
        return $this->urls->forCartMini();
    }

    /**
     * Die Adresse einer Warenkorb-Aktion: `add`, `update` oder `remove`.
     */
    public function cartActionUrl(string $action): string
    {
        return $this->urls->forCartAction($action);
    }

    public function taxonUrl(Taxon $taxon): string
    {
        return $this->urls->forTaxon($taxon);
    }

    /**
     * Die Adresse einer Listenansicht: Kategorie-Adresse plus Listenzustand.
     *
     * Ein Template baut damit jeden Verweis aus dem Zustand, den er herstellen
     * soll — `wsc_sylius_listing_url(listingBase, listing.withPage(2))` —, statt
     * Adressen selbst zusammenzusetzen. Entspricht der Zustand dem Standard,
     * bleibt die Adresse ohne Zusatz; es gibt für dieselbe Ansicht also nur
     * eine Adresse.
     */
    public function listingUrl(string $base, ListingQuery $query): string
    {
        return $this->withParameters($base, $query->toParameters());
    }

    /**
     * Die Adresse der Suchseite, wahlweise mit einem Suchzustand.
     *
     * Ohne Zustand ist es die nackte Adresse — das braucht das Formular als
     * `action`. Mit Zustand entsteht daraus der Verweis der Seitennavigation:
     * `wsc_sylius_search_url(query.withPageFor(group, 2), pageUrl)`.
     *
     * `$base` ist die Adresse der Seite, sofern der Aufrufer sie schon kennt —
     * die Suchseite kennt sie. Ohne Angabe wird sie aus dem Webspace der
     * laufenden Anfrage gebildet; nur so lässt sich das Suchformular auch in
     * den Kopf einer beliebigen anderen Seite hängen.
     */
    public function searchUrl(?SearchQuery $query = null, ?string $base = null): string
    {
        $base ??= $this->urls->forSearch();

        return null === $query ? $base : $this->withParameters($base, $query->toParameters());
    }

    /**
     * Die Adresse der Sofortsuche, für das Skript im Suchformular.
     */
    public function searchSuggestUrl(): string
    {
        return $this->urls->forSuggest();
    }

    /**
     * Die Adresse eines Treffers.
     *
     * Der Index kennt nur Slug und Art — die Adresse entsteht hier, und zwar
     * je Art auf ihrem eigenen Weg: ein Produkt über sein Marker-Segment, eine
     * Seite über ihren Slug. Genau deshalb steht im Index keine fertige
     * Adresse: Ein umgebautes Adressschema entwertet den Index nicht (#58).
     */
    public function searchResultUrl(SearchHit $hit): string
    {
        return $this->resultUrls->forHit($hit);
    }

    /**
     * @param array<string, scalar|list<string>> $parameters
     */
    private function withParameters(string $base, array $parameters): string
    {
        $encoded = \http_build_query($parameters, '', '&', \PHP_QUERY_RFC3986);

        return '' === $encoded ? $base : $base . '?' . $encoded;
    }
}
