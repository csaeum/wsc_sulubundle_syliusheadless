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

namespace WSC\SuluSyliusHeadlessBundle\Search\Document;

use Sulu\Article\Domain\Model\ArticleDimensionContentInterface;
use Sulu\Page\Domain\Model\PageDimensionContentInterface;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;

/**
 * Macht aus einer Sulu-Seite oder einem Artikel ein Dokument für den Suchindex.
 *
 * **Der ganze Text zählt.** Titel und Teaser allein fänden einen Absatz mitten
 * auf einer Landingpage nie — genau danach wird aber gesucht. Der Fliesstext
 * wird deshalb aus den Blockdaten der Vorlage zusammengetragen.
 *
 * Wie bei den Produkten steht im Dokument der **Slug**, nicht die fertige
 * Adresse: Sprach- und Portalpräfix kämen aus Sulus RouteGenerator, der auf der
 * Konsole weder Host noch Präfix kennt.
 */
final readonly class ContentDocumentFactory
{
    /**
     * Schlüssel, deren Werte redaktioneller Text sind.
     *
     * **Eine Positivliste, keine Ausschlussliste.** In den Blockdaten steht der
     * Text gleichberechtigt neben den Einstellungen des Themes: `marginTop`
     * (`mt-5`), `style` (`one_column`), `sortMethod` (`ASC`). Am laufenden
     * Projekt geprüft — eine Ausschlussliste wäre bei jedem neuen Block wieder
     * unvollständig, und „left" fände dann sämtliche Seiten.
     *
     * Was hier fehlt, fangen die beiden anderen Regeln in
     * {@see isEditorialText()} ab.
     *
     * @var list<string>
     */
    private const array TEXT_KEYS = [
        'title',
        'subtitle',
        'headline',
        'subheadline',
        'text',
        'description',
        'teaser',
        'content',
        'caption',
        'quote',
        'author',
        'label',
        'lead',
        'intro',
        'summary',
        'excerpt',
        'question',
        'answer',
        'buttontext',
        'linktext',
    ];

    /**
     * Ab so vielen Wörtern gilt ein Wert als Fliesstext, gleich unter welchem
     * Schlüssel er steht. „mt-5" und „price ASC" bleiben damit draussen.
     */
    private const int SENTENCE_WORD_COUNT = 3;

    private const int MINIMUM_WORD_LENGTH = 3;

    public function documentId(DocumentType $type, string $uuid): string
    {
        return $type->documentId($uuid);
    }

    /**
     * @return array<string, mixed>
     */
    public function create(
        DocumentType $type,
        string $uuid,
        PageDimensionContentInterface|ArticleDimensionContentInterface $content,
        \DateTimeImmutable $indexedAt,
    ): array {
        return [
            'type' => $type->value,
            'reference' => $uuid,
            'slug' => $content->getRoute()?->getSlug() ?? '',
            'title' => $this->firstFilled($content->getTitle(), $content->getExcerptTitle()),
            'teaser' => $this->firstFilled($content->getExcerptDescription(), $content->getSeoDescription()),
            'body' => $this->collectText($content->getTemplateData()),
            'indexedAt' => $indexedAt->format(\DATE_ATOM),
        ];
    }

    /**
     * Sammelt allen Text aus den Blockdaten einer Vorlage.
     *
     * Eingesammelt werden ausschliesslich **Werte**, nie Schlüssel — und auch
     * nur solche, die wie Text aussehen: keine Zahlen, keine Kennungen, keine
     * Adressen.
     *
     * @param array<array-key, mixed> $data
     */
    private function collectText(array $data): string
    {
        $parts = [];
        $this->walk($data, $parts);

        return \implode(' ', $parts);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $parts
     * @param string                  $key  Schlüssel, unter dem diese Ebene steht; Listen
     *                                      erben ihn, damit `manual: [code, code]` als das
     *                                      erkannt wird, was es ist
     */
    private function walk(array $data, array &$parts, string $key = ''): void
    {
        foreach ($data as $childKey => $value) {
            $currentKey = \is_string($childKey) ? $childKey : $key;

            if (\is_array($value)) {
                $this->walk($value, $parts, $currentKey);

                continue;
            }

            if (!\is_string($value)) {
                continue;
            }

            if (!$this->isEditorialText($currentKey, $value)) {
                continue;
            }

            $text = $this->plainText($value);

            if ($this->isSearchableText($text)) {
                $parts[] = $text;
            }
        }
    }

    /**
     * Ist dieser Wert redaktioneller Text — und nicht eine Einstellung?
     *
     * Drei Wege hinein, damit auch Blöcke fremder Bundles erfasst werden:
     * ein bekannter Textschlüssel, Auszeichnung im Wert (Rich-Text-Feld) oder
     * schlicht ein ganzer Satz.
     */
    private function isEditorialText(string $key, string $value): bool
    {
        if (\in_array(\strtolower($key), self::TEXT_KEYS, true)) {
            return true;
        }

        if ($value !== \strip_tags($value)) {
            return true;
        }

        return \count(\preg_split('/\s+/u', \trim($value)) ?: []) >= self::SENTENCE_WORD_COUNT;
    }

    /**
     * Ist diese Zeichenkette Text, den jemand suchen würde?
     */
    private function isSearchableText(string $text): bool
    {
        if (\mb_strlen($text) < self::MINIMUM_WORD_LENGTH || \is_numeric($text)) {
            return false;
        }

        // Adressen und Kennungen: Ihre Bestandteile sehen wie Wörter aus und
        // erzeugen genau deshalb Zufallstreffer.
        if (\str_starts_with($text, 'http://') || \str_starts_with($text, 'https://') || \str_starts_with($text, '/')) {
            return false;
        }

        return 1 !== \preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $text);
    }

    private function plainText(string $value): string
    {
        $value = \strip_tags($value);
        $value = \html_entity_decode($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return \trim((string) \preg_replace('/\s+/u', ' ', $value));
    }

    private function firstFilled(?string ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            if (null !== $candidate && '' !== \trim($candidate)) {
                return $this->plainText($candidate);
            }
        }

        return '';
    }
}
