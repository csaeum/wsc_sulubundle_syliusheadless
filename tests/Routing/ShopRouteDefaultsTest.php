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
use WSC\SuluSyliusHeadlessBundle\Controller\CategoryPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteDefaults;

/**
 * Prüft, welche Angaben eine Shop-Adresse an ihren Controller mitgibt.
 *
 * Die Variantenadresse ist der besondere Fall: Sulus Route-Tabelle kennt nur
 * eine `resourceId`-Spalte, dort stehen Produkt- und Variantencode also
 * zusammen. Was einmal zusammengesetzt wird ({@see self::variantResourceId()}),
 * muss beim Zerlegen wieder genau herauskommen.
 */
#[CoversClass(ShopRouteDefaults::class)]
final class ShopRouteDefaultsTest extends TestCase
{
    public function testAProductAddressNamesItsOwnController(): void
    {
        $defaults = ShopRouteDefaults::forType(ShopResourceType::Product, 'CAP_1');

        self::assertSame(ProductPageController::class, $defaults['_controller']);
        self::assertSame('CAP_1', $defaults[ShopRouteDefaults::CODE]);
        self::assertArrayNotHasKey(ShopRouteDefaults::VARIANT_CODE, $defaults);
    }

    public function testATaxonAddressNamesItsOwnController(): void
    {
        $defaults = ShopRouteDefaults::forType(ShopResourceType::Taxon, 'caps');

        self::assertSame(CategoryPageController::class, $defaults['_controller']);
        self::assertSame('caps', $defaults[ShopRouteDefaults::CODE]);
    }

    public function testAVariantAddressLeadsToTheSameControllerAsItsProduct(): void
    {
        $resourceId = ShopRouteDefaults::variantResourceId('BMW_Oregon', 'BMW_Oregon-blau');
        $defaults = ShopRouteDefaults::forType(ShopResourceType::Variant, $resourceId);

        self::assertSame(ProductPageController::class, $defaults['_controller']);
        self::assertSame('BMW_Oregon', $defaults[ShopRouteDefaults::CODE]);
        self::assertSame('BMW_Oregon-blau', $defaults[ShopRouteDefaults::VARIANT_CODE]);
    }

    public function testARemarkableCodeSurvivesTheRoundTrip(): void
    {
        // Sylius-Codes tragen selbst Bindestriche ("...-variant-0") — genau
        // deshalb trennt ein eigenes Zeichen (`::`), keiner der beiden Codes
        // darf dabei verstümmelt werden.
        $resourceId = ShopRouteDefaults::variantResourceId(
            'Beach_Bonfire_Beauty',
            'Beach_Bonfire_Beauty-variant-3',
        );
        $defaults = ShopRouteDefaults::forType(ShopResourceType::Variant, $resourceId);

        self::assertSame('Beach_Bonfire_Beauty', $defaults[ShopRouteDefaults::CODE]);
        self::assertSame('Beach_Bonfire_Beauty-variant-3', $defaults[ShopRouteDefaults::VARIANT_CODE]);
    }
}
