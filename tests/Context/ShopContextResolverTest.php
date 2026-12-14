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
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Webspace;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelInfo;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopUnavailableException;

/**
 * Prüft die Auflösung des Shop-Kontexts.
 *
 * Der Schwerpunkt liegt auf den Fehlerfällen: Eine falsche Zuordnung liefert
 * keine Fehlermeldung vom Shop, sondern plausibel aussehende falsche Preise.
 * Genau deshalb muss sie hier scheitern.
 */
#[CoversClass(ShopContextResolver::class)]
#[CoversClass(ChannelProvider::class)]
#[CoversClass(ChannelInfo::class)]
final class ShopContextResolverTest extends TestCase
{
    private int $apiCalls = 0;

    protected function setUp(): void
    {
        $this->apiCalls = 0;
    }

    public function testWebspaceAndLocaleBecomeTheShopContext(): void
    {
        $context = $this->createResolver()->forWebspace('website', 'de');

        self::assertSame('FASHION_WEB', $context->channelCode);
        self::assertSame('de_DE', $context->localeCode);
    }

    public function testCurrencyComesFromTheShopNotFromTheConfiguration(): void
    {
        // Die Konfiguration nennt keine Währung — sie steht nirgends im Bundle.
        $context = $this->createResolver(channelPayload: $this->channel(baseCurrency: 'EUR'))
            ->forWebspace('website', 'en');

        self::assertSame('EUR', $context->currencyCode);
    }

    public function testUnknownWebspaceNamesTheConfiguredOnes(): void
    {
        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/"magazin".*"website"/s');

        $this->createResolver()->forWebspace('magazin', 'de');
    }

    public function testUnmappedLocaleNamesTheExistingMappings(): void
    {
        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/"fr".*"en", "de"/s');

        $this->createResolver()->forWebspace('website', 'fr');
    }

    public function testMismatchedChannelIsRefusedWithBothCodes(): void
    {
        // Der klassische Fall: api.base_url zeigt auf den Host eines anderen
        // Channels. Ohne diese Prüfung kämen dessen Preise heraus.
        $resolver = $this->createResolver(channelPayload: $this->channel(code: 'WEB_EUR', baseCurrency: 'EUR'));

        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/FASHION_WEB.*WEB_EUR/s');

        $resolver->forWebspace('website', 'en');
    }

    public function testLocaleNotReleasedByTheChannelIsRefused(): void
    {
        // Der Fall aus #11: Die Übersetzung liegt vor, der Channel gibt sie
        // nicht frei, und die API antwortet trotzdem mit HTTP 200.
        $resolver = $this->createResolver(channelPayload: $this->channel(locales: ['en_US']));

        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/de_DE.*freigegeben/s');

        $resolver->forWebspace('website', 'de');
    }

    public function testShopWithoutAChannelFailsWithAReadableMessage(): void
    {
        $resolver = $this->createResolver(channelPayload: ['hydra:totalItems' => 0, 'hydra:member' => []]);

        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/nennt keinen Channel/');

        $resolver->forWebspace('website', 'en');
    }

    public function testUnmatchedHostnameIsReportedAsConfigurationProblem(): void
    {
        $resolver = $this->createResolver(
            responseFactory: static fn (): MockResponse => new MockResponse(
                \json_encode(['hydra:description' => 'sylius_api_channel not found'], \JSON_THROW_ON_ERROR),
                ['http_code' => 500],
            ),
        );

        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/Hostname/');

        $resolver->forWebspace('website', 'en');
    }

    public function testGenuineServerErrorBecomesAnOutage(): void
    {
        // Eine Störung des Shops darf nicht als Fehlkonfiguration erscheinen —
        // sonst sucht man an der falschen Stelle. Sie ist ein **Ausfall**, und
        // daraus wird auf der Seite ein 503 statt eines 404 (#20).
        $resolver = $this->createResolver(
            responseFactory: static fn (): MockResponse => new MockResponse('', ['http_code' => 503]),
        );

        $this->expectException(ShopUnavailableException::class);

        $resolver->forWebspace('website', 'en');
    }

