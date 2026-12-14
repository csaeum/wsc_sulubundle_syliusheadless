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
 * Der Shop-Kontext lässt sich nicht bestimmen.
 *
 * Erbt bewusst **nicht** von {@see SyliusApiException}: Wer Störungen des Shops
 * abfängt, um eine Seite bedienbar zu halten (#20), darf eine Fehlkonfiguration
 * nicht mitverschlucken. Ein nicht erreichbarer Shop ist ein Betriebsproblem
 * und geht vorüber; ein falsch zugeordneter Channel liefert dauerhaft falsche
 * Preise und muss auffallen.
 */
final class ShopContextException extends \RuntimeException
{
}
