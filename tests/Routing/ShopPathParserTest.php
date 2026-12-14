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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Routing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;

/**
 * Prüft das Zerlegen und Zusammensetzen der Shop-Adressen.
 *
 * Diese Klasse entscheidet als erste und billigste Stufe, ob das Bundle
 * überhaupt zuständig ist — ohne Datenbank und ohne Shop. Was sie fälschlich
 * annimmt, kostet später eine Anfrage; was sie fälschlich ablehnt, macht eine
 * Seite unerreichbar.
 */
#[CoversClass(ShopPathParser::class)]
#[CoversClass(ShopRouteConfig::class)]
final class ShopPathParserTest extends TestCase
{
    private ShopPathParser $parser;

    protected function setUp(): void
    {
        $this->parser = new ShopPathParser(new ShopRouteConfig([
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE', 'en' => 'en_US'],
                'routes' => [
                    'product' => ['de' => 'p', 'en' => 'p'],
                    'category' => ['de' => 'k', 'en' => 'c'],
                    'search' => ['de' => 'suche'],
                ],
            ],
        ]));
    }

    public function testAProductAddressStartsWithItsMarker(): void
    {
        $path = $this->parser->parse('/p/winter-cap', 'website', 'de');

        self::assertNotNull($path);
        self::assertSame(ShopResourceType::Product, $path->type);
        self::assertSame('winter-cap', $path->slug);
    }

    public function testCategorySlugKeepsItsLevels(): void
    {
        $path = $this->parser->parse('/k/t-shirts/men', 'website', 'de');

        self::assertNotNull($path);

        // Der hierarchische Slug bleibt unangetastet: Genau so erwartet ihn
        // der Shop bei `taxons-by-slug`.
        self::assertSame('t-shirts/men', $path->slug);
        self::assertSame(ShopResourceType::Taxon, $path->type);
    }

    public function testTheCategoryMarkerDependsOnTheLanguage(): void
    {
        self::assertNotNull($this->parser->parse('/k/caps', 'website', 'de'));
        self::assertNotNull($this->parser->parse('/c/caps', 'website', 'en'));

        // Der fremdsprachige Marker ist kein Marker — sonst wäre dieselbe Ware
        // in jeder Sprache doppelt erreichbar.
        self::assertNull($this->parser->parse('/k/caps', 'website', 'en'));
        self::assertNull($this->parser->parse('/c/caps', 'website', 'de'));
    }

    public function testAMarkerCountsOnlyAtTheBeginning(): void
    {
        // Sonst wäre dieselbe Ware unter jeder beliebigen Seite noch einmal
        // erreichbar — /impressum/p/winter-cap ist kein Produkt.
        self::assertNull($this->parser->parse('/impressum/p/winter-cap', 'website', 'de'));
        self::assertNull($this->parser->parse('/shop/k/t-shirts/men', 'website', 'de'));
    }

    public function testAPathWithoutAMarkerIsNoneOfOurBusiness(): void
    {
        foreach (['/impressum', '/', '/agb', '/caps/winter', '/shop-chris/eben2'] as $path) {
            self::assertNull($this->parser->parse($path, 'website', 'de'), $path);
        }
    }

    public function testAMarkerWithoutSlugIsHalfAnAddress(): void
    {
        self::assertNull($this->parser->parse('/p', 'website', 'de'));
        self::assertNull($this->parser->parse('/p/', 'website', 'de'));
    }

    public function testAnUnconfiguredWebspaceFallsBackToTheDefaults(): void
    {
        $path = $this->parser->parse('/p/winter-cap', 'unbekannt', 'de');

        self::assertNotNull($path);
        self::assertSame(ShopResourceType::Product, $path->type);

        // Ohne Konfiguration gilt die englische Kurzform, nicht die deutsche.
        self::assertNull($this->parser->parse('/k/caps', 'unbekannt', 'de'));
        self::assertNotNull($this->parser->parse('/c/caps', 'unbekannt', 'de'));
    }

    public function testBuildIsTheReverseOfParse(): void
    {
        $built = $this->parser->build('website', 'de', ShopResourceType::Taxon, 't-shirts/men');

        self::assertSame('/k/t-shirts/men', $built);

        $path = $this->parser->parse($built, 'website', 'de');

        self::assertNotNull($path);
        self::assertSame('t-shirts/men', $path->slug);
    }

    public function testAVariantSharesTheProductMarker(): void
    {
        // Eine Ausführung hat keine eigene Adressart (#21) — ihre Adresse liegt
        // unter demselben Marker wie die ihres Produkts.
        self::assertSame(
            '/p/beach-bonfire-beauty-s-petite',
            $this->parser->build('website', 'de', ShopResourceType::Variant, 'beach-bonfire-beauty-s-petite'),
        );

        // Ohne bereits gemerkte Adresse lässt sich einem Segment allein nicht
        // ansehen, ob es einen Produkt- oder einen Variantenslug meint — das
        // Auflösen gegen den Shop (ShopRouteLoader) versucht deshalb immer
        // den Produktweg.
        $path = $this->parser->parse('/p/beach-bonfire-beauty-s-petite', 'website', 'de');

        self::assertNotNull($path);
        self::assertSame(ShopResourceType::Product, $path->type);
    }

    public function testAProductHasOneAddressRegardlessOfItsCategories(): void
    {
        self::assertSame(
            '/p/winter-cap',
            $this->parser->build('website', 'de', ShopResourceType::Product, 'winter-cap'),
        );
    }

    public function testTheSearchPageIsRecognisedByItsWholeSlug(): void
    {
        // Kein Marker-Segment: Die Suche ist eine einzelne Seite, keine Art
        // von Seiten. Der Vergleich geht deshalb über den ganzen Slug.
        self::assertTrue($this->parser->isSearch('/suche', 'website', 'de'));
        self::assertTrue($this->parser->isSearch('suche', 'website', 'de'));
        self::assertFalse($this->parser->isSearch('/suche/jeans', 'website', 'de'));
        self::assertFalse($this->parser->isSearch('/impressum', 'website', 'de'));
    }

    public function testWithoutConfigurationTheSearchKeepsItsEnglishSlug(): void
    {
        self::assertTrue($this->parser->isSearch('/search', 'website', 'en'));
        self::assertSame('/search', $this->parser->buildSearch('website', 'en'));
    }

    public function testTheSearchAddressIsBuiltFromTheSameValueItIsRecognisedBy(): void
    {
        $built = $this->parser->buildSearch('website', 'de');

        self::assertSame('/suche', $built);
        self::assertTrue($this->parser->isSearch($built, 'website', 'de'));
    }

    public function testASearchPathOfSeveralSegmentsWorksAsWell(): void
    {
        // Etwa `shop/suche`, wenn der Shop unter einem eigenen Zweig liegt.
        $parser = new ShopPathParser(new ShopRouteConfig([
            'website' => ['routes' => ['search' => ['de' => '/shop/suche/']]],
        ]));

        self::assertSame('/shop/suche', $parser->buildSearch('website', 'de'));
        self::assertTrue($parser->isSearch('/shop/suche', 'website', 'de'));
    }
}
