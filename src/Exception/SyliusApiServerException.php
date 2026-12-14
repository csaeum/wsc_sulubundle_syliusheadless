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

namespace WSC\SuluSyliusHeadlessBundle\Exception;

/**
 * Der Shop hat mit einem Fehlerstatus geantwortet (5xx oder ein 4xx ausser 404).
 *
 * Die Meldung stammt nach Möglichkeit aus der Antwort selbst
 * (`hydra:description` beziehungsweise `detail`), damit im Log steht, was
 * Sylius bemängelt hat.
 */
final class SyliusApiServerException extends SyliusApiException
{
    public function __construct(
        public readonly int $statusCode,
        public readonly string $path,
        string $message = '',
        ?\Throwable $previous = null,
        public readonly ?string $detail = null,
    ) {
        parent::__construct(
            '' !== $message
                ? $message
                : \sprintf('Shop antwortete mit Status %d auf %s', $statusCode, $path),
            $statusCode,
            $previous,
        );
    }
}
