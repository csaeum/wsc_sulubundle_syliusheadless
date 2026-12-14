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
 * Ein Warenkorb, wie ihn die Shop-API führt.
 *
 * Bewusst schmal: Der Zustand liegt in Sylius, hier steht nur, was Sulu zum
 * Anzeigen und Wiederherstellen braucht.
 *
 * Der Token ist ein Geheimnis — wer ihn kennt, kann den Warenkorb übernehmen.
 * Er gehört nie in eine URL, ein Log oder eine Fehlermeldung.
 */
final readonly class Cart
{
    /**
     * @param list<CartItem> $items
     * @param ?string        $couponCode     der eingelöste Gutscheincode, null ohne
     * @param ?Price         $promotionTotal Rabatte des Warenkorbs, wie der Shop sie meldet (negativ, **netto**)
     * @param ?Price         $taxExcludedTotal Steuer, die der Shop **auf** die Einzelpreise aufschlägt (Steuersatz ohne
     *                                         „im Preis enthalten“). Nur dann sind `unitPrice` und `subtotal` netto (#75).
     * @param ?Price         $taxIncludedTotal Steuer, die schon **in** den Einzelpreisen steckt
     */
    public function __construct(
        public string $tokenValue,
        public string $localeCode,
        public Price $itemsTotal,
        public Price $total,
        public array $items = [],
        public ?string $couponCode = null,
        public ?Price $promotionTotal = null,
        public ?Price $taxExcludedTotal = null,
        public ?Price $taxIncludedTotal = null,
    ) {
    }

    /**
     * Schlägt der Shop bei mindestens einer Position Steuer auf den Einzelpreis auf? Dann stehen Einzelpreis und
     * Positionssumme nicht auf derselben Basis, und die Seite muss es sagen (#75).
     */
    public function hasTaxOnTop(): bool
    {
        return null !== $this->taxExcludedTotal && $this->taxExcludedTotal->amount > 0;
    }

    public function hasCoupon(): bool
    {
        return null !== $this->couponCode;
    }

    /**
     * Ob der Gutschein den Warenkorb gerade günstiger macht.
     *
     * Der Shop behält einen Code, dessen Bedingung später nicht mehr stimmt (Mindestmenge
     * unterschritten), und rechnet dann einfach keinen Rabatt mehr — ohne Meldung (gemessen).
     * Die Seite sagt es dem Besucher, statt einen wirkungslosen Code als Ersparnis auszugeben.
     */
    public function couponIsEffective(): bool
    {
        return $this->hasCoupon() && null !== $this->promotionTotal && 0 !== $this->promotionTotal->amount;
    }

    /**
     * Was der Gutschein spart — nur dort, wo der Betrag stimmt (#75).
     *
     * `orderPromotionTotal` bezieht sich auf die Preise, wie der Shop sie führt. Ohne aufgeschlagene Steuer sind das
     * dieselben, die die Seite zeigt, und die Ersparnis ist genau der Rabatt (gemessen: 155,22 bei Rabatt −155,22 und
     * `itemsTotal` 456,54 → 301,32). Schlägt der Shop bei einem Artikel Steuer auf, ist der Rabatt netto, die Summe
     * aber brutto und die Steuer sinkt mit dem Rabatt mit: Die tatsächliche Ersparnis ist dann eine andere Zahl, die
     * das Bundle nicht liefern darf, ohne zu rechnen. Dort bleibt es beim Vermerk ohne Betrag.
     */
    public function savings(): ?Price
    {
        if (!$this->couponIsEffective() || $this->hasTaxOnTop() || null === $this->promotionTotal) {
            return null;
        }

        return new Price(\abs($this->promotionTotal->amount), $this->promotionTotal->currencyCode);
    }

    public function isEmpty(): bool
    {
        return [] === $this->items;
    }

    /**
     * Anzahl der Positionen — jede Variante zählt einmal.
     */
    public function positionCount(): int
    {
        return \count($this->items);
    }

    /**
     * Stückzahl über alle Positionen, wie sie im Mini-Warenkorb steht.
     */
    public function quantityTotal(): int
    {
        return \array_sum(\array_map(static fn (CartItem $item): int => $item->quantity, $this->items));
    }

    public function item(int $id): ?CartItem
    {
        foreach ($this->items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }

        return null;
    }
}
