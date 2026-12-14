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
 * Macht aus der konfigurierten Suchadresse eine Route — und aus ihrer
 * Geschwisteradresse `…/suggest` die der Sofortsuche (#60).
 *
 * Eigener Loader neben {@see ShopRouteLoader}, nicht dessen Erweiterung: Die
 * Suche braucht weder Shop noch Datenbank, sondern nur einen
 * Zeichenkettenvergleich. Sie in den Shop-Loader zu hängen hiesse, sie hinter
 * dessen Marker-Prüfung zu verstecken — und jede Änderung dort beträfe auch
 * die Suche.
 *
 * Läuft wie der Shop-Loader mit **Priorität 10** und damit nach Sulus eigenem
 * Loader (100): Legt jemand eine redaktionelle Seite unter `/suche` an,
 * gewinnt diese. Das ist gewollt — die Redaktion hat das letzte Wort über ihre
 * Adressen, und ein unerreichbares Suchformular fällt sofort auf.
 */
final readonly class SearchRouteLoader implements RouteCollectionForRequestLoaderInterface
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

        if ($this->parser->isSearch($slugPath, $webspaceKey, $locale)) {
            $collection->add(
                SearchRouteDefaults::ROUTE_NAME,
                new SymfonyRoute(
                    $path,
                    SearchRouteDefaults::defaults(),
                    host: $request->getHost(),
                    methods: ['GET'],
                ),
            );

            return $collection;
        }

        // Die Sofortsuche liegt als Geschwister unter der Suchseite. Sie
        // dieselbe Prüfung durchlaufen zu lassen ist der Grund, warum sie
        // Webspace und Sprache kennt, ohne sie zu erfragen.
        if ($this->parser->isSuggest($slugPath, $webspaceKey, $locale)) {
            $collection->add(
                SearchRouteDefaults::SUGGEST_ROUTE_NAME,
                new SymfonyRoute(
                    $path,
                    SearchRouteDefaults::suggestDefaults(),
                    host: $request->getHost(),
                    methods: ['GET'],
                ),
            );
        }

        return $collection;
    }
}
