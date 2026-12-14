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
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Controller\SearchWebhookController;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ProductDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\DocumentWriter;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ProductIndexer;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\TaxonNameResolver;
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTargets;
use WSC\SuluSyliusHeadlessBundle\Search\WebhookSignature;
use WSC\SuluSyliusHeadlessBundle\Tests\OpenSearchMock;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft den Empfang der Änderungsmeldungen — gegen Mock-Shop und Mock-Index.
 */
#[CoversClass(SearchWebhookController::class)]
final class SearchWebhookControllerTest extends TestCase
{
    private const string SECRET = 'geheim';

    private const string ALIAS = 'wsc_search_website_en';

    private const string LIVE_INDEX = 'wsc_search_website_en_1';

    public function testWithoutASecretTheEndpointDoesNotExist(): void
    {
        // Nicht 403: Das verriete, dass hier etwas zu holen wäre.
        $response = $this->controller(new OpenSearchMock(), secret: null)
            ->productsAction($this->request('{"updated":[]}', signed: false));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testAnUnsignedRequestIsRejected(): void
    {
        $response = $this->controller(new OpenSearchMock())
            ->productsAction($this->request('{"updated":[]}', signed: false));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testATamperedPayloadIsRejected(): void
    {
        $request = $this->request('{"updated":["Winter_Cap"]}');
        $tampered = new Request(
            server: ['REQUEST_METHOD' => 'POST'],
            content: '{"updated":["Alles_Andere"]}',
        );
        $tampered->headers->add($request->headers->all());

        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->controller(new OpenSearchMock())->productsAction($tampered)->getStatusCode(),
        );
    }

    public function testMalformedBodyIsRejected(): void
    {
        $response = $this->controller(new OpenSearchMock())->productsAction($this->request('{"updated":"cap"}'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testChangedProductsAreWrittenToTheLiveIndex(): void
    {
        $search = $this->searchMock();

        $response = $this->controller($search)->productsAction($this->request('{"updated":["Winter_Cap"]}'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('"aktualisiert":1', (string) $response->getContent());
        self::assertStringContainsString('"_index":"' . self::LIVE_INDEX . '"', $search->lastRawBody('POST', '/_bulk'));
    }

    public function testRemovedProductsAreDeleted(): void
    {
        $search = $this->searchMock();

        $response = $this->controller($search)->productsAction($this->request('{"removed":["Alte_Tasse"]}'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertContains(
            'DELETE /' . self::LIVE_INDEX . '/_doc/product%3AAlte_Tasse',
            $search->calls(),
        );
    }

    public function testAProductTheShopNoLongerKnowsIsRemoved(): void
    {
        // Der Shop meldet eine Änderung, liefert das Produkt aber nicht mehr —
        // dann gehört es aus dem Index, nicht in einen Fehler.
        $search = $this->searchMock();
        $shop = $this->shopMock();
        $shop->onPath('products/Verschwunden', fn (): mixed => $shop->notFound());

        $response = $this->controller($search, shop: $shop)
            ->productsAction($this->request('{"updated":["Verschwunden"]}'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('"entfernt":1', (string) $response->getContent());
    }

    private function request(string $payload, bool $signed = true): Request
    {
        $request = new Request(server: ['REQUEST_METHOD' => 'POST'], content: $payload);

        if ($signed) {
            $now = \time();
            $request->headers->set(WebhookSignature::TIMESTAMP_HEADER, (string) $now);
            $request->headers->set(
                WebhookSignature::SIGNATURE_HEADER,
                (new WebhookSignature(self::SECRET))->sign($payload, $now),
            );
        }

        return $request;
    }

    private function searchMock(): OpenSearchMock
    {
        return (new OpenSearchMock())
            ->on('GET', '/_alias/' . self::ALIAS, [self::LIVE_INDEX => ['aliases' => [self::ALIAS => []]]])
            ->on('POST', '/_bulk', ['errors' => false, 'items' => []])
            ->on('POST', '/' . self::LIVE_INDEX . '/_refresh', ['_shards' => ['successful' => 1]])
            ->on('DELETE', '/' . self::LIVE_INDEX . '/_doc/product%3AAlte_Tasse', ['result' => 'deleted'])
            ->on('DELETE', '/' . self::LIVE_INDEX . '/_doc/product%3AVerschwunden', ['result' => 'deleted']);
    }

    private function shopMock(): ShopApiMock
    {
        $mock = new ShopApiMock();
        $mock->onPath('taxons', fn (): mixed => $mock->collection([['code' => 'caps', 'name' => 'Caps']]));
        $mock->onPath('products', fn (): mixed => $mock->collection([['code' => 'Winter_Cap']]));
        $mock->onPath('products/Winter_Cap', fn (): mixed => $mock->item([
            'code' => 'Winter_Cap',
            'name' => 'Winter Cap',
            'slug' => 'winter-cap',
        ]));

        return $mock;
    }

    private function controller(
        OpenSearchMock $search,
        ?string $secret = self::SECRET,
        ?ShopApiMock $shop = null,
    ): SearchWebhookController {
        $shop ??= $this->shopMock();

        $apiClient = new SyliusApiClient($shop->httpClient(), ShopApiMock::BASE_URL);
        $catalog = new CachedCatalogClient($apiClient, new ArrayAdapter(), enabled: false);
        $products = new ProductRepository($catalog, new ProductMapper());
        $searchClient = new OpenSearchClient($search->httpClient(), OpenSearchMock::BASE_URL);
        $targets = new SearchTargets([
            'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['en' => 'en_US']],
        ]);
        $indexManager = new IndexManager($searchClient, new IndexSchema(['en' => 'english']), new IndexNames());

        return new SearchWebhookController(
            new WebhookSignature($secret),
            new ProductIndexer(
                $products,
                new TaxonNameResolver(new TaxonRepository($catalog, new TaxonMapper()), $products),
                new ProductDocumentFactory(),
                $searchClient,
            ),
            new DocumentWriter($searchClient, $indexManager, $targets),
            $indexManager,
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['en' => 'en_US']]],
                new ChannelProvider($apiClient, new ArrayAdapter()),
            ),
        );
    }
}
