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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Catalog;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\CountryRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft die Lieferländer eines Channels (#34): sortiert nach Name, unbrauchbare Einträge werden
 * übergangen, weitere Seiten werden mitgelesen.
 */
#[CoversClass(CountryRepository::class)]
final class CountryRepositoryTest extends TestCase
{
    private function repository(ShopApiMock $shop): CountryRepository
    {
        return new CountryRepository(new CachedCatalogClient(
            new SyliusApiClient($shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        ));
    }

    public function testCountriesAreSortedByNameAndBrokenEntriesAreSkipped(): void
    {
        $shop = new ShopApiMock();
        $shop->onPath('countries', fn () => $shop->collection([
            ['code' => 'DE', 'name' => 'Germany'],
            ['code' => 'AT', 'name' => 'Austria'],
            ['name' => 'ohne Code'],
            ['code' => '', 'name' => 'leer'],
            ['code' => 'CH'],
        ]));

        $countries = $this->repository($shop)->findAll(new CatalogCacheContext('X', 'en_US', 'USD'));

        // CH ohne Namen zeigt seinen Code.
        self::assertSame(['AT', 'CH', 'DE'], \array_map(static fn ($c) => $c->code, $countries));
        self::assertSame('CH', $countries[1]->name);
    }

    public function testFollowingPagesAreRead(): void
    {
        $shop = new ShopApiMock();
        $shop->onPath('countries', function (string $url) use ($shop) {
            $query = [];
            \parse_str((string) \parse_url($url, \PHP_URL_QUERY), $query);

            if ('2' === ($query['page'] ?? '1')) {
                return $shop->collection([['code' => 'BE', 'name' => 'Belgium']], 2);
            }

            return $shop->item([
                'hydra:totalItems' => 2,
                'hydra:member' => [['code' => 'AT', 'name' => 'Austria']],
                'hydra:view' => ['hydra:next' => '/api/v2/shop/countries?page=2'],
            ]);
        });

        $countries = $this->repository($shop)->findAll(new CatalogCacheContext('X', 'en_US', 'USD'));

        self::assertSame(['AT', 'BE'], \array_map(static fn ($c) => $c->code, $countries));
    }

    public function testAnEmptyChannelListYieldsNoCountries(): void
    {
        $shop = new ShopApiMock();
        $shop->onPath('countries', fn () => $shop->collection([]));

        self::assertSame([], $this->repository($shop)->findAll(new CatalogCacheContext('X', 'en_US', 'USD')));
    }
}
