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

use WSC\SuluSyliusHeadlessBundle\Controller\SearchPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\SearchSuggestController;

/**
 * Die Angaben, mit denen die Suchseite bei ihrem Controller landet.
 *
 * Eigene Klasse neben {@see ShopRouteDefaults}, weil die Suche keinen Code
 * mitbringt: Sie ist eine einzelne Seite, kein Eintrag aus dem Shop. Der
 * Routenname ist deshalb für alle Sprachen derselbe — Sulu baut je Anfrage
 * eine Sammlung mit genau einer Route, ein Name kollidiert also nicht mit
 * sich selbst.
 */
final readonly class SearchRouteDefaults
{
    public const string ROUTE_NAME = 'wsc_sylius.search';
    public const string SUGGEST_ROUTE_NAME = 'wsc_sylius.search_suggest';

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return ['_controller' => SearchPageController::class];
    }

    /**
     * @return array<string, string>
     */
    public static function suggestDefaults(): array
    {
        return ['_controller' => SearchSuggestController::class];
    }
}
