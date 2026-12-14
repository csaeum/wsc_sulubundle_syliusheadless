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

use Sulu\Bundle\AdminBundle\Metadata\ListMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\ListMetadata\ListMetadata;
use Sulu\Bundle\AdminBundle\Metadata\ListMetadata\ListMetadataLoaderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Gemeinsame Grundlage für die Spalten der Auswahl-Dialoge.
 *
 * **Bewusst in PHP statt als Listen-XML:** Sulus XML-Format ist auf den
 * Doctrine-ListBuilder zugeschnitten und verlangt zu jeder Spalte `entity-name`
 * und `field-name`. Für eine Fremd-API müssten dort Werte stehen, die nichts
 * bedeuten — eine Datei, die vorgibt, auf eine Datenbank zu zeigen, die es
 * nicht gibt. Die Metadaten selbst brauchen nur Name, Titel, Typ und
 * Sichtbarkeit.
 *
 * Sortiert wird grundsätzlich nicht über die Spaltenköpfe: Die Shop-API bietet
 * nur eigene Sortierungen an, und ein Spaltenkopf, der sich anklicken lässt
 * aber nichts tut, ist schlimmer als keiner.
 */
abstract readonly class ListMetadataLoader implements ListMetadataLoaderInterface
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, mixed> $metadataOptions
     */
    public function getMetadata(string $key, string $locale, array $metadataOptions = []): ?ListMetadata
    {
        if ($this->listKey() !== $key) {
            // Fremde Schlüssel bleiben unberührt: Sulu fragt alle Lader der
            // Reihe nach und nimmt den ersten, der antwortet.
            return null;
        }

        $list = new ListMetadata();

        foreach ($this->fields() as [$name, $translationKey, $type, $visibility]) {
            $field = new FieldMetadata($name);
            $field->setLabel($this->translator->trans($translationKey, [], 'admin', $locale));
            $field->setType($type);
            $field->setVisibility($visibility);
            $field->setSortable(false);

            $list->addField($field);
        }

        return $list;
    }

    /**
     * Der Listen-Schlüssel, auf den dieser Lader antwortet.
     */
    abstract protected function listKey(): string;

    /**
     * Die Spalten: Name, Übersetzungsschlüssel, Typ, Sichtbarkeit.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    abstract protected function fields(): array;
}
