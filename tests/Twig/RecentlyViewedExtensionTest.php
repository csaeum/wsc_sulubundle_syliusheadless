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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Twig\RecentlyViewedExtension;

#[CoversClass(RecentlyViewedExtension::class)]
final class RecentlyViewedExtensionTest extends TestCase
{
    public function testTheSettingsCarryTheEndpointLimitAndConsentCategory(): void
    {
        $settings = RecentlyViewedExtensionFactory::enabled()->settings();

        self::assertTrue($settings['enabled']);
        self::assertSame('/_wsc/recently-viewed', $settings['endpoint']);
        self::assertSame(12, $settings['limit']);
        self::assertSame('comfort', $settings['category']);
    }

    public function testWithoutTheMountedRouteTheFeatureStaysOffInsteadOfFailing(): void
    {
        $settings = RecentlyViewedExtensionFactory::enabled(withRoute: false)->settings();

        self::assertFalse($settings['enabled']);
        self::assertSame('', $settings['endpoint']);
    }

    public function testItCanBeSwitchedOff(): void
    {
        self::assertFalse(RecentlyViewedExtensionFactory::enabled(enabled: false)->settings()['enabled']);
    }
}
