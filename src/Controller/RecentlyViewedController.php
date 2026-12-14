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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;

/**
 * Das HTML-Fragment für "Zuletzt angesehen" (#46).
 *
 * Der Browser kennt die Produktcodes (#45), der Server die Produkte. Diese Antwort verbindet beides:
 * Sie bekommt Codes, in der Reihenfolge des Besuchers, und liefert fertige Kacheln.
 *
 * - **Nie zwischengespeichert.** Die Codes stammen vom Besucher; ein gemeinsamer Cache hielte
 *   Kombinationen einzelner Personen fest. Die Produktdaten selbst kommen aus dem Katalog-Cache.
 * - **Still bei Lücken.** Ein Produkt, das es im Shop nicht mehr gibt, fällt aus der Liste, ohne dass
 *   jemand etwas merkt. Sind alle weg, ist die Antwort leer (204) und der Block bleibt unsichtbar.
 * - **Kein Fehler im Seitenkopf.** Ist der Shop gestört, kommt 503 und der Block bleibt unsichtbar.
 * - **Begrenzt und geprüft.** Höchstens {@see MAX_CODES} Codes, jeder nur aus Buchstaben, Ziffern,
 *   Unterstrich, Punkt und Bindestrich — alles andere wird übergangen.
 */
final readonly class RecentlyViewedController
{
    public const int MAX_CODES = 24;

    private const array LAYOUTS = ['slider', 'grid', 'list'];

    public function __construct(
        private ShopContextResolver $contextResolver,
        private ShopRouteConfig $routeConfig,
        private ProductRepository $products,
        private Environment $twig,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $webspace = $request->query->getString('webspace');
        $locale = $request->query->getString('locale');

        if (!$this->routeConfig->knowsWebspace($webspace) || 1 !== \preg_match('/^[a-z]{2}(?:[_-][A-Za-z]{2})?$/', $locale)) {
            return $this->uncached(new Response('', Response::HTTP_BAD_REQUEST));
        }

        $codes = $this->codes($request->query->getString('codes'));

        if ([] === $codes) {
            return $this->uncached(new Response('', Response::HTTP_NO_CONTENT));
        }

        try {
            $context = $this->contextResolver->forWebspace($webspace, $locale);
            $products = $this->load($codes, $context);
        } catch (SyliusApiException | ShopContextException $exception) {
            $this->logger->error('"Zuletzt angesehen" konnte nicht geladen werden: {reason}', ['reason' => $exception->getMessage()]);

            return $this->uncached(new Response('', Response::HTTP_SERVICE_UNAVAILABLE));
        }

        if ([] === $products) {
            return $this->uncached(new Response('', Response::HTTP_NO_CONTENT));
        }

        $layout = $request->query->getString('layout');

        return $this->uncached(new Response($this->twig->render('@WSCSuluSyliusHeadless/recently/_items.html.twig', [
            'products' => $products,
            'layout' => \in_array($layout, self::LAYOUTS, true) ? $layout : 'slider',
            'webspace' => $webspace,
            'locale' => $locale,
        ])));
    }

    /**
     * @return list<string>
     */
    private function codes(string $raw): array
    {
        $codes = [];

        foreach (\explode(',', $raw) as $code) {
            if (1 === \preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $code) && !\in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return \array_slice($codes, 0, self::MAX_CODES);
    }

    /**
     * @param list<string> $codes
     *
     * @return list<Product>
     */
    private function load(array $codes, \WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext $context): array
    {
        $products = [];

        foreach ($codes as $code) {
            try {
                $products[] = $this->products->findByCode($code, $context);
            } catch (SyliusApiNotFoundException) {
                // Das Produkt gibt es nicht mehr: still weglassen.
                continue;
            }
        }

        return $products;
    }

    private function uncached(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->addCacheControlDirective('must-revalidate');

        return $response;
    }
}
