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

namespace WSC\SuluSyliusHeadlessBundle\Seo;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;

/**
 * Findet die Adressen eines Produkts oder einer Kategorie in jeder Sprache
 * desselben Webspace, für das `hreflang`-Attribut der Shop-Seiten (#24).
 *
 * **Bewusste Grenze:** Nur Sprachen **innerhalb eines** Webspace — ein
 * Sprachpräfix wie `/de`, kein eigener Domainaufbau je Land. Dieses Bundle
 * spricht heute mit genau **einer** Sylius-API-Basis-URL
 * (`wsc_sulu_sylius_headless.api.base_url`); welchen Channel sie liefert,
 * bestimmt Sylius allein über den Hostnamen dieser Adresse (siehe
 * {@see ShopContextResolver::forWebspace()}). Ein Aufbau mit einer eigenen
 * Domain je Land — und damit einem eigenen Sylius-Channel je Domain — würde
 * mehrere Basis-URLs brauchen; das ist die Aufgabe des Domain-Switchers aus
 * Phase 7 (#32–#34), nicht dieser Klasse.
 *
 * **Nachschlag über den Code, nicht über den Slug**: Der Slug einer Kategorie
 * unterscheidet sich zwischen Sprachen tatsächlich (#23) — ein Produkt oder
 * eine Kategorie in einer anderen Sprache lässt sich deshalb nur über ihren
 * sprachneutralen Code wiederfinden, nie über den Slug der aktuellen Seite.
 *
 * **Kein eigener Übersetzungs-Fallback**: Fehlt eine Übersetzung, liefert die
 * Shop-API selbst die der Standardsprache — live geprüft (Sylius fällt bei
 * einer unbekannten Sprache auf die Sprachfamilie, sonst auf die
 * Channel-Standardsprache zurück). Eine zweite Fallback-Logik hier wäre eine
 * Stelle, an der sie von Sylius' eigenem Verhalten abweichen könnte.
 *
 * Eine Fehlkonfiguration einer **einzelnen** Sprache (etwa am Channel nicht
 * freigegeben) lässt nur deren Alternate entfallen — anders als beim
 * Haupt-Kontext einer Seite darf eine SEO-Zusatzangabe die ganze Seite nicht
 * mitreissen.
 */
final readonly class HreflangResolver
{
    public function __construct(
        private ShopRouteConfig $routeConfig,
        private ShopContextResolver $contextResolver,
        private ShopAbsoluteUrlResolver $urls,
        private ProductRepository $products,
        private TaxonRepository $taxons,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @return list<array{locale: string, url: string}>
     */
    public function forProduct(string $productCode, string $webspaceKey, string $host, string $scheme): array
    {
        return $this->resolve(
            ShopResourceType::Product,
            $webspaceKey,
            $host,
            $scheme,
            fn (string $suluLocale) => $this->products->findByCode(
                $productCode,
                $this->contextResolver->forWebspace($webspaceKey, $suluLocale),
            )->slug,
        );
    }

    /**
     * @return list<array{locale: string, url: string}>
     */
    public function forTaxon(string $taxonCode, string $webspaceKey, string $host, string $scheme): array
    {
        return $this->resolve(
            ShopResourceType::Taxon,
            $webspaceKey,
            $host,
            $scheme,
            fn (string $suluLocale) => $this->taxons->findByCode(
                $taxonCode,
                $this->contextResolver->forWebspace($webspaceKey, $suluLocale),
            )->slug,
        );
    }

    /**
     * @param callable(string): string $slugInLocale
     *
     * @return list<array{locale: string, url: string}>
     */
    private function resolve(
        ShopResourceType $type,
        string $webspaceKey,
        string $host,
        string $scheme,
        callable $slugInLocale,
    ): array {
        $alternates = [];

        foreach (\array_keys($this->routeConfig->locales($webspaceKey)) as $suluLocale) {
            try {
                $slug = $slugInLocale($suluLocale);
            } catch (ShopContextException | SyliusApiException $exception) {
                $this->logger->warning(
                    'Hreflang: "{locale}" des Webspace "{webspace}" lässt sich nicht auflösen: {reason}',
                    ['locale' => $suluLocale, 'webspace' => $webspaceKey, 'reason' => $exception->getMessage()],
                );

                continue;
            }

            $url = $this->urls->resolve($type, $slug, $webspaceKey, $suluLocale, $host, $scheme);

            if (null === $url) {
                continue;
            }

            $alternates[] = ['locale' => $suluLocale, 'url' => $url];
        }

        return $alternates;
    }
}
