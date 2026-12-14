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

use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;

/**
 * Welche Indizes es gibt — abgeleitet, nicht konfiguriert.
 *
 * Die Kombinationen stammen aus `wsc_sulu_sylius_headless.channels`, also aus
 * derselben Zuordnung, die auch der Kontext der Shop-Aufrufe benutzt. Eine
 * eigene Liste für die Suche wäre eine zweite Stelle für denselben Wert — und
 * damit eine Stelle, an der eine neue Sprache vergessen wird.
 */
final readonly class SearchTargets
{
    /**
     * @param array<string, array{channel_code?: string, locales?: array<string, string>, routes?: array<string, mixed>}> $channels
     */
    public function __construct(private array $channels = [])
    {
    }

    /**
     * Alle geführten Kombinationen aus Webspace und Sprache.
     *
     * @return list<SearchTarget>
     */
    public function all(): array
    {
        $targets = [];

        foreach ($this->channels as $webspaceKey => $mapping) {
            foreach ($mapping['locales'] ?? [] as $suluLocale => $syliusLocale) {
                $targets[] = new SearchTarget((string) $webspaceKey, (string) $suluLocale, $syliusLocale);
            }
        }

        return $targets;
    }

    /**
     * Die Auswahl zu den Angaben auf der Konsole.
     *
     * Ohne Angabe gilt alles. Passt eine Angabe auf nichts, bricht die Auswahl
     * mit der Liste der vorhandenen Ziele ab: Ein leerer Lauf, der sich wie
     * Erfolg anfühlt, ist der schlechtere Ausgang.
     *
     * @return list<SearchTarget>
     *
     * @throws SearchIndexException
     */
    public function select(?string $webspaceKey = null, ?string $suluLocale = null): array
    {
        $all = $this->all();

        if ([] === $all) {
            throw new SearchIndexException(
                'Es ist kein Webspace konfiguriert, für den ein Suchindex geführt werden könnte. '
                . 'Die Zuordnung steht unter "wsc_sulu_sylius_headless.channels"; die Sprachen '
                . 'des Index stammen aus deren "locales".',
            );
        }

        $selected = \array_values(\array_filter(
            $all,
            static fn (SearchTarget $target): bool => (null === $webspaceKey || $target->webspaceKey === $webspaceKey)
                && (null === $suluLocale || $target->suluLocale === $suluLocale),
        ));

        if ([] === $selected) {
            throw new SearchIndexException(\sprintf(
                'Zu Webspace "%s" und Sprache "%s" gibt es keinen Index. Geführt werden: %s.',
                $webspaceKey ?? '*',
                $suluLocale ?? '*',
                \implode(', ', \array_map(static fn (SearchTarget $t): string => $t->describe(), $all)),
            ));
        }

        return $selected;
    }
}
