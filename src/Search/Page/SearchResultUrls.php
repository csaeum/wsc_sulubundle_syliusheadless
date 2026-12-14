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

namespace WSC\SuluSyliusHeadlessBundle\Search\Page;

use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;

/**
 * Macht aus einem Treffer eine Adresse.
 *
 * Im Dokument steht der Slug, nie ein fertiger Link — Sprach- und Portalpräfix
 * kommen erst hier dazu, und je Art auf ihrem eigenen Weg: ein Produkt über
 * sein Marker-Segment, eine Seite über ihren Slug. Genau deshalb entwertet ein
 * umgebautes Adressschema den Index nicht (#58).
 *
 * Eigener Dienst, weil zwei Stellen dasselbe brauchen: die Trefferliste in
 * Twig und die JSON-Antwort der Sofortsuche (#60). Zweimal dieselbe
 * Fallunterscheidung wären zwei Stellen, an denen eine neue Dokumentart
 * vergessen wird.
 */
final readonly class SearchResultUrls
{
    public function __construct(
        private ShopUrlGenerator $urls,
    ) {
    }

    /**
     * Webspace und Sprache dürfen fehlen, solange eine Website-Anfrage läuft —
     * dann stammen sie aus ihr. Ausserhalb sind sie anzugeben.
     */
    public function forHit(SearchHit $hit, ?string $webspaceKey = null, ?string $locale = null): string
    {
        return $hit->isProduct()
            ? $this->urls->generate(ShopResourceType::Product, $hit->slug, $webspaceKey, $locale)
            : $this->urls->forContent($hit->slug, $webspaceKey, $locale);
    }
}
