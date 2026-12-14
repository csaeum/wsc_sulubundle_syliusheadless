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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Twig;

use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;
use WSC\SuluSyliusHeadlessBundle\Tracking\ProductCodeResolver;
use WSC\SuluSyliusHeadlessBundle\Tracking\ShopTracker;
use WSC\SuluSyliusHeadlessBundle\Twig\TrackingExtension;

/**
 * Baut die Tracking-Erweiterung für Tests, deren Templates die Funktionen aufrufen (#68).
 */
final class TrackingExtensionFactory
{
    /**
     * Wie in einem Projekt ohne walkeros-Bundle: Alle Funktionen geben nichts aus.
     */
    public static function inactive(): TrackingExtension
    {
        return self::create(null, new ShopApiMock());
    }

    /**
     * Mit einem Ersatz für das walkeros-Bundle (Methoden `entity`, `action`, `globals`).
     */
    public static function withWalker(object $walker, ShopApiMock $shop, ?RequestAnalyzerInterface $analyzer = null): TrackingExtension
    {
        return self::create($walker, $shop, $analyzer);
    }

    private static function create(?object $walker, ShopApiMock $shop, ?RequestAnalyzerInterface $analyzer = null): TrackingExtension
    {
        $client = new SyliusApiClient($shop->httpClient(), ShopApiMock::BASE_URL);
        $cache = new ArrayAdapter();
        $catalog = new CachedCatalogClient($client, $cache);

        return new TrackingExtension(
            new ShopTracker($walker),
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE']]],
                new ChannelProvider($client, $cache),
                $analyzer,
            ),
            new TaxonRepository($catalog, new TaxonMapper()),
            new ProductCodeResolver($catalog),
        );
    }
}
