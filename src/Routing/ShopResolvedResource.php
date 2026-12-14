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
 * Was eine noch unbekannte Adresse beim Shop tatsächlich meint (#21).
 *
 * `ShopPathParser` kann einer Adresse unter dem Produkt-Marker nur die Art
 * `Product` zuweisen — Produkt und Variante teilen sich das Segment, siehe
 * {@see ShopResourceType}. Erst {@see ShopRouteLoader} klärt beim Shop, ob es
 * sich um ein Produkt oder um eine Ausführung handelt; das Ergebnis trägt
 * diese Klasse.
 */
final readonly class ShopResolvedResource
{
    public function __construct(
        public ShopResourceType $type,
        public string $resourceId,
    ) {
    }
}
