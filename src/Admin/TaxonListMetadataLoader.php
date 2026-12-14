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
 * Die Spalten des Kategorie-Baums im Auswahl-Dialog.
 *
 * Der Pfad steht daneben, weil Kategoriebezeichnungen sich wiederholen: „Men"
 * gibt es unter T-Shirts wie unter Jeans. Erst `t-shirts/men` macht klar,
 * welche gemeint ist.
 */
final readonly class TaxonListMetadataLoader extends ListMetadataLoader
{
    protected function listKey(): string
    {
        return TaxonSelectionController::RESOURCE_KEY;
    }

    protected function fields(): array
    {
        return [
            ['name', 'wsc_sylius.taxon_name', 'string', FieldDescriptorInterface::VISIBILITY_ALWAYS],
            ['slug', 'wsc_sylius.taxon_path', 'string', FieldDescriptorInterface::VISIBILITY_YES],
        ];
    }
}
