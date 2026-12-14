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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;

/**
 * Prüft die Namensbildung — vor allem die Normalisierung.
 *
 * OpenSearch lehnt Grossbuchstaben in Indexnamen ab. Ein Webspace-Schlüssel
 * wie `Shop-DE` würde sonst zu einer Fehlermeldung führen, die auf den Namen
 * zeigt und nicht auf dessen Herkunft.
 */
#[CoversClass(IndexNames::class)]
final class IndexNamesTest extends TestCase
{
    public function testAliasCarriesWebspaceAndLocale(): void
    {
        self::assertSame('wsc_search_website_de', (new IndexNames())->alias('website', 'de'));
    }

    public function testNamesAreLowercasedAndStrippedOfForbiddenCharacters(): void
    {
        $names = new IndexNames();

        self::assertSame('wsc_search_shop_de_de_at', $names->alias('Shop-DE', 'de-AT'));
    }

    public function testVersionedIndexCarriesATimestamp(): void
    {
        $names = new IndexNames();
        $at = new \DateTimeImmutable('2026-09-17 12:04:05');

        self::assertSame('wsc_search_website_de_20260917120405', $names->versioned('website', 'de', $at));
    }

    public function testPatternMatchesEveryVersionOfTheAlias(): void
    {
        $names = new IndexNames();

        self::assertSame('wsc_search_website_de_*', $names->pattern('website', 'de'));
    }

    public function testPrefixKeepsInstallationsApart(): void
    {
        // Zwei Installationen an einem OpenSearch würden sich sonst die
        // Aliase gegenseitig überschreiben.
        self::assertSame('kunde_a_website_de', (new IndexNames('Kunde-A'))->alias('website', 'de'));
    }
}
