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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;

/**
 * Der Mini-Warenkorb im Kopfbereich (#27).
 *
 * Die Seiten, in die er eingebaut ist, dürfen aus einem Zwischenspeicher kommen
 * und sind für alle gleich. Deshalb steht im HTML nur ein leerer Platzhalter;
 * Anzahl und Summe holt das Skript hier ab. Diese Antwort ist die einzige, die
 * den Warenkorb des Besuchers kennt, und sie ist nie speicherbar (#28).
 *
 * Legt keinen Warenkorb an: Ohne Warenkorb ist die Antwort schlicht leer.
 */
final readonly class CartMiniController extends AbstractCartController
{
    public function __construct(
        ShopRequestContext $requestContext,
        ShopContextResolver $contextResolver,
        CartRepository $carts,
        ShopUrlGenerator $urls,
        private Environment $twig,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        parent::__construct($requestContext, $contextResolver, $carts, $urls);
    }

    public function __invoke(Request $request): Response
    {
        try {
            $cart = $this->carts->find($this->context($request));
        } catch (SyliusApiException | ShopContextException $exception) {
            $this->logger->error('Der Mini-Warenkorb konnte nicht geladen werden: {reason}', ['reason' => $exception->getMessage()]);

            // Das Skript lässt den Platzhalter dann unverändert: lieber keine Zahl als eine falsche.
            return $this->uncached(new JsonResponse(['ok' => false], Response::HTTP_SERVICE_UNAVAILABLE));
        }

        $cartUrl = $this->urls->forCart();

        return $this->uncached(new JsonResponse([
            'ok' => true,
            'positionCount' => $cart?->positionCount() ?? 0,
            'quantityTotal' => $cart?->quantityTotal() ?? 0,
            'total' => $cart?->itemsTotal->toDecimalString(),
            'currencyCode' => $cart?->itemsTotal->currencyCode,
            'cartUrl' => $cartUrl,
            'html' => $this->twig->render('@WSCSuluSyliusHeadless/cart/_mini_content.html.twig', [
                'cart' => $cart,
                'cartUrl' => $cartUrl,
            ]),
        ]));
    }
}
