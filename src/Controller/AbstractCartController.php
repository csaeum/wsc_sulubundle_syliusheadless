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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Cart\CartRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;

/**
 * Das Gemeinsame von Warenkorbseite und Warenkorb-Aktionen (#26).
 *
 * Beide brauchen denselben Kontext und beide dürfen **nie** gecacht werden:
 * Ein Warenkorb gehört einem Besucher (#28).
 */
abstract readonly class AbstractCartController
{
    /** Schlüssel der Hinweise in der Session; sie überleben genau einen Seitenaufruf. */
    protected const string FLASH_SUCCESS = 'wsc_sylius_cart_success';
    protected const string FLASH_ERROR = 'wsc_sylius_cart_error';

    public function __construct(
        protected ShopRequestContext $requestContext,
        protected ShopContextResolver $contextResolver,
        protected CartRepository $carts,
        protected ShopUrlGenerator $urls,
    ) {
    }

    /**
     * @throws NotFoundHttpException     ohne Webspace
     * @throws SyliusApiException        wenn der Shop nicht antwortet
     * @throws ShopContextException      bei Fehlkonfiguration
     */
    protected function context(Request $request): CatalogCacheContext
    {
        $webspaceKey = $this->requestContext->webspace($request);

        if (null === $webspaceKey) {
            throw new NotFoundHttpException('Zur Anfrage gehört kein Sulu-Webspace.');
        }

        return $this->contextResolver->forWebspace($webspaceKey, $request->getLocale());
    }

    /**
     * Macht die Antwort für jeden Zwischenspeicher unbrauchbar.
     *
     * `no-store` zusätzlich zu `private`: Auch der Zurück-Knopf des Browsers
     * soll keinen Warenkorb aus dem Speicher zeigen, den es so nicht mehr gibt.
     */
    protected function uncached(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->addCacheControlDirective('must-revalidate');

        return $response;
    }
}
