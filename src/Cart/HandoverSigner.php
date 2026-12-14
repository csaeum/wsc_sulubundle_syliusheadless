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

namespace WSC\SuluSyliusHeadlessBundle\Cart;

/**
 * Signiert den serverseitigen Aufruf an die Übergabe-Schnittstelle von Sylius (#30).
 *
 * Das Gegenstück liegt in `wsc_syliusbundle_suluintegration` (`RequestSigner`): Beide müssen
 * dieselbe Zeichenkette signieren, sonst lehnt Sylius jeden Aufruf mit 401 ab. Signiert wird
 * Zeitstempel, Methode, Pfad und der Hash des Bodys mit HMAC-SHA256.
 */
final readonly class HandoverSigner
{
    public function __construct(private string $secret)
    {
    }

    public function sign(string $method, string $path, string $body, int $timestamp): string
    {
        $canonical = \implode("\n", [(string) $timestamp, \strtoupper($method), $path, \hash('sha256', $body)]);

        return \hash_hmac('sha256', $canonical, $this->secret);
    }
}
