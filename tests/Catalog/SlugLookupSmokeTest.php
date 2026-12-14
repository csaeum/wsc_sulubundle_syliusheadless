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
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Prüft die Auflösung von Slugs gegen den echten Shop.
 *
 * Der Shop beantwortet `products-by-slug` und `taxons-by-slug` mit einer
 * Weiterleitung auf die Adresse mit dem Code. Ob der HTTP-Client ihr folgt und
 * **in welcher Sprache** dabei geantwortet wird, lässt sich nur hier zeigen:
 * Beim Folgen fällt der Query-Parameter `localeCode` weg, weil das Ziel keine
 * Query trägt. Wirksam bleibt `Accept-Language`. Deshalb prüft dieser Test den
 * Namen in der Antwort und nicht nur den Statuscode.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class SlugLookupSmokeTest extends TestCase
{
    private ProductRepository $products;
    private TaxonRepository $taxons;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $catalog = new CachedCatalogClient(
            new SyliusApiClient(
                HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
                $baseUrl,
            ),
            new ArrayAdapter(),
        );

        $this->products = new ProductRepository($catalog, new ProductMapper());
        $this->taxons = new TaxonRepository($catalog, new TaxonMapper());
    }

    public function testAProductSlugLeadsToItsProduct(): void
    {
        $product = $this->products->findBySlug('adventurous-aurora-cap', $this->context('en_US'));

        self::assertSame('Adventurous_Aurora_Cap', $product->code);
        self::assertSame('adventurous-aurora-cap', $product->slug);
    }

    public function testACategorySlugKeepsItsLevels(): void
    {
        // Mehrteilige Slugs funktionieren; der Shop löst den ganzen Pfad auf.
        $taxon = $this->taxons->findBySlug('t-shirts/men', $this->context('en_US'));

        self::assertSame('mens_t_shirts', $taxon->code);
    }

    public function testTheLookUpAnswersInTheRequestedLanguage(): void
    {
        $taxon = $this->taxons->findBySlug('category/et-enim-provident', $this->context('de_DE'));

        self::assertSame('dresses', $taxon->code);

        // Der Beleg dafür, dass Accept-Language die Weiterleitung übersteht.
        self::assertSame('et enim provident', $taxon->name);
    }

    public function testASlugOfAnotherLanguageIsNotFound(): void
    {
        // Genau so soll es sein: Eine Seite darf nicht unter der Adresse einer
        // fremden Sprache erscheinen.
        $this->expectException(SyliusApiNotFoundException::class);

        $this->taxons->findBySlug('category/dresses', $this->context('de_DE'));
    }

    public function testAnUnknownSlugIsNotFound(): void
    {
        $this->expectException(SyliusApiNotFoundException::class);

        $this->products->findBySlug('gibt-es-nicht', $this->context('en_US'));
    }

    private function context(string $localeCode): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', $localeCode, 'USD');
    }
}
