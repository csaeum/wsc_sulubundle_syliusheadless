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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Catalog;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Prüft, wie das Repository den Kategoriebaum zusammensetzt.
 *
 * Die aufgerufenen Adressen werden mitgeschrieben: Der Baum entsteht aus
 * mehreren Aufrufen, und wie viele es sind, ist hier die eigentliche Aussage.
 */
#[CoversClass(TaxonRepository::class)]
final class TaxonRepositoryTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        $this->requestedUrls = [];
    }

    public function testRootTaxonsAreFetchedWithOneCall(): void
    {
        $repository = $this->createRepository([
            'taxons' => $this->collection([
                ['code' => 't_shirts', 'name' => 'T-shirts'],
                ['code' => 'caps', 'name' => 'Caps'],
            ]),
        ]);

        $roots = $repository->findRootTaxons($this->context());

        self::assertCount(2, $roots);
        self::assertSame('T-shirts', $roots[0]->name);
        self::assertCount(1, $this->requestedUrls);
        self::assertStringContainsString('itemsPerPage=100', $this->requestedUrls[0]);
    }

    public function testTreeLoadsChildrenPerBranch(): void
    {
        $repository = $this->createRepository($this->threeLevelShop());

        $tree = $repository->findTree($this->context());

        self::assertCount(1, $tree);
        $root = $tree[0];

        self::assertTrue($root->hasLoadedChildren());
        self::assertSame(['mens_t_shirts'], $this->codesOf($root->children()));

        $child = $root->children()[0];
        self::assertSame(['mens_slim'], $this->codesOf($child->children()));

        // Wurzelliste plus je ein Aufruf für die beiden nachgeladenen Ebenen.
        self::assertCount(3, $this->requestedUrls);
    }

    public function testMaxDepthLeavesDeeperLevelsUnloaded(): void
    {
        $repository = $this->createRepository($this->threeLevelShop());

        $tree = $repository->findTree($this->context(), maxDepth: 2);
        $child = $tree[0]->children()[0];

        // Entscheidend: nicht "keine Kinder", sondern "noch nicht geladen".
        self::assertFalse($child->hasLoadedChildren());
        self::assertTrue($child->hasChildren());
        self::assertCount(2, $this->requestedUrls);
    }

    public function testDepthOfOneLoadsNothingBeyondTheRoots(): void
    {
        $repository = $this->createRepository($this->threeLevelShop());

        $tree = $repository->findTree($this->context(), maxDepth: 1);

        self::assertFalse($tree[0]->hasLoadedChildren());
        self::assertCount(1, $this->requestedUrls);
    }

    public function testCircularDataDoesNotLoopForever(): void
    {
        // Ausgedachte, im Shop nicht mögliche Daten: Die Kategorie führt über
        // ihr Kind auf sich selbst zurück. Der Aufbau muss trotzdem enden.
        $repository = $this->createRepository([
            'taxons' => $this->collection([
                ['code' => 'a', 'children' => ['/api/v2/shop/taxons/b']],
            ]),
            'taxons/a' => ['code' => 'a', 'children' => ['/api/v2/shop/taxons/b']],
            'taxons/b' => ['code' => 'b', 'children' => ['/api/v2/shop/taxons/a']],
        ]);

        $tree = $repository->findTree($this->context(), maxDepth: 10);

        $b = $tree[0]->children()[0];
        self::assertSame('b', $b->code);
        self::assertSame([], $b->children(), 'Der Rückverweis auf "a" wird nicht weiterverfolgt.');
    }

    public function testSecondIdenticalCallComesFromTheCache(): void
    {
        $repository = $this->createRepository([
            'taxons' => $this->collection([['code' => 'caps']]),
        ]);

        $repository->findRootTaxons($this->context());
        $repository->findRootTaxons($this->context());

        self::assertCount(1, $this->requestedUrls, 'Die zweite Abfrage darf den Shop nicht erreichen.');
    }

    public function testDifferentLocalesAreCachedSeparately(): void
    {
        $repository = $this->createRepository([
            'taxons' => $this->collection([['code' => 'dresses', 'name' => 'Dresses']]),
        ]);

        $repository->findRootTaxons(new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD'));
        $repository->findRootTaxons(new CatalogCacheContext('FASHION_WEB', 'de_DE', 'USD'));

        self::assertCount(2, $this->requestedUrls, 'Ein Sprachwechsel braucht einen eigenen Eintrag.');
        self::assertStringContainsString('en_US', $this->requestedUrls[0]);
        self::assertStringContainsString('de_DE', $this->requestedUrls[1]);
    }

    /**
     * Ein Shop mit drei Ebenen: t_shirts → mens_t_shirts → mens_slim.
     *
     * @return array<string, array<string, mixed>>
     */
    private function threeLevelShop(): array
    {
        return [
            'taxons' => $this->collection([
                ['code' => 't_shirts', 'children' => ['/api/v2/shop/taxons/mens_t_shirts']],
            ]),
            'taxons/mens_t_shirts' => [
                'code' => 'mens_t_shirts',
                'children' => ['/api/v2/shop/taxons/mens_slim'],
            ],
            'taxons/mens_slim' => ['code' => 'mens_slim', 'children' => []],
        ];
    }

    /**
     * @param list<Taxon> $taxons
     *
     * @return list<string>
     */
    private function codesOf(array $taxons): array
    {
        return \array_map(static fn (Taxon $taxon): string => $taxon->code, $taxons);
    }

    /**
     * Antworten werden über den Pfad zugeordnet, nicht über die Reihenfolge:
     * Der Baumaufbau entscheidet selbst, was er wann holt. Jeder Aufruf bekommt
     * eine frische MockResponse — eine bereits gelesene lässt sich nicht
     * ein zweites Mal ausliefern.
     *
     * @param array<string, array<string, mixed>> $payloadsByPath
     */
    private function createRepository(array $payloadsByPath): TaxonRepository
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) use ($payloadsByPath): MockResponse {
            $this->requestedUrls[] = $url;

            $path = \ltrim((string) \parse_url($url, \PHP_URL_PATH), '/');
            $path = \str_replace('api/v2/shop/', '', $path);

            if (!isset($payloadsByPath[$path])) {
                return new MockResponse('{}', ['http_code' => 404]);
            }

            return new MockResponse(\json_encode($payloadsByPath[$path], \JSON_THROW_ON_ERROR));
        });

        return new TaxonRepository(
            new CachedCatalogClient(
                new SyliusApiClient($httpClient, 'https://shop.example.com/api/v2/shop'),
                new ArrayAdapter(),
            ),
            new TaxonMapper(),
        );
    }

    /**
     * @param list<array<string, mixed>> $members
     *
     * @return array<string, mixed>
     */
    private function collection(array $members): array
    {
        return [
            'hydra:totalItems' => \count($members),
            'hydra:member' => $members,
        ];
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD');
    }
}
