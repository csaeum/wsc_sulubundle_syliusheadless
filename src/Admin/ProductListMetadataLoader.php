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

namespace WSC\SuluSyliusHeadlessBundle\Admin;

use Sulu\Component\Rest\ListBuilder\FieldDescriptorInterface;

/**
 * Die Spalten der Produktliste im Auswahl-Dialog.
 *
 * Bild und Preis stehen dabei, weil der Name allein nicht genügt: Im Testshop
 * heissen Produkte „Aurora Surge T-Shirt" und „Adventurous Aurora Cap" — wer
 * das richtige treffen will, braucht mehr als eine Zeile Text.
 */
final readonly class ProductListMetadataLoader extends ListMetadataLoader
{
    protected function listKey(): string
    {
        return ProductSelectionController::RESOURCE_KEY;
    }

    protected function fields(): array
    {
        return [
            ['image', 'wsc_sylius.image', 'thumbnails', FieldDescriptorInterface::VISIBILITY_ALWAYS],
            ['name', 'wsc_sylius.product_name', 'string', FieldDescriptorInterface::VISIBILITY_ALWAYS],
            ['code', 'wsc_sylius.product_code', 'string', FieldDescriptorInterface::VISIBILITY_YES],
            ['price', 'wsc_sylius.price', 'number', FieldDescriptorInterface::VISIBILITY_YES],
        ];
    }
}
