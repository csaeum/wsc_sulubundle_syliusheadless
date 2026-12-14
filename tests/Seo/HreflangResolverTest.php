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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Seo\HreflangResolver;
use WSC\SuluSyliusHeadlessBundle\Tests\ShopApiMock;

/**
 * Prüft die Alternativ-Adressen fürs `hreflang`-Attribut (#24): eine je
 * konfigurierter Sprache des Webspace, mit dem übersetzten Slug und dem
 * korrekten Sprachpräfix — und dass eine einzelne fehlkonfigurierte Sprache
 * nur ihren eigenen Eintrag kostet, nie die ganze Liste.
 */
#[CoversClass(HreflangResolver::class)]
final class HreflangResolverTest extends TestCase
{
    private const string HOST = 'sulu-bundles.ddev.site';

    /**
     * Wie im realen Testprojekt: `en` als Standardsprache ohne Präfix, `de`
     * mit `/de`.
     *
     * @var array<string, string>
     */
    private const array PREFIXES = ['en' => '', 'de' => '/de'];

    private ShopApiMock $shop;

    protected function setUp(): void
    {
        $this->shop = new ShopApiMock();
    }

    public function testProductAlternatesUseTheTranslatedSlugAndPrefixOfEachLanguage(): void
    {
        // Wie bei den Taxons in #23 belegt: Der Slug ist Teil der Übersetzung,
        // nicht des Produkts selbst — Deutsch und Englisch liefern hier
        // bewusst unterschiedliche Zeichenketten.
        $this->onProduct('cap', ['en' => 'cap', 'de' => 'muetze']);

        $resolver = $this->resolver();

        self::assertSame([
            ['locale' => 'en', 'url' => 'https://sulu-bundles.ddev.site/p/cap'],
            ['locale' => 'de', 'url' => 'https://sulu-bundles.ddev.site/de/p/muetze'],
        ], $resolver->forProduct('cap', 'website', self::HOST, 'https'));
    }

    public function testTaxonAlternatesUseTheTranslatedSlugAndPrefixOfEachLanguage(): void
    {
        $this->onTaxon('t_shirts', ['en' => 'category/t-shirts', 'de' => 't-shirts']);

        $resolver = $this->resolver();

        self::assertSame([
            ['locale' => 'en', 'url' => 'https://sulu-bundles.ddev.site/k/category/t-shirts'],
            ['locale' => 'de', 'url' => 'https://sulu-bundles.ddev.site/de/k/t-shirts'],
        ], $resolver->forTaxon('t_shirts', 'website', self::HOST, 'https'));
    }

    public function testAWebspaceWithoutAMatchingPortalYieldsNoAlternates(): void
    {
        $this->onProduct('cap', ['en' => 'cap', 'de' => 'cap']);

        $resolver = $this->resolver(prefixes: []);

        self::assertSame([], $resolver->forProduct('cap', 'website', self::HOST, 'https'));
    }

    public function testALanguageTheChannelDoesNotSupportIsSkippedWithoutBreakingTheOthers(): void
    {
        $this->onProduct('cap', ['en' => 'cap', 'de' => 'cap']);

        // "fr" ist in der Bundle-Konfiguration einer Sylius-Locale zugeordnet,
        // die der Test-Channel nicht freigibt (der Mock kennt nur en_US und
        // de_DE) — genau die Fehlkonfiguration, die ShopContextResolver
        // meldet. Für eine SEO-Zusatzangabe darf sie nur diesen einen Eintrag
        // kosten, nicht die ganze Seite.
        $resolver = $this->resolver(
            locales: ['en' => 'en_US', 'de' => 'de_DE', 'fr' => 'fr_FR'],
            prefixes: ['en' => '', 'de' => '/de', 'fr' => '/fr'],
        );

        self::assertSame([
            ['locale' => 'en', 'url' => 'https://sulu-bundles.ddev.site/p/cap'],
            ['locale' => 'de', 'url' => 'https://sulu-bundles.ddev.site/de/p/cap'],
        ], $resolver->forProduct('cap', 'website', self::HOST, 'https'));
    }

    /**
     * @param array<string, string> $slugPerSuluLocale
     */
    private function onProduct(string $code, array $slugPerSuluLocale): void
    {
        $this->shop->onPath('products/' . $code, function (string $url) use ($code, $slugPerSuluLocale): MockResponse {
            $locale = $this->localeFromQuery($url);
            $slug = $slugPerSuluLocale[$this->suluLocaleFor($locale)] ?? $code;

            return $this->shop->item(['code' => $code, 'name' => $code, 'slug' => $slug]);
        });
    }

    /**
     * @param array<string, string> $slugPerSuluLocale
     */
    private function onTaxon(string $code, array $slugPerSuluLocale): void
    {
        $this->shop->onPath('taxons/' . $code, function (string $url) use ($code, $slugPerSuluLocale): MockResponse {
            $locale = $this->localeFromQuery($url);
            $slug = $slugPerSuluLocale[$this->suluLocaleFor($locale)] ?? $code;

            return $this->shop->item(['code' => $code, 'name' => $code, 'slug' => $slug]);
        });
    }

    private function localeFromQuery(string $url): ?string
    {
        $query = [];
        \parse_str((string) \parse_url($url, \PHP_URL_QUERY), $query);

        return \is_string($query['localeCode'] ?? null) ? $query['localeCode'] : null;
    }

    /**
     * Kehrt die feste Sulu-zu-Sylius-Zuordnung dieses Tests um, damit die
     * Mock-Antwort anhand der angefragten Sylius-Locale weiss, welchen Slug
     * sie liefern soll.
     */
    private function suluLocaleFor(?string $syliusLocale): string
    {
        return match ($syliusLocale) {
            'de_DE' => 'de',
            'fr_FR' => 'fr',
            default => 'en',
        };
    }

    /**
     * @param array<string, string> $locales  Sulu-Locale => Sylius-Locale
     * @param array<string, string> $prefixes Sulu-Locale => Adresspräfix, wie Sulus Portal es lieferte
     */
    private function resolver(
        array $locales = ['en' => 'en_US', 'de' => 'de_DE'],
        array $prefixes = self::PREFIXES,
    ): HreflangResolver {
        $channels = [
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => $locales,
                'routes' => [
                    'product' => \array_fill_keys(\array_keys($locales), 'p'),
                    'category' => \array_fill_keys(\array_keys($locales), 'k'),
                ],
            ],
        ];
        $routeConfig = new ShopRouteConfig($channels);

        $catalog = new CachedCatalogClient(
            new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL),
            new ArrayAdapter(),
        );

        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('findUrlByResourceLocator')->willReturnCallback(
            function (
                ?string $resourceLocator,
                ?string $environment,
                string $locale,
                ?string $webspaceKey,
                ?string $requestedHost,
                ?string $scheme,
            ) use ($prefixes): ?string {
                if (self::HOST !== $requestedHost || !isset($prefixes[$locale])) {
                    return null;
                }

                return $scheme . '://' . self::HOST . $prefixes[$locale] . $resourceLocator;
            },
        );

        return new HreflangResolver(
            $routeConfig,
            new ShopContextResolver(
                $channels,
                new ChannelProvider(new SyliusApiClient($this->shop->httpClient(), ShopApiMock::BASE_URL), new ArrayAdapter()),
            ),
            new ShopAbsoluteUrlResolver($webspaceManager, new ShopPathParser($routeConfig)),
            new ProductRepository($catalog, new ProductMapper()),
            new TaxonRepository($catalog, new TaxonMapper()),
        );
    }
}
