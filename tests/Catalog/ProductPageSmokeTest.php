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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\HttpClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOption;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductOptionValue;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductOptionRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\VariantSelector;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Prüft die Bausteine der Produktseite gegen den echten Shop.
 *
 * Die Unit-Tests arbeiten mit gespeicherten Antworten; hier zeigt sich, ob die
 * Wege dorthin noch stimmen — insbesondere, dass die Namen der Optionswerte
 * hinter einer eigenen Adresse liegen und die Angaben eines Produkts hinter
 * einem Unterpfad, den das Produkt selbst nicht nennt.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class ProductPageSmokeTest extends TestCase
{
    private ProductRepository $products;
    private ProductOptionRepository $options;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $catalog = new CachedCatalogClient(
            new SyliusApiClient(
                HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
                $baseUrl,
            ),
            new ArrayAdapter(),
        );

        $this->products = new ProductRepository($catalog, new ProductMapper());
        $this->options = new ProductOptionRepository($catalog);
    }

    public function testASizeSelectionCarriesReadableNames(): void
    {
        $product = $this->products->findByCode('Ethereal_Drift_T_Shirt', $this->context(), withVariants: true);
        $options = $this->options->findForProduct($product, $this->context());

        self::assertCount(1, $options);
        self::assertSame('T-shirt size', $options[0]->label());
        self::assertSame(
            ['S', 'M', 'L', 'XL', 'XXL'],
            \array_map(static fn (ProductOptionValue $v): string => $v->label(), $options[0]->values),
        );
    }

    public function testTwoOptionsAreOfferedSeparately(): void
    {
        // Der schwierigere Fall, und er kommt im Testbestand wirklich vor.
        $product = $this->products->findByCode('Beach_Bonfire_Beauty', $this->context(), withVariants: true);
        $options = $this->options->findForProduct($product, $this->context());

        self::assertSame(['dress_size', 'dress_height'], \array_map(
            static fn (ProductOption $o): string => $o->code,
            $options,
        ));
        self::assertCount(15, $product->variants());

        // Eine vollständige Auswahl trifft genau eine der 15 Kombinationen.
        $variant = new VariantSelector()->select($product, [
            'dress_size' => 'dress_s',
            'dress_height' => 'dress_height_petite',
        ]);

        self::assertNotNull($variant);
        self::assertSame('S Petite', $variant->name);
    }

    public function testAttributesComeWithNameAndValue(): void
    {
        $attributes = $this->products->findAttributes('Ethereal_Drift_T_Shirt', $this->context());

        self::assertGreaterThanOrEqual(3, \count($attributes));

        $byCode = [];

        foreach ($attributes as $attribute) {
            $byCode[$attribute->code] = $attribute;
        }

        self::assertArrayHasKey('t_shirt_material', $byCode);
        self::assertSame('T-shirt material', $byCode['t_shirt_material']->label());
        self::assertNotSame('', $byCode['t_shirt_material']->displayValue());
    }

    public function testAProductWithoutOptionsOffersNoSelection(): void
    {
        $product = $this->products->findByCode('Adventurous_Aurora_Cap', $this->context(), withVariants: true);

        self::assertFalse($product->hasOptions());
        self::assertSame([], $this->options->findForProduct($product, $this->context()));
    }

    private function context(): CatalogCacheContext
    {
        return new CatalogCacheContext('FASHION_WEB', 'en_US', 'USD');
    }
}