    public function testAnUnreachableShopIsAnOutage(): void
    {
        // Keine Antwort überhaupt — der zweite Weg, auf dem ein Ausfall
        // ankommt. Vorher endete er in einem 500 auf jeder Shop-Seite.
        $resolver = $this->createResolver(
            responseFactory: static fn (): MockResponse => throw new TransportException('Failed to connect'),
        );

        $this->expectException(ShopUnavailableException::class);

        $resolver->forWebspace('website', 'en');
    }

    public function testAMissingChannelEndpointIsAnOutageAndNotAMissingPage(): void
    {
        // Der Fall, der vor #20 am teuersten war: Ein gestoppter Shop
        // antwortete mit 404, und daraus wurde „der Shop kennt dieses Produkt
        // nicht mehr" — mit einem 404 für jede Produktseite.
        $resolver = $this->createResolver(
            responseFactory: static fn (): MockResponse => new MockResponse('', ['http_code' => 404]),
        );

        $this->expectException(ShopUnavailableException::class);

        $resolver->forWebspace('website', 'en');
    }

    public function testChannelIsFetchedOnlyOnce(): void
    {
        $resolver = $this->createResolver();

        $resolver->forWebspace('website', 'en');
        $resolver->forWebspace('website', 'de');

        self::assertSame(1, $this->apiCalls, 'Der Channel ändert sich innerhalb einer Anfrage nicht.');
    }

    public function testResolveUsesWebspaceAndLocaleOfTheRequest(): void
    {
        $webspace = new Webspace();
        $webspace->setKey('website');

        $localization = new Localization('de');

        // Ein Stub, kein Mock: Geprüft wird das Ergebnis, nicht ob Sulu
        // aufgerufen wurde.
        $analyzer = $this->createStub(RequestAnalyzerInterface::class);
        $analyzer->method('getWebspace')->willReturn($webspace);
        $analyzer->method('getCurrentLocalization')->willReturn($localization);

        $context = $this->createResolver(requestAnalyzer: $analyzer)->resolve();

        self::assertSame('de_DE', $context->localeCode);
    }

    public function testResolveWithoutWebspacePointsToTheExplicitWay(): void
    {
        // Sulu-Admin und Konsole: Dort gehört kein Webspace zur Anfrage.
        $this->expectException(ShopContextException::class);
        $this->expectExceptionMessageMatches('/forWebspace/');

        $this->createResolver()->resolve();
    }

    public function testAnOutageIsAttemptedOnlyOncePerRequest(): void
    {
        // #63: Bei einem hängenden Shop kostet jeder Versuch die volle Wartezeit.
        // Mehrere Shop-Blöcke einer Seite dürfen sie nicht mehrfach abwarten.
        $resolver = $this->createResolver(
            responseFactory: static fn (): MockResponse => new MockResponse('', ['http_code' => 503]),
        );

        $outages = 0;
        for ($block = 1; $block <= 3; ++$block) {
            try {
                $resolver->forWebspace('website', 'en');
            } catch (ShopUnavailableException) {
                ++$outages;
            }
        }

        self::assertSame(3, $outages, 'Der Ausfall muss bei jedem Block ankommen.');
        self::assertSame(1, $this->apiCalls, 'Drei Blöcke dürfen nur einen Versuch gegen den toten Shop auslösen.');
    }

    public function testAnOutageIsForgottenAfterReset(): void
    {
        $channels = $this->failingThenWorkingChannels();
        $provider = $channels['provider'];

        $outage = false;
        try {
            $provider->current();
        } catch (ShopUnavailableException) {
            $outage = true;
        }

        self::assertTrue($outage, 'Der erste Aufruf trifft den Ausfall.');
        $provider->reset();

        self::assertSame('FASHION_WEB', $provider->current()->code);
        self::assertSame(2, $this->apiCalls, 'Nach reset() wird wieder gefragt, eine überstandene Störung bleibt nicht kleben.');
    }

