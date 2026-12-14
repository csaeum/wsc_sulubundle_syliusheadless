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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Context;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use WSC\SuluSyliusHeadlessBundle\Context\ShopAvailability;

/**
 * Prüft den Merker, der eine leere Stelle von einer gestörten unterscheidet.
 */
#[CoversClass(ShopAvailability::class)]
final class ShopAvailabilityTest extends TestCase
{
    public function testWithoutAnythingReportedTheShopCountsAsAvailable(): void
    {
        self::assertTrue((new ShopAvailability())->isAvailable());
    }

    public function testAReportedOutageIsLoggedOnlyOnce(): void
    {
        // Bei einem Ausfall wäre eine Seite mit zehn Shop-Blöcken sonst zehn
        // Zeilen im Protokoll — und die elfte Störung fiele niemandem auf.
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };

        $availability = new ShopAvailability($logger);
        $availability->markUnavailable('erste Störung');
        $availability->markUnavailable('zweite Störung');

        self::assertFalse($availability->isAvailable());
        self::assertCount(1, $logger->lines);
    }

    public function testTheNextRequestStartsAvailableAgain(): void
    {
        // In Betriebsarten mit stehendem Container wäre der Shop sonst bis zum
        // Neustart „kaputt".
        $availability = new ShopAvailability();
        $availability->markUnavailable('Störung');
        $availability->reset();

        self::assertTrue($availability->isAvailable());
    }
}
