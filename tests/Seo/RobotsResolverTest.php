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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductAttribute;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsDirective;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;

/**
 * Prüft die drei Ebenen aus #22 und ihre eingebauten Voreinstellungen.
 *
 * Die Reihenfolge der Prüfungen ist die Aussage dieser Klasse: erst ohne
 * jeden Wert (die Voreinstellung allein), dann mit genau einer gesetzten
 * Ebene, zuletzt mit mehreren gleichzeitig — dort gewinnt immer die
 * spezifischere.
 */
#[CoversClass(RobotsResolver::class)]
#[CoversClass(RobotsDirective::class)]
final class RobotsResolverTest extends TestCase
{
    private RobotsResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new RobotsResolver();
    }

    public function testAProductPageIsIndexFollowWithoutAnyOverride(): void
    {
        // Ein Hauptartikel ist von sich aus indexierbar — und das wird
        // ausgeschrieben, nicht dem Fehlen eines Tags überlassen (#22).
        self::assertSame(RobotsDirective::IndexFollow, $this->resolver->forProduct(null, null));
    }

    public function testAProductPageFollowsTheGlobalDefault(): void
    {
        self::assertSame(
            RobotsDirective::NoIndexNoFollow,
            $this->resolver->forProduct(null, RobotsDirective::NoIndexNoFollow),
        );
    }

    public function testAProductLevelOverrideWinsOverTheGlobalDefault(): void
    {
        self::assertSame(
            RobotsDirective::IndexNoFollow,
            $this->resolver->forProduct(RobotsDirective::IndexNoFollow, RobotsDirective::NoIndexNoFollow),
        );
    }

    public function testAVariantAddressIsNoIndexFollowWithoutAnyOverride(): void
    {
        // Die eingebaute Voreinstellung (#21): Sie hat ein Canonical auf den
        // Hauptartikel, soll aber trotzdem gefunden werden können.
        self::assertSame(RobotsDirective::NoIndexFollow, $this->resolver->forVariant(null, null));
    }

    public function testAVariantAddressFollowsTheGlobalDefault(): void
    {
        self::assertSame(
            RobotsDirective::IndexFollow,
            $this->resolver->forVariant(null, RobotsDirective::IndexFollow),
        );
    }

    public function testAProductLevelOverrideAppliesToTheVariantAddressToo(): void
    {
        // Es gibt in Sylius kein eigenes Attribut auf der Variante — die
        // Ebene "Hauptartikel" gilt deshalb für beide Adressen gleich.
        self::assertSame(
            RobotsDirective::IndexNoFollow,
            $this->resolver->forVariant(RobotsDirective::IndexNoFollow, RobotsDirective::NoIndexNoFollow),
        );
    }

    public function testAnUnnarrowedListingIsIndexFollowWithoutAGlobalDefault(): void
    {
        self::assertSame(RobotsDirective::IndexFollow, $this->resolver->forListing(false, null));
    }

    public function testAnUnnarrowedListingFollowsTheGlobalDefault(): void
    {
        self::assertSame(
            RobotsDirective::NoIndexNoFollow,
            $this->resolver->forListing(false, RobotsDirective::NoIndexNoFollow),
        );
    }

    public function testANarrowedListingIsAlwaysNoIndexFollowRegardlessOfTheGlobalDefault(): void
    {
        // Sonst erzeugte jede Kombination aus Filter und Sortierung einen
        // eigenen Indexeintrag mit denselben Produkten — eine
        // Konfigurationsfrage darf das nicht rückgängig machen können.
        self::assertSame(
            RobotsDirective::NoIndexFollow,
            $this->resolver->forListing(true, RobotsDirective::IndexFollow),
        );
    }

    public function testTheAttributeIsFoundByItsReservedCode(): void
    {
        $attributes = [
            new ProductAttribute('material', 'Material', 'Wolle', 'text'),
            new ProductAttribute(RobotsResolver::ATTRIBUTE_CODE, 'Robots', 'noindex,nofollow', 'text'),
        ];

        self::assertSame(RobotsDirective::NoIndexNoFollow, $this->resolver->overrideFromAttributes($attributes));
    }

    public function testAMissingAttributeIsNoOverride(): void
    {
        self::assertNull($this->resolver->overrideFromAttributes([
            new ProductAttribute('material', 'Material', 'Wolle', 'text'),
        ]));
    }

    public function testAnUnknownAttributeValueIsNoOverride(): void
    {
        // Ein Anhängsel, kein Fehler — wie ein unbekannter Sortierwert in der
        // Adresse (#20): Die nächste Ebene entscheidet.
        self::assertNull($this->resolver->overrideFromAttributes([
            new ProductAttribute(RobotsResolver::ATTRIBUTE_CODE, 'Robots', 'was auch immer', 'text'),
        ]));
    }

    /**
     * Massgeblich für die Sitemap (#23): Nur wer hier `true` ist, bekommt
     * überhaupt einen Eintrag.
     */
    public function testIndexFollowAndIndexNoFollowAreIndexable(): void
    {
        self::assertTrue(RobotsDirective::IndexFollow->isIndexable());
        self::assertTrue(RobotsDirective::IndexNoFollow->isIndexable());
    }

    public function testNoIndexVariantsAreNotIndexable(): void
    {
        self::assertFalse(RobotsDirective::NoIndexFollow->isIndexable());
        self::assertFalse(RobotsDirective::NoIndexNoFollow->isIndexable());
    }
}
