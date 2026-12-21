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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Price;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\CartRejectedException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiServerException;

/**
 * Legt den Warenkorb des Besuchers an und stellt ihn wieder her (#25).
 *
 * Spricht ausschliesslich über den {@see SyliusApiClient}, nie über den
 * Katalog-Zwischenspeicher: Ein Warenkorb gehört einem Besucher und darf nicht
 * in einem Cache landen, den andere lesen.
 *
 * Grundsätze:
 * - Angelegt wird erst, wenn ihn jemand braucht ({@see self::getOrCreate()}),
 *   nicht bei jedem Seitenaufruf. Sonst füllte jeder Suchmaschinen-Besuch den
 *   Shop mit leeren Warenkörben.
 * - Ein Token, den der Shop nicht mehr kennt oder der nicht mehr zu einem
 *   offenen Warenkorb gehört (bestellt, storniert), wird verworfen — der
 *   Besucher bekommt einen neuen, leeren Warenkorb statt eines Fehlers.
 * - Ein Shop-Ausfall verwirft den Token dagegen **nicht**: Wer den Warenkorb
 *   wegen eines Fehlers im Shop vergisst, verliert ihn zu Unrecht.
 */
final class CartRepository
{
    /** Zustand eines offenen Warenkorbs in Sylius. */
    private const string STATE_CART = 'cart';

    /** Zustand einer stornierten Bestellung: kein Kauf, kein `purchase`-Ereignis. */
    private const string STATE_CANCELLED = 'cancelled';

    /** Endung, bei der die Shop-API den Abruf des Warenkorbs mit 403 verweigert (Sylius-Bundle #13). */
    private const string UNREADABLE_TOKEN_SUFFIX = '~';

    /** Höchstzahl der Versuche, einen lesbaren Token zu bekommen; danach gilt der letzte. */
    private const int MAX_CREATE_ATTEMPTS = 3;

