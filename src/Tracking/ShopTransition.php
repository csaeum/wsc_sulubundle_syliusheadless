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

namespace WSC\SuluSyliusHeadlessBundle\Tracking;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Führt die Übergabe-Adresse an die Kasse über den Übergang des walkeros-Bundles (#68, #30).
 *
 * Der Besucher bleibt so im Shop derselbe: Die Route `/shop-uebergang` hängt Einwilligung und Kennung als
 * kurzlebigen Token an die Adresse an. Query und Fragment der Übergabe-Adresse (der Einmal-Schlüssel) bleiben
 * erhalten.
 *
 * Wie `ShopTracker` nur in eine Richtung und ohne Typ auf das andere Bundle: Ist `wsc_sulubundle_walkeros` nicht
 * installiert, ist `$handover` `null`, und die Adresse bleibt unverändert. Dasselbe gilt, wenn der Shop-Host dort
 * nicht erlaubt ist oder die Funktion fehlschlägt — die Kasse darf nie an der Kennung scheitern.
 */
final class ShopTransition
{
    public function __construct(
        private readonly ?object $handover = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function through(string $target): string
    {
        if (null === $this->handover) {
            return $target;
        }

        try {
            $callable = [$this->handover, 'linkTo'];

            if (!\is_callable($callable)) {
                return $target;
            }

            $result = $callable($target);

            return \is_string($result) && '' !== $result ? $result : $target;
        } catch (\Throwable $exception) {
            $this->logger->warning('Übergang für die Kasse übersprungen: {reason}', ['reason' => $exception->getMessage()]);

            return $target;
        }
    }
}
