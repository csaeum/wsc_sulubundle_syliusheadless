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
use WSC\SuluSyliusHeadlessBundle\Search\WebhookSignature;

/**
 * Prüft die Absicherung der Änderungsmeldungen.
 */
#[CoversClass(WebhookSignature::class)]
final class WebhookSignatureTest extends TestCase
{
    private const string SECRET = 'geheim';

    private const string PAYLOAD = '{"updated":["Winter_Cap"]}';

    private const int NOW = 1_800_000_000;

    public function testAValidSignaturePasses(): void
    {
        $signature = new WebhookSignature(self::SECRET);

        self::assertTrue($signature->verify(
            self::PAYLOAD,
            $signature->sign(self::PAYLOAD, self::NOW),
            (string) self::NOW,
            self::NOW,
        ));
    }

    public function testAChangedPayloadFails(): void
    {
        $signature = new WebhookSignature(self::SECRET);
        $valid = $signature->sign(self::PAYLOAD, self::NOW);

        self::assertFalse($signature->verify('{"updated":["Etwas_Anderes"]}', $valid, (string) self::NOW, self::NOW));
    }

    public function testAnotherSecretFails(): void
    {
        $foreign = (new WebhookSignature('anderes'))->sign(self::PAYLOAD, self::NOW);

        self::assertFalse(
            (new WebhookSignature(self::SECRET))->verify(self::PAYLOAD, $foreign, (string) self::NOW, self::NOW),
        );
    }

    public function testAnOldSignatureFails(): void
    {
        // Der Zeitstempel steckt in der Signatur, damit eine abgefangene
        // Meldung nicht beliebig oft erneut eingespielt werden kann.
        $signature = new WebhookSignature(self::SECRET, tolerance: 300);
        $old = self::NOW - 600;

        self::assertFalse($signature->verify(
            self::PAYLOAD,
            $signature->sign(self::PAYLOAD, $old),
            (string) $old,
            self::NOW,
        ));
    }

    public function testATimestampFromTheFutureFails(): void
    {
        $signature = new WebhookSignature(self::SECRET, tolerance: 300);
        $future = self::NOW + 600;

        self::assertFalse($signature->verify(
            self::PAYLOAD,
            $signature->sign(self::PAYLOAD, $future),
            (string) $future,
            self::NOW,
        ));
    }

    public function testWithoutASecretNothingPasses(): void
    {
        // Ohne Geheimnis ist der Empfang aus — nicht offen.
        $signature = new WebhookSignature(null);

        self::assertFalse($signature->isConfigured());
        self::assertFalse($signature->verify(self::PAYLOAD, 'egal', (string) self::NOW, self::NOW));
    }

    public function testMissingHeadersFail(): void
    {
        $signature = new WebhookSignature(self::SECRET);

        self::assertFalse($signature->verify(self::PAYLOAD, null, (string) self::NOW, self::NOW));
        self::assertFalse($signature->verify(self::PAYLOAD, 'abc', null, self::NOW));
        self::assertFalse($signature->verify(self::PAYLOAD, 'abc', 'keine-zahl', self::NOW));
    }
}
