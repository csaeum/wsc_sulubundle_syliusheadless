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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Routing;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Route\Domain\Model\Route;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteRegistrar;

/**
 * Prüft, was sich das Bundle über ausgelieferte Adressen merkt.
 *
 * Hier ist ausnahmsweise das **Verhalten** die Aussage und nicht das Ergebnis:
 * Ob geschrieben wird, entscheidet darüber, ob eine alte Adresse später
 * weiterleitet — und ob eine fremde Seite überschrieben wird.
 */
#[CoversClass(ShopRouteRegistrar::class)]
final class ShopRouteRegistrarTest extends TestCase
{
    public function testAnUnknownAddressIsWrittenDown(): void
    {
        $routes = $this->createMock(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturn(null);

        $written = null;
        $routes->expects(self::once())->method('add')
            ->willReturnCallback(static function (Route $route) use (&$written): void {
                $written = $route;
            });

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush');

        $changed = (new ShopRouteRegistrar($routes, $entityManager))
            ->remember(ShopResourceType::Product, 'CAP_1', '/shop/p/winter-cap', 'website', 'de');

        self::assertInstanceOf(Route::class, $written);
        self::assertSame('/shop/p/winter-cap', $written->getSlug());
        self::assertSame('wsc_sylius_product', $written->getResourceKey());
        self::assertSame('CAP_1', $written->getResourceId());
        self::assertSame('website', $written->getWebspace());

        // Neu heisst nicht geändert: Es gibt nichts, wohin umgeleitet werden müsste.
        self::assertFalse($changed);
    }

    public function testAnUnchangedAddressCostsNoWrite(): void
    {
        $routes = $this->createMock(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturn(
            new Route('wsc_sylius_product', 'CAP_1', 'de', '/shop/p/winter-cap', 'website'),
        );
        $routes->expects(self::never())->method('add');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        self::assertFalse(
            (new ShopRouteRegistrar($routes, $entityManager))
                ->remember(ShopResourceType::Product, 'CAP_1', '/shop/p/winter-cap', 'website', 'de'),
        );
    }

    public function testAChangedSlugIsFollowed(): void
    {
        $known = new Route('wsc_sylius_product', 'CAP_1', 'de', '/shop/p/alte-adresse', 'website');

        // Ein Stub: Geprüft wird, was mit dem Eintrag geschieht — nicht, wie
        // oft jemand danach gefragt hat.
        $routes = $this->createStub(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturn($known);

        $entityManager = $this->createMock(EntityManagerInterface::class);

        // Das Speichern ist zugleich die Weiterleitung: Sulu schreibt die alte
        // Adresse dabei selbst in die Historie.
        $entityManager->expects(self::once())->method('flush');

        $changed = (new ShopRouteRegistrar($routes, $entityManager))
            ->remember(ShopResourceType::Product, 'CAP_1', '/shop/p/neue-adresse', 'website', 'de');

        self::assertTrue($changed);
        self::assertSame('/shop/p/neue-adresse', $known->getSlug());
    }

    public function testGoingBackToAFormerAddressRemovesItsRedirect(): void
    {
        // Am laufenden System aufgetreten: Wer einen Slug im Shop ändert und
        // später zurücknimmt, stiess auf die eigene Weiterleitung. Der Eintrag
        // konnte nicht zurück (Webspace, Sprache und Slug sind eindeutig), und
        // es blieb eine Weiterleitung stehen, die im Kreis zeigte.
        $known = new Route('wsc_sylius_product', 'CAP_1', 'de', '/shop/p/zwischenadresse', 'website');
        $history = new Route(
            Route::HISTORY_RESOURCE_KEY,
            'wsc_sylius_product::CAP_1',
            'de',
            '/shop/p/winter-cap',
            'website',
        );

        $routes = $this->createMock(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturnCallback(
            static fn (array $filters): Route => isset($filters['slug']) ? $history : $known,
        );
        $routes->expects(self::once())->method('remove')->with($history);

        self::assertTrue(
            (new ShopRouteRegistrar($routes, $this->createStub(EntityManagerInterface::class)))
                ->remember(ShopResourceType::Product, 'CAP_1', '/shop/p/winter-cap', 'website', 'de'),
        );

        self::assertSame('/shop/p/winter-cap', $known->getSlug());
    }

    public function testAForeignRedirectIsNotTouched(): void
    {
        // Nur die eigene Historie wird geräumt. Die Weiterleitung einer
        // anderen Ware wegzunehmen, hiesse deren alte Verweise zu brechen.
        $known = new Route('wsc_sylius_product', 'CAP_1', 'de', '/shop/p/zwischenadresse', 'website');
        $foreign = new Route(
            Route::HISTORY_RESOURCE_KEY,
            'wsc_sylius_product::CAP_2',
            'de',
            '/shop/p/winter-cap',
            'website',
        );

        $routes = $this->createMock(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturnCallback(
            static fn (array $filters): Route => isset($filters['slug']) ? $foreign : $known,
        );
        $routes->expects(self::never())->method('remove');

        (new ShopRouteRegistrar($routes, $this->createStub(EntityManagerInterface::class)))
            ->remember(ShopResourceType::Product, 'CAP_1', '/shop/p/winter-cap', 'website', 'de');
    }

    public function testAnOccupiedAddressIsLeftAlone(): void
    {
        $routes = $this->createMock(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willReturnCallback(
            static fn (array $filters): ?Route => isset($filters['slug'])
                // Die Adresse gehört bereits einer redaktionellen Seite.
                ? new Route('pages', 'uuid', 'de', '/shop/p/winter-cap', 'website')
                : null,
        );
        $routes->expects(self::never())->method('add');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        self::assertFalse(
            (new ShopRouteRegistrar($routes, $entityManager))
                ->remember(ShopResourceType::Product, 'CAP_1', '/shop/p/winter-cap', 'website', 'de'),
        );
    }

    public function testAFailingDatabaseDoesNotBreakThePage(): void
    {
        $routes = $this->createStub(RouteRepositoryInterface::class);
        $routes->method('findOneBy')->willThrowException(new \RuntimeException('Datenbank weg'));

        self::assertFalse(
            (new ShopRouteRegistrar($routes, $this->createStub(EntityManagerInterface::class)))
                ->remember(ShopResourceType::Product, 'CAP_1', '/shop/p/winter-cap', 'website', 'de'),
        );
    }
}
