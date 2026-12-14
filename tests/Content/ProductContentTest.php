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
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Content\PropertyResolver\ProductSelectionPropertyResolver;
use WSC\SuluSyliusHeadlessBundle\Content\PropertyResolver\SingleProductSelectionPropertyResolver;
use WSC\SuluSyliusHeadlessBundle\Content\ResourceLoader\ProductResourceLoader;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopAvailability;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;

/**
 * Prüft, wie eine gespeicherte Produktauswahl wieder zu Produkten wird.
 *
 * In der Seite stehen nur Codes. Der Property-Resolver macht daraus Aufträge,
 * der Resource-Loader holt sie gebündelt — und was der Shop nicht mehr kennt,
 * fehlt am Ende einfach.
 */
#[CoversClass(ProductSelectionPropertyResolver::class)]
#[CoversClass(SingleProductSelectionPropertyResolver::class)]
#[CoversClass(ProductResourceLoader::class)]
final class ProductContentTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    private bool $shopDown = false;

    protected function setUp(): void
    {
        $this->requestedUrls = [];
    }

    public function testStoredCodesBecomeLoadingRequests(): void
    {
        $view = (new ProductSelectionPropertyResolver())->resolve(['cap', 'shirt'], 'de');

        /** @var list<ResolvableResource> $resolvables */
        $resolvables = $view->getContent();

        self::assertCount(2, $resolvables);
        self::assertSame('cap', $resolvables[0]->getId());
        self::assertSame(ProductResourceLoader::RESOURCE_LOADER_KEY, $resolvables[0]->getResourceLoaderKey());
        self::assertSame(['cap', 'shirt'], $view->getView()['codes']);
    }

    public function testUnusableStoredValuesGiveAnEmptySelection(): void
    {
        $resolver = new ProductSelectionPropertyResolver();

        // Solche Werte entstehen, wenn eine Vorlage geändert wurde. Eine alte
        // Seite darf daran nicht zerbrechen.
        foreach ([null, '', 42, ['a' => 'cap'], [null, 7, '']] as $stored) {
            self::assertSame([], $resolver->resolve($stored, 'de')->getContent());
        }
    }

    public function testSingleSelectionResolvesOneCode(): void
    {
        $resolver = new SingleProductSelectionPropertyResolver();

        $view = $resolver->resolve('cap', 'de');
        /** @var ResolvableResource $resolvable */
        $resolvable = $view->getContent();

        self::assertSame('cap', $resolvable->getId());
        self::assertNull($resolver->resolve('', 'de')->getContent());
        self::assertNull($resolver->resolve(null, 'de')->getContent());
    }

    public function testLoaderReturnsAMapKeyedByCode(): void
    {
        $products = $this->createLoader()->load(['cap', 'shirt'], 'de');

        self::assertSame(['cap', 'shirt'], \array_keys($products));
        self::assertSame('Produkt cap', $products['cap']->name);
        self::assertSame('Produkt shirt', $products['shirt']->name);
    }

    public function testDeletedProductIsSimplyMissing(): void
    {
        $products = $this->createLoader()->load(['cap', 'weg', 'shirt'], 'de');

        // Das ist der Kern des Akzeptanzkriteriums „gelöschtes Produkt bricht
        // die Seite nicht": kein Sonderfall, sondern eine Lücke in der Karte.
        self::assertSame(['cap', 'shirt'], \array_keys($products));
    }

    public function testEmptySelectionAsksTheShopNothing(): void
    {
        self::assertSame([], $this->createLoader()->load([], 'de'));
        self::assertSame([], $this->requestedUrls);
    }

    public function testADisturbedShopLeavesTheEditorialPageStanding(): void
    {
        // Eine redaktionelle Seite mit einem Produktblock darf nicht am Shop
        // hängen: Text, Navigation und Impressum haben mit ihm nichts zu tun.
        $this->shopDown = true;
        $availability = new ShopAvailability();

        self::assertSame([], $this->createLoader($availability)->load(['CAP_1'], 'de'));

        // Und die Lücke bleibt erklärbar, statt wie ein Redaktionsfehler
        // auszusehen.
        self::assertFalse($availability->isAvailable());
    }

    public function testWithAnAnsweringShopNothingIsMarkedAsDisturbed(): void
    {
        $availability = new ShopAvailability();

        $this->createLoader($availability)->load(['CAP_1'], 'de');

        self::assertTrue($availability->isAvailable());
    }

    private function createLoader(?ShopAvailability $availability = null): ProductResourceLoader
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requestedUrls[] = $url;

            if (\str_contains($url, '/channels')) {
                if ($this->shopDown) {
                    // Der Shop antwortet mit einer Störung — nicht mit „gibt
                    // es nicht".
                    return new MockResponse('{}', ['http_code' => 503]);
                }

                return new MockResponse(\json_encode([
                    'hydra:member' => [[
                        'code' => 'FASHION_WEB',
                        'baseCurrency' => '/api/v2/shop/currencies/USD',
                        'defaultLocale' => '/api/v2/shop/locales/en_US',
                        'locales' => ['/api/v2/shop/locales/en_US', '/api/v2/shop/locales/de_DE'],
                    ]],
                ], \JSON_THROW_ON_ERROR));
            }

            if (\str_contains($url, '/products/weg')) {
                return new MockResponse('{}', ['http_code' => 404]);
            }

            $code = \basename((string) \parse_url($url, \PHP_URL_PATH));

            return new MockResponse(\json_encode(
                ['code' => $code, 'name' => 'Produkt ' . $code],
                \JSON_THROW_ON_ERROR,
            ));
        });

        $client = new SyliusApiClient($httpClient, 'https://shop.example.com/api/v2/shop');

        return new ProductResourceLoader(
            new ProductRepository(
                new CachedCatalogClient($client, new ArrayAdapter()),
                new ProductMapper(),
            ),
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE']]],
                new ChannelProvider($client, new ArrayAdapter()),
            ),
            $availability ?? new ShopAvailability(),
        );
    }
}