    public function testAConfigurationProblemIsNotRememberedAsAnOutage(): void
    {
        // Eine Fehlkonfiguration kostet keine Wartezeit und braucht keinen Merker.
        $resolver = $this->createResolver(
            channelPayload: ['hydra:totalItems' => 0, 'hydra:member' => []],
        );

        $problems = 0;
        for ($block = 1; $block <= 2; ++$block) {
            try {
                $resolver->forWebspace('website', 'en');
            } catch (ShopContextException) {
                ++$problems;
            }
        }

        self::assertSame(2, $problems, 'Ohne Channel scheitert jeder Aufruf mit der Meldung der Fehlkonfiguration.');
        self::assertSame(2, $this->apiCalls, 'Die Fehlkonfiguration wird nicht als Ausfall gemerkt: jeder Aufruf fragt neu und bekommt dieselbe Meldung.');
    }

    /**
     * @return array{provider: ChannelProvider}
     */
    private function failingThenWorkingChannels(): array
    {
        $payload = ['hydra:totalItems' => 1, 'hydra:member' => [$this->channelMember()]];
        $httpClient = new MockHttpClient(function () use ($payload): MockResponse {
            ++$this->apiCalls;

            return 1 === $this->apiCalls
                ? new MockResponse('', ['http_code' => 503])
                : new MockResponse(\json_encode($payload, \JSON_THROW_ON_ERROR));
        });

        return ['provider' => new ChannelProvider(
            new SyliusApiClient($httpClient, 'https://shop.example.com/api/v2/shop'),
            new ArrayAdapter(),
        )];
    }

    /**
     * @param array<string, mixed>|null $channelPayload
     */
    private function createResolver(
        ?array $channelPayload = null,
        ?\Closure $responseFactory = null,
        ?RequestAnalyzerInterface $requestAnalyzer = null,
    ): ShopContextResolver {
        $payload = $channelPayload ?? ['hydra:totalItems' => 1, 'hydra:member' => [$this->channelMember()]];

        $httpClient = new MockHttpClient(function () use ($payload, $responseFactory): MockResponse {
            ++$this->apiCalls;

            if (null !== $responseFactory) {
                return $responseFactory();
            }

            return new MockResponse(\json_encode($payload, \JSON_THROW_ON_ERROR));
        });

        return new ShopContextResolver(
            [
                'website' => [
                    'channel_code' => 'FASHION_WEB',
                    'locales' => ['en' => 'en_US', 'de' => 'de_DE'],
                ],
            ],
            new ChannelProvider(
                new SyliusApiClient($httpClient, 'https://shop.example.com/api/v2/shop'),
                new ArrayAdapter(),
            ),
            $requestAnalyzer,
        );
    }

    /**
     * Eine Sammelantwort mit genau einem Channel — so, wie die Shop-API sie für
     * den angefragten Hostnamen liefert.
     *
     * @param list<string> $locales
     *
     * @return array<string, mixed>
     */
    private function channel(
        string $code = 'FASHION_WEB',
        string $baseCurrency = 'USD',
        array $locales = ['en_US', 'de_DE'],
    ): array {
        return [
            'hydra:totalItems' => 1,
            'hydra:member' => [$this->channelMember($code, $baseCurrency, $locales)],
        ];
    }

    /**
     * @param list<string> $locales
     *
     * @return array<string, mixed>
     */
    private function channelMember(
        string $code = 'FASHION_WEB',
        string $baseCurrency = 'USD',
        array $locales = ['en_US', 'de_DE'],
    ): array {
        return [
            '@id' => '/api/v2/shop/channels/' . $code,
            'code' => $code,
            'baseCurrency' => '/api/v2/shop/currencies/' . $baseCurrency,
            'defaultLocale' => '/api/v2/shop/locales/' . ($locales[0] ?? 'en_US'),
            'locales' => \array_map(static fn (string $l): string => '/api/v2/shop/locales/' . $l, $locales),
        ];
    }
}
