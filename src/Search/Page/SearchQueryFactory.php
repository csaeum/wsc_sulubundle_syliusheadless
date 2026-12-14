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

use Symfony\Component\HttpFoundation\Request;

/**
 * Liest den Suchzustand aus einer Anfrage.
 *
 * Die eine Stelle, an der aus Adresszusätzen ein Suchbegriff wird — und damit
 * die eine Stelle, an der geprüft wird. Ein Suchfeld nimmt entgegen, was
 * jemand eintippt; das ist die am wenigsten vertrauenswürdige Eingabe einer
 * Website überhaupt:
 *
 * - Der Begriff wird **gekürzt und normalisiert**: Steuerzeichen raus,
 *   Zeilenumbrüche und Mehrfach-Leerzeichen zu einem, Länge begrenzt. Ein
 *   Begriff von zehntausend Zeichen ist keine Suche, sondern ein Versuch.
 * - Die Seitenzahlen werden auf mindestens 1 geklemmt.
 *
 * Gelesen wird über `all()`, nie über `get()`: `InputBag::get()` wirft bei
 * einem Array-Wert eine `BadRequestException`, `/suche?q[]=a` endete also mit
 * HTTP 400 statt mit einem leeren Suchfeld. Dieselbe Stolperfalle wie bei der
 * Kategorieseite.
 */
final readonly class SearchQueryFactory
{
    /**
     * Mehr als das ist kein Suchbegriff mehr.
     *
     * Die Grenze schützt zugleich den Index: Die Abfrage aus #58 verlangt
     * jedes Wort der Eingabe, ein sehr langer Begriff wird also teuer, bevor
     * er nutzlos wird.
     */
    private const int MAXIMUM_TERM_LENGTH = 128;

    public function fromRequest(Request $request): SearchQuery
    {
        $parameters = $request->query->all();

        return new SearchQuery(
            $this->readTerm($parameters[SearchQuery::TERM_PARAMETER] ?? null),
            $this->readPage($parameters[SearchQuery::PRODUCT_PAGE_PARAMETER] ?? null),
            $this->readPage($parameters[SearchQuery::CONTENT_PAGE_PARAMETER] ?? null),
        );
    }

    private function readTerm(mixed $value): string
    {
        if (!\is_string($value)) {
            return '';
        }

        // Steuerzeichen, die **kein** Trennzeichen sind, fliegen ersatzlos
        // heraus. Die doppelte Verneinung `[^\P{C}\s]` liest sich sperrig,
        // trifft aber genau das: Steuerzeichen ohne Zeilenumbruch und
        // Tabulator. Würde man sie durch ein Leerzeichen ersetzen, zerfiele
        // „jeans" mit einem Null-Byte in der Mitte in „jea ns" — und die
        // Abfrage aus #58 verlangt jedes Wort, fände also nichts mehr.
        $term = (string) \preg_replace('/[^\P{C}\s]+/u', '', $value);

        // Zeilenumbruch und Tabulator dagegen sind Trenner und werden zu
        // einem Leerzeichen.
        $term = \trim((string) \preg_replace('/\s+/u', ' ', $term));

        return \mb_substr($term, 0, self::MAXIMUM_TERM_LENGTH);
    }

    private function readPage(mixed $value): int
    {
        return \is_numeric($value) ? \max(1, (int) $value) : 1;
    }
}
