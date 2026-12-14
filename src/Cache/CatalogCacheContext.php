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

namespace WSC\SuluSyliusHeadlessBundle\Cache;

/**
 * Der Kontext, in dem Katalogdaten gelesen werden.
 *
 * Diese drei Angaben bestimmen, welche Daten der Shop liefert — vor allem die
 * Preise. Sie gehören deshalb in jeden Cache-Schlüssel: Ohne sie bekäme ein
 * Besucher unter Umständen die Preise eines anderen Channels zu sehen.
 *
 * Ermittelt wird er vom
 * {@see \WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver}; an die
 * Repositories wird er ausdrücklich übergeben statt hineingereicht, damit an
 * der Aufrufstelle sichtbar bleibt, in welchem Kontext gelesen wird.
 */
final readonly class CatalogCacheContext
{
    public function __construct(
        public string $channelCode,
        public string $localeCode,
        public string $currencyCode,
    ) {
    }

    /**
     * Kurzform für den Cache-Schlüssel.
     */
    public function toKeyPart(): string
    {
        return \sprintf('%s|%s|%s', $this->channelCode, $this->localeCode, $this->currencyCode);
    }
}
