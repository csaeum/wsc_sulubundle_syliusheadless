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
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\LiveOrders\DemoOrders;
use WSC\SuluSyliusHeadlessBundle\LiveOrders\RecentOrdersClient;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;

/**
 * Das HTML-Fragment für "aktuelle Bestellungen" (#47).
 *
 * Der Browser bekommt fertigen, maskierten Text — nie die Rohdaten. Was Sylius liefert, ist bereits
 * anonymisiert (#17); hier wird es zusätzlich nur als Text ausgegeben, nie als Daten für Skripte.
 *
 * - **Für alle gleich, kurz cachefähig.** Die Antwort enthält nichts über den Besucher.
 * - **Leise bei Lücken.** Keine Bestellungen oder gestörter Shop: 204, das Widget bleibt unsichtbar.
 * - **Testmodus** (`demo`): erfundene Beispieldaten, ohne den Shop zu fragen.
 */
final readonly class LiveOrdersController
{
    public function __construct(
        private ShopContextResolver $contextResolver,
        private ShopRouteConfig $routeConfig,
        private RecentOrdersClient $orders,
        private Environment $twig,
        private bool $demo,
        private int $cacheTtl,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $webspace = $request->query->getString('webspace');
        $locale = $request->query->getString('locale');

        if (!$this->routeConfig->knowsWebspace($webspace) || 1 !== \preg_match('/^[a-z]{2}(?:[_-][A-Za-z]{2})?$/', $locale)) {
            return $this->respond(new Response('', Response::HTTP_BAD_REQUEST), false);
        }

        if ($this->demo) {
            $orders = DemoOrders::all();
        } else {
            try {
                $orders = $this->orders->recent($this->contextResolver->forWebspace($webspace, $locale)->channelCode);
            } catch (ShopContextException $exception) {
                $this->logger->error('Live orders: context could not be resolved: {reason}', ['reason' => $exception->getMessage()]);
                $orders = [];
            }
        }

        if ([] === $orders) {
            return $this->respond(new Response('', Response::HTTP_NO_CONTENT), true);
        }

        return $this->respond(new Response($this->twig->render('@WSCSuluSyliusHeadless/live_orders/_items.html.twig', [
            'orders' => $orders,
            'locale' => $locale,
            'show_image' => $request->query->getBoolean('image', true),
        ])), true);
    }

    private function respond(Response $response, bool $cacheable): Response
    {
        if ($cacheable && !$this->demo) {
            $response->setPublic();
            $response->setMaxAge($this->cacheTtl);
        } else {
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
        }

        return $response;
    }
}
