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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Content\Application\ContentResolver\Value\ResolvableResource;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Content\PropertyResolver\SingleTaxonSelectionPropertyResolver;
use WSC\SuluSyliusHeadlessBundle\Content\PropertyResolver\TaxonSelectionPropertyResolver;
use WSC\SuluSyliusHeadlessBundle\Content\ResourceLoader\TaxonResourceLoader;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft, wie eine gespeicherte Kategorie-Auswahl wieder zu Kategorien wird.
 */
#[CoversClass(TaxonSelectionPropertyResolver::class)]
#[CoversClass(SingleTaxonSelectionPropertyResolver::class)]
#[CoversClass(TaxonResourceLoader::class)]
final class TaxonContentTest extends TestCase
{
    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testStoredCodesBecomeLoadingRequests(): void
    {
        $view = (new TaxonSelectionPropertyResolver())->resolve(['caps', 'jeans'], 'de');

        /** @var list<ResolvableResource> $resolvables */
        $resolvables = $view->getContent();

        self::assertCount(2, $resolvables);
        self::assertSame('caps', $resolvables[0]->getId());
        self::assertSame(TaxonResourceLoader::RESOURCE_LOADER_KEY, $resolvables[0]->getResourceLoaderKey());
    }

    public function testUnusableStoredValuesGiveAnEmptySelection(): void
    {
        $resolver = new TaxonSelectionPropertyResolver();

        foreach ([null, '', 42, ['a' => 'caps'], [null, 7, '']] as $stored) {
            self::assertSame([], $resolver->resolve($stored, 'de')->getContent());
        }
    }

    public function testSingleSelectionResolvesOneCode(): void
    {
        $resolver = new SingleTaxonSelectionPropertyResolver();

        /** @var ResolvableResource $resolvable */
        $resolvable = $resolver->resolve('caps', 'de')->getContent();

        self::assertSame('caps', $resolvable->getId());
        self::assertNull($resolver->resolve('', 'de')->getContent());
    }

    public function testLoaderDeliversNameAndPath(): void
    {
        $taxons = $this->loader()->load(['caps'], 'de');

        self::assertSame('Caps', $taxons['caps']->name);

        // Der Slug kommt hierarchisch aus dem Shop und trägt später das Routing.
        self::assertSame('category/caps', $taxons['caps']->slug);
    }

    public function testDeletedTaxonIsSimplyMissing(): void
    {
        $taxons = $this->loader()->load(['caps', 'weg'], 'de');

        self::assertSame(['caps'], \array_keys($taxons));
    }

    public function testEmptySelectionAsksTheShopNothing(): void
    {
        self::assertSame([], $this->loader()->load([], 'de'));
        self::assertSame([], $this->shop->requestedUrls());
    }

    private function loader(): TaxonResourceLoader
    {
        $this->shop->onPath('taxons/caps', fn (): MockResponse => $this->shop->item([
            'code' => 'caps', 'name' => 'Caps', 'slug' => 'category/caps', 'children' => [],
        ]));
        $this->shop->onPath('taxons/weg', fn (): MockResponse => $this->shop->notFound());

        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL);

        return new TaxonResourceLoader(
            new TaxonRepository(new CachedCatalogClient($client, new ArrayAdapter()), new TaxonMapper()),
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE']]],
                new ChannelProvider($client, new ArrayAdapter()),
            ),
        );
    }
}
