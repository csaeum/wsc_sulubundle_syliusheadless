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
 * Der Shop hat eine Warenkorb-Änderung abgelehnt (HTTP 422).
 *
 * Kein Ausfall, sondern eine fachliche Auskunft — etwa eine unzulässige Menge
 * oder eine Variante, die es nicht mehr gibt. Der Text stammt vom Shop und
 * kommt in der Sprache der Anfrage; er ist für den Besucher bestimmt und wird
 * deshalb angezeigt, nicht protokolliert (#26).
 */
final class CartRejectedException extends SyliusApiException
{
    public function __construct(
        public readonly string $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($reason, 422, $previous);
    }
}
