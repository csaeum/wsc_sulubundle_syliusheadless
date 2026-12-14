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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\HttpClient;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;

/**
 * Prüft die Kontextauflösung gegen den echten Shop.
 *
 * Die Unit-Tests arbeiten mit ausgedachten Channel-Antworten; hier wird gegen
 * den laufenden Testshop geprüft, dass `/channels` tatsächlich den Channel des
 * Hostnamens liefert und dass die Währung von dort stammt.
 *
 * Läuft nur mit gesetzter `SYLIUS_API_BASE_URL`.
 */
#[Group('smoke')]
#[CoversNothing]
final class ShopContextSmokeTest extends TestCase
{
    private ChannelProvider $channelProvider;

    protected function setUp(): void
    {
        $baseUrl = \getenv('SYLIUS_API_BASE_URL');

        if (!\is_string($baseUrl) || '' === $baseUrl) {
            self::markTestSkipped('SYLIUS_API_BASE_URL ist nicht gesetzt, kein erreichbarer Shop.');
        }

        $this->channelProvider = new ChannelProvider(
            new SyliusApiClient(
                HttpClient::create(['verify_peer' => false, 'verify_host' => false]),
                $baseUrl,
            ),
            new ArrayAdapter(),
        );
    }

    public function testShopNamesItsChannelAndCurrency(): void
    {
        $channel = $this->channelProvider->current();

        self::assertSame('FASHION_WEB', $channel->code, 'Der Hostname bestimmt den Channel.');
        self::assertSame('USD', $channel->baseCurrencyCode);
        self::assertSame('en_US', $channel->defaultLocaleCode);

        // Beide Sprachen sind am Channel freigegeben — de_DE seit #11.
        self::assertTrue($channel->supportsLocale('en_US'));
        self::assertTrue($channel->supportsLocale('de_DE'));
    }

    public function testResolvedContextCarriesTheShopCurrency(): void
    {
        $context = $this->resolver()->forWebspace('website', 'de');

        self::assertSame('FASHION_WEB', $context->channelCode);
        self::assertSame('de_DE', $context->localeCode);
        self::assertSame('USD', $context->currencyCode);
    }

    public function testLocaleOutsideTheChannelIsRefused(): void
    {
        // fr_FR ist im Testshop übersetzt, aber am Channel nicht freigegeben.
        // Die API würde das mit HTTP 200 und englischen Texten beantworten.
        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/fr_FR/');

        $this->resolver()->forWebspace('website', 'fr');
    }

    private function resolver(): ShopContextResolver
    {
        return new ShopContextResolver(
            [
                'website' => [
                    'channel_code' => 'FASHION_WEB',
                    'locales' => ['en' => 'en_US', 'de' => 'de_DE', 'fr' => 'fr_FR'],
                ],
            ],
            $this->channelProvider,
        );
    }
}
