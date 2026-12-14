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

namespace WSC\SuluSyliusHeadlessBundle\Routing;

use WSC\SuluSyliusHeadlessBundle\Controller\CategoryPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;

/**
 * Die Angaben, mit denen eine Shop-Adresse bei ihrem Controller landet.
 *
 * Eine Adresse kann auf zwei Wegen hierher kommen: frisch aufgelöst
 * ({@see ShopRouteLoader}) oder aus Sulus Route-Tabelle
 * ({@see ShopRouteDefaultsProvider}). Beide Wege müssen dieselben Angaben
 * erzeugen — deshalb entstehen sie nur an dieser einen Stelle.
 */
final readonly class ShopRouteDefaults
{
    /**
     * Schlüssel, unter dem der Code des Produkts oder der Kategorie steht.
     */
    public const string CODE = 'code';

    /**
     * Schlüssel, unter dem der Code der Ausführung steht — nur bei einer
     * Variantenadresse gesetzt (#21).
     */
    public const string VARIANT_CODE = 'variantCode';

    /**
     * Trennt Produkt- und Variantencode in {@see self::VARIANT_CODE}. Sylius
     * benutzt in eigenen Codes Buchstaben, Ziffern und Bindestriche — dieses
     * Zeichen kommt dort nicht vor und lässt sich beim Zerlegen nicht
     * verwechseln.
     */
    private const string VARIANT_RESOURCE_ID_SEPARATOR = '::';

    /**
     * @return array<string, string>
     */
    public static function forType(ShopResourceType $type, string $resourceId): array
    {
        return match ($type) {
            ShopResourceType::Product => [
                '_controller' => ProductPageController::class,
                self::CODE => $resourceId,
            ],
            ShopResourceType::Taxon => [
                '_controller' => CategoryPageController::class,
                self::CODE => $resourceId,
            ],
            // Dieselbe Seite wie das Produkt, nur mit vorgewählter
            // Ausführung — deshalb derselbe Controller.
            ShopResourceType::Variant => [
                '_controller' => ProductPageController::class,
                ...self::splitVariantResourceId($resourceId),
            ],
        };
    }

    /**
     * Die `resourceId`, unter der eine Variantenadresse in Sulus
     * Route-Tabelle steht: Produkt- und Variantencode zusammen, weil die
     * Tabelle nur eine Spalte dafür hat.
     */
    public static function variantResourceId(string $code, string $variantCode): string
    {
        return $code . self::VARIANT_RESOURCE_ID_SEPARATOR . $variantCode;
    }

    /**
     * Ein Name, der eine Adresse eindeutig benennt und nicht mit Sulus
     * eigenen Routen kollidiert.
     */
    public static function routeName(ShopResourceType $type, string $code): string
    {
        return 'wsc_sylius.' . $type->value . '.' . \preg_replace('/[^A-Za-z0-9_.]/', '_', $code);
    }

    /**
     * @return array{code: string, variantCode: string}
     */
    private static function splitVariantResourceId(string $resourceId): array
    {
        [$code, $variantCode] = \array_pad(\explode(self::VARIANT_RESOURCE_ID_SEPARATOR, $resourceId, 2), 2, '');

        return [self::CODE => $code, self::VARIANT_CODE => $variantCode];
    }
}
