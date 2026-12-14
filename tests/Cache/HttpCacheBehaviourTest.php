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
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogPageCacheListener;
use WSC\SuluSyliusHeadlessBundle\Controller\CartMiniController;
use WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController;

/**
 * Der Nachweis für #28 mit Symfonys echtem HTTP-Cache — demselben, den Sulu in
 * `prod` vorschaltet: Eine Produktseite wird für alle Besucher nur **einmal**
 * erzeugt, der Warenkorb dagegen jedes Mal und nie über die Grenze eines
 * Besuchers hinweg.
 */
#[CoversClass(CatalogPageCacheListener::class)]
final class HttpCacheBehaviourTest extends TestCase
{
    private string $directory;

    /** @var array<string, int> wie oft die Anwendung (nicht der Cache) je Adresse antwortete */
    private array $hits = [];

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/wsc-http-cache-' . \bin2hex(\random_bytes(4));
        $this->hits = [];
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->directory . '/*/*') ?: [] as $file) {
            @\unlink($file);
        }
        foreach (\glob($this->directory . '/*') ?: [] as $dir) {
            @\rmdir($dir);
        }
        @\rmdir($this->directory);
    }

    public function testTheProductPageIsBuiltOnceForAllVisitors(): void
    {
        $cache = $this->cache();

        $first = $cache->handle($this->request('/p/cap', cookie: 'PHPSESSID=visitor-a'));
        $second = $cache->handle($this->request('/p/cap'));
        $third = $cache->handle($this->request('/p/cap', cookie: 'PHPSESSID=visitor-b'));

        // Die Seite entstand genau einmal, obwohl drei Besucher sie abriefen — auch solche mit Session-Cookie.
        self::assertSame(1, $this->hits['/p/cap']);
        self::assertStringContainsString('fresh', (string) $second->headers->get('X-Symfony-Cache'));
        self::assertStringContainsString('fresh', (string) $third->headers->get('X-Symfony-Cache'));
        self::assertSame($first->getContent(), $third->getContent());
    }

    public function testEachCartRequestReachesTheApplicationAndNobodySeesAnothersCart(): void
    {
        $cache = $this->cache();

        $a = $cache->handle($this->request('/cart/mini', cookie: 'PHPSESSID=visitor-a'));
        $b = $cache->handle($this->request('/cart/mini', cookie: 'PHPSESSID=visitor-b'));
        $aAgain = $cache->handle($this->request('/cart/mini', cookie: 'PHPSESSID=visitor-a'));
        $anonymous = $cache->handle($this->request('/cart/mini'));

        self::assertSame(4, $this->hits['/cart/mini']);
        self::assertSame('cart of visitor-a', $a->getContent());
        self::assertSame('cart of visitor-b', $b->getContent());
        self::assertSame('cart of visitor-a', $aAgain->getContent());
        self::assertSame('cart of nobody', $anonymous->getContent());
    }

    public function testAnOutageIsNotKeptByTheCache(): void
    {
        $cache = $this->cache(failing: true);

        $down = $cache->handle($this->request('/p/cap'));
        $cache = $this->cache(failing: false);
        $up = $cache->handle($this->request('/p/cap'));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $down->getStatusCode());
        self::assertSame(Response::HTTP_OK, $up->getStatusCode());
    }

    private function request(string $path, ?string $cookie = null): Request
    {
        $request = Request::create('https://example.com' . $path);
        if (null !== $cookie) {
            $request->headers->set('Cookie', $cookie);
        }

        return $request;
    }

    private function cache(bool $failing = false): HttpCache
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('kernel.response', (new CatalogPageCacheListener(300))->onKernelResponse(...));

        $kernel = new class ($this, $dispatcher, $failing) implements HttpKernelInterface {
            public function __construct(
                private readonly HttpCacheBehaviourTest $test,
                private readonly EventDispatcher $dispatcher,
                private readonly bool $failing,
            ) {
            }

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                $path = $request->getPathInfo();
                $this->test->recordHit($path);

                if (\str_starts_with($path, '/cart')) {
                    $request->attributes->set('_controller', CartMiniController::class);
                    $visitor = \str_contains((string) $request->headers->get('Cookie'), 'visitor-a') ? 'visitor-a'
                        : (\str_contains((string) $request->headers->get('Cookie'), 'visitor-b') ? 'visitor-b' : 'nobody');
                    $response = new Response('cart of ' . $visitor);
                    $response->setPrivate();
                    $response->headers->addCacheControlDirective('no-store');
                } else {
                    $request->attributes->set('_controller', ProductPageController::class);
                    $response = new Response('product page', $this->failing ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK);
                }

                $this->dispatcher->dispatch(new ResponseEvent($this, $request, $type, $response), 'kernel.response');

                return $response;
            }
        };

        return new HttpCache($kernel, new Store($this->directory), null, ['debug' => true]);
    }

    /**
     * @internal Zähler für die Anwendung im Test
     */
    public function recordHit(string $path): void
    {
        $this->hits[$path] = ($this->hits[$path] ?? 0) + 1;
    }
}
