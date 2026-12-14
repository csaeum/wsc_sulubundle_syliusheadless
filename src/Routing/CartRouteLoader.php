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

use Sulu\Route\Application\Routing\Matcher\RouteCollectionForRequestLoaderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection;

/**
 * Macht aus dem konfigurierten Warenkorb-Slug die Seite (GET) und ihre drei
 * Aktionen darunter (POST) — nach dem Muster der Suche ({@see SearchRouteLoader}).
 *
 * Priorität 10, also nach Sulus eigenem Loader: Eine redaktionelle Seite unter
 * derselben Adresse gewinnt, und ein unerreichbarer Warenkorb fällt sofort auf.
 */
final readonly class CartRouteLoader implements RouteCollectionForRequestLoaderInterface
{
    public function __construct(
        private ShopRequestContext $requestContext,
        private ShopRouteConfig $config,
        private ShopPathParser $parser,
    ) {
    }

    public function getRouteCollectionForRequest(Request $request): RouteCollection
    {
        $collection = new RouteCollection();

        $webspaceKey = $this->requestContext->webspace($request);
        $slugPath = $this->requestContext->slug($request);

        if (null === $webspaceKey || null === $slugPath || !$this->config->knowsWebspace($webspaceKey)) {
            return $collection;
        }

        $locale = $request->getLocale();
        $path = \rawurldecode($request->getPathInfo());

        if ($this->parser->isCart($slugPath, $webspaceKey, $locale)) {
            $collection->add(
                CartRouteDefaults::PAGE_ROUTE_NAME,
                new SymfonyRoute($path, CartRouteDefaults::page(), host: $request->getHost(), methods: ['GET']),
            );

            return $collection;
        }

        if ($this->parser->isCartMini($slugPath, $webspaceKey, $locale)) {
            $collection->add(
                CartRouteDefaults::MINI_ROUTE_NAME,
                new SymfonyRoute($path, CartRouteDefaults::mini(), host: $request->getHost(), methods: ['GET']),
            );

            return $collection;
        }

        if ($this->parser->isCartThanks($slugPath, $webspaceKey, $locale)) {
            $collection->add(
                CartRouteDefaults::THANKS_ROUTE_NAME,
                new SymfonyRoute($path, CartRouteDefaults::thanks(), host: $request->getHost(), methods: ['GET']),
            );

            return $collection;
        }

        $action = $this->parser->cartAction($slugPath, $webspaceKey, $locale);
        if (null !== $action) {
            $collection->add(
                CartRouteDefaults::ACTION_ROUTE_NAME,
                new SymfonyRoute($path, CartRouteDefaults::action($action), host: $request->getHost(), methods: ['POST']),
            );
        }

        return $collection;
    }
}
