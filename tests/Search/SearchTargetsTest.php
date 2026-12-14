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
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTargets;

/**
 * Prüft, dass die Index-Ziele aus der Channel-Zuordnung entstehen.
 */
#[CoversClass(SearchTargets::class)]
#[CoversClass(SearchTarget::class)]
final class SearchTargetsTest extends TestCase
{
    public function testEveryWebspaceLocalePairBecomesATarget(): void
    {
        $targets = $this->targets()->all();

        self::assertSame(
            ['website/de', 'website/en', 'shop/fr'],
            \array_map(static fn (SearchTarget $t): string => $t->describe(), $targets),
        );
        // Die Sylius-Sprache wandert mit: Der Indexer braucht sie für den
        // Aufruf der Shop-API, der Index für seinen Namen die von Sulu.
        self::assertSame('de_DE', $targets[0]->syliusLocale);
    }

    public function testSelectionNarrowsByWebspaceAndLocale(): void
    {
        $selected = $this->targets()->select('website', 'en');

        self::assertCount(1, $selected);
        self::assertSame('website/en', $selected[0]->describe());
    }

    public function testSelectionWithoutMatchNamesWhatExists(): void
    {
        // Ein leerer Lauf, der sich wie Erfolg anfühlt, ist der schlechtere
        // Ausgang: Dann glaubt man, der Index sei gebaut.
        $this->expectException(SearchIndexException::class);
        $this->expectExceptionMessage('website/de, website/en, shop/fr');

        $this->targets()->select('website', 'it');
    }

    public function testWithoutConfiguredWebspacesTheMessageSaysWhereToLook(): void
    {
        $this->expectException(SearchIndexException::class);
        $this->expectExceptionMessage('wsc_sulu_sylius_headless.channels');

        (new SearchTargets())->select();
    }

    private function targets(): SearchTargets
    {
        return new SearchTargets([
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE', 'en' => 'en_US'],
            ],
            'shop' => [
                'channel_code' => 'SHOP_FR',
                'locales' => ['fr' => 'fr_FR'],
            ],
        ]);
    }
}
