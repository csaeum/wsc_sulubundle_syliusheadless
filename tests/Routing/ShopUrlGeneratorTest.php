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
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;

/**
 * Prüft die Adressen, die in Verweisen und in der Weiterleitung landen.
 *
 * Diese Klasse ist die einzige Stelle, an der eine Shop-Adresse entsteht —
 * Templates, Canonical und Sitemap hängen später daran.
 */
#[CoversClass(ShopUrlGenerator::class)]
final class ShopUrlGeneratorTest extends TestCase
{
    public function testAProductHasOneAddress(): void
    {
        $product = new Product('CAP_1', 'Wintermütze', 'winter-cap');

        // Unabhängig davon, in welchen Kategorien das Produkt geführt wird.
        self::assertSame(
            '/de/p/winter-cap',
            $this->generator()->forProduct($product, 'website', 'de'),
        );
    }

    public function testAVariantAddressExtendsTheProductSlug(): void
    {
        $product = new Product('BMW_Oregon', 'BMW Leder | Oregon', 'bmw-leder-oregon');

        self::assertSame(
            '/de/p/bmw-leder-oregon-blau',
            $this->generator()->forVariant($product, 'blau', 'website', 'de'),
        );

        // Dieselbe Regel gilt für den Weiterleitungsvergleich im Controller —
        // sie steht deshalb an dieser einen Stelle, nicht doppelt.
        self::assertSame('bmw-leder-oregon-blau', $this->generator()->variantSlug($product, 'blau'));
    }

    public function testCategoryUrlKeepsTheHierarchicalSlug(): void
    {
        $taxon = new Taxon('mens_t_shirts', 'Herren', 't-shirts/men');

        self::assertSame(
            '/de/k/t-shirts/men',
            $this->generator()->forTaxon($taxon, 'website', 'de'),
        );
    }

    public function testOutsideARequestWebspaceAndLocaleMustBeNamed(): void
    {
        // Ohne Anfrage gibt es keinen Webspace. Raten wäre hier besonders
        // heikel: Die Adresse landet in Verweisen und im Index.
        $this->expectException(ShopContextException::class);

        $this->generator()->forTaxon(new Taxon('caps', 'Caps', 'category/caps'));
    }

    private function generator(): ShopUrlGenerator
    {
        $config = new ShopRouteConfig([
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE'],
                'routes' => [
                    'product' => ['de' => 'p'],
                    'category' => ['de' => 'k'],
                ],
            ],
        ]);

        // Sulus Generator stellt das Sprachpräfix des Portals voran; hier
        // genügt eine nachvollziehbare Nachbildung davon.
        $routeGenerator = $this->createStub(RouteGeneratorInterface::class);
        $routeGenerator->method('generate')->willReturnCallback(
            static fn (string $slug, ?string $locale = null): string => '/' . $locale . $slug,
        );

        return new ShopUrlGenerator(new ShopPathParser($config), $routeGenerator);
    }
}
