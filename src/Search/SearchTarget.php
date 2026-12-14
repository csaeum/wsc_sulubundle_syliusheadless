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

namespace WSC\SuluSyliusHeadlessBundle\Search;

/**
 * Ein Index-Ziel: Webspace und Sprache, für die ein Index geführt wird.
 *
 * Trägt beide Sprachformen mit sich — die von Sulu (`de`) und die von Sylius
 * (`de_DE`). Der Indexer (#58, Schritt 3) braucht die eine für den Namen des
 * Index und die andere für den Aufruf der Shop-API; sie an dieser Stelle
 * zusammenzuführen erspart es jedem Aufrufer, die Zuordnung erneut
 * nachzuschlagen.
 */
final readonly class SearchTarget
{
    public function __construct(
        public string $webspaceKey,
        public string $suluLocale,
        public string $syliusLocale,
    ) {
    }

    public function describe(): string
    {
        return \sprintf('%s/%s', $this->webspaceKey, $this->suluLocale);
    }
}
