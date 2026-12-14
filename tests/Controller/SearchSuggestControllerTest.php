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
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Controller\SearchSuggestController;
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

/**
 * Prüft die Sofortsuche.
 *
 * Sie sitzt im Kopf **jeder** Seite. Deshalb steht hier im Mittelpunkt, was sie
 * im Fehlerfall tut: Sie darf niemals eine Ausnahme bis in die Seite tragen.
 */
#[CoversClass(SearchSuggestController::class)]
#[CoversClass(SearchResultUrls::class)]
final class SearchSuggestControllerTest extends TestCase
{
    private OpenSearchMock $index;

    protected function setUp(): void
    {
        $this->index = new OpenSearchMock();
    }

    public function testTheAnswerCarriesFinishedAddresses(): void
    {
        // Das Skript soll keine Adressen zusammensetzen müssen — es kennt weder
        // Marker-Segmente noch Sprachpräfixe.
        $this->answerWith(
            products: [$this->hit('product', 'CAP_1', 'Wintermütze', 'winter-cap')],
            content: [$this->hit('page', 'uuid-1', 'Über uns', 'ueber-uns')],
        );

        $payload = $this->call('/suche/suggest?q=jeans');

        self::assertSame('/de/p/winter-cap', $payload['groups'][0]['hits'][0]['url']);
        self::assertSame('/de/ueber-uns', $payload['groups'][1]['hits'][0]['url']);
    }

    public function testEachGroupCarriesItsLabelAndItsTotal(): void
    {
        $this->answerWith(
            products: [$this->hit('product', 'CAP_1', 'Wintermütze', 'winter-cap')],
            productTotal: 41,
            content: [$this->hit('page', 'uuid-1', 'Über uns', 'ueber-uns')],
        );

        $payload = $this->call('/suche/suggest?q=jeans');

        self::assertSame(['products', 'content'], \array_column($payload['groups'], 'key'));
        self::assertSame(['Produkte', 'Seiten'], \array_column($payload['groups'], 'label'));
        self::assertSame(41, $payload['groups'][0]['total']);
        self::assertSame(42, $payload['total']);
    }

    public function testTheAnswerPointsToTheFullResultPage(): void
    {
        $this->answerWith();

        self::assertSame('/de/suche?q=blaue%20jeans', $this->call('/suche/suggest?q=blaue+jeans')['url']);
    }

    public function testAnEmptyGroupIsLeftOutEntirely(): void
    {
        // Im Overlay wäre sie eine Überschrift ohne Inhalt.
        $this->answerWith(products: [$this->hit('product', 'CAP_1', 'Wintermütze', 'winter-cap')]);

        $payload = $this->call('/suche/suggest?q=mütze');

        self::assertSame(['products'], \array_column($payload['groups'], 'key'));
    }

    public function testTheOverlayAsksForFewerHitsThanThePage(): void
    {
        $this->answerWith();

        $this->call('/suche/suggest?q=jeans');

        $body = $this->index->lastBody('POST', '/wsc_search_website_de/_search');

        self::assertSame(5, $body['size']);
    }

    public function testATooShortTermNeverReachesTheIndex(): void
    {
        $payload = $this->call('/suche/suggest?q=j');

        self::assertSame(0, $payload['total']);
        self::assertSame([], $payload['groups']);
        self::assertSame([], $this->index->calls());
    }

    public function testADisturbedIndexAnswersEmptyAndSaysSo(): void
    {
        // Kein Handler: Der Mock antwortet wie ein OpenSearch ohne diesen Index.
        $response = $this->respond('/suche/suggest?q=jeans');

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());

        /** @var array<string, mixed> $payload */
        $payload = \json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        // Eine gültige, leere Antwort — das Skript blendet das Overlay dann
        // einfach nicht ein, und der Seitenkopf bleibt unberührt.
        self::assertSame([], $payload['groups']);
        self::assertSame('jeans', $payload['term']);
    }

    public function testTheAnswerIsNeverCached(): void
    {
        // Was jemand tippt, gehört nicht in einen fremden Proxy.
        $this->answerWith();

        $cacheControl = $this->respond('/suche/suggest?q=jeans')->headers->get('Cache-Control');

        self::assertIsString($cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    /**
     * @return array<string, mixed>
     */
    private function call(string $uri): array
    {
        /** @var array<string, mixed> $payload */
        $payload = \json_decode(
            (string) $this->respond($uri)->getContent(),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        return $payload;
    }

    private function respond(string $uri): Response
    {
        $request = Request::create('https://example.com' . $uri);
        $request->setLocale('de');
        $request->attributes->set('webspace', 'website');
        $request->attributes->set('slug', '/suche/suggest');

        $urls = $this->urls();

        $controller = new SearchSuggestController(
            new ShopRequestContext(),
            $urls,
            new SearchResultUrls($urls),
            new SearchQueryFactory(),
            new Searcher(
                new OpenSearchClient($this->index->httpClient(), OpenSearchMock::BASE_URL),
                new IndexSchema(['de' => 'german']),
                new IndexNames(),
            ),
        );

        return $controller($request);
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

        return new ShopUrlGenerator(new ShopPathParser($config), $routeGenerator);
    }
}
