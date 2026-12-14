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
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Admin\TaxonSelectionController;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft den Kategoriebaum für den Sulu-Admin.
 *
 * Entscheidend ist die Form: Sulus Baum-Darstellung liest die Kinder aus
 * `_embedded` und schaltet das Aufklapp-Dreieck über `hasChildren`.
 */
#[CoversClass(TaxonSelectionController::class)]
final class TaxonSelectionControllerTest extends TestCase
{
    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testTreeIsNestedTheWaySuluReadsIt(): void
    {
        $data = $this->call(['locale' => 'de']);
        $rows = $this->rowsOf($data);

        self::assertSame(['t_shirts', 'caps'], \array_column($rows, 'id'));
        self::assertTrue($rows[0]['hasChildren']);
        self::assertFalse($rows[1]['hasChildren']);

        /** @var array<string, mixed> $children */
        $children = $rows[0]['_embedded'][TaxonSelectionController::RESOURCE_KEY];
        self::assertSame(['mens_t_shirts'], \array_column($children, 'id'));

        // Ein Blatt trägt kein leeres _embedded: Sulu prüft auf Vorhandensein.
        self::assertArrayNotHasKey('_embedded', $rows[1]);
    }

    public function testRowCarriesNameAndPath(): void
    {
        $rows = $this->rowsOf($this->call(['locale' => 'de']));

        self::assertSame('T-Shirts', $rows[0]['name']);

        // Der Pfad unterscheidet gleichnamige Kategorien voneinander.
        self::assertSame('category/t-shirts', $rows[0]['slug']);
    }

    public function testSelectedTaxonsAreFoundInTheLoadedTree(): void
    {
        $rows = $this->rowsOf($this->call(['locale' => 'de', 'ids' => 'mens_t_shirts,caps']));

        self::assertSame(['mens_t_shirts', 'caps'], \array_column($rows, 'id'));

        // Für die bereits gewählten Einträge wird der Baum nicht erneut geholt:
        // Es bleibt beim Aufbau — die Wurzelliste und der eine Zweig mit Kindern.
        self::assertSame(2, $this->shop->countCalls('taxons'));
    }

    public function testUnknownSelectionIsSkippedInsteadOfFailing(): void
    {
        $rows = $this->rowsOf($this->call(['locale' => 'de', 'ids' => 'caps,gibt-es-nicht']));

        self::assertSame(['caps'], \array_column($rows, 'id'));
    }

    public function testDetailRouteAnswersWithOneTaxon(): void
    {
        $response = $this->controller()->detailAction('caps', new Request(['locale' => 'de']));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('caps', (string) $response->getContent());
    }

    public function testDetailRouteAnswersWith404ForARemovedTaxon(): void
    {
        // Sulu wertet genau diesen Status aus und leert das Feld.
        $response = $this->controller()->detailAction('weg', new Request(['locale' => 'de']));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testUnmappedLocaleAnswersWithTheReason(): void
    {
        $response = $this->controller()->listAction(new Request(['locale' => 'fr']));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertStringContainsString('fr', (string) $response->getContent());
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function call(array $query): array
    {
        $response = $this->controller()->listAction(new Request($query));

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
        $rows = $data['_embedded'][TaxonSelectionController::RESOURCE_KEY];

        return $rows;
    }

    private function controller(): TaxonSelectionController
    {
        $this->shop->onPath('taxons', fn (): MockResponse => $this->shop->collection([
            ['code' => 't_shirts', 'name' => 'T-Shirts', 'slug' => 'category/t-shirts',
                'children' => ['/api/v2/shop/taxons/mens_t_shirts']],
            ['code' => 'caps', 'name' => 'Caps', 'slug' => 'category/caps', 'children' => []],
        ]));
        $this->shop->onPath('taxons/mens_t_shirts', fn (): MockResponse => $this->shop->item([
            'code' => 'mens_t_shirts', 'name' => 'Herren', 'slug' => 't-shirts/men', 'children' => [],
        ]));
        $this->shop->onPath('taxons/caps', fn (): MockResponse => $this->shop->item([
            'code' => 'caps', 'name' => 'Caps', 'slug' => 'category/caps', 'children' => [],
        ]));
        $this->shop->onPath('taxons/weg', fn (): MockResponse => $this->shop->notFound());

        $client = new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL);

        return new TaxonSelectionController(
            new TaxonRepository(new CachedCatalogClient($client, new ArrayAdapter()), new TaxonMapper()),
            new ShopContextResolver(
                ['website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['en' => 'en_US', 'de' => 'de_DE']]],
                new ChannelProvider($client, new ArrayAdapter()),
            ),
        );
    }
}