    public function __construct(
        private readonly SyliusApiClient $client,
        private readonly CartTokenStorage $tokenStorage,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Der aktuelle Warenkorb, falls der Besucher einen hat. Legt nichts an.
     *
     * @throws SyliusApiException bei Shop-Ausfall; der Token bleibt dann erhalten
     */
    public function find(CatalogCacheContext $context): ?Cart
    {
        $token = $this->tokenStorage->get($context->channelCode);
        if (null === $token) {
            return null;
        }

        try {
            $data = $this->client->get('orders/' . \rawurlencode($token));
        } catch (SyliusApiException $exception) {
            if (!self::isCartGone($exception)) {
                throw $exception;
            }

            $this->discard($context, self::goneReason($exception));

            return null;
        }

        if (self::STATE_CART !== ($data['state'] ?? null)) {
            // Bestellt oder storniert: Der Token gehört nicht mehr zu einem Warenkorb.
            $this->discard($context, 'Warenkorb ist nicht mehr offen');

            return null;
        }

        return $this->map($data, $context);
    }

    /**
     * Die Bestellung zum Token des Besuchers, sobald sie abgeschlossen ist — und danach ist der
     * Warenkorb leer (#31).
     *
     * Wer vom Checkout zurückkehrt, hat in der Session noch den Token seines Warenkorbs; im Shop ist
     * daraus die Bestellung geworden. Sie wird hier **einmal** geliefert und der Token dabei
     * vergessen: Ein Neuladen der Dankesseite meldet kein zweites Mal denselben Kauf, und Seiten, die
     * den Warenkorb anzeigen, sehen keinen mehr.
     *
     * Ohne Treffer bleibt der Token unberührt: Ist der Warenkorb noch offen (Abbruch) oder passt die
     * erwartete Nummer nicht, geschieht nichts.
     *
     * @param ?string $expectedNumber die Nummer, die der Shop bei der Rückkehr mitgab; stimmt sie nicht
     *                                mit der Bestellung zum eigenen Token überein, gilt die Rückkehr nicht
     *
     * @throws SyliusApiException bei Shop-Ausfall; der Token bleibt dann erhalten
     */
    public function takeCompletedOrder(CatalogCacheContext $context, ?string $expectedNumber = null): ?CompletedOrder
    {
        $token = $this->tokenStorage->get($context->channelCode);
        if (null === $token) {
            return null;
        }

        try {
            $data = $this->client->get('orders/' . \rawurlencode($token));
        } catch (SyliusApiException $exception) {
            if (!self::isCartGone($exception)) {
                throw $exception;
            }

            $this->discard($context, self::goneReason($exception));

            return null;
        }

        $state = $data['state'] ?? null;
        $number = $data['number'] ?? null;

        // Offen (Abbruch) oder storniert (kein Kauf): kein Ereignis, der Token wird nicht hier verbraucht.
        if (self::STATE_CART === $state || self::STATE_CANCELLED === $state || !\is_string($number) || '' === $number) {
            return null;
        }

        if (null !== $expectedNumber && $expectedNumber !== $number) {
            $this->logger->warning('Rückkehr aus dem Checkout mit abweichender Bestellnummer ignoriert.');

            return null;
        }

        $this->discard($context, 'Bestellung abgeschlossen');

        return $this->mapOrder($data, $number, $context);
    }

    /**
     * Der aktuelle Warenkorb; ist keiner vorhanden, wird ein neuer angelegt.
     *
     * @throws SyliusApiException
     */
    public function getOrCreate(CatalogCacheContext $context): Cart
    {
        return $this->find($context) ?? $this->create($context);
    }

    /**
     * Vergisst den Warenkorb in der Session. Der Warenkorb im Shop bleibt bestehen.
     */
    public function forget(CatalogCacheContext $context): void
    {
        $this->tokenStorage->remove($context->channelCode);
    }

    /**
     * Legt eine Variante in den Warenkorb; ist schon eine gleiche darin, erhöht der Shop die Menge.
     *
     * Legt den Warenkorb an, falls es noch keinen gibt — erst hier, nicht beim
     * Seitenaufruf.
     *
     * @throws CartRejectedException wenn der Shop ablehnt (Menge, unbekannte Variante)
     * @throws SyliusApiException    bei Shop-Ausfall
     */
    public function addItem(CatalogCacheContext $context, string $variantCode, int $quantity): Cart
    {
        $cart = $this->getOrCreate($context);

        return $this->write($context, fn (): array => $this->client->post(
            'orders/' . \rawurlencode($cart->tokenValue) . '/items',
            ['productVariant' => $variantCode, 'quantity' => $quantity],
        ));
    }

    /**
     * Setzt die Menge einer Position.
     *
     * Ist die Position nicht mehr da — etwa weil sie mit einer gleichen zusammengeführt
     * wurde und eine neue id bekam —, wird nichts verändert und der aktuelle Warenkorb
     * zurückgegeben; die Seite zeigt dann, wie es wirklich aussieht.
     *
     * @throws CartRejectedException
     * @throws SyliusApiException
     */
    public function changeQuantity(CatalogCacheContext $context, int $itemId, int $quantity): Cart
    {
        $cart = $this->find($context);
        if (null === $cart || null === $cart->item($itemId)) {
            return $cart ?? $this->getOrCreate($context);
        }

        return $this->write($context, fn (): array => $this->client->patch(
            'orders/' . \rawurlencode($cart->tokenValue) . '/items/' . $itemId,
            ['quantity' => $quantity],
        ));
    }

    /**
     * Entfernt eine Position. Eine, die es nicht mehr gibt, gilt als entfernt.
     *
     * @throws SyliusApiException
     */
    public function removeItem(CatalogCacheContext $context, int $itemId): Cart
    {
        $cart = $this->find($context);
        if (null === $cart) {
            return $this->getOrCreate($context);
        }

        if (null !== $cart->item($itemId)) {
            try {
                $this->client->delete('orders/' . \rawurlencode($cart->tokenValue) . '/items/' . $itemId);
            } catch (SyliusApiNotFoundException) {
                // Zwischen Lesen und Löschen schon weg — das Ziel ist erreicht.
            }
        }

        return $this->find($context) ?? $this->getOrCreate($context);
    }

    /**
     * Löst einen Gutscheincode im Warenkorb ein.
     *
     * Legt **keinen** Warenkorb an: Ein Code ohne Artikel hat nichts, worauf er wirken könnte.
     * Der Shop prüft Code, Laufzeit, Nutzungsgrenze und Bedingungen und antwortet mit 422
     * `Coupon code is invalid` — für alle Ursachen gleich (gemessen), deshalb gibt es hier
     * keine feinere Unterscheidung.
     *
     * @throws CartRejectedException bei ungültigem Code oder leerem Warenkorb
     * @throws SyliusApiException    bei Shop-Ausfall
     */
    public function applyCoupon(CatalogCacheContext $context, string $code): Cart
    {
        $cart = $this->find($context);
        if (null === $cart || $cart->isEmpty()) {
            throw new CartRejectedException('Legen Sie zuerst einen Artikel in den Warenkorb, dann können Sie einen Gutschein einlösen.');
        }

        return $this->write($context, fn (): array => $this->client->put(
            'orders/' . \rawurlencode($cart->tokenValue),
            ['couponCode' => $code],
        ));
    }

    /**
     * Nimmt den Gutschein wieder heraus. Ohne Gutschein ist das nichts zu tun.
     *
     * @throws SyliusApiException
     */
    public function removeCoupon(CatalogCacheContext $context): Cart
    {
        $cart = $this->find($context);
        if (null === $cart) {
            return $this->getOrCreate($context);
        }

        if (!$cart->hasCoupon()) {
            return $cart;
        }

        return $this->write($context, fn (): array => $this->client->put(
            'orders/' . \rawurlencode($cart->tokenValue),
            ['couponCode' => null],
        ));
    }

    /**
     * Führt einen schreibenden Aufruf aus und übersetzt die Ablehnung des Shops.
     *
     * 422 ist eine Auskunft für den Besucher, kein Fehler des Systems. Alles
     * andere (Ausfall, 5xx) bleibt eine Ausnahme und wird nicht verschluckt.
     *
     * @param \Closure(): array<string, mixed> $call
     */
    private function write(CatalogCacheContext $context, \Closure $call): Cart
    {
        try {
            return $this->map($call(), $context);
        } catch (SyliusApiServerException $exception) {
            if (422 === $exception->statusCode) {
                throw new CartRejectedException($exception->detail ?? 'Der Shop hat die Änderung abgelehnt.', $exception);
            }

            throw $exception;
        }
    }

    /**
     * @throws SyliusApiException
     */
    private function create(CatalogCacheContext $context): Cart
    {
        // Sylius gibt Warenkörbe mit einem Token auf "~" an Schreibzugriffe weiter, verweigert
        // aber das Lesen (403, siehe Sylius-Bundle #13). Ein solcher Warenkorb würde Artikel
        // annehmen und beim nächsten Abruf verworfen. Deshalb gleich einen neuen anfordern.
        $attempt = 0;
        do {
            ++$attempt;
            $data = $this->client->post('orders', ['localeCode' => $context->localeCode]);
            $cart = $this->map($data, $context);
        } while (\str_ends_with($cart->tokenValue, self::UNREADABLE_TOKEN_SUFFIX) && $attempt < self::MAX_CREATE_ATTEMPTS);

        if (\str_ends_with($cart->tokenValue, self::UNREADABLE_TOKEN_SUFFIX)) {
            $this->logger->warning('Der Shop vergab mehrfach einen nicht lesbaren Warenkorb-Token (Channel {channel}).', [
                'channel' => $context->channelCode,
            ]);
        }

        $this->tokenStorage->set($context->channelCode, $cart->tokenValue);
        $this->logger->info('Warenkorb angelegt (Channel {channel}).', ['channel' => $context->channelCode]);

        return $cart;
    }

    /**
     * Ob der Shop den Warenkorb nicht (mehr) herausgibt: unbekannt (404) oder verweigert (403).
     *
     * Sylius antwortet für unbekannte Token und für solche auf "~" mit 403 statt 404. Nur der Abruf des
     * Warenkorbs selbst darf so gedeutet werden, ein 403 auf einem Schreibpfad bleibt ein Fehler.
     */
    private static function isCartGone(SyliusApiException $exception): bool
    {
        return $exception instanceof SyliusApiNotFoundException
            || ($exception instanceof SyliusApiServerException && 403 === $exception->statusCode);
    }

    private static function goneReason(SyliusApiException $exception): string
    {
        return $exception instanceof SyliusApiNotFoundException
            ? 'Shop kennt den Warenkorb nicht mehr'
            : 'Shop verweigert den Zugriff auf den Warenkorb';
    }

    private function discard(CatalogCacheContext $context, string $reason): void
    {
        $this->tokenStorage->remove($context->channelCode);
        $this->logger->info('Warenkorb-Token verworfen: {reason} (Channel {channel}).', [
            'reason' => $reason,
            'channel' => $context->channelCode,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function map(array $data, CatalogCacheContext $context): Cart
    {
        $token = $data['tokenValue'] ?? null;
        if (!\is_string($token) || '' === $token) {
            throw new SyliusApiException('Die Shop-API lieferte einen Warenkorb ohne Token.');
        }

        $currency = \is_string($data['currencyCode'] ?? null) ? $data['currencyCode'] : $context->currencyCode;
        $items = [];
        foreach (\is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            $mapped = \is_array($item) ? $this->mapItem($item, $currency) : null;
            if (null !== $mapped) {
                $items[] = $mapped;
            }
        }

        return new Cart(
            $token,
            \is_string($data['localeCode'] ?? null) ? $data['localeCode'] : $context->localeCode,
            new Price(self::amount($data, 'itemsTotal'), $currency),
            new Price(self::amount($data, 'total'), $currency),
            $items,
            self::couponCode($data),
            new Price(self::amount($data, 'orderPromotionTotal'), $currency),
            new Price(self::amount($data, 'taxExcludedTotal'), $currency),
            new Price(self::amount($data, 'taxIncludedTotal'), $currency),
        );
    }

    /**
     * Bildet nur ab, was Dankesseite und Tracking brauchen — Mailadresse, Namen und Adressen aus der
     * Antwort werden bewusst nicht gelesen.
     *
     * @param array<string, mixed> $data
     */
    private function mapOrder(array $data, string $number, CatalogCacheContext $context): CompletedOrder
    {
        $currency = \is_string($data['currencyCode'] ?? null) ? $data['currencyCode'] : $context->currencyCode;
        $items = [];
        foreach (\is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            $mapped = \is_array($item) ? $this->mapItem($item, $currency) : null;
            if (null !== $mapped) {
                $items[] = $mapped;
            }
        }

        return new CompletedOrder(
            $number,
            $currency,
            new Price(self::amount($data, 'itemsTotal'), $currency),
            new Price(self::amount($data, 'shippingTotal'), $currency),
            new Price(self::amount($data, 'taxTotal'), $currency),
            new Price(self::amount($data, 'orderPromotionTotal'), $currency),
            new Price(self::amount($data, 'total'), $currency),
            $items,
            self::couponCode($data),
        );
    }

    /**
     * Eine Position ohne id oder Variante lässt sich weder ändern noch entfernen
     * und wird deshalb nicht angezeigt, statt die Seite zu zerstören.
     *
     * @param array<mixed> $item
     */
    private function mapItem(array $item, string $currency): ?CartItem
    {
        $id = $item['id'] ?? null;
        $variant = \is_string($item['variant'] ?? null) ? \basename($item['variant']) : '';
        if (!\is_int($id) || '' === $variant) {
            return null;
        }

        return new CartItem(
            $id,
            \rawurldecode($variant),
            \is_string($item['productName'] ?? null) ? $item['productName'] : '',
            \is_string($item['variantName'] ?? null) ? $item['variantName'] : '',
            \is_int($item['quantity'] ?? null) ? $item['quantity'] : 0,
            new Price(self::amount($item, 'unitPrice'), $currency),
            new Price(self::amount($item, 'originalUnitPrice', self::amount($item, 'unitPrice')), $currency),
            new Price(self::amount($item, 'subtotal'), $currency),
            new Price(self::amount($item, 'total'), $currency),
        );
    }

    /**
     * Der Code steht in `promotionCoupon.code`, das Feld fehlt oder ist null ohne Gutschein.
     *
     * @param array<mixed> $data
     */
    private static function couponCode(array $data): ?string
    {
        $coupon = $data['promotionCoupon'] ?? null;
        $code = \is_array($coupon) ? ($coupon['code'] ?? null) : null;

        return \is_string($code) && '' !== $code ? $code : null;
    }

    /**
     * @param array<mixed> $data
     */
    private static function amount(array $data, string $key, int $default = 0): int
    {
        return \is_int($data[$key] ?? null) ? $data[$key] : $default;
    }
}
