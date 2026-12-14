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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\HttpClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Prüft den Kategoriebaum gegen den echten Shop.
 *
 * Die Unit-Tests arbeiten mit gespeicherten Antworten; dieser Test stellt
 * sicher, dass diese Aufzeichnungen nicht von der Wirklichkeit abgewichen sind
 * — etwa nach einem Sylius-Update.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class TaxonCatalogSmokeTest extends TestCase
{
    private TaxonRepository $repository;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $this->repository = new TaxonRepository(
            new CachedCatalogClient(
                new SyliusApiClient(
                    HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
                    $baseUrl,
                ),
                new ArrayAdapter(),
            ),
            new TaxonMapper(),
        );
    }

    public function testRootTaxonsMatchTheRecordedFixture(): void
    {
        $roots = $this->repository->findRootTaxons($this->context('en_US'));

        self::assertSame(
            ['t_shirts', 'caps', 'dresses', 'jeans'],
            \array_map(static fn (Taxon $taxon): string => $taxon->code, $roots),
        );
        self::assertSame('category/t-shirts', $roots[0]->slug);
    }

    public function testTreeIsBuiltCompletely(): void
    {
        $tree = $this->repository->findTree($this->context('en_US'));

        $flat = [];
        foreach ($tree as $root) {
            foreach ($root->flatten() as $taxon) {
                $flat[] = $taxon->code;
            }
        }

        // Der Testbestand kennt zehn Kategorien unterhalb der Wurzel `category`.
        self::assertContains('mens_t_shirts', $flat);
        self::assertContains('caps_with_pompons', $flat);
        self::assertCount(10, $flat);
    }

    public function testLocaleSwitchDeliversTheTranslatedNames(): void
    {
        $english = $this->repository->findByCode('dresses', $this->context('en_US'));
        $german = $this->repository->findByCode('dresses', $this->context('de_DE'));

        self::assertSame('Dresses', $english->name);

        // Das eigentliche Akzeptanzkriterium von #11. Voraussetzung ist, dass
        // de_DE am Channel freigegeben ist — ohne das liefert die API
        // unbemerkt weiter Englisch (siehe docs/setup.md).
        self::assertNotSame($english->name, $german->name);
        self::assertNotSame($english->slug, $german->slug);
    }

    public function testUnknownTaxonRaisesNotFound(): void
    {
        $this->expectException(SyliusApiNotFoundException::class);

        $this->repository->findByCode('gibt-es-nicht', $this->context('en_US'));
    }

    private function context(string $localeCode): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', $localeCode, 'USD');
    }
}
