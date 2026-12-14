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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Tracking;

use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Tracking\ShopTransition;

final class ShopTransitionTest extends TestCase
{
    private const TARGET = 'https://shop.example.eu/wsc/handover?key=abc';

    public function testWithoutWalkerBundleTheAddressStaysTheSame(): void
    {
        self::assertSame(self::TARGET, (new ShopTransition())->through(self::TARGET));
    }

    public function testAddressGoesThroughTheTransitionOfTheWalkerBundle(): void
    {
        $walker = new class () {
            public function linkTo(string $target): string
            {
                return '/shop-uebergang?ziel=' . \rawurlencode($target);
            }
        };

        self::assertSame(
            '/shop-uebergang?ziel=' . \rawurlencode(self::TARGET),
            (new ShopTransition($walker))->through(self::TARGET),
        );
    }

    public function testAFailingWalkerBundleNeverBreaksTheCheckout(): void
    {
        $walker = new class () {
            public function linkTo(string $target): string
            {
                throw new \RuntimeException('boom');
            }
        };

        self::assertSame(self::TARGET, (new ShopTransition($walker))->through(self::TARGET));
    }

    public function testAnObjectWithoutTheFunctionLeavesTheAddressAlone(): void
    {
        self::assertSame(self::TARGET, (new ShopTransition(new \stdClass()))->through(self::TARGET));
    }
}
