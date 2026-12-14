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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sulu\Route\Application\Routing\Matcher\RouteCollectionForRequestLoaderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductOptionRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSlugGenerator;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopUnavailableException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Macht aus einer noch unbekannten Shop-Adresse eine Route.
 *
 * Sulu fragt seine eingetragenen Routen zuerst (Priorität 100) und nimmt die
 * erste nicht-leere Antwort. Dieser Loader läuft mit **Priorität 10** und kommt
 * damit erst dran, wenn keine redaktionelle Seite passt: Eine Sulu-Seite kann
 * von einer Shop-Adresse also gar nicht verdeckt werden — das ist keine Regel,
 * die jemand einhalten muss, sondern eine Eigenschaft des Aufbaus.
 *
 * Gearbeitet wird in der Reihenfolge der Kosten: erst Zeichenketten, dann die
 * Datenbank, erst zuletzt der Shop.
 */
final readonly class ShopRouteLoader implements RouteCollectionForRequestLoaderInterface
{
    /**
     * So lange soll ein Client warten, bevor er es erneut versucht.
     */
    private const int RETRY_AFTER_SECONDS = 120;

    public function __construct(
        private ShopRequestContext $requestContext,
        private ShopRouteConfig $config,
        private ShopPathParser $parser,
        private ShopContextResolver $contextResolver,
        private ProductRepository $products,
        private TaxonRepository $taxons,
        private ProductOptionRepository $options,
        private VariantSlugGenerator $variantSlugs,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function getRouteCollectionForRequest(Request $request): RouteCollection
    {
        $empty = new RouteCollection();

        $webspaceKey = $this->requestContext->webspace($request);
        $slugPath = $this->requestContext->slug($request);

        if (null === $webspaceKey || null === $slugPath || !$this->config->knowsWebspace($webspaceKey)) {
            return $empty;
        }

        $locale = $request->getLocale();
        $shopPath = $this->parser->parse($slugPath, $webspaceKey, $locale);

        // Ohne Marker-Segment ist das Bundle nicht zuständig. Der häufigste
        // Fall überhaupt — und er kostet hier nichts.
        if (null === $shopPath) {
            return $empty;
        }

        $resolved = $this->resolve($shopPath, $webspaceKey, $locale);

        if (null === $resolved) {
            return $empty;
        }

        $collection = new RouteCollection();
        $collection->add(
            ShopRouteDefaults::routeName($resolved->type, $resolved->resourceId),
            new SymfonyRoute(
                \rawurldecode($request->getPathInfo()),
                ShopRouteDefaults::forType($resolved->type, $resolved->resourceId),
                host: $request->getHost(),
            ),
        );

        return $collection;
    }

    /**
     * Fragt den Shop nach dem Slug.
     *
     * Ein unbekannter Slug ist kein Fehler, sondern eine Adresse, die es nicht
     * gibt — Sulu zeigt dann seine gewohnte 404-Seite. Eine **Störung** des
     * Shops wird dagegen nie in ein 404 verwandelt: Sie endet mit **503**,
     * damit nicht ein Ausfall stillschweigend den halben Katalog aus dem Index
     * nimmt (#20).
     */
    private function resolve(ShopPath $path, string $webspaceKey, string $locale): ?ShopResolvedResource
    {
        try {
            $context = $this->contextResolver->forWebspace($webspaceKey, $locale);
        } catch (ShopUnavailableException $exception) {
            // Der Shop ist nicht da. Die Adresse **gibt es** — sie kann nur
            // gerade nicht bedient werden. Würde hier `null` zurückkommen,
            // zeigte Sulu seine 404-Seite und erklärte damit jede Shop-Adresse
            // für ungültig, solange die Störung dauert.
            throw $this->unavailable($path, $exception);
        } catch (ShopContextException $exception) {
            $this->logger->warning(
                'Shop-Adresse "{path}" wird nicht bedient: {reason}',
                ['path' => $path->slug, 'reason' => $exception->getMessage()],
            );

            return null;
        }

        try {
            return match ($path->type) {
                ShopResourceType::Product => $this->resolveProductOrVariant($path->slug, $context),
                ShopResourceType::Taxon => new ShopResolvedResource(
                    ShopResourceType::Taxon,
                    $this->taxons->findBySlug($path->slug, $context)->code,
                ),
                // Unerreichbar: Eine Variante teilt sich ihren Marker mit dem
                // Produkt (#21), und ShopPathParser::parse() versucht diesen
                // immer zuerst als Produkt — siehe ShopResourceType.
                ShopResourceType::Variant => throw new \LogicException(
                    'ShopPathParser liefert für einen Marker niemals ShopResourceType::Variant.',
                ),
            };
        } catch (SyliusApiNotFoundException) {
            // Der Shop antwortet und kennt den Slug nicht: Die Adresse gibt es
            // nicht. Sulu zeigt seine gewohnte 404-Seite.
            return null;
        } catch (SyliusApiException $exception) {
            throw $this->unavailable($path, $exception);
        }
    }

    /**
     * Löst eine Adresse unter dem Produkt-Marker auf — als Produkt, oder,
     * wenn das scheitert, als **noch nie ausgelieferte** Variantenadresse
     * (#21).
     *
     * Genau dieser zweite Weg ist der Grund für die ganze Methode: Ohne ihn
     * würde eine Suchmaschine, die eine Variantenadresse aus einer früheren
     * Sitzung noch kennt — oder nach einem geleerten Cache einfach die erste
     * überhaupt —, mit einem waschechten 404 abgewiesen, obwohl es das
     * Produkt und die Ausführung im Shop weiterhin gibt. Der Fehler wäre
     * unser eigener, die Meldung in der Search Console träfe trotzdem den
     * Shop.
     *
     * @throws SyliusApiNotFoundException wenn auch das nicht zu einer echten Ausführung führt
     */
    private function resolveProductOrVariant(string $slug, CatalogCacheContext $context): ShopResolvedResource
    {
        try {
            return new ShopResolvedResource(ShopResourceType::Product, $this->products->findBySlug($slug, $context)->code);
        } catch (SyliusApiNotFoundException $exception) {
            return $this->resolveVariant($slug, $context) ?? throw $exception;
        }
    }

    /**
     * Zerlegt den Slug an jedem Bindestrich in ein mögliches Produkt-Präfix
     * und ein Anhängsel — vom längsten Präfix zum kürzesten, denn ein
     * Produkt-Slug kann selbst Bindestriche enthalten
     * (`beach-bonfire-beauty-s-petite`: erst bei drei von vier Versuchen
     * stimmt das Präfix). Passt ein Präfix zu einem echten Produkt, gilt der
     * Rest als Adress-Anhängsel einer seiner Ausführungen — trifft **keine**
     * darauf zu, ist die Adresse ungültig, unabhängig davon, ob ein kürzeres
     * Präfix zufällig auch existiert.
     */
    private function resolveVariant(string $slug, CatalogCacheContext $context): ?ShopResolvedResource
    {
        $segments = \explode('-', $slug);

        for ($cut = \count($segments) - 1; $cut >= 1; --$cut) {
            $candidateSlug = \implode('-', \array_slice($segments, 0, $cut));
            $suffix = \implode('-', \array_slice($segments, $cut));

            try {
                $product = $this->products->findBySlug($candidateSlug, $context, withVariants: true);
            } catch (SyliusApiNotFoundException) {
                continue;
            }

            return $this->resolveVariantOf($product, $suffix, $context);
        }

        return null;
    }

    private function resolveVariantOf(Product $product, string $suffix, CatalogCacheContext $context): ?ShopResolvedResource
    {
        $options = $this->options->findForProduct($product, $context);

        foreach ($product->variants() as $variant) {
            if ($this->variantSlugs->generate($variant, $options) === $suffix) {
                return new ShopResolvedResource(
                    ShopResourceType::Variant,
                    ShopRouteDefaults::variantResourceId($product->code, $variant->code),
                );
            }
        }

        return null;
    }

    /**
     * Eine Störung wird zur Störungsantwort, nicht zu einem Serverfehler.
     *
     * Ein 500 im Routing zöge die ganze Seite mit — auch dann, wenn nur der
     * Shop hustet. Der Aufruf landet dadurch in derselben Fehlerseite wie ein
     * Ausfall im Controller, mit demselben Statuscode.
     */
    private function unavailable(ShopPath $path, \Throwable $exception): ServiceUnavailableHttpException
    {
        $this->logger->error(
            'Shop-Adresse "{path}" konnte nicht aufgelöst werden: {reason}',
            ['path' => $path->slug, 'reason' => $exception->getMessage()],
        );

        return new ServiceUnavailableHttpException(
            self::RETRY_AFTER_SECONDS,
            'Der Shop ist gerade nicht erreichbar.',
            $exception,
        );
    }
}
