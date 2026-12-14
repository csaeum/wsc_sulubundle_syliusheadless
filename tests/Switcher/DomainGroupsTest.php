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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Switcher;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Manager\WebspaceCollection;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\Webspace;
use WSC\SuluSyliusHeadlessBundle\Switcher\DomainGroups;

/**
 * Prüft, welche Ziele der Switcher anbietet (#32): nur andere, nur aktive,
 * nur solche, die in Sulu wirklich existieren.
 */
#[CoversClass(DomainGroups::class)]
final class DomainGroupsTest extends TestCase
{
    private const array GROUPS = [
        'dach' => ['entries' => [
            'de' => ['webspace' => 'shop_de', 'locale' => 'de', 'channel_code' => 'DE_WEB', 'country' => 'DE', 'label' => 'Deutschland'],
            'at' => ['webspace' => 'shop_at', 'locale' => 'de', 'channel_code' => 'AT_WEB', 'country' => 'AT'],
            'ch' => ['webspace' => 'shop_ch', 'locale' => 'de', 'channel_code' => 'CH_WEB', 'country' => 'CH', 'enabled' => false],
            'xx' => ['webspace' => 'shop_gone', 'locale' => 'de', 'channel_code' => 'XX_WEB'],
            'nl' => ['webspace' => 'shop_at', 'locale' => 'nl', 'channel_code' => 'AT_WEB'],
        ]],
        'world' => ['entries' => [
            'com' => ['webspace' => 'shop_com', 'locale' => 'en', 'channel_code' => 'COM_WEB'],
        ]],
    ];

    private function domainGroups(): DomainGroups
    {
        $webspaces = ['shop_de' => ['de'], 'shop_at' => ['de'], 'shop_ch' => ['de'], 'shop_com' => ['en']];
        $built = [];

        foreach ($webspaces as $key => $locales) {
            $webspace = new Webspace();
            $webspace->setKey($key);

            foreach ($locales as $locale) {
                $localization = new Localization();
                $localization->setLanguage($locale);
                $webspace->addLocalization($localization);
            }

            $built[$key] = $webspace;
        }

        $collection = new WebspaceCollection($built);

        $manager = $this->createStub(WebspaceManagerInterface::class);
        $manager->method('getWebspaceCollection')->willReturn($collection);

        return new DomainGroups(self::GROUPS, $manager);
    }

    public function testTheCurrentEntryIsNotOfferedAndInactiveOnesAreSkipped(): void
    {
        $alternatives = $this->domainGroups()->alternatives('shop_de', 'de');

        // at: aktiv. ch: stillgelegt. xx: Webspace unbekannt. nl: Sprache fehlt im Webspace.
        self::assertSame(['at'], \array_map(static fn ($e) => $e->id, $alternatives));
    }

    public function testAGroupOnlyOffersItsOwnMembers(): void
    {
        $groups = $this->domainGroups();

        self::assertSame([], $groups->alternatives('shop_com', 'en'));
        self::assertSame(['de'], \array_map(static fn ($e) => $e->id, $groups->alternatives('shop_at', 'de')));
    }

    public function testNothingIsOfferedForAnUnlistedCombination(): void
    {
        self::assertSame([], $this->domainGroups()->alternatives('website', 'de'));
        self::assertNull($this->domainGroups()->current('website', 'de'));
    }

    public function testAnEntryCarriesItsDisplayName(): void
    {
        $groups = $this->domainGroups();

        self::assertSame('Deutschland', $groups->current('shop_de', 'de')?->displayName());
        self::assertSame('AT', $groups->current('shop_at', 'de')?->displayName());
        self::assertSame('xx', $groups->current('shop_gone', 'de')?->displayName());
    }

    public function testAnEmptyConfigurationOffersNothing(): void
    {
        $manager = $this->createStub(WebspaceManagerInterface::class);

        self::assertSame([], (new DomainGroups([], $manager))->alternatives('shop_de', 'de'));
    }
}
