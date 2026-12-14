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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Sitemap;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\PortalInformation;
use Sulu\Component\Webspace\Webspace;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Sitemap\SitemapWebspaceResolver;

/**
 * Prüft, wie ein angefragter Host auf Webspace und Sprachen abgebildet wird (#23).
 */
#[CoversClass(SitemapWebspaceResolver::class)]
final class SitemapWebspaceResolverTest extends TestCase
{
    public function testAMatchedWebspaceYieldsOneTupleForEachConfiguredLocale(): void
    {
        $resolver = $this->resolver(
            portalWebspaceKeys: ['website'],
            channels: [
                'website' => [
                    'channel_code' => 'FASHION_WEB',
                    'locales' => ['de' => 'de_DE', 'en' => 'en_US'],
                ],
            ],
        );

        $tuples = $resolver->resolve('sulu-bundles.ddev.site');

        self::assertSame([
            ['webspaceKey' => 'website', 'suluLocale' => 'de'],
            ['webspaceKey' => 'website', 'suluLocale' => 'en'],
        ], $tuples);
    }

    public function testAHostMatchingNoKnownWebspaceYieldsNothing(): void
    {
        // Sulu findet zum Host ein Portal, aber es gehört keinem Webspace,
        // den dieses Bundle kennt — ein fremder Webspace auf demselben Server.
        $resolver = $this->resolver(
            portalWebspaceKeys: ['other'],
            channels: [
                'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE']],
            ],
        );

        self::assertSame([], $resolver->resolve('fremd.example.com'));
    }

    public function testAHostWithoutAnyMatchingPortalYieldsNothing(): void
    {
        $resolver = $this->resolver(portalWebspaceKeys: [], channels: [
            'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE']],
        ]);

        self::assertSame([], $resolver->resolve('unbekannt.example.com'));
    }

    public function testTheSameWebspaceIsNeverListedTwice(): void
    {
        // Mehrere Portal-Treffer für denselben Webspace (etwa je Sprache) —
        // die Sprachen kommen trotzdem nur einmal aus der Konfiguration.
        $resolver = $this->resolver(
            portalWebspaceKeys: ['website', 'website'],
            channels: [
                'website' => ['channel_code' => 'FASHION_WEB', 'locales' => ['de' => 'de_DE']],
            ],
        );

        self::assertSame(
            [['webspaceKey' => 'website', 'suluLocale' => 'de']],
            $resolver->resolve('sulu-bundles.ddev.site'),
        );
    }

    /**
     * @param list<string>                        $portalWebspaceKeys
     * @param array<string, array<string, mixed>>  $channels
     */
    private function resolver(array $portalWebspaceKeys, array $channels): SitemapWebspaceResolver
    {
        $portalInformations = \array_map(
            static function (string $webspaceKey): PortalInformation {
                $webspace = new Webspace();
                $webspace->setKey($webspaceKey);

                return new PortalInformation(1, $webspace);
            },
            $portalWebspaceKeys,
        );

        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('findPortalInformationsByHostIncludingSubdomains')->willReturn($portalInformations);

        return new SitemapWebspaceResolver($webspaceManager, new ShopRouteConfig($channels), 'test');
    }
}
