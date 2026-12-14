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

namespace WSC\SuluSyliusHeadlessBundle\Context;

/**
 * Der Channel, so wie die Shop-API ihn sieht.
 *
 * Bewusst kein Abbild der Konfiguration, sondern der Wirklichkeit: Welcher
 * Channel antwortet, in welcher Währung er rechnet und welche Sprachen er
 * freigibt. Die Konfiguration wird dagegen geprüft — nicht umgekehrt.
 */
final readonly class ChannelInfo
{
    /**
     * @param list<string> $locales am Channel freigegebene Sylius-Locales
     */
    public function __construct(
        public string $code,
        public string $baseCurrencyCode,
        public string $defaultLocaleCode = '',
        public array $locales = [],
    ) {
    }

    /**
     * Gibt der Channel diese Sprache aus?
     *
     * Die Frage ist nicht akademisch: Eine nicht freigegebene Sprache
     * beantwortet die API mit den Inhalten der Standardsprache — mit HTTP 200
     * und ohne jeden Hinweis.
     */
    public function supportsLocale(string $localeCode): bool
    {
        return \in_array($localeCode, $this->locales, true);
    }
}
