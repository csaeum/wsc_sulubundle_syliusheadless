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

use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;

/**
 * Baut die Adresse einer Shop-Seite.
 *
 * Die eine Stelle, an der aus Marker und Slug eine Adresse wird —
 * benutzt von den Templates, von der Weiterleitung auf die kanonische Adresse
 * und später von Canonical und Sitemap (#21 ff.). Ein zweiter Ort dafür wäre
 * ein Ort, an dem eine Schemaänderung vergessen wird.
 *
 * Das Voranstellen von Sprach- und Portalpräfix übernimmt Sulus eigener
 * Generator; hier entsteht nur der Pfad innerhalb des Webspace.
 */
final readonly class ShopUrlGenerator
{
    public function __construct(
        private ShopPathParser $parser,
        private RouteGeneratorInterface $routeGenerator,
        private ?RequestAnalyzerInterface $requestAnalyzer = null,
    ) {
    }

    /**
     * @param int-mask-of<UrlGeneratorInterface::*> $referenceType absolut fürs Canonical-Tag (#21), sonst der Standard
     */
    public function forProduct(
        Product $product,
        ?string $webspaceKey = null,
        ?string $locale = null,
        int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH,
    ): string {
        return $this->generate(ShopResourceType::Product, $product->slug, $webspaceKey, $locale, $referenceType);
    }

    public function forTaxon(Taxon $taxon, ?string $webspaceKey = null, ?string $locale = null): string
    {
        return $this->generate(ShopResourceType::Taxon, $taxon->slug, $webspaceKey, $locale);
    }

    /**
     * Die zweite, sprechende Adresse einer Ausführung (#21).
     *
     * `$variantSlugSuffix` kommt aus dem {@see \WSC\SuluSyliusHeadlessBundle\Catalog\VariantSlugGenerator}
     * — diese Klasse verbindet ihn nur noch mit dem Produkt-Slug, sie bildet
     * ihn nicht selbst. Das Verbinden steht an einer Stelle, weil dieselbe
     * Regel an drei Orten gilt: hier, bei der Weiterleitungsprüfung des
     * Controllers und beim Merken der Adresse.
     */
    public function forVariant(
        Product $product,
        string $variantSlugSuffix,
        ?string $webspaceKey = null,
        ?string $locale = null,
    ): string {
        return $this->generate(ShopResourceType::Variant, $this->variantSlug($product, $variantSlugSuffix), $webspaceKey, $locale);
    }

    /**
     * Der Slug einer Ausführung: der des Produkts, um ihr Anhängsel ergänzt.
     */
    public function variantSlug(Product $product, string $variantSlugSuffix): string
    {
        return $product->slug . '-' . $variantSlugSuffix;
    }

    /**
     * Die Adresse der Suchseite.
     *
     * Ohne Angaben gilt der Webspace der laufenden Anfrage — ein Template
     * bindet das Suchformular damit ein, ohne etwas über Webspaces zu wissen.
     */
    public function forSearch(?string $webspaceKey = null, ?string $locale = null): string
    {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate(
            $this->parser->buildSearch($webspaceKey, $locale),
            $locale,
            $webspaceKey,
        );
    }

    /**
     * Die Adresse der Sofortsuche (#60).
     *
     * Sie ist das Geschwister der Suchseite und wandert mit ihr: Liegt die
     * Suche unter `/suche`, liegt der Endpunkt unter `/suche/suggest`. Das
     * Skript im Suchformular bekommt sie deshalb vom Server und setzt nie
     * selbst eine Adresse zusammen.
     */
    public function forSuggest(?string $webspaceKey = null, ?string $locale = null): string
    {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate(
            $this->parser->buildSuggest($webspaceKey, $locale),
            $locale,
            $webspaceKey,
        );
    }

    /**
     * Die Adresse der Warenkorbseite (#26).
     */
    public function forCart(?string $webspaceKey = null, ?string $locale = null): string
    {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate(
            $this->parser->buildCart($webspaceKey, $locale),
            $locale,
            $webspaceKey,
        );
    }

    /**
     * Die Adresse des Mini-Warenkorbs (#27), den das Skript im Kopfbereich abruft.
     */
    public function forCartMini(?string $webspaceKey = null, ?string $locale = null): string
    {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate(
            $this->parser->buildCartMini($webspaceKey, $locale),
            $locale,
            $webspaceKey,
        );
    }

    /**
     * Die Adresse der Dankesseite (#31); auf sie leitet Sylius nach dem Kauf zurück.
     */
    public function forCartThanks(?string $webspaceKey = null, ?string $locale = null): string
    {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate(
            $this->parser->buildCartThanks($webspaceKey, $locale),
            $locale,
            $webspaceKey,
        );
    }

    /**
     * Die Adresse einer Warenkorb-Aktion (`add`, `update`, `remove`).
     */
    public function forCartAction(string $action, ?string $webspaceKey = null, ?string $locale = null): string
    {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate(
            $this->parser->buildCartAction($webspaceKey, $locale, $action),
            $locale,
            $webspaceKey,
        );
    }

    /**
     * Die Adresse zu einem redaktionellen Slug, wie ihn Sulu führt.
     *
     * Gebraucht für die Treffer der Suche: Im Index steht der Slug einer Seite
     * (`/caps`), nicht ihre fertige Adresse — Sprach- und Portalpräfix kommen
     * erst hier dazu. Für Produkte und Kategorien gilt derselbe Grundsatz, nur
     * tritt bei ihnen zusätzlich das Marker-Segment davor.
     */
    public function forContent(string $slug, ?string $webspaceKey = null, ?string $locale = null): string
    {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate('/' . \ltrim($slug, '/'), $locale, $webspaceKey);
    }

    /**
     * Die vollständige Adresse, wie sie im Browser steht.
     *
     * @param int-mask-of<UrlGeneratorInterface::*> $referenceType
     */
    public function generate(
        ShopResourceType $type,
        string $slug,
        ?string $webspaceKey = null,
        ?string $locale = null,
        int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH,
    ): string {
        [$webspaceKey, $locale] = $this->resolveContext($webspaceKey, $locale);

        return $this->routeGenerator->generate(
            $this->slugPath($type, $slug, $webspaceKey, $locale),
            $locale,
            $webspaceKey,
            $referenceType,
        );
    }

    /**
     * Der Pfad innerhalb des Webspace, so wie er in Sulus Route-Tabelle steht.
     */
    public function slugPath(ShopResourceType $type, string $slug, string $webspaceKey, string $locale): string
    {
        return $this->parser->build($webspaceKey, $locale, $type, $slug);
    }

    /**
     * @return array{string, string}
     *
     * @throws ShopContextException
     */
    private function resolveContext(?string $webspaceKey, ?string $locale): array
    {
        $webspaceKey ??= $this->requestAnalyzer?->getWebspace()?->getKey();
        $locale ??= $this->requestAnalyzer?->getCurrentLocalization()?->getLocale();

        if (null === $webspaceKey || null === $locale) {
            throw new ShopContextException(
                'Für eine Shop-Adresse werden Webspace und Sprache gebraucht. Ausserhalb '
                . 'einer Website-Anfrage sind sie ausdrücklich anzugeben.',
            );
        }

        return [$webspaceKey, $locale];
    }
}
