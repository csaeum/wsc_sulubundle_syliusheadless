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
 * Die Namen der Indizes und ihrer Aliase.
 *
 * Gesucht wird immer über den **Alias**, geschrieben immer in einen Index mit
 * Zeitstempel. Dadurch kann der Neuaufbau (#58, Schritt 5) neu aufbauen,
 * befüllen und erst dann umhängen — die Suche läuft währenddessen auf dem
 * alten Stand weiter, statt auf einem halb gefüllten Index zu stehen.
 *
 * Die Namen werden **normalisiert**: OpenSearch verlangt Kleinschreibung und
 * verbietet eine Reihe von Zeichen. Ein Webspace-Schlüssel wie `Shop-DE` wäre
 * sonst ein Index, den der Server ablehnt — mit einer Meldung, die auf den
 * Namen zeigt und nicht auf dessen Herkunft.
 */
final readonly class IndexNames
{
    public const string DEFAULT_PREFIX = 'wsc_search';

    private string $prefix;

    public function __construct(string $prefix = self::DEFAULT_PREFIX)
    {
        $this->prefix = self::sanitize($prefix);
    }

    /**
     * Der Name, unter dem gesucht wird.
     */
    public function alias(string $webspaceKey, string $suluLocale): string
    {
        return \sprintf('%s_%s_%s', $this->prefix, self::sanitize($webspaceKey), self::sanitize($suluLocale));
    }

    /**
     * Der Name des Index hinter dem Alias, mit Zeitstempel.
     */
    public function versioned(string $webspaceKey, string $suluLocale, ?\DateTimeImmutable $at = null): string
    {
        $at ??= new \DateTimeImmutable();

        return $this->alias($webspaceKey, $suluLocale) . '_' . $at->format('YmdHis');
    }

    /**
     * Alle Indizes dieses Alias, für Aufräumarbeiten.
     */
    public function pattern(string $webspaceKey, string $suluLocale): string
    {
        return $this->alias($webspaceKey, $suluLocale) . '_*';
    }

    /**
     * Macht aus einem beliebigen Bezeichner einen zulässigen Namensteil.
     */
    private static function sanitize(string $value): string
    {
        $value = \strtolower($value);
        $value = (string) \preg_replace('/[^a-z0-9]+/', '_', $value);

        return \trim($value, '_');
    }
}
