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

namespace WSC\SuluSyliusHeadlessBundle\Catalog\Model;

/**
 * Ein wählbarer Wert einer Produktoption, etwa „S" in der Gruppe „Grösse".
 *
 * Der Name kostet einen eigenen Aufruf: Die Option nennt ihre Werte nur als
 * Adressen. Abgeleitet wird er **nicht** — der Name der Variante trägt bei
 * mehreren Optionen bereits die zusammengesetzte Bezeichnung („S Petite"),
 * und in einem gepflegten Shop steht dort ohnehin, was die Redaktion
 * hineinschreibt.
 */
final readonly class ProductOptionValue
{
    public function __construct(
        public string $code,
        public string $name = '',
    ) {
    }

    /**
     * Was anzuzeigen ist — notfalls der Code, damit nie eine leere
     * Schaltfläche entsteht.
     */
    public function label(): string
    {
        return '' !== $this->name ? $this->name : $this->code;
    }
}
