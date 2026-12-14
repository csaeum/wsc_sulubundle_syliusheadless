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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Routing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use WSC\SuluSyliusHeadlessBundle\Controller\SearchPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\SearchSuggestController;
use WSC\SuluSyliusHeadlessBundle\Routing\SearchRouteDefaults;
use WSC\SuluSyliusHeadlessBundle\Routing\SearchRouteLoader;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;

/**
 * Prüft, wann aus einer Adresse die Suchseite wird.
 *
 * Der Loader arbeitet ausschliesslich auf Zeichenketten: kein Shop, keine
 * Datenbank. Diese Klasse hält das fest — sie kommt selbst ohne beides aus.
 */
#[CoversClass(SearchRouteLoader::class)]
#[CoversClass(SearchRouteDefaults::class)]
final class SearchRouteLoaderTest extends TestCase
{
    public function testTheConfiguredAddressBecomesARouteToTheSearchPage(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/suche'));

        self::assertCount(1, $collection);

        $route = $collection->get(SearchRouteDefaults::ROUTE_NAME);

        self::assertNotNull($route);
        self::assertSame(SearchPageController::class, $route->getDefault('_controller'));
        self::assertSame(['GET'], $route->getMethods());
    }

    public function testAnotherLanguageHasItsOwnAddress(): void
    {
        // Der Slug ist Teil der sichtbaren Adresse; „suche" auf einer
        // englischen Seite wäre ein Übersetzungsfehler mit Lesezeichenfolgen.
        self::assertCount(1, $this->loader()->getRouteCollectionForRequest($this->request('/search', 'en')));
        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($this->request('/suche', 'en')));
    }

    public function testWithoutConfigurationTheDefaultSlugApplies(): void
    {
        $loader = $this->loader(['website' => ['channel_code' => 'FASHION_WEB']]);

        self::assertCount(1, $loader->getRouteCollectionForRequest($this->request('/search')));
    }

    public function testTheSuggestEndpointSitsUnderTheSearchPage(): void
    {
        $collection = $this->loader()->getRouteCollectionForRequest($this->request('/suche/suggest'));

        $route = $collection->get(SearchRouteDefaults::SUGGEST_ROUTE_NAME);

        self::assertNotNull($route);
        self::assertSame(SearchSuggestController::class, $route->getDefault('_controller'));

        // Und nicht zugleich die Seite selbst.
        self::assertNull($collection->get(SearchRouteDefaults::ROUTE_NAME));
    }

    public function testTheSuggestEndpointFollowsTheConfiguredSlug(): void
    {
        // Liegt die Suche woanders, wandert der Endpunkt mit — er ist ihr
        // Geschwister, keine feste Adresse.
        self::assertCount(1, $this->loader()->getRouteCollectionForRequest($this->request('/search/suggest', 'en')));
        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($this->request('/suche/suggest', 'en')));
    }

    public function testAnyOtherAddressIsNoneOfOurBusiness(): void
    {
        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($this->request('/impressum')));
        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($this->request('/suche/details')));
        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($this->request('/suche/suggest/mehr')));
    }

    public function testAnUnknownWebspaceIsLeftAlone(): void
    {
        $request = $this->request('/suche');
        $request->attributes->set('webspace', 'fremder-webspace');

        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($request));
    }

    public function testARequestWithoutWebspaceIsLeftAlone(): void
    {
        // Kommt bei Aufrufen ausserhalb einer Website-Anfrage vor — der Loader
        // darf daran nicht scheitern.
        $request = Request::create('https://example.com/suche');

        self::assertCount(0, $this->loader()->getRouteCollectionForRequest($request));
    }

    public function testTheAddressKeepsThePrefixOfItsWebspace(): void
    {
        // Der Vergleich läuft über den Slug, die Route trägt den vollen Pfad:
        // Ein Webspace mit /de/ vorne funktioniert dadurch unverändert.
        $request = Request::create('https://example.com/de/suche');
        $request->setLocale('de');
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', '/suche');

        $route = $this->loader()->getRouteCollectionForRequest($request)->get(SearchRouteDefaults::ROUTE_NAME);

        self::assertNotNull($route);
        self::assertSame('/de/suche', $route->getPath());
    }

    /**
     * @param array<string, array<string, mixed>>|null $channels
     */
    private function loader(?array $channels = null): SearchRouteLoader
    {
        $config = new ShopRouteConfig($channels ?? $this->channels());

        return new SearchRouteLoader(new ShopRequestContext(), $config, new ShopPathParser($config));
    }

    private function request(string $path, string $locale = 'de'): Request
    {
        $request = Request::create('https://example.com' . $path);
        $request->setLocale($locale);
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', $path);

        return $request;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function channels(): array
    {
        return [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE', 'en' => 'en_US'],
                'routes' => [
                    'product' => ['de' => 'p'],
                    'category' => ['de' => 'k'],
                    'search' => ['de' => 'suche'],
                ],
            ],
        ];
    }
}
