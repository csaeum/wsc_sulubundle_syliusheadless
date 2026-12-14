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

/**
 * Gemerkte Variantenadressen (#21).
 */
final readonly class VariantRouteDefaultsProvider extends ShopRouteDefaultsProvider
{
    public static function getResourceKey(): string
    {
        return ShopResourceType::Variant->value;
    }

    protected static function type(): ShopResourceType
    {
        return ShopResourceType::Variant;
    }
}
