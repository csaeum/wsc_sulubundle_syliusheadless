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

namespace WSC\SuluSyliusHeadlessBundle\Switcher;

/**
 * Ein Ziel des Switchers: eine Sprache eines Webspace mit ihrem Sylius-Channel (#32).
 */
final readonly class DomainEntry
{
    public function __construct(
        public string $group,
        public string $id,
        public string $webspace,
        public string $locale,
        public string $channelCode,
        public ?string $country = null,
        public ?string $label = null,
        public ?string $apiBaseUrl = null,
        public bool $enabled = true,
    ) {
    }

    /**
     * Name für die Auswahl: Anzeigename, sonst Ländercode, sonst der Eintragsname.
     */
    public function displayName(): string
    {
        return $this->label ?? $this->country ?? $this->id;
    }

    public function isSame(string $webspace, string $locale): bool
    {
        return $this->webspace === $webspace && $this->locale === $locale;
    }
}
