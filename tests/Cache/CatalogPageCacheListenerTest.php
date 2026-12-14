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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogPageCacheListener;
use WSC\SuluSyliusHeadlessBundle\Controller\CartMiniController;
use WSC\SuluSyliusHeadlessBundle\Controller\CartPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\CategoryPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;
use WSC\SuluSyliusHeadlessBundle\Controller\SearchPageController;

/**
 * Welche Antworten für den gemeinsamen HTTP-Cache freigegeben werden (#28) —
 * und, wichtiger, welche nie.
 */
#[CoversClass(CatalogPageCacheListener::class)]
final class CatalogPageCacheListenerTest extends TestCase
{
    public function testProductAndCategoryPagesAreSharedWithAShortBrowserLifetime(): void
    {
        foreach ([ProductPageController::class, CategoryPageController::class] as $controller) {
            $response = $this->act($controller, new Response('page'));
            $cacheControl = (string) $response->headers->get('Cache-Control');

            self::assertStringContainsString('public', $cacheControl, $controller);
            self::assertStringContainsString('s-maxage=300', $cacheControl, $controller);
            self::assertStringContainsString('max-age=0', $cacheControl, $controller);
        }
    }

    public function testCartAndSearchControllersAreNeverShared(): void
    {
        foreach ([CartPageController::class, CartMiniController::class, SearchPageController::class, 'App\\Whatever'] as $controller) {
            $response = $this->act($controller, new Response('x'));

            self::assertStringNotContainsString('s-maxage', (string) $response->headers->get('Cache-Control'), $controller);
            self::assertFalse($response->headers->hasCacheControlDirective('public'), $controller);
        }
    }

    public function testAnOutageIsNeverShared(): void
    {
        $response = $this->act(ProductPageController::class, new Response('down', Response::HTTP_SERVICE_UNAVAILABLE));

        self::assertStringNotContainsString('s-maxage', (string) $response->headers->get('Cache-Control'));
    }

    public function testARedirectAndAnErrorAreLeftAlone(): void
    {
        foreach ([Response::HTTP_MOVED_PERMANENTLY, Response::HTTP_NOT_FOUND] as $status) {
            $response = $this->act(CategoryPageController::class, new Response('', $status));

            self::assertStringNotContainsString('s-maxage', (string) $response->headers->get('Cache-Control'), (string) $status);
        }
    }

    public function testAResponseWithACookieIsNeverShared(): void
    {
        $response = new Response('page');
        $response->headers->setCookie(new Cookie('PHPSESSID', 'abc'));

        self::assertStringNotContainsString('s-maxage', (string) $this->act(ProductPageController::class, $response)->headers->get('Cache-Control'));
    }

    public function testARequestThatStartedASessionIsNeverShared(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        $response = $this->act(ProductPageController::class, new Response('page'), session: $session);

        self::assertStringNotContainsString('s-maxage', (string) $response->headers->get('Cache-Control'));
    }

    public function testAnEarlierDecisionIsRespected(): void
    {
        $noStore = new Response('page');
        $noStore->headers->addCacheControlDirective('no-store');
        $ownLifetime = new Response('page');
        $ownLifetime->setSharedMaxAge(60);

        self::assertFalse($this->act(ProductPageController::class, $noStore)->headers->hasCacheControlDirective('public'));
        self::assertStringContainsString('s-maxage=60', (string) $this->act(ProductPageController::class, $ownLifetime)->headers->get('Cache-Control'));
    }

    public function testNonCacheableMethodsAreLeftAlone(): void
    {
        $response = $this->act(ProductPageController::class, new Response('page'), method: 'POST');

        self::assertStringNotContainsString('s-maxage', (string) $response->headers->get('Cache-Control'));
    }

    public function testZeroSwitchesTheSharingOff(): void
    {
        $response = $this->act(ProductPageController::class, new Response('page'), ttl: 0);

        self::assertStringNotContainsString('s-maxage', (string) $response->headers->get('Cache-Control'));
    }

    private function act(string $controller, Response $response, ?Session $session = null, string $method = 'GET', int $ttl = 300): Response
    {
        $request = Request::create('https://example.com/p/cap', $method);
        $request->attributes->set('_controller', $controller);
        if (null !== $session) {
            $request->setSession($session);
        }

        $kernel = $this->createStub(KernelInterface::class);
        (new CatalogPageCacheListener($ttl))->onKernelResponse(
            new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response),
        );

        return $response;
    }
}
