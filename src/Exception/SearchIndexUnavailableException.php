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
 * Der Suchindex war nicht erreichbar, antwortete zu langsam oder ist nicht
 * eingerichtet.
 *
 * Abzugrenzen von einem Fehler *im* Index (falsches Feld, ungültige Abfrage):
 * Hier ist nichts kaputt, es fehlt nur die Gegenstelle. Die Suchseite zeigt
 * darauf einen gestalteten Hinweis statt einer Fehlerseite (#19).
 */
final class SearchIndexUnavailableException extends SearchIndexException
{
}
