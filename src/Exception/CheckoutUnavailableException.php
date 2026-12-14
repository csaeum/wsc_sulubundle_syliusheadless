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
 * Die Übergabe an die Kasse ist nicht möglich — der Warenkorb selbst ist in Ordnung.
 *
 * Gründe: Übergabe nicht eingerichtet, Shop nicht erreichbar, Signatur abgelehnt oder eine
 * Antwort, der nicht zu trauen ist. Der Besucher behält seinen Warenkorb und kann es erneut
 * versuchen; die Ursache steht im Protokoll, nie in der Meldung.
 */
final class CheckoutUnavailableException extends SyliusApiException
{
}
