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
 * Prüft, ob eine Meldung des Shops echt ist.
 *
 * Signiert wird **Zeitstempel und Rumpf zusammen** mit einem gemeinsamen
 * Geheimnis. Der Zeitstempel gehört in die Signatur, sonst liesse sich eine
 * abgefangene Meldung beliebig oft erneut einspielen.
 *
 * Ohne hinterlegtes Geheimnis ist der Empfang **aus**. Ein offener Endpunkt
 * wäre eine Einladung, den Index mit fremden Inhalten zu füllen.
 */
final readonly class WebhookSignature
{
    public const string SIGNATURE_HEADER = 'X-WSC-Signature';

    public const string TIMESTAMP_HEADER = 'X-WSC-Timestamp';

    private ?string $secret;

    /**
     * @param int $tolerance Zulässiger Abstand zur eigenen Uhr in Sekunden
     */
    public function __construct(?string $secret, private int $tolerance = 300)
    {
        $this->secret = '' !== $secret ? $secret : null;
    }

    public function isConfigured(): bool
    {
        return null !== $this->secret;
    }

    /**
     * Die Signatur zu einem Rumpf — dieselbe Rechnung, die der Sender anstellt.
     */
    public function sign(string $payload, int $timestamp): string
    {
        if (null === $this->secret) {
            throw new \LogicException('Ohne Geheimnis lässt sich nichts signieren.');
        }

        return \hash_hmac('sha256', $timestamp . '.' . $payload, $this->secret);
    }

    public function verify(string $payload, ?string $signature, ?string $timestamp, ?int $now = null): bool
    {
        if (null === $this->secret || null === $signature || null === $timestamp || !\is_numeric($timestamp)) {
            return false;
        }

        if (\abs(($now ?? \time()) - (int) $timestamp) > $this->tolerance) {
            return false;
        }

        // Zeitkonstanter Vergleich: Ein Vergleich mit === verriete über die
        // Laufzeit, wie viele Zeichen bereits stimmen.
        return \hash_equals($this->sign($payload, (int) $timestamp), $signature);
    }
}
