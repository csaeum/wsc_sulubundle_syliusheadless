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
 * Die Arten von Dokumenten, die gemeinsam in einem Index liegen.
 *
 * Das Typfeld ist der Grund, warum ein Index genügt: Die Suchseite zeigt
 * Produkte und Inhalte in getrennten Gruppen (#19), holt sie aber mit
 * derselben Abfrage. Eine gemeinsame Rangfolge über beide Arten wäre eine
 * Scheingenauigkeit — die Trennung geschieht deshalb über diesen Filter,
 * nicht über zwei Indizes.
 */
enum DocumentType: string
{
    case Product = 'product';
    case Page = 'page';
    case Article = 'article';

    /**
     * Die Kennung eines Dokuments im Index.
     *
     * Aus Art und Herkunftsschlüssel, damit ein zweiter Indexlauf überschreibt
     * statt zu verdoppeln: Produktcodes und Sulu-UUIDs stammen aus
     * verschiedenen Welten und könnten sonst kollidieren.
     */
    public function documentId(string $reference): string
    {
        return $this->value . ':' . $reference;
    }
}
