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

namespace WSC\SuluSyliusHeadlessBundle\Cart;

use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;

/**
 * Eine Position im Warenkorb.
 *
 * Die `id` ist die des Shops und **nicht verlässlich stabil**: Fügt man eine Variante
 * hinzu, die schon im Warenkorb liegt, führt Sylius beide zusammen und kann der Position
 * eine neue `id` geben (einmal so gemessen, #26). Eine id darf deshalb nie aus einer
 * älteren Seite übernommen werden, ohne dass der Shop sie bestätigt.
 */
final readonly class CartItem
{
    public function __construct(
        public int $id,
        public string $variantCode,
        public string $productName,
        public string $variantName,
        public int $quantity,
        public Price $unitPrice,
        public Price $originalUnitPrice,
        public Price $subtotal,
        public Price $total,
    ) {
    }

    /**
     * Hat der Shop auf diese Position Steuer aufgeschlagen? `subtotal` ist der Preis vor Steuer-Aufschlag, `total` der
     * Betrag danach. Beides liefert der Shop, hier wird nichts gerechnet (#75).
     */
    public function hasTaxOnTop(): bool
    {
        return $this->total->amount > $this->subtotal->amount;
    }

    public function isReduced(): bool
    {
        return $this->originalUnitPrice->amount > $this->unitPrice->amount;
    }
}
