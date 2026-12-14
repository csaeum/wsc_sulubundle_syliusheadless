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

namespace WSC\SuluSyliusHeadlessBundle\Cache;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use WSC\SuluSyliusHeadlessBundle\Controller\CategoryPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;

/**
 * Gibt Produkt- und Kategorieseiten für den HTTP-Cache frei (#28).
 *
 * Eine einzige Stelle entscheidet, welche Antworten des Bundles in einen
 * gemeinsamen Zwischenspeicher (Sulus Symfony-Cache oder Varnish) dürfen — und
 * es sind nur diese beiden Seitenarten. Alles andere bleibt, wie es ist:
 * Warenkorbseite, Aktionen und Mini-Warenkorb setzen selbst `private, no-store`,
 * die Suche bleibt unverändert privat (ein langer Schwanz an Suchbegriffen, siehe
 * `docs/architecture.md`).
 *
 * Eine Seite wird nur freigegeben, wenn **alle** Bedingungen erfüllt sind:
 *
 * - die Antwort ist ein 200 (ein 503 bei Shop-Ausfall darf nie im Cache landen),
 * - die Anfrage ist GET oder HEAD,
 * - die Antwort setzt kein Cookie und es lief keine Session,
 * - niemand hat der Antwort bereits `no-store` oder eine eigene Lebensdauer mitgegeben.
 *
 * Die Seiten sind für alle Besucher gleich: Der Kanal folgt dem Hostnamen und
 * die Sprache der Adresse, beides steckt im Cache-Schlüssel. Es steht nichts
 * Persönliches im HTML — das Formular „In den Warenkorb" trägt bewusst kein
 * CSRF-Token (siehe `CartActionController`).
 */
final readonly class CatalogPageCacheListener
{
    private const array CONTROLLERS = [ProductPageController::class, CategoryPageController::class];

    /**
     * @param int $pageTtl Lebensdauer im gemeinsamen Cache in Sekunden; 0 schaltet das Freigeben ab
     */
    public function __construct(
        private int $pageTtl,
    ) {
    }

    #[AsEventListener]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if ($this->pageTtl <= 0 || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!\in_array($request->attributes->get('_controller'), self::CONTROLLERS, true)) {
            return;
        }

        if (!$request->isMethodCacheable() || Response::HTTP_OK !== $response->getStatusCode()) {
            return;
        }

        // Eine Session oder ein Cookie macht die Antwort persönlich — nie freigeben.
        if ([] !== $response->headers->getCookies() || ($request->hasSession() && $request->getSession()->isStarted())) {
            return;
        }

        // Hat schon jemand entschieden (etwa ein Projekt-Listener), bleibt es dabei. Auf `private`
        // lässt sich das nicht prüfen: Symfony meldet es bei jeder Antwort ohne Angabe von selbst.
        if ($response->headers->hasCacheControlDirective('no-store')
            || $response->headers->hasCacheControlDirective('s-maxage')
        ) {
            return;
        }

        // `max-age=0`: Der Browser fragt jedes Mal nach, der gemeinsame Cache hält die Seite.
        $response->setPublic();
        $response->setMaxAge(0);
        $response->setSharedMaxAge($this->pageTtl);
    }
}
