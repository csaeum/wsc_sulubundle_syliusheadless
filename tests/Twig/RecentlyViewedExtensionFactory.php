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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Twig\RecentlyViewedExtension;

/**
 * Baut die Erweiterung für Tests, die echte Templates rendern.
 */
final class RecentlyViewedExtensionFactory
{
    public static function enabled(bool $withRoute = true, bool $enabled = true): RecentlyViewedExtension
    {
        $routes = new RouteCollection();

        if ($withRoute) {
            $routes->add(RecentlyViewedExtension::ROUTE, new Route('/_wsc/recently-viewed'));
        }

        return new RecentlyViewedExtension(
            new UrlGenerator($routes, new RequestContext()),
            new RequestStack(),
            new ShopRequestContext(),
            $enabled,
            12,
            'comfort',
        );
    }
}
