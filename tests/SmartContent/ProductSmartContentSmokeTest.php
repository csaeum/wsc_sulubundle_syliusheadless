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

namespace WSC\SuluSyliusHeadlessBundle\Tests\SmartContent;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\HttpClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\SmartContent\ProductSmartContentProvider;

/**
 * Prüft den Filter des Blocks gegen den echten Shop.
 *
 * Der Unit-Test belegt nur, dass der Parameter mitgeschickt wird. Ob Sylius ihn
 * auch **auswertet**, zeigt allein der laufende Shop — bei `?search=` und
 * `?name=` tut er es nämlich nicht, und das fiel erst hier auf.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class ProductSmartContentSmokeTest extends TestCase
{
    private ProductSmartContentProvider $provider;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $client = new SyliusApiClient(
            HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
            $baseUrl,
        );

        $this->provider = new ProductSmartContentProvider(
            new ProductRepository(new CachedCatalogClient($client, new ArrayAdapter()), new ProductMapper()),
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['en' => 'en_US', 'de' => 'de_DE']]],
                new ChannelProvider($client, new ArrayAdapter()),
            ),
        );
    }

    public function testTheCategoryFilterReallyNarrowsTheCatalog(): void
    {
        $all = $this->provider->countBy(['locale' => 'de']);
        $caps = $this->provider->countBy(['locale' => 'de', 'dataSource' => 'caps']);

        self::assertSame(87, $all);
        self::assertSame(17, $caps);
    }

    public function testTheLimitIsRespectedAndTheOrderFollowsThePrice(): void
    {
        $found = $this->provider->findFlatBy(
            ['locale' => 'de', 'dataSource' => 'caps', 'limit' => 5],
            ['price' => 'asc'],
        );

        self::assertCount(5, $found);

        $descending = $this->provider->findFlatBy(
            ['locale' => 'de', 'dataSource' => 'caps', 'limit' => 5],
            ['price' => 'desc'],
        );

        // Wäre die Sortierung wirkungslos, käme zweimal dieselbe Reihe.
        self::assertNotSame($found, $descending);
    }

    public function testAnEmptyCategoryDeliversNothingInsteadOfEverything(): void
    {
        // Der gefährliche Fall: Ein übergangener Filter liefert den ganzen
        // Katalog und sieht im Frontend nach einem Erfolg aus.
        self::assertSame([], $this->provider->findFlatBy(
            ['locale' => 'de', 'dataSource' => 'gibt-es-nicht', 'limit' => 5],
            [],
        ));
    }
}
