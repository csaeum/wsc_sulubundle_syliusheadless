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
 * Basis aller Fehler beim Zugriff auf den Suchindex.
 *
 * Getrennt von {@see SyliusApiException}, weil die Suche ein abgeleiteter
 * Zwischenspeicher ist: Fällt sie aus, bleibt der Katalog benutzbar. Die
 * Suchseite darf das eine also auffangen, ohne das andere mitzuverdecken.
 */
class SearchIndexException extends \RuntimeException
{
}
