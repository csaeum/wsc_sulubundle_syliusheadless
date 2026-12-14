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

use Sulu\Route\Application\Routing\Matcher\RouteDefaultsProviderInterface;
use Sulu\Route\Domain\Model\Route;

/**
 * Führt eine bereits gemerkte Shop-Adresse zu ihrem Controller.
 *
 * Bewusst **ohne** Zugriff auf den Shop: Zur Routing-Zeit steht nur fest,
 * welcher Code gemeint ist. Ob es ihn noch gibt, entscheidet sich beim
 * Aufbau der Seite — dort lässt sich ein entferntes Produkt als 404
 * beantworten, ohne das Routing mit Fehlerbehandlung zu belasten.
 */
abstract readonly class ShopRouteDefaultsProvider implements RouteDefaultsProviderInterface
{
    /**
     * @return array<string, mixed>
     */
    public function getDefaults(Route $route): array
    {
        return ShopRouteDefaults::forType(static::type(), $route->getResourceId());
    }

    abstract protected static function type(): ShopResourceType;
}
