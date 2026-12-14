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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductAttribute;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOption;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductOptionRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSelector;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSlugGenerator;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\PriceBasis\PriceBasisClient;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopDeliveredAddress;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteDefaults;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteRegistrar;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Seo\HreflangResolver;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsDirective;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;

/**
 * Die Seite eines Produkts.
 *
 * Die Auswahl der Ausführung kommt aus der Adresse
 * (`?option[dress_size]=dress_s`). Das ist der Weg, den das Formular ohne
 * JavaScript geht; mit Skript wird dieselbe Auswahl ohne Seitenwechsel
 * umgeschaltet. Beide Wege führen zum selben Ergebnis — deshalb entsteht die
 * Seite immer vollständig, auch wenn niemand etwas ausgewählt hat.
 *
 * Eine vollständig gewählte Ausführung bekommt zusätzlich eine zweite,
 * sprechende Adresse (#21) — `/p/beach-bonfire-beauty-s-petite` neben
 * `/p/beach-bonfire-beauty`. Diese Seite bleibt trotzdem die eine kanonische
 * Adresse des Produkts: Was im `<head>` als Canonical steht, entscheidet das
 * Template über {@see \WSC\SuluSyliusHeadlessBundle\Twig\ShopUrlExtension},
 * nicht diese Klasse.
 *
 * @extends ShopPageController<Product>
 */
