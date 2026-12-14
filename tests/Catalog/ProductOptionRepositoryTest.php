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
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\OptionValueReference;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOption;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductOptionRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft, wie aus den beiden produktbezogenen Listen eine benutzbare Auswahl wird.
 *
 * Die Shop-API filtert Gruppen und Werte nach dem Produkt (`?productCode=`, #56).
 * Wichtig ist beides: dass die Namen ankommen — und dass die Zahl der Anfragen
 * nicht mit der Zahl der Gruppen und Werte wächst.
 */
#[CoversClass(ProductOptionRepository::class)]
#[CoversClass(ProductOption::class)]
final class ProductOptionRepositoryTest extends TestCase
{
    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testOptionsCarryTheirNamesAndValues(): void
    {
        $options = $this->repository()->findForProduct($this->shirt(), $this->context());

        self::assertCount(1, $options);
        self::assertSame('Grösse', $options[0]->label());
        self::assertSame(['S', 'L'], \array_map(static fn ($v): string => $v->label(), $options[0]->values));
    }

    public function testGroupsAndValuesCostTwoRequestsWhateverTheirNumber(): void
    {
        // Zwei Gruppen mit zusammen fünf Werten: trotzdem je Liste ein Aufruf.
        $this->shop->productOptions(
            ['size' => 'Grösse', 'color' => 'Farbe'],
            [
                'size_s' => ['size', 'S'], 'size_m' => ['size', 'M'], 'size_l' => ['size', 'L'],
                'color_red' => ['color', 'Rot'], 'color_blue' => ['color', 'Blau'],
            ],
        );
        $product = (new Product('SHIRT_1', 'T-Shirt', 't-shirt', optionCodes: ['size', 'color']))->withVariants([
            new ProductVariant('SHIRT_1-s-red', 'S Rot', true, null, null, [
                new OptionValueReference('size', 'size_s'),
                new OptionValueReference('color', 'color_red'),
            ]),
            new ProductVariant('SHIRT_1-m-blue', 'M Blau', true, null, null, [
                new OptionValueReference('size', 'size_m'),
                new OptionValueReference('color', 'color_blue'),
            ]),
            new ProductVariant('SHIRT_1-l-red', 'L Rot', true, null, null, [
                new OptionValueReference('size', 'size_l'),
                new OptionValueReference('color', 'color_red'),
            ]),
        ]);

        $options = $this->newRepository()->findForProduct($product, $this->context());

        self::assertCount(2, $this->shop->requestedUrls());
        self::assertSame(1, $this->shop->countCalls('product-options?'));
        self::assertSame(1, $this->shop->countCalls('product-option-values?'));
        self::assertSame(['size', 'color'], \array_map(static fn (ProductOption $o): string => $o->code, $options));
        self::assertSame(['Rot', 'Blau'], \array_map(static fn ($v): string => $v->label(), $options[1]->values));
    }

    public function testBothListsAreAskedForTheProduct(): void
    {
        $this->repository()->findForProduct($this->shirt(), $this->context());

        foreach ($this->shop->requestedUrls() as $url) {
            self::assertStringContainsString('productCode=SHIRT_1', $url);
        }
    }

    public function testOnlyValuesThatTheVariantsUseAreShown(): void
    {
        // Die Antwort kennt drei Werte, das Produkt wird in zweien angeboten.
        $options = $this->repository()->findForProduct($this->shirt(), $this->context());

        self::assertNotContains('size_m', \array_map(static fn ($v): string => $v->code, $options[0]->values));
    }

    public function testTheOrderOfTheVariantsDecidesTheOrderOfTheValues(): void
    {
        $options = $this->repository()->findForProduct($this->shirt(), $this->context());

        // S steht vor L, weil die erste Variante S ist — nicht alphabetisch.
        self::assertSame(['size_s', 'size_l'], \array_map(static fn ($v): string => $v->code, $options[0]->values));
    }

    public function testTheSecondCallCostsNothing(): void
    {
        $repository = $this->repository();

        $repository->findForProduct($this->shirt(), $this->context());
        $before = \count($this->shop->requestedUrls());

        $repository->findForProduct($this->shirt(), $this->context());

        self::assertCount($before, $this->shop->requestedUrls());
    }

    public function testAProductWithoutOptionsAsksNothing(): void
    {
        $product = (new Product('CAP_1', 'Wintermütze', 'winter-cap'))->withVariants([
            new ProductVariant('CAP_1-one'),
        ]);

        self::assertSame([], $this->repository()->findForProduct($product, $this->context()));
        self::assertSame([], $this->shop->requestedUrls());
    }

    public function testARemovedOptionIsSkippedInsteadOfFailing(): void
    {
        $product = (new Product('SHIRT_1', 'T-Shirt', 't-shirt', optionCodes: ['weg']))
            ->withVariants([
                new ProductVariant('SHIRT_1-s', 'S', true, null, null, [
                    new OptionValueReference('weg', 'weg_1'),
                ]),
            ]);

        self::assertSame([], $this->repository()->findForProduct($product, $this->context()));
    }

    public function testAValueOfAnotherGroupIsIgnored(): void
    {
        // Ein Wert, der laut Antwort zu einer anderen Gruppe gehört, darf nicht unter dieser erscheinen.
        $this->shop->productOptions(
            ['size' => 'Grösse', 'color' => 'Farbe'],
            ['size_s' => ['color', 'S']],
        );
        $options = $this->newRepository()->findForProduct($this->shirt(), $this->context());

        self::assertSame([], $options);
    }

    public function testFollowingPagesAreRead(): void
    {
        // Mehr Werte als eine Seite fasst: die zweite Seite wird mitgelesen.
        $this->shop->onPath('product-options', fn (): MockResponse => $this->shop->collection([
            ['code' => 'size', 'name' => 'Grösse'],
        ]));
        $this->shop->onPath('product-option-values', function (string $url): MockResponse {
            if (\str_contains($url, 'page=2')) {
                return $this->shop->collection([
                    ['code' => 'size_l', 'option' => '/api/v2/shop/product-options/size', 'value' => 'L'],
                ]);
            }

            return $this->shop->item([
                'hydra:totalItems' => 2,
                'hydra:member' => [
                    ['code' => 'size_s', 'option' => '/api/v2/shop/product-options/size', 'value' => 'S'],
                ],
                'hydra:view' => ['hydra:next' => '/api/v2/shop/product-option-values?productCode=SHIRT_1&page=2'],
            ]);
        });

        $options = $this->newRepository()->findForProduct($this->shirt(), $this->context());

        self::assertSame(['S', 'L'], \array_map(static fn ($v): string => $v->label(), $options[0]->values));
    }

    private function repository(): ProductOptionRepository
    {
        $this->shop->productOptions(
            ['size' => 'Grösse'],
            ['size_s' => ['size', 'S'], 'size_m' => ['size', 'M'], 'size_l' => ['size', 'L']],
        );

        return $this->newRepository();
    }

    private function newRepository(): ProductOptionRepository
    {
        return new ProductOptionRepository(new CachedCatalogClient(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        ));
    }

    private function shirt(): Product
    {
        return (new Product('SHIRT_1', 'T-Shirt', 't-shirt', optionCodes: ['size']))->withVariants([
            new ProductVariant('SHIRT_1-s', 'S', true, null, null, [
                new OptionValueReference('size', 'size_s'),
            ]),
            new ProductVariant('SHIRT_1-l', 'L', true, null, null, [
                new OptionValueReference('size', 'size_l'),
            ]),
        ]);
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'de_DE', 'EUR');
    }
}
