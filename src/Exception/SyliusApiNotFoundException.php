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
 * Die angefragte Ressource gibt es im Shop nicht (HTTP 404).
 *
 * Tritt im Alltag auf, wenn ein Produkt entfernt wurde, auf das eine
 * Sulu-Seite noch verweist. Aufrufer sollen diesen Fall gezielt abfangen und
 * die Seite bedienbar halten, statt einen Fehler zu zeigen.
 */
final class SyliusApiNotFoundException extends SyliusApiException
{
    public function __construct(
        public readonly string $path,
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            '' !== $message ? $message : \sprintf('Im Shop nicht gefunden: %s', $path),
            404,
            $previous,
        );
    }
}
