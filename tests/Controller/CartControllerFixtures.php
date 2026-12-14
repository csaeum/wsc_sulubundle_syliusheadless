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

use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Webspace;
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Cart\CartTokenStorage;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultUrls;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;
use WSC\SuluSyliusHeadlessBundle\Tests\Twig\TrackingExtensionFactory;
use WSC\SuluSyliusHeadlessBundle\Twig\ShopUrlExtension;

/**
 * Gemeinsamer Aufbau der Warenkorb-Controller-Tests (#26): ein Shop aus dem Mock,
 * eine Session, die echten Templates und Adressen mit Sprachpräfix.
 */
trait CartControllerFixtures
{
    private const string TOKEN = 'tok~123_abc';

    private ShopApiMock $shop;
    private Session $session;

    private function setUpShop(): void
    {
        $this->shop = new ShopApiMock();
        $this->session = new Session(new MockArraySessionStorage());
    }

    private function carts(): CartRepository
    {
        $stack = new RequestStack();
        $request = new Request();
        $request->setSession($this->session);
        $stack->push($request);

        return new CartRepository(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new CartTokenStorage($stack),
        );
    }

    private function storeToken(): void
    {
        $this->session->set('wsc_sylius_headless.cart_token.FASHION_WEB', self::TOKEN);
    }

    private function contextResolver(): ShopContextResolver
    {
        return new ShopContextResolver(
            ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE'], 'routes' => ['cart' => ['de' => 'warenkorb']]]],
            new ChannelProvider(new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL), new ArrayAdapter()),
        );
    }

    private function urls(): ShopUrlGenerator
    {
        $config = new ShopRouteConfig([
            'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE'], 'routes' => ['cart' => ['de' => 'warenkorb']]],
        ]);

        $routeGenerator = $this->createStub(RouteGeneratorInterface::class);
        $routeGenerator->method('generate')->willReturnCallback(
            static fn (string $slug, ?string $locale = null): string => '/' . $locale . $slug,
        );

        $webspace = new Webspace();
        $webspace->setKey('website');
        $analyzer = $this->createStub(RequestAnalyzerInterface::class);
        $analyzer->method('getWebspace')->willReturn($webspace);
        $analyzer->method('getCurrentLocalization')->willReturn(new Localization('de'));

        return new ShopUrlGenerator(new ShopPathParser($config), $routeGenerator, $analyzer);
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader([__DIR__ . '/../../templates'], __DIR__ . '/../..'));
        $urls = $this->urls();
        $twig->addExtension(new ShopUrlExtension($urls, new SearchResultUrls($urls)));
        $twig->addExtension(TrackingExtensionFactory::inactive());

        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(__DIR__ . '/../../templates', 'WSCSuluSyliusHeadless');
        }

        return $twig;
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $headers
     */
    private function post(string $path, array $post, array $headers = []): Request
    {
        $request = Request::create('https://example.com' . $path, 'POST', $post);
        $request->setLocale('de');
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', $path);
        $request->setSession($this->session);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    private function get(string $path): Request
    {
        $request = Request::create('https://example.com' . $path);
        $request->setLocale('de');
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', $path);
        $request->setSession($this->session);

        return $request;
    }

    /**
     * Ein Warenkorb, wie ihn die Shop-API liefert.
     *
     * @param list<array{id: int, variant: string, name: string, quantity: int, unit: int}> $items
     * @param array<string, mixed>                                                          $extra weitere Felder, etwa `promotionCoupon`
     *
     * @return array<string, mixed>
     */
    private function order(array $items = [], array $extra = []): array
    {
        $total = 0;
        $mapped = [];
        foreach ($items as $item) {
            $total += $item['unit'] * $item['quantity'];
            $mapped[] = [
                'id' => $item['id'],
                'variant' => '/api/v2/shop/product-variants/' . $item['variant'],
                'productName' => $item['name'],
                'variantName' => $item['name'] . ' M',
                'quantity' => $item['quantity'],
                'unitPrice' => $item['unit'],
                'originalUnitPrice' => $item['unit'],
                'subtotal' => $item['unit'] * $item['quantity'],
                'total' => $item['unit'] * $item['quantity'],
            ];
        }

        return [
            'tokenValue' => self::TOKEN,
            'state' => 'cart',
            'localeCode' => 'de_DE',
            'currencyCode' => 'EUR',
            'items' => $mapped,
            'itemsTotal' => $total,
            'total' => $total,
            ...$extra,
        ];
    }
}
