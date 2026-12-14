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
 * Eine abgeschlossene Bestellung, soweit Sulu sie für Dankesseite und Tracking braucht (#31).
 *
 * Bewusst **ohne personenbezogene Daten**: Die Shop-API liefert zur Bestellung auch Mailadresse,
 * Namen und Adressen — sie werden nicht abgebildet und können deshalb weder in einer Seite noch in
 * einem Tracking-Ereignis landen. Es bleibt, was ein `purchase`-Ereignis braucht: Nummer, Beträge,
 * Gutschein und Positionen.
 */
final readonly class CompletedOrder
{
    /**
     * @param list<CartItem> $items
     */
    public function __construct(
        public string $number,
        public string $currencyCode,
        public Price $itemsTotal,
        public Price $shippingTotal,
        public Price $taxTotal,
        public Price $promotionTotal,
        public Price $total,
        public array $items = [],
        public ?string $couponCode = null,
    ) {
    }

    /**
     * Die Angaben für ein `purchase`-Ereignis, Beträge in Hauptwährung (Dezimalzahl).
     *
     * Der Gutschein steht hier als Code, nicht als Person: Er sagt etwas über die Aktion, nicht über
     * den Kunden. Wer ihn nicht im Tracking haben will, lässt das Feld in seiner Vorlage weg.
     *
     * @return array<string, mixed>
     */
    public function purchaseData(): array
    {
        return [
            'transactionId' => $this->number,
            'currency' => $this->currencyCode,
            'value' => $this->total->toDecimal(),
            'shipping' => $this->shippingTotal->toDecimal(),
            'tax' => $this->taxTotal->toDecimal(),
            'coupon' => $this->couponCode,
            'items' => \array_map(static fn (CartItem $item): array => [
                'id' => $item->variantCode,
                'name' => $item->productName,
                'variant' => $item->variantName,
                'quantity' => $item->quantity,
                'price' => $item->unitPrice->toDecimal(),
            ], $this->items),
        ];
    }
}
