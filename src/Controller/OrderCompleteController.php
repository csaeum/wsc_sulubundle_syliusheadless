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
use Twig\Environment;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Cart\CompletedOrder;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;

/**
 * Die Dankesseite nach dem Checkout (#31).
 *
 * Sylius leitet den Kunden nach dem Kauf hierher und hängt nur die Bestellnummer an
 * (`?wsc_order=…`) — keine Namen, Adressen oder Mailadressen. Die Bestellung selbst holt die Seite
 * mit dem **eigenen** Token aus der Session; die Nummer in der Adresse dient nur als Gegenprobe. Wer
 * die Adresse mit einer fremden Nummer aufruft, sieht deshalb nichts von einer fremden Bestellung.
 *
 * Die Bestellung wird einmal geliefert und der Token dabei vergessen: Ein Neuladen der Seite meldet
 * den Kauf nicht ein zweites Mal, der Warenkorb ist danach leer. Für das `purchase`-Ereignis liegt
 * ein JSON-Block ohne personenbezogene Angaben in der Seite; ob und wann er als Ereignis gesendet
 * wird, entscheidet das Tracking-Bundle nach der Einwilligung — dieses Bundle liest keinen Consent.
 */
final readonly class OrderCompleteController extends AbstractCartController
{
    /** Die Nummer in der Adresse ist nur eine Gegenprobe; alles Unplausible wird ignoriert. */
    private const string NUMBER_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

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
        $order = null;
        $unavailable = false;

        try {
            $order = $this->carts->takeCompletedOrder($this->context($request), $this->number($request));
        } catch (SyliusApiException | ShopContextException $exception) {
            // The token is kept on an outage, so a reload can still deliver the order.
            $this->logger->error('Die Bestellung konnte nicht geladen werden: {reason}', ['reason' => $exception->getMessage()]);
            $unavailable = true;
        }

        $response = new Response(
            $this->twig->render('@WSCSuluSyliusHeadless/pages/order_complete.html.twig', [
                'order' => $order,
                'unavailable' => $unavailable,
                'purchaseJson' => $order instanceof CompletedOrder ? $this->purchaseJson($order) : null,
                'cartUrl' => $this->urls->forCart(),
            ]),
            $unavailable ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK,
        );

        return $this->uncached($response);
    }

    private function number(Request $request): ?string
    {
        $number = $request->query->get('wsc_order');

        return \is_string($number) && 1 === \preg_match(self::NUMBER_PATTERN, $number) ? $number : null;
    }

    /**
     * Für einen `<script type="application/json">`-Block: ohne `<`, `>`, `&` und Anführungszeichen im
     * Rohtext, damit kein Produktname den Block beenden oder das Dokument stören kann.
     */
    private function purchaseJson(CompletedOrder $order): string
    {
        return \json_encode(
            $order->purchaseData(),
            \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_UNESCAPED_UNICODE,
        );
    }
}
