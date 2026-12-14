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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Admin\ProductSelectionController;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;

/**
 * Prüft den Listen-Endpunkt für das Auswahlfeld im Sulu-Admin.
 *
 * Zwei Dinge stehen im Mittelpunkt: die Antwortform, die Sulus Listen
 * voraussetzen, und der Suchfilter — `search` und `name` werden von der
 * Shop-API stillschweigend übergangen und dürfen deshalb nicht dorthin
 * gelangen.
 */
#[CoversClass(ProductSelectionController::class)]
final class ProductSelectionControllerTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        $this->requestedUrls = [];
    }

    public function testResponseHasTheShapeSuluExpects(): void
    {
        $controller = $this->createController($this->productPage([
            ['code' => 'cap', 'name' => 'Eine Mütze'],
        ], total: 87));

        $data = $this->call($controller, ['locale' => 'de', 'page' => '1', 'limit' => '10']);

        self::assertArrayHasKey('_embedded', $data);
        self::assertArrayHasKey(ProductSelectionController::RESOURCE_KEY, $data['_embedded']);
        self::assertSame(87, $data['total']);
        self::assertSame(1, $data['page']);
        self::assertSame(10, $data['limit']);
    }

    public function testRowIdIsTheProductCode(): void
    {
        $controller = $this->createController($this->productPage([
            [
                'id' => 4711,
                'code' => 'cap',
                'name' => 'Eine Mütze',
                'images' => [['path' => 'https://shop.example.com/cap.webp', 'type' => 'main']],
                'defaultVariantData' => ['@id' => '/api/v2/shop/product-variants/cap-s', 'price' => 1995],
            ],
        ]));

        $rows = $this->rowsOf($this->call($controller, ['locale' => 'de']));

        // Die Sylius-ID wäre eine zweite Kennung ohne Nutzen; gespeichert wird
        // der Code.
        self::assertSame('cap', $rows[0]['id']);
        self::assertSame('Eine Mütze', $rows[0]['name']);
        self::assertSame(19.95, $rows[0]['price']);
        self::assertSame(['sulu-40x40' => 'https://shop.example.com/cap.webp'], $rows[0]['image']);
    }

    public function testSearchIsTranslatedToTheOnlyFilterThatWorks(): void
    {
        $controller = $this->createController($this->productPage([]));

        $this->call($controller, ['locale' => 'de', 'search' => 'Mütze']);

        $url = $this->productListUrl();

        // Gemessen am Testshop: `search` und `name` liefern den ganzen Katalog,
        // werden also übergangen. Nur `translations.name` filtert wirklich.
        self::assertStringContainsString('translations.name=', $url);
        self::assertStringNotContainsString('search=', $url);
    }

    public function testSelectedProductsAreFetchedOneByOne(): void
    {
        $controller = $this->createController(
            responder: function (string $url): MockResponse {
                if (\str_contains($url, '/products/weg')) {
                    return new MockResponse('{}', ['http_code' => 404]);
                }

                $code = \basename(\parse_url($url, \PHP_URL_PATH) ?: '');

                return $this->response(['code' => $code, 'name' => 'Produkt ' . $code]);
            },
        );

        $rows = $this->rowsOf($this->call($controller, ['locale' => 'de', 'ids' => 'cap,weg,shirt']));

        // Ein im Shop entferntes Produkt fällt aus der Liste, statt die Maske
        // scheitern zu lassen.
        self::assertSame(['cap', 'shirt'], \array_column($rows, 'id'));
        self::assertCount(3, $this->productUrls(), 'Die Shop-API kennt keinen Filter nach Code.');
    }

    public function testEmptyIdsMeanNothingSelectedNotTheWholeCatalogue(): void
    {
        $controller = $this->createController($this->productPage([['code' => 'cap']]));

        $data = $this->call($controller, ['locale' => 'de', 'ids' => '']);

        self::assertSame([], $this->rowsOf($data));
        self::assertSame(0, $data['total']);
        self::assertSame([], $this->productUrls(), 'Ohne Auswahl gibt es nichts zu holen.');
    }

    public function testWebspaceFallsBackToTheOnlyConfiguredOne(): void
    {
        $controller = $this->createController($this->productPage([['code' => 'cap']]));

        $data = $this->call($controller, ['locale' => 'de']);

        self::assertCount(1, $this->rowsOf($data));
    }

    public function testDetailRouteAnswersWithOneProduct(): void
    {
        $controller = $this->createController(['code' => 'cap', 'name' => 'Eine Mütze']);

        $response = $controller->detailAction('cap', new Request(['locale' => 'de']));

        /** @var array<string, mixed> $row */
        $row = \json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('cap', $row['id']);
    }

    public function testDetailRouteAnswersWith404ForARemovedProduct(): void
    {
        $controller = $this->createController(
            responder: static fn (): MockResponse => new MockResponse('{}', ['http_code' => 404]),
        );

        $response = $controller->detailAction('weg', new Request(['locale' => 'de']));

        // Sulu wertet genau diesen Status aus und leert das Feld. Ein 500 oder
        // eine leere 200-Antwort liesse die Maske stehenbleiben.
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testUnmappedLocaleAnswersWithTheReason(): void
    {
        $controller = $this->createController($this->productPage([]));

        $response = $controller->listAction(new Request(['locale' => 'fr']));

        // Eine leere Liste würde wie „keine Produkte" aussehen. Der Redakteur
        // soll die Ursache sehen.
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertStringContainsString('fr', (string) $response->getContent());
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function call(ProductSelectionController $controller, array $query): array
    {
        $response = $controller->listAction(new Request($query));

        /** @var array<string, mixed> $decoded */
        $decoded = \json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOf(array $data): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $data['_embedded'][ProductSelectionController::RESOURCE_KEY];

        return $rows;
    }

    /**
     * Alle Adressen ausser der Channel-Abfrage.
     *
     * Der Kontext kostet einen eigenen Aufruf (#12). Gezählt werden sollen hier
     * aber die Produktabrufe.
     *
     * @return list<string>
     */
    private function productUrls(): array
    {
        return \array_values(\array_filter(
            $this->requestedUrls,
            static fn (string $url): bool => !\str_contains($url, '/channels'),
        ));
    }

    private function productListUrl(): string
    {
        $urls = $this->productUrls();

        return $urls[0] ?? self::fail('Es wurde keine Produktliste abgerufen.');
    }

    /**
     * @param array<string, mixed>|null $productResponse
     */
    private function createController(?array $productResponse = null, ?\Closure $responder = null): ProductSelectionController
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) use ($productResponse, $responder): MockResponse {
            $this->requestedUrls[] = $url;

            if (\str_contains($url, '/channels')) {
                // Der Kontext entsteht über die Channel-Antwort des Shops (#12).
                return $this->response([
                    'hydra:member' => [[
                        'code' => 'FASHION_WEB',
                        'baseCurrency' => '/api/v2/shop/currencies/USD',
                        'defaultLocale' => '/api/v2/shop/locales/en_US',
                        'locales' => ['/api/v2/shop/locales/en_US', '/api/v2/shop/locales/de_DE'],
                    ]],
                ]);
            }

            if (null !== $responder) {
                return $responder($url);
            }

            return $this->response($productResponse ?? []);
        });

        $client = new SyliusApiClient($httpClient, 'https://shop.example.com/api/v2/shop');

        return new ProductSelectionController(
            new ProductRepository(
                new CachedCatalogClient($client, new ArrayAdapter()),
                new ProductMapper(),
            ),
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['en' => 'en_US', 'de' => 'de_DE']]],
                new ChannelProvider($client, new ArrayAdapter()),
            ),
        );
    }

    /**
     * @param list<array<string, mixed>> $members
     *
     * @return array<string, mixed>
     */
    private function productPage(array $members, ?int $total = null): array
    {
        return [
            'hydra:totalItems' => $total ?? \count($members),
            'hydra:member' => $members,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function response(array $payload): MockResponse
    {
        return new MockResponse(\json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}
