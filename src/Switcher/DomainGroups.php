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

use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;

/**
 * Löst die konfigurierten Domain-Gruppen auf (#32).
 *
 * Beantwortet eine Frage: Welche anderen Ziele sind von hier aus erreichbar?
 * Ein Ziel erscheint nicht, wenn es
 *
 * - der aktuelle Webspace in der aktuellen Sprache ist (die eigene Auswahl zeigt nur andere),
 * - in der Konfiguration stillgelegt ist (`enabled: false`; so lässt sich auch ein
 *   Wartungsfall abbilden — Sulu selbst kennt keinen Wartungsmodus je Webspace), oder
 * - in Sulu nicht (mehr) existiert: Webspace unbekannt oder Sprache dort nicht vorhanden.
 *   Das ist eine Fehlkonfiguration, die den Switcher nicht zerstören darf; ein Eintrag,
 *   der ins Leere führt, wäre schlimmer als ein fehlender.
 */
final readonly class DomainGroups
{
    /** @var list<DomainEntry> */
    private array $entries;

    /**
     * @param array<string, array{entries?: array<string, array<string, mixed>>}> $groups
     *                                                                                  Aus `wsc_sulu_sylius_headless.domain_groups`
     */
    public function __construct(
        array $groups,
        private WebspaceManagerInterface $webspaceManager,
    ) {
        $entries = [];

        foreach ($groups as $group => $definition) {
            foreach ($definition['entries'] ?? [] as $id => $entry) {
                $entries[] = new DomainEntry(
                    (string) $group,
                    (string) $id,
                    (string) $entry['webspace'],
                    (string) $entry['locale'],
                    (string) $entry['channel_code'],
                    self::nullableString($entry['country'] ?? null),
                    self::nullableString($entry['label'] ?? null),
                    self::nullableString($entry['api_base_url'] ?? null),
                    (bool) ($entry['enabled'] ?? true),
                );
            }
        }

        $this->entries = $entries;
    }

    /**
     * Der Eintrag, zu dem die laufende Anfrage gehört — `null`, wenn die Kombination
     * in keiner Gruppe steht (dann gibt es keinen Switcher).
     */
    public function current(string $webspace, string $locale): ?DomainEntry
    {
        foreach ($this->entries as $entry) {
            if ($entry->isSame($webspace, $locale)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Die anderen, aktiven Ziele der Gruppe, zu der die laufende Anfrage gehört.
     *
     * @return list<DomainEntry>
     */
    public function alternatives(string $webspace, string $locale): array
    {
        $current = $this->current($webspace, $locale);

        if (null === $current) {
            return [];
        }

        $alternatives = [];

        foreach ($this->entries as $entry) {
            if ($entry->group !== $current->group || $entry->isSame($webspace, $locale)) {
                continue;
            }

            if ($this->isActive($entry)) {
                $alternatives[] = $entry;
            }
        }

        return $alternatives;
    }

    private function isActive(DomainEntry $entry): bool
    {
        if (!$entry->enabled) {
            return false;
        }

        $webspace = $this->webspaceManager->getWebspaceCollection()->getWebspace($entry->webspace);

        if (null === $webspace) {
            return false;
        }

        return null !== $webspace->getLocalization($entry->locale);
    }

    private static function nullableString(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
