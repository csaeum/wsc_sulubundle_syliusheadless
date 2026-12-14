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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use WSC\SuluSyliusHeadlessBundle\Controller\SearchPageController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\Page\Searcher;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQueryFactory;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultUrls;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;
use WSC\SuluSyliusHeadlessBundle\Tests\Twig\TrackingExtensionFactory;
use WSC\SuluSyliusHeadlessBundle\Twig\SearchScriptExtension;
use WSC\SuluSyliusHeadlessBundle\Twig\ShopUrlExtension;

/**
 * Prüft die Suchseite mit ihren vier Ausgängen.
 *
 * Gerendert werden die **echten** Templates des Bundles, nicht
 * Test-Attrappen: Bei einer Seite, deren ganzer Zweck die Darstellung ist,
 * wäre ein Test gegen ein erfundenes Template ein Test über nichts.
 */
#[CoversClass(SearchPageController::class)]
final class SearchPageControllerTest extends TestCase
{
    private OpenSearchMock $index;

    protected function setUp(): void
    {
        $this->index = new OpenSearchMock();
    }

    public function testAnEmptySearchIsAPageAndNotAnError(): void
    {
        $response = ($this->controller())($this->request('/suche'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Geben Sie ein, wonach Sie suchen', (string) $response->getContent());
        self::assertSame([], $this->index->calls());
    }

    public function testATooShortEntryNamesTheMinimum(): void
    {
        $content = (string) ($this->controller())($this->request('/suche?q=j'))->getContent();

        self::assertStringContainsString('mindestens 2 Zeichen', $content);
        self::assertSame([], $this->index->calls());
    }

    public function testProductsAndContentAppearInSeparateSections(): void
    {
        $this->answerWith(
            products: [$this->hit('product', 'CAP_1', 'Wintermütze', 'winter-cap')],
            content: [$this->hit('page', 'uuid-1', 'Über uns', 'ueber-uns')],
        );

        $content = (string) ($this->controller())($this->request('/suche?q=jeans'))->getContent();

        self::assertStringContainsString('>Produkte', $content);
        self::assertStringContainsString('>Seiten', $content);

        // Jede Art auf ihrem eigenen Weg zur Adresse: das Produkt über sein
        // Marker-Segment, die Seite über ihren Slug.
        self::assertStringContainsString('href="/de/p/winter-cap"', $content);
        self::assertStringContainsString('href="/de/ueber-uns"', $content);
    }

    public function testASearchWithoutResultsIsAnAnswerNotAnError(): void
    {
        $this->answerWith();

        $response = ($this->controller())($this->request('/suche?q=gibtesnicht'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('haben wir nichts gefunden', (string) $response->getContent());
    }

    public function testAnUnreachableIndexAnswersWithServiceUnavailable(): void
    {
        // Kein Handler: Der Mock antwortet wie ein OpenSearch ohne diesen Index.
        $response = ($this->controller())($this->request('/suche?q=jeans'));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());

        $content = (string) $response->getContent();

        self::assertStringContainsString('steht gerade nicht zur Verfügung', $content);

        // Und eben **nicht** die Auskunft, es gäbe nichts.
        self::assertStringNotContainsString('nichts gefunden', $content);
    }

    public function testTheTermAndTheCountAreReadyForTracking(): void
    {
        $this->answerWith(
            products: [$this->hit('product', 'CAP_1', 'Wintermütze', 'winter-cap')],
            productTotal: 87,
        );

        $content = (string) ($this->controller())($this->request('/suche?q=jeans'))->getContent();

        self::assertStringContainsString('data-wsc-search-term="jeans"', $content);
        self::assertStringContainsString('data-wsc-search-hits="87"', $content);
    }

    public function testEvenAnEmptyResultCarriesTheTrackingData(): void
    {
        // Eine Suche ohne Treffer ist die wertvollste Auskunft über das
        // Sortiment — sie darf im Tracking nicht fehlen.
        $this->answerWith();

        $content = (string) ($this->controller())($this->request('/suche?q=gibtesnicht'))->getContent();

        self::assertStringContainsString('data-wsc-search-term="gibtesnicht"', $content);
        self::assertStringContainsString('data-wsc-search-hits="0"', $content);
    }

    public function testPagingOneGroupLeavesTheOtherWhereItIs(): void
    {
        $this->answerWith(
            products: [$this->hit('product', 'CAP_1', 'Wintermütze', 'winter-cap')],
            productTotal: 87,
        );

        $content = (string) ($this->controller())($this->request('/suche?q=jeans&cpage=3'))->getContent();

        // Der Verweis auf Seite 2 der Produkte behält `cpage=3`.
        self::assertStringContainsString('q=jeans&amp;page=2&amp;cpage=3', $content);
    }

    public function testEveryResultPageStaysOutOfTheSearchEngineIndex(): void
    {
        $this->answerWith();

        $content = (string) ($this->controller())($this->request('/suche?q=jeans'))->getContent();

        self::assertStringContainsString('name="robots" content="noindex,follow"', $content);
    }

    /**
     * @param list<array<string, mixed>> $products
     * @param list<array<string, mixed>> $content
     */
    private function answerWith(array $products = [], array $content = [], ?int $productTotal = null): void
    {
        $this->index->onBodyContaining('POST', '/wsc_search_website_de/_search', '["product"]', [
            'hits' => [
                'total' => ['value' => $productTotal ?? \count($products), 'relation' => 'eq'],
                'hits' => $products,
            ],
        ]);

        $this->index->onBodyContaining('POST', '/wsc_search_website_de/_search', '"article"', [
            'hits' => [
                'total' => ['value' => \count($content), 'relation' => 'eq'],
                'hits' => $content,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function hit(string $type, string $reference, string $title, string $slug): array
    {
        return [
            '_score' => 2.0,
            '_source' => [
                'type' => $type,
                'reference' => $reference,
                'title' => $title,
                'slug' => $slug,
                'teaser' => 'Kurz erklärt.',
            ],
        ];
    }

    private function controller(): SearchPageController
    {
        return new SearchPageController(
            new ShopRequestContext(),
            $this->urls(),
            new SearchQueryFactory(),
            new Searcher(
                new OpenSearchClient($this->index->httpClient(), OpenSearchMock::BASE_URL),
                new IndexSchema(['de' => 'german']),
                new IndexNames(),
            ),
            $this->twig(),
        );
    }

    private function request(string $uri): Request
    {
        $request = Request::create('https://example.com' . $uri);
        $request->setLocale('de');
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', '/suche');

        return $request;
    }

    private function urls(): ShopUrlGenerator
    {
        $config = new ShopRouteConfig([
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE'],
                'routes' => ['search' => ['de' => 'suche']],
            ],
        ]);

        $routeGenerator = $this->createStub(RouteGeneratorInterface::class);
        $routeGenerator->method('generate')->willReturnCallback(
            static function (string $slug, ?string $locale = null): string {
                return '/' . $locale . $slug;
            },
        );

        // Die Adresse eines Treffers entsteht wie die eines Produkts: ohne
        // Angaben, aus dem Webspace der laufenden Anfrage. Der Stub bildet den
        // Website-Kontext nach, den es im Betrieb immer gibt.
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
        $twig->addExtension(new SearchScriptExtension());
        $twig->addExtension(TrackingExtensionFactory::inactive());

        // Der Namensraum zeigt auf dieselben Dateien, die das Bundle ausliefert.
        $loader = $twig->getLoader();

        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(__DIR__ . '/../../templates', 'WSCSuluSyliusHeadless');
        }

        return $twig;
    }
}
