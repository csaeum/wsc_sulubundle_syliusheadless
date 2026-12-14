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

namespace WSC\SuluSyliusHeadlessBundle\Catalog;

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;

/**
 * Eine Seite einer Produktliste.
 *
 * Wie {@see \WSC\SuluSyliusHeadlessBundle\Client\PaginatedResult}, nur mit
 * fertigen Produkt-Objekten statt roher Antwortdaten.
 *
 * @template-implements \IteratorAggregate<int, Product>
 */
final readonly class ProductPage implements \IteratorAggregate, \Countable
{
    /**
     * @param list<Product> $products
     */
    public function __construct(
        public array $products,
        public int $totalItems,
        public ?int $nextPage = null,
    ) {
    }

    /**
     * @return \Traversable<int, Product>
     */
    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->products);
    }

    public function count(): int
    {
        return \count($this->products);
    }

    public function hasNextPage(): bool
    {
        return null !== $this->nextPage;
    }

    public function isEmpty(): bool
    {
        return [] === $this->products;
    }
}
