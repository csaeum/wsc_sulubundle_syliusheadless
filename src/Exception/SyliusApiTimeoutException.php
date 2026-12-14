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
 * Der Shop war nicht erreichbar oder hat zu lange gebraucht.
 *
 * Abzugrenzen von einem Serverfehler: Hier kam keine Antwort an, es ist also
 * unbekannt, ob die Anfrage im Shop ausgeführt wurde. Das ist bei
 * schreibenden Zugriffen auf den Warenkorb wichtig.
 */
final class SyliusApiTimeoutException extends SyliusApiException
{
}
