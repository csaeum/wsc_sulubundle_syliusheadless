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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Webspace;
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Controller\RecentlyViewedController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultUrls;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;
use WSC\SuluSyliusHeadlessBundle\Tests\Twig\RecentlyViewedExtensionFactory;
use WSC\SuluSyliusHeadlessBundle\Tests\Twig\TrackingExtensionFactory;
use WSC\SuluSyliusHeadlessBundle\Twig\ShopUrlExtension;

/**
 * Das Fragment für "Zuletzt angesehen" (#46): Reihenfolge, stilles Auslassen, Prüfung der Eingabe.
 */
#[CoversClass(RecentlyViewedController::class)]
final class RecentlyViewedControllerTest extends TestCase
{
    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();

        foreach (['A' => 'Alpha', 'B' => 'Beta'] as $code => $name) {
            $this->shop->onPath('products/' . $code, fn (): \Symfony\Component\HttpClient\Response\MockResponse => $this->shop->item([
                'code' => $code, 'name' => $name, 'slug' => \strtolower($name),
                'defaultVariantData' => ['name' => 'S', 'inStock' => true, 'price' => 1000],
            ]));
        }

        $this->shop->onPath('products/GONE', fn () => $this->shop->notFound());
    }

    public function testTheTilesFollowTheOrderOfTheVisitorAndDropRemovedProductsSilently(): void
    {
        $response = ($this->controller())($this->request(['codes' => 'B,GONE,A', 'layout' => 'grid']));
        $content = (string) $response->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertLessThan(\strpos($content, 'Alpha'), \strpos($content, 'Beta'), 'Reihenfolge des Besuchers bleibt.');
        self::assertStringNotContainsString('GONE', $content);
        self::assertStringContainsString('grid-cols-2', $content);
    }

    public function testWhenEverythingIsGoneTheAnswerIsEmptyAndThereforeInvisible(): void
    {
        $response = ($this->controller())($this->request(['codes' => 'GONE']));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
    }

    public function testTheAnswerIsNeverSharedBetweenVisitors(): void
    {
        $response = ($this->controller())($this->request(['codes' => 'A']));

        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testMalformedCodesAreIgnoredAndNothingIsAskedFromTheShopForThem(): void
    {
        $response = ($this->controller())($this->request(['codes' => '../admin,a b,<script>,' . \str_repeat('x', 101)]));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(0, $this->shop->countCalls('products/'));
    }

    public function testAtMostTheLimitOfCodesIsLookedUp(): void
    {
        $codes = \implode(',', \array_map(static fn (int $i): string => 'C' . $i, \range(1, 60)));

        ($this->controller())($this->request(['codes' => $codes]));

        self::assertLessThanOrEqual(RecentlyViewedController::MAX_CODES, $this->shop->countCalls('products/'));
    }

    public function testAnUnknownWebspaceOrBrokenLocaleIsRejected(): void
    {
        self::assertSame(400, ($this->controller())($this->request(['codes' => 'A', 'webspace' => 'nope']))->getStatusCode());
        self::assertSame(400, ($this->controller())($this->request(['codes' => 'A', 'locale' => '../x']))->getStatusCode());
    }

    public function testAShopOutageAnswersWithServiceUnavailable(): void
    {
        $this->shop->onPath('products/DOWN', fn () => $this->shop->serverError());

        self::assertSame(503, ($this->controller())($this->request(['codes' => 'A,DOWN']))->getStatusCode());
    }

    /**
     * @param array<string, string> $query
     */
    private function request(array $query): Request
    {
        return Request::create('https://example.com/_wsc/recently-viewed', 'GET', $query + ['webspace' => 'website', 'locale' => 'de']);
    }

    private function controller(): RecentlyViewedController
    {
        $channels = [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE'],
                'routes' => ['product' => ['de' => 'p'], 'category' => ['de' => 'k']],
            ],
        ];
        $config = new ShopRouteConfig($channels);

        $routeGenerator = $this->createStub(RouteGeneratorInterface::class);
        $routeGenerator->method('generate')->willReturnCallback(
            static fn (string $slug, ?string $locale = null): string => '/' . $locale . $slug,
        );

        $webspace = new Webspace();
        $webspace->setKey('website');
        $analyzer = $this->createStub(RequestAnalyzerInterface::class);
        $analyzer->method('getWebspace')->willReturn($webspace);
        $analyzer->method('getCurrentLocalization')->willReturn(new Localization('de'));

        $urls = new ShopUrlGenerator(new ShopPathParser($config), $routeGenerator, $analyzer);

        $twig = new Environment(new FilesystemLoader([__DIR__ . '/../../templates'], __DIR__ . '/../..'));
        $twig->addExtension(new ShopUrlExtension($urls, new SearchResultUrls($urls)));
        $twig->addExtension(TrackingExtensionFactory::inactive());
        $twig->addExtension(RecentlyViewedExtensionFactory::enabled());
        $loader = $twig->getLoader();

        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(__DIR__ . '/../../templates', 'WSCSuluSyliusHeadless');
        }

        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL);

        return new RecentlyViewedController(
            new ShopContextResolver($channels, new ChannelProvider($client, new ArrayAdapter())),
            $config,
            new ProductRepository(new CachedCatalogClient($client, new ArrayAdapter()), new ProductMapper()),
            $twig,
        );
    }
}