final readonly class ProductPageController extends ShopPageController
{
    /**
     * Name des Adresszusatzes für die Auswahl.
     */
    public const string OPTION_PARAMETER = 'option';

    public function __construct(
        ShopRequestContext $requestContext,
        ShopContextResolver $contextResolver,
        ShopRouteRegistrar $registrar,
        ShopUrlGenerator $urls,
        Environment $twig,
        LoggerInterface $logger,
        private ProductRepository $products,
        private ProductOptionRepository $options,
        private VariantSelector $selector,
        private VariantSlugGenerator $variantSlugs,
        private ShopRouteConfig $routeConfig,
        private RobotsResolver $robots,
        private HreflangResolver $hreflang,
        private PriceBasisClient $priceBasis,
    ) {
        parent::__construct($requestContext, $contextResolver, $registrar, $urls, $twig, $logger);
    }

    protected function load(string $code, CatalogCacheContext $context): object
    {
        // Mit Varianten: Preis und Verfügbarkeit jeder Ausführung stehen damit
        // beim Seitenaufbau bereit und brauchen später keinen Nachschlag.
        return $this->products->findByCode($code, $context, withVariants: true);
    }

    protected function slugOf(object $subject): string
    {
        return $subject->slug;
    }

    /**
     * Bei einer Variantenadresse (#21) gilt **deren** Adresse als
     * ausgeliefert, nicht die des Produkts — sonst hielte die
     * Weiterleitungsprüfung der Basisklasse die Variantenadresse für einen
     * veralteten Produkt-Slug und leitete sie sofort wieder auf das Produkt
     * zurück.
     *
     * Die Adresse wird dabei **frisch** aus den aktuellen Optionswerten
     * gebildet, nicht aus der gemerkten Zeichenkette übernommen: Ändert sich
     * das Label eines Werts im Shop, muss die alte Adresse ebenso
     * weiterleiten können wie ein geänderter Produkt-Slug es heute schon tut.
     *
     * @param Product $subject
     */
    protected function deliveredAddress(
        string $code,
        object $subject,
        CatalogCacheContext $context,
        ?string $variantCode,
    ): ShopDeliveredAddress {
        if (null === $variantCode) {
            return parent::deliveredAddress($code, $subject, $context, $variantCode);
        }

        $variant = $this->findVariant($subject, $variantCode);

        if (null === $variant) {
            // Die Ausführung gibt es nicht mehr — umbenannt oder entfernt.
            // Anders als beim Produkt selbst nie eine Weiterleitung: Die
            // gemeinte Auswahl kennt niemand mehr, wohin sollte sie zeigen?
            throw new NotFoundHttpException(\sprintf(
                'Der Shop kennt die Ausführung "%s" von "%s" nicht mehr.',
                $variantCode,
                $code,
            ));
        }

        $suffix = $this->variantSlugs->generate($variant, $this->options->findForProduct($subject, $context));

        if (null === $suffix) {
            // Die Auswahlgruppe hinter der Adresse gibt es im Shop nicht
            // mehr — dieselbe Lage wie ein Optionscode ohne Label (#17), nur
            // an der Adresse statt an der Auswahlbox.
            throw new NotFoundHttpException(\sprintf(
                'Die Adresse der Ausführung "%s" lässt sich nicht mehr bilden.',
                $variantCode,
            ));
        }

        return new ShopDeliveredAddress(
            ShopResourceType::Variant,
            ShopRouteDefaults::variantResourceId($code, $variant->code),
            $this->urls->variantSlug($subject, $suffix),
        );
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
        $options = $this->options->findForProduct($subject, $context);

        $variant = null !== $variantCode ? $this->findVariant($subject, $variantCode) : null;
        $variant ??= $this->selector->select($subject, $this->chosenValues($request));

        $attributes = $this->products->findAttributes($subject->code, $context);

        return [
            'product' => $subject,
            'options' => $options,
            'variants' => $subject->variants(),
            'variant' => $variant,
            'selected' => $this->selector->valuesOf($variant),
            'attributes' => $attributes,
            'optionParameter' => self::OPTION_PARAMETER,
            // Varianten, bei denen die Steuer auf den Preis aufgeschlagen wird (#75). Leer, wenn der Shop nichts sagt.
            'taxOnTop' => $this->priceBasis->variantsWithTaxOnTop($context->channelCode, $subject->code),
            // Die teilbare Adresse der gerade gezeigten Ausführung (#21) —
            // unabhängig davon, ob sie über das Formular gewählt wurde oder
            // schon in der Adresse stand. Erst dieses Merken macht eine per
            // Formular gewählte Kombination beim ersten Mal schon teilbar,
            // nicht erst beim zweiten Aufruf.
            'variantUrl' => $this->rememberAndUrlOf($subject, $variant, $options, $request),
            // Das Robots-Meta-Tag (#22) — immer ausgeschrieben, auch als
            // "index,follow": Ein fehlendes Tag gilt zwar ebenfalls als diese
            // Voreinstellung, aber nicht jede Suchmaschine liest das
            // zuverlässig als bewusste Entscheidung.
            'robots' => $this->robotsFor($subject, $variantCode, $attributes, $request)->value,
            // Die Adressen desselben Produkts in jeder Sprache dieses
            // Webspace (#24) — leer ausserhalb einer erkannten Anfrage, statt
            // mit einer Ausnahme abzubrechen.
            'alternates' => $this->alternatesFor($subject, $request),
        ];
    }

    protected function template(): string
    {
        return '@WSCSuluSyliusHeadless/pages/product.html.twig';
    }

    protected function type(): ShopResourceType
    {
        return ShopResourceType::Product;
    }

    /**
     * Liest die Auswahl aus der Adresse.
     *
     * Was keine Zeichenkette ist, wird übergangen: Ein Adresszusatz ist
     * niemandes Versprechen, und eine Produktseite darf an einem fremden
     * Anhängsel nicht scheitern.
     *
     * @return array<string, string>
     */
    private function chosenValues(Request $request): array
    {
        $chosen = [];

        foreach ($request->query->all(self::OPTION_PARAMETER) as $optionCode => $valueCode) {
            if (\is_string($optionCode) && \is_string($valueCode) && '' !== $valueCode) {
                $chosen[$optionCode] = $valueCode;
            }
        }

        return $chosen;
    }

    private function findVariant(Product $product, string $variantCode): ?ProductVariant
    {
        foreach ($product->variants() as $variant) {
            if ($variant->code === $variantCode) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Die Ebene "Hauptartikel" gilt für die Produktseite und für jede ihrer
     * Variantenadressen gleich (#22) — siehe {@see RobotsResolver}.
     *
     * @param list<ProductAttribute> $attributes
     */
    private function robotsFor(
        Product $product,
        ?string $variantCode,
        array $attributes,
        Request $request,
    ): RobotsDirective {
        $override = $this->robots->overrideFromAttributes($attributes);

        $webspaceKey = $this->requestContext->webspace($request);
        $globalDefault = null !== $webspaceKey ? $this->routeConfig->robotsDefault($webspaceKey) : null;

        return null !== $variantCode
            ? $this->robots->forVariant($override, $globalDefault)
            : $this->robots->forProduct($override, $globalDefault);
    }

    /**
     * @return list<array{locale: string, url: string}>
     */
    private function alternatesFor(Product $product, Request $request): array
    {
        $webspaceKey = $this->requestContext->webspace($request);

        if (null === $webspaceKey) {
            return [];
        }

        return $this->hreflang->forProduct($product->code, $webspaceKey, $request->getHost(), $request->getScheme());
    }

    /**
     * @param list<ProductOption> $options
     */
    private function rememberAndUrlOf(
        Product $product,
        ?ProductVariant $variant,
        array $options,
        Request $request,
    ): ?string {
        if (null === $variant) {
            return null;
        }

        $suffix = $this->variantSlugs->generate($variant, $options);

        if (null === $suffix) {
            return null;
        }

        $webspaceKey = $this->requestContext->webspace($request);

        if (null === $webspaceKey) {
            return null;
        }

        $locale = $request->getLocale();
        $slug = $this->urls->variantSlug($product, $suffix);

        $this->registrar->remember(
            ShopResourceType::Variant,
            ShopRouteDefaults::variantResourceId($product->code, $variant->code),
            $this->urls->slugPath(ShopResourceType::Variant, $slug, $webspaceKey, $locale),
            $webspaceKey,
            $locale,
        );

        return $this->urls->forVariant($product, $suffix, $webspaceKey, $locale);
    }
}
