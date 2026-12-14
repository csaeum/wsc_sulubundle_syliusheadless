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
 * Der Shop ist gerade nicht ansprechbar.
 *
 * Die Unterscheidung, um die es in #20 geht: **„weg" ist nicht dasselbe wie
 * „gerade nicht da"**. Ein entferntes Produkt ist eine Seite, die es nicht mehr
 * gibt — 404, und eine Suchmaschine darf sie austragen. Ein Ausfall ist ein
 * Zustand, der vorübergeht — 503, und die Seite bleibt im Index.
 *
 * Vor #20 wurde beides vermischt: Je nachdem, was die Gegenstelle antwortete,
 * endete ein Ausfall als 404 („der Shop kennt das Produkt nicht mehr") oder als
 * 500. Am laufenden System gemessen — ein gestoppter Shop lieferte auf der
 * Produktseite ein 404.
 *
 * Erbt von {@see SyliusApiException}, damit vorhandene Auffanglinien — Admin,
 * Indexlauf, Webhook — sie ohne Änderung mit abdecken.
 */
final class ShopUnavailableException extends SyliusApiException
{
}
