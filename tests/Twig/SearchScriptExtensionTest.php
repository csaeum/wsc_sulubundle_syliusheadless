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
use WSC\SuluSyliusHeadlessBundle\Twig\SearchScriptExtension;

/**
 * Prüft, dass das Skript der Sofortsuche einmal je Anfrage ausgeliefert wird.
 */
#[CoversClass(SearchScriptExtension::class)]
final class SearchScriptExtensionTest extends TestCase
{
    public function testTheScriptIsNeededOnceAndThenNoMore(): void
    {
        $extension = new SearchScriptExtension();

        // Das Formular steht auf der Suchseite zweimal: im Kopf und im Inhalt.
        self::assertTrue($extension->needed());
        self::assertFalse($extension->needed());
        self::assertFalse($extension->needed());
    }

    public function testTheNextRequestGetsItsScriptAgain(): void
    {
        // In Betriebsarten, in denen der Container zwischen Anfragen stehen
        // bleibt, bekäme sonst nur die erste Seite ihr Skript.
        $extension = new SearchScriptExtension();

        $extension->needed();
        $extension->reset();

        self::assertTrue($extension->needed());
    }
}
