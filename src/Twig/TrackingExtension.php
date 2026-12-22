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

namespace WSC\SuluSyliusHeadlessBundle\Twig;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use WSC\SuluSyliusHeadlessBundle\Cart\Cart;
use WSC\SuluSyliusHeadlessBundle\Cart\CartItem;
use WSC\SuluSyliusHeadlessBundle\Cart\CompletedOrder;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductVariant;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Tracking\ProductCodeResolver;
use WSC\SuluSyliusHeadlessBundle\Tracking\ShopTracker;

/**
 * Twig-Funktionen für die Shop-Events von walkerOS (#68).
 *
 * Jede Funktion gibt fertige `data-elb*`-Attribute aus — oder **nichts**, wenn das walkeros-Bundle fehlt,
 * das Tagging oder das Event abgeschaltet ist oder beim Zusammenstellen etwas schiefgeht. Eine Seite
 * bricht nie an Tracking.
 *
 * Werte: Beträge in Einheiten mit Punkt (aus Cent umgerechnet, nie als `11990`), `id` ist der Produkt-Code,
 * `variant` der Varianten-Code nur wenn gewählt, `category` der Name des Haupt-Taxons.
 * Keine personenbezogenen Daten.
 */
final class TrackingExtension extends AbstractExtension
{
    public function __construct(
        private readonly ShopTracker $tracker,
        private readonly ShopContextResolver $contexts,
        private readonly TaxonRepository $taxons,
        private readonly ProductCodeResolver $productCodes,
        private readonly string $orderIdPrefix = 'SO-',
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('wsc_sylius_elb_globals', $this->globals(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_product_view', $this->productView(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_list_view', $this->listView(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_product_click', $this->productClick(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_cart_add', $this->cartAdd(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_cart_remove', $this->cartRemove(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_cart_view', $this->cartView(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_checkout', $this->checkout(...), ['is_safe' => ['html']]),
            new TwigFunction('wsc_sylius_elb_order_complete', $this->orderComplete(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * `pagetype` für den `<body>`: pro Seite genau einer (`product`, `category`, `cart`).
     */
    public function globals(?string $pagetype): string
    {
        if (null === $pagetype || '' === $pagetype) {
            return '';
        }

        return $this->safely(fn (): string => $this->tracker->globals(['pagetype' => $pagetype]));
    }

    /**
     * Produktseite beim Laden. `variant` steht nur, wenn eine Ausführung gewählt ist.
     */
    public function productView(Product $product, ?ProductVariant $variant = null): string
    {
        return $this->safely(fn (): string => $this->tracker->entity(
            'product',
            $this->productData($product, $variant, $variant?->price),
            'load:view',
            'product_view',
        ));
    }

    /**
     * Listen- und Kategorieseite beim Laden. **Nicht** je Produktkasten — sonst feuert jede Box
     * ein eigenes `product view`.
     */
    public function listView(string $name): string
    {
        return $this->safely(fn (): string => $this->tracker->entity('list', ['name' => $name], 'load:view', 'list_view'));
    }

    /**
     * Klick auf ein Produkt in einer Liste; `position` zählt ab 1.
     */
    public function productClick(Product $product, int $position): string
    {
        return $this->safely(fn (): string => $this->tracker->entity(
            'product',
            $this->productData($product, null, $product->displayPrice()) + ['position' => $position],
            'click',
            'product_click',
        ));
    }

    /**
     * „In den Warenkorb“ am Formular. Die Menge ist zunächst 1; das Warenkorb-Skript führt sie
     * mit dem Mengenfeld nach.
     */
    public function cartAdd(Product $product, ?ProductVariant $variant = null): string
    {
        return $this->safely(fn (): string => $this->tracker->entity(
            'product',
            $this->productData($product, $variant, $variant?->price) + ['quantity' => 1],
            'submit:add',
            'cart_add',
        ));
    }

    /**
     * „Entfernen“ einer Warenkorbposition am Formular; die Menge ist die der entfernten Position.
     */
    public function cartRemove(CartItem $item): string
    {
        return $this->safely(function () use ($item): string {
            $data = [
                'id' => $this->productCodeOf($item),
                'name' => $item->productName,
                'variant' => $item->variantCode,
                'price' => $item->unitPrice->toDecimal(),
                'currency' => $item->unitPrice->currencyCode,
                'quantity' => $item->quantity,
            ];

            return $this->tracker->entity('product', $data, 'submit:remove', 'cart_remove');
        });
    }

    /**
     * Warenkorbseite beim Laden. Nie in einer gecachten Antwort: Die Seite wird ungecacht ausgeliefert.
     */
    public function cartView(?Cart $cart): string
    {
        return $this->safely(fn (): string => $this->tracker->entity('cart', $this->cartData($cart), 'load:view', 'cart_view'));
    }

    /**
     * „Zur Kasse“ am Formular. Das entspricht **nicht** `begin_checkout` — das meldet der Checkout selbst.
     */
    public function checkout(?Cart $cart): string
    {
        return $this->safely(fn (): string => $this->tracker->entity('cart', $this->cartData($cart), 'submit:checkout', 'checkout_begin'));
    }

    /**
     * Dankesseite beim Laden: das Ereignis `order complete` (Browser-Seite des Kaufs).
     *
     * Gibt ein verstecktes Element samt Positionen aus, nicht nur Attribute. Die Seite zeigt die Bestellung
     * nur einmal (danach ist der Token vergessen), also entsteht höchstens ein Ereignis je Bestellung.
     * Die `id` trägt den Vorsatz, damit sie nie reine Ziffern ist; sie ist dieselbe wie im Server-Ereignis
     * des Sylius-Bundles, der Stack zählt die Bestellung daher einmal. Keine personenbezogenen Daten.
     */
    public function orderComplete(?CompletedOrder $order): string
    {
        if (null === $order) {
            return '';
        }

        return $this->safely(function () use ($order): string {
            $attributes = $this->tracker->entity('order', [
                'id' => $this->orderIdPrefix . $order->number,
                'value' => $order->total->toDecimal(),
                'tax' => $order->taxTotal->toDecimal(),
                'shipping' => $order->shippingTotal->toDecimal(),
                'currency' => $order->currencyCode,
                'coupon' => $order->couponCode,
            ], 'load:complete', 'order_complete');

            if ('' === $attributes) {
                return '';
            }

            $html = '<div hidden ' . $attributes . '>';
            foreach ($order->items as $item) {
                $html .= '<span ' . $this->tracker->child('product', $this->orderItemData($item), 'order_complete') . '></span>';
            }

            return $html . '</div>';
        });
    }

    /**
     * Eine Bestellposition als `product`: Produkt-Code in `id`, Varianten-Code in `variant`, Einzelpreis
     * brutto (Positionssumme geteilt durch die Menge, so wie der Shop sie berechnet hat).
     *
     * @return array<string, mixed>
     */
    private function orderItemData(CartItem $item): array
    {
        $quantity = \max(1, $item->quantity);

        return [
            'id' => $this->productCodeOf($item),
            'name' => $item->productName,
            'variant' => $item->variantCode,
            'price' => \round($item->total->amount / $quantity) / 100,
            'quantity' => $item->quantity,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productData(Product $product, ?ProductVariant $variant, ?Price $price): array
    {
        return [
            'id' => $product->code,
            'name' => $product->name,
            'variant' => $variant?->code,
            'price' => $price?->toDecimal(),
            'currency' => $price?->currencyCode,
            'category' => $this->categoryName($product),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cartData(?Cart $cart): array
    {
        if (null === $cart) {
            return [];
        }

        return [
            'value' => $cart->itemsTotal->toDecimal(),
            'currency' => $cart->itemsTotal->currencyCode,
        ];
    }

    private function categoryName(Product $product): ?string
    {
        if (null === $product->mainTaxonCode) {
            return null;
        }

        try {
            return $this->taxons->findByCode($product->mainTaxonCode, $this->contexts->resolve())->name;
        } catch (SyliusApiException | ShopContextException) {
            // Eine fehlende Kategorie lässt das Event ohne `category` laufen, es verhindert es nicht.
            return null;
        }
    }

    private function productCodeOf(CartItem $item): ?string
    {
        try {
            return $this->productCodes->forVariant($item->variantCode, $this->contexts->resolve());
        } catch (ShopContextException) {
            return null;
        }
    }

    /**
     * @param callable(): string $build
     */
    private function safely(callable $build): string
    {
        if (!$this->tracker->isAvailable()) {
            return '';
        }

        try {
            return $build();
        } catch (\Throwable $exception) {
            $this->logger->warning('Tracking-Attribute nicht gebildet: {reason}', ['reason' => $exception->getMessage()]);

            return '';
        }
    }
}
