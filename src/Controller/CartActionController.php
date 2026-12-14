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

namespace WSC\SuluSyliusHeadlessBundle\Controller;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Twig\Environment;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Cart\Cart;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Cart\CheckoutHandover;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\CartRejectedException;
use WSC\SuluSyliusHeadlessBundle\Exception\CheckoutUnavailableException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Tracking\ShopTransition;

/**
 * Hinzufügen, Menge ändern, Entfernen (#26).
 *
 * Eine Klasse für die drei Aktionen, weil sie denselben Rahmen haben: Eingabe
 * prüfen, Shop fragen, antworten. Zwei Antwortwege auf **dieselbe** Aktion:
 *
 * - **Ohne JavaScript:** Weiterleitung (303) auf die Warenkorbseite, der Hinweis
 *   reist in der Session mit. Ein Neuladen wiederholt dadurch nicht die Aktion.
 * - **Mit JavaScript** (`Accept: application/json`): JSON mit Hinweis, Zählern und
 *   auf Wunsch (`X-WSC-Fragment: cart`) dem fertig gerenderten Warenkorb.
 *
 * Schutz gegen fremde Seiten: Eine ausdrücklich seitenübergreifende Anfrage
 * (`Sec-Fetch-Site: cross-site`) wird abgewiesen. Ein CSRF-Token im Formular
 * stünde im HTML einer gecachten Produktseite und wäre für alle gleich.
 */
