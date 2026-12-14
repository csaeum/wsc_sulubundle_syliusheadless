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

namespace WSC\SuluSyliusHeadlessBundle\Search;

/**
 * Die beiden Abschnitte einer Trefferliste.
 *
 * Produkte und Inhalte erscheinen getrennt, mit eigener Seitennavigation. Eine
 * gemeinsame Rangfolge über beide Arten wäre eine Scheingenauigkeit: Der
 * Punktwert eines Produkttitels und der eines Blogabsatzes entstehen aus
 * verschiedenen Feldern und verschiedenen Textmengen — sie zu vergleichen
 * ergibt eine Zahl, aber keine Aussage (#19).
 *
 * Die Trennung geschieht über einen Filter auf das Typfeld, nicht über zwei
 * Indizes: Ein Index je Sprache genügt, die Arten liegen darin nebeneinander.
 */
enum SearchGroup: string
{
    case Products = 'products';
    case Content = 'content';

    /**
     * Die Dokumentarten dieser Gruppe.
     *
     * Seiten und Artikel liegen zusammen in einer Gruppe: Für die Suchende ist
     * beides „eine Seite dieser Website" — dass Sulu sie verschieden verwaltet,
     * ist eine Frage der Redaktion, nicht der Suche.
     *
     * @return list<DocumentType>
     */
    public function types(): array
    {
        return match ($this) {
            self::Products => [DocumentType::Product],
            self::Content => [DocumentType::Page, DocumentType::Article],
        };
    }

    /**
     * Dieselben Arten, wie sie im Index stehen.
     *
     * @return list<string>
     */
    public function typeValues(): array
    {
        return \array_map(static fn (DocumentType $type): string => $type->value, $this->types());
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
