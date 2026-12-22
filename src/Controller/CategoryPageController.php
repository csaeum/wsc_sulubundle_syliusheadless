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

namespace WSC\SuluSyliusHeadlessBundle\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQuery;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingQueryFactory;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\ListingSort;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\Pagination;
use WSC\SuluSyliusHeadlessBundle\Catalog\Listing\VariantListingBuilder;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductPage;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteRegistrar;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Seo\HreflangResolver;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;

/**
 * Die Seite einer Kategorie.
 *
 * Blättern, Sortieren und die Auswahl einer Unterkategorie stehen vollständig
 * in der Adresse (`?page=2&sort=price&taxon[]=mens_t_shirts`). Damit ist jede
 * Ansicht teilbar und mit dem Zurück-Knopf erreichbar — und dieselbe Adresse
 * liefert morgen dieselbe Ansicht.
 *
 * Die Produkte kommen mit **einer** Abfrage: Der Kategoriefilter der Shop-API
 * schliesst den Unterbaum ein, die Kinder müssen also nicht einzeln abgefragt
 * werden. Nachgeladen werden nur die Namen der Unterkategorien für die
 * Filterleiste.
 *
 * @extends ShopPageController<Taxon>
 */
final readonly class CategoryPageController extends ShopPageController
{
    public function __construct(
        ShopRequestContext $requestContext,
        ShopContextResolver $contextResolver,
        ShopRouteRegistrar $registrar,
        ShopUrlGenerator $urls,
        Environment $twig,
        LoggerInterface $logger,
        private TaxonRepository $taxons,
        private ProductRepository $products,
        private VariantListingBuilder $variantListings,
        private ListingQueryFactory $listingQueries,
        private ShopRouteConfig $routeConfig,
        private RobotsResolver $robots,
        private HreflangResolver $hreflang,
        private int $itemsPerPage = 24,
    ) {
        parent::__construct($requestContext, $contextResolver, $registrar, $urls, $twig, $logger);
    }

    protected function load(string $code, CatalogCacheContext $context): object
    {
        return $this->taxons->findByCode($code, $context);
    }

    protected function slugOf(object $subject): string
    {
        return $subject->slug;
    }

    /**
     * @return array<string, mixed>
     */
    protected function templateVariables(
        object $subject,
        CatalogCacheContext $context,
        Request $request,
        ?string $variantCode = null,
    ): array {
        $listing = $this->listingQueries->fromRequest($request, $subject);

        // Auf Variantenebene gilt der Preisbereich für die Varianten (er geht nicht an die API),
        // sonst nur, wenn die Shop-API den Filter kennt (#12) — sie würde ihn sonst still übergehen.
        $variantPage = $subject->variantListing
            ? $this->variantListings->build(
                $context,
                $listing->apiParameters($subject->code, false),
                $listing->sort,
                $listing->page,
                $this->itemsPerPage,
                $listing->priceFrom,
                $listing->priceTo,
            )
            : null;

        $apiPrice = null === $variantPage && $this->products->supportsPriceFilter($context);

        // Ohne Variantenebene (Kennzeichen aus oder Kategorie zu gross) die Hauptartikel wie bisher.
        $page = null === $variantPage
            ? $this->products->findListingPage(
                $context,
                $listing->page,
                $this->itemsPerPage,
                $listing->apiParameters($subject->code, $apiPrice),
            )
            : new ProductPage([], $variantPage->totalItems);

        $pagination = new Pagination($listing->page, $this->itemsPerPage, $page->totalItems);

        if ($pagination->isBeyondEnd()) {
            // Die Shop-API liefert hier 200 mit leerer Liste. Ausgeliefert wäre
            // das eine unbegrenzte Menge leerer Seiten, die eine Suchmaschine
            // bereitwillig aufsammelt.
            throw new NotFoundHttpException(\sprintf(
                'Die Kategorie "%s" hat keine Seite %d.',
                $subject->code,
                $listing->page,
            ));
        }

        $webspaceKey = $this->requestContext->webspace($request);
        $globalDefault = null !== $webspaceKey ? $this->routeConfig->robotsDefault($webspaceKey) : null;

        return [
            'taxon' => $subject,
            'products' => $page->products,
            // Kacheln auf Variantenebene (#43); null, wenn die Kategorie Hauptartikel zeigt.
            'variantItems' => $variantPage?->items,
            'total' => $page->totalItems,
            'pagination' => $pagination,
            'listing' => $listing,
            'sorts' => ListingSort::all(),
            'subcategories' => $this->taxons->findChildren($subject, $context),
            'sortParameter' => ListingQuery::SORT_PARAMETER,
            // Das Preisformular nur, wenn es wirkt: auf Variantenebene immer, sonst mit dem Filter der Shop-API.
            'priceFilter' => null !== $variantPage || $apiPrice,
            'priceFromParameter' => ListingQuery::PRICE_FROM_PARAMETER,
            'priceToParameter' => ListingQuery::PRICE_TO_PARAMETER,
            'currencyCode' => $context->currencyCode,
            // Das Robots-Meta-Tag (#22), immer ausgeschrieben: "noindex,follow"
            // für eine abweichende Ansicht (Filter, Sortierung), sonst die
            // globale Voreinstellung — siehe RobotsResolver::forListing().
            'robots' => $this->robots->forListing($listing->isNarrowed(), $globalDefault)->value,
            // Die Adressen derselben unveränderten Kategorie in jeder Sprache
            // dieses Webspace (#24) — nie die aktuelle Filter- oder
            // Sortieransicht, dieselbe Ebene wie das Canonical-Tag im Template.
            'alternates' => null !== $webspaceKey
                ? $this->hreflang->forTaxon($subject->code, $webspaceKey, $request->getHost(), $request->getScheme())
                : [],
        ];
    }

    protected function template(): string
    {
        return '@WSCSuluSyliusHeadless/pages/category.html.twig';
    }

    protected function type(): ShopResourceType
    {
        return ShopResourceType::Taxon;
    }
}
