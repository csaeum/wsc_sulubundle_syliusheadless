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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Twig\Environment;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Cart\CheckoutHandover;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Switcher\DeliveryNotice;
use WSC\SuluSyliusHeadlessBundle\Switcher\DeliveryNoticeData;

/**
 * Die Warenkorbseite (#26).
 *
 * Zeigt den Warenkorb des Besuchers, **ohne ihn anzulegen**: Wer die Seite nur
 * aufruft, bekommt keinen Warenkorb im Shop und keine Session. Ist der Shop
 * nicht erreichbar, antwortet die Seite mit 503 und sagt das — eine leere
 * Anzeige wäre die Auskunft, der Warenkorb sei weg.
 */
final readonly class CartPageController extends AbstractCartController
{
    public function __construct(
        ShopRequestContext $requestContext,
        ShopContextResolver $contextResolver,
        CartRepository $carts,
        ShopUrlGenerator $urls,
        private Environment $twig,
        private LoggerInterface $logger = new NullLogger(),
        private ?CheckoutHandover $handover = null,
        private ?DeliveryNotice $deliveryNotice = null,
    ) {
        parent::__construct($requestContext, $contextResolver, $carts, $urls);
    }

    public function __invoke(Request $request): Response
    {
        $cart = null;
        $unavailable = false;

        try {
            $cart = $this->carts->find($this->context($request));
        } catch (SyliusApiException | ShopContextException $exception) {
            $this->logger->error('Der Warenkorb konnte nicht geladen werden: {reason}', ['reason' => $exception->getMessage()]);
            $unavailable = true;
        }

        $response = new Response(
            $this->twig->render('@WSCSuluSyliusHeadless/pages/cart.html.twig', [
                'cart' => $cart,
                'unavailable' => $unavailable,
                'messages' => $this->withHandoverHint($this->flashes($request), $request),
                'cartUrl' => $this->urls->forCart(),
                // Lieferländer-Hinweis (#34); null, wenn es keine Alternative gibt.
                'deliveryNotice' => $this->deliveryNotice($request),
                // Aktion der Übergabe (#30); ohne eingerichtetes Geheimnis zeigt die Vorlage keine Schaltfläche.
                'checkoutUrl' => true === $this->handover?->isConfigured()
                    ? $this->urls->forCartAction(ShopRouteConfig::CART_CHECKOUT)
                    : null,
                'updateUrl' => $this->urls->forCartAction(ShopRouteConfig::CART_UPDATE),
                'removeUrl' => $this->urls->forCartAction(ShopRouteConfig::CART_REMOVE),
            ]),
            $unavailable ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK,
        );

        return $this->uncached($response);
    }

    /**
     * Der Lieferländer-Hinweis; ein Fehler beim Zusammenstellen darf die Warenkorbseite nie treffen.
     */
    private function deliveryNotice(Request $request): ?DeliveryNoticeData
    {
        $webspace = $this->requestContext->webspace($request);

        if (null === $this->deliveryNotice || null === $webspace) {
            return null;
        }

        try {
            return $this->deliveryNotice->forPage($webspace, $request->getLocale(), $request->getHost(), $request->getScheme());
        } catch (\Throwable $exception) {
            $this->logger->error('Der Lieferländer-Hinweis konnte nicht gebildet werden: {reason}', ['reason' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Die Hinweise der letzten Aktion, die ohne Skript über eine Weiterleitung hierher kamen.
     *
     * @return array{success: list<string>, error: list<string>}
     */
    private function flashes(Request $request): array
    {
        $session = $request->hasSession() ? $request->getSession() : null;

        if (!$session instanceof FlashBagAwareSessionInterface) {
            return ['success' => [], 'error' => []];
        }

        $bag = $session->getFlashBag();

        return [
            'success' => \array_values(\array_filter($bag->get(self::FLASH_SUCCESS), \is_string(...))),
            'error' => \array_values(\array_filter($bag->get(self::FLASH_ERROR), \is_string(...))),
        ];
    }

    /**
     * Sylius schickt einen Besucher mit `?wsc_handover=failed` zurück, wenn die Übergabe scheiterte
     * (Schlüssel benutzt, abgelaufen oder Warenkorb weg). Der Hinweis steht im Klartext, der Grund
     * nicht: Aus der Adresse soll sich nichts über vorhandene Schlüssel ablesen lassen.
     *
     * @param array{success: list<string>, error: list<string>} $messages
     *
     * @return array{success: list<string>, error: list<string>}
     */
    private function withHandoverHint(array $messages, Request $request): array
    {
        if ('failed' === $request->query->get('wsc_handover')) {
            $messages['error'][] = 'Die Übergabe an die Kasse hat nicht geklappt. Ihr Warenkorb ist unverändert, bitte versuchen Sie es noch einmal.';
        }

        return $messages;
    }
}
