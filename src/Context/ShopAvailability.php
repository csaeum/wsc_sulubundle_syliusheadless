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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Hält fest, ob der Shop während dieser Anfrage geantwortet hat.
 *
 * Auf einer **redaktionellen** Seite darf ein Shop-Ausfall nicht die ganze
 * Seite mitreissen: Der Text, das Impressum, die Navigation haben mit dem Shop
 * nichts zu tun. Die Shop-Bestandteile fangen den Ausfall deshalb ab und
 * liefern nichts — aber „nichts" sieht aus wie „hier ist nichts gepflegt".
 *
 * Genau diese Verwechslung verhindert der Merker: Das Template kann einen
 * Hinweis zeigen, statt stillschweigend leer zu bleiben. Er gilt für die Dauer
 * **einer** Anfrage; `ResetInterface` sorgt dafür, dass er in Betriebsarten
 * mit stehendem Container nicht in die nächste hinüberwandert.
 *
 * Auf einer **Shop**-Seite gilt das Gegenteil: Dort ist der Ausfall die ganze
 * Auskunft, und {@see \WSC\SuluSyliusHeadlessBundle\Controller\ShopPageController}
 * antwortet mit 503.
 */
final class ShopAvailability implements ResetInterface
{
    private bool $available = true;

    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Meldet, dass ein Shop-Bestandteil wegen einer Störung leer bleibt.
     */
    public function markUnavailable(string $reason): void
    {
        if (!$this->available) {
            return;
        }

        $this->available = false;

        // Einmal je Anfrage, nicht einmal je Block: Bei einem Ausfall wäre
        // sonst jede Seite mit zehn Shop-Blöcken zehn Zeilen im Protokoll.
        $this->logger->error(
            'Shop-Inhalte dieser Seite bleiben leer, der Shop antwortet nicht: {reason}',
            ['reason' => $reason],
        );
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function reset(): void
    {
        $this->available = true;
    }
}
