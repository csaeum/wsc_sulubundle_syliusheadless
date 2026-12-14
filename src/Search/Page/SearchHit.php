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

namespace WSC\SuluSyliusHeadlessBundle\Search\Page;

use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;

/**
 * Ein Treffer, wie ihn die Seite anzeigt.
 *
 * Ein typisiertes Objekt statt des rohen Dokuments — dieselbe Regel wie bei den
 * Antworten der Shop-API: Ein Template soll `hit.title` schreiben und nicht
 * `hit['_source']['title'] ?? ''`.
 *
 * **Kein Preis.** Der Index führt keine Preise (#58), und die Shop-API kann
 * eine Menge bestimmter Produkte nicht in einem Aufruf liefern: Am 2026-09-17
 * am laufenden Shop geprüft, `?code=…`, `?code[]=…` und `?code[in][]=…`
 * beantwortet sie mit unverändert allen 87 Produkten. Einzelabrufe kosteten bei
 * kaltem Katalog-Cache rund 150 ms je Treffer — für eine Zahl, die einen Klick
 * weiter live und richtig steht.
 */
final readonly class SearchHit
{
    public function __construct(
        public DocumentType $type,
        public string $reference,
        public string $title,
        public string $slug,
        public string $teaser,
        public ?string $imageUrl = null,
        public float $score = 0.0,
    ) {
    }

    /**
     * Ist dieser Treffer ein Produkt?
     *
     * Das Template entscheidet daran, wie es ihn darstellt — als Kachel oder
     * als Titel mit Textausschnitt.
     */
    public function isProduct(): bool
    {
        return DocumentType::Product === $this->type;
    }
}