final readonly class CartActionController extends AbstractCartController
{
    /** Die Grenzen der Shop-API für eine Menge. */
    private const int MIN_QUANTITY = 1;
    private const int MAX_QUANTITY = 9999;

    public function __construct(
        ShopRequestContext $requestContext,
        ShopContextResolver $contextResolver,
        CartRepository $carts,
        ShopUrlGenerator $urls,
        private Environment $twig,
        private LoggerInterface $logger = new NullLogger(),
        private ?CheckoutHandover $handover = null,
        private ?ShopTransition $transition = null,
    ) {
        parent::__construct($requestContext, $contextResolver, $carts, $urls);
    }

    public function __invoke(Request $request, string $action): Response
    {
        if ('cross-site' === $request->headers->get('Sec-Fetch-Site')) {
            return $this->uncached(new Response('Seitenübergreifende Anfragen sind nicht erlaubt.', Response::HTTP_FORBIDDEN));
        }

        if (ShopRouteConfig::CART_CHECKOUT === $action) {
            return $this->checkout($request);
        }

        $cart = null;
        $success = null;
        $error = null;
        $status = Response::HTTP_OK;

        try {
            $context = $this->context($request);

            try {
                [$cart, $success] = $this->perform($action, $request, $context);
            } catch (CartRejectedException $exception) {
                // Eine Auskunft des Shops, kein Ausfall: Menge unzulässig, Variante weg.
                $error = $exception->reason;
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                $cart = $this->carts->find($context);
            }
        } catch (SyliusApiException | ShopContextException $exception) {
            $this->logger->error('Warenkorb-Aktion {action} fehlgeschlagen: {reason}', [
                'action' => $action,
                'reason' => $exception->getMessage(),
            ]);
            $error = 'Der Shop ist gerade nicht erreichbar. Bitte versuchen Sie es gleich noch einmal.';
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
        }

        return $this->uncached(
            $this->wantsJson($request)
                ? $this->jsonResponse($request, $cart, $success, $error, $status)
                : $this->redirectResponse($request, $success, $error),
        );
    }

    /**
     * Übergabe an die Kasse (#30): bei Erfolg Weiterleitung zu Sylius, sonst zurück zur Warenkorbseite
     * mit einem Hinweis. Der Warenkorb bleibt in beiden Fällen unangetastet.
     *
     * Ohne JavaScript ist das eine Weiterleitung (303) des Browsers; mit JavaScript liefert dieselbe
     * Aktion `redirect` im JSON, damit die Seite selbst entscheidet.
     */
    private function checkout(Request $request): Response
    {
        $error = null;
        $status = Response::HTTP_OK;
        $url = null;

        try {
            $url = $this->handover?->start($this->context($request))
                ?? throw new CheckoutUnavailableException('Die Kasse ist nicht eingerichtet.');
        } catch (CartRejectedException $exception) {
            $error = $exception->reason;
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        } catch (CheckoutUnavailableException $exception) {
            $error = $exception->getMessage();
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
        } catch (SyliusApiException | ShopContextException $exception) {
            $this->logger->error('Übergabe an die Kasse fehlgeschlagen: {reason}', ['reason' => $exception->getMessage()]);
            $error = 'Der Shop ist gerade nicht erreichbar. Bitte versuchen Sie es gleich noch einmal.';
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
        }

        if (null === $url) {
            return $this->uncached(
                $this->wantsJson($request)
                    ? $this->jsonResponse($request, null, null, $error, $status)
                    : $this->redirectResponse($request, null, $error),
            );
        }

        // Über den Übergang des walkeros-Bundles, falls vorhanden: Der Besucher behält im Shop seine Kennung (#68).
        $url = $this->transition?->through($url) ?? $url;

        if ($this->wantsJson($request)) {
            return $this->noReferrer($this->uncached(new JsonResponse(['ok' => true, 'redirect' => $url])));
        }

        // 303: Die Übergabe-Adresse trägt einen Einmal-Schlüssel; sie wird nie zwischengespeichert.
        return $this->noReferrer($this->uncached(new RedirectResponse($url, Response::HTTP_SEE_OTHER)));
    }

    private function noReferrer(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * @return array{Cart, string} der Warenkorb danach und der Hinweis für den Besucher
     *
     * @throws CartRejectedException
     * @throws SyliusApiException
     */
    private function perform(string $action, Request $request, CatalogCacheContext $context): array
    {
        $quantity = $this->quantity($request->request->get('quantity'));

        return match ($action) {
            ShopRouteConfig::CART_ADD => [
                $this->carts->addItem($context, $this->variant($request), $quantity ?? 1),
                'Der Artikel wurde in den Warenkorb gelegt.',
            ],
            ShopRouteConfig::CART_UPDATE => match (true) {
                null === $quantity => throw new CartRejectedException($this->quantityHint()),
                0 === $quantity => [$this->carts->removeItem($context, $this->item($request)), 'Die Position wurde entfernt.'],
                default => [$this->carts->changeQuantity($context, $this->item($request), $quantity), 'Die Menge wurde geändert.'],
            },
            ShopRouteConfig::CART_REMOVE => [
                $this->carts->removeItem($context, $this->item($request)),
                'Die Position wurde entfernt.',
            ],
            ShopRouteConfig::CART_COUPON => [
                $this->applyCoupon($context, $this->coupon($request)),
                'Der Gutschein wurde eingelöst.',
            ],
            ShopRouteConfig::CART_COUPON_REMOVE => [
                $this->carts->removeCoupon($context),
                'Der Gutschein wurde entfernt.',
            ],
            default => throw new CartRejectedException('Unbekannte Aktion.'),
        };
    }

    private function variant(Request $request): string
    {
        $variant = $request->request->get('variant');

        if (!\is_string($variant) || '' === \trim($variant) || \strlen($variant) > 255) {
            throw new CartRejectedException('Bitte wählen Sie zuerst eine Ausführung des Artikels.');
        }

        return \trim($variant);
    }

    /**
     * Der Shop begründet eine Ablehnung für jede Ursache gleich ("Coupon code is invalid", gemessen):
     * falscher Code, abgelaufen, aufgebraucht, Bedingung nicht erfüllt. Die Meldung nennt deshalb
     * alle Möglichkeiten, statt eine zu behaupten — und sie ist deutsch, nicht die englische des Shops.
     *
     * @throws CartRejectedException
     * @throws \WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException
     */
    private function applyCoupon(CatalogCacheContext $context, string $code): Cart
    {
        try {
            return $this->carts->applyCoupon($context, $code);
        } catch (CartRejectedException $exception) {
            if (null !== $exception->getPrevious()) {
                throw new CartRejectedException(
                    'Dieser Gutscheincode ist ungültig, abgelaufen oder für Ihren Warenkorb nicht anwendbar '
                    . '(zum Beispiel wegen einer Mindestmenge).',
                    $exception,
                );
            }

            throw $exception;
        }
    }

    private function coupon(Request $request): string
    {
        $code = $request->request->get('code');
        $code = \is_string($code) ? \trim($code) : '';

        // Keine eigene Zeichenregel: Welche Codes gelten, entscheidet der Shop. Hier nur Grenzen
        // gegen Unsinn — leer, überlang, Steuerzeichen.
        if ('' === $code || \mb_strlen($code) > 100 || 1 === \preg_match('/\p{C}/u', $code)) {
            throw new CartRejectedException('Bitte geben Sie einen Gutscheincode ein.');
        }

        return $code;
    }

    private function item(Request $request): int
    {
        $item = $request->request->get('item');

        if (!\is_string($item) || 1 !== \preg_match('/^[1-9][0-9]{0,9}$/', $item)) {
            throw new CartRejectedException('Diese Position gibt es nicht.');
        }

        return (int) $item;
    }

    /**
     * Eine Menge von 1 bis 9999, 0 bei "entfernen" (nur bei `update`) — oder null, wenn keine angegeben ist.
     */
    private function quantity(mixed $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (!\is_string($value) || 1 !== \preg_match('/^[0-9]{1,5}$/', $value) || (int) $value > self::MAX_QUANTITY) {
            throw new CartRejectedException($this->quantityHint());
        }

        return (int) $value;
    }

    private function quantityHint(): string
    {
        return \sprintf('Bitte geben Sie eine Menge zwischen %d und %d an.', self::MIN_QUANTITY, self::MAX_QUANTITY);
    }

    private function wantsJson(Request $request): bool
    {
        return \str_contains((string) $request->headers->get('Accept'), 'application/json');
    }

    private function jsonResponse(Request $request, ?Cart $cart, ?string $success, ?string $error, int $status): JsonResponse
    {
        $payload = [
            'ok' => null === $error,
            'message' => $error ?? $success,
            'positionCount' => $cart?->positionCount() ?? 0,
            'quantityTotal' => $cart?->quantityTotal() ?? 0,
            'cartUrl' => $this->urls->forCart(),
        ];

        if ('cart' === $request->headers->get('X-WSC-Fragment') && null !== $cart) {
            $payload['html'] = $this->twig->render('@WSCSuluSyliusHeadless/cart/_content.html.twig', [
                'cart' => $cart,
                'updateUrl' => $this->urls->forCartAction(ShopRouteConfig::CART_UPDATE),
                'removeUrl' => $this->urls->forCartAction(ShopRouteConfig::CART_REMOVE),
                'cartUrl' => $payload['cartUrl'],
                'checkoutUrl' => true === $this->handover?->isConfigured()
                    ? $this->urls->forCartAction(ShopRouteConfig::CART_CHECKOUT)
                    : null,
            ]);
        }

        return new JsonResponse($payload, $status);
    }

    private function redirectResponse(Request $request, ?string $success, ?string $error): RedirectResponse
    {
        $session = $request->hasSession() ? $request->getSession() : null;

        if ($session instanceof FlashBagAwareSessionInterface) {
            $bag = $session->getFlashBag();

            if (null !== $error) {
                $bag->add(self::FLASH_ERROR, $error);
            } elseif (null !== $success) {
                $bag->add(self::FLASH_SUCCESS, $success);
            }
        }

        // 303: Der Browser holt die Seite mit GET — ein Neuladen wiederholt die Aktion nicht.
        return new RedirectResponse($this->urls->forCart(), Response::HTTP_SEE_OTHER);
    }
}
