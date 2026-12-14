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

use WSC\SuluSyliusHeadlessBundle\Controller\CartActionController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartMiniController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\OrderCompleteController;

/**
 * Die Angaben, mit denen Warenkorbseite und -aktionen bei ihren Controllern landen (#26).
 */
final readonly class CartRouteDefaults
{
    public const string PAGE_ROUTE_NAME = 'wsc_sylius.cart';
    public const string ACTION_ROUTE_NAME = 'wsc_sylius.cart_action';
    public const string MINI_ROUTE_NAME = 'wsc_sylius.cart_mini';
    public const string THANKS_ROUTE_NAME = 'wsc_sylius.cart_thanks';

    /**
     * @return array<string, string>
     */
    public static function page(): array
    {
        return ['_controller' => CartPageController::class];
    }

    /**
     * @return array<string, string>
     */
    public static function mini(): array
    {
        return ['_controller' => CartMiniController::class];
    }

    /**
     * @return array<string, string>
     */
    public static function thanks(): array
    {
        return ['_controller' => OrderCompleteController::class];
    }

    /**
     * @return array<string, string>
     */
    public static function action(string $action): array
    {
        return ['_controller' => CartActionController::class, 'action' => $action];
    }
}
