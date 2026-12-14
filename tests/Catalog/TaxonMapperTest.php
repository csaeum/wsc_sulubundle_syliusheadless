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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Catalog;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WSC\SuluSyliusHeadlessBundle\Catalog\ApiResponseReader;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ProductImage;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Prüft die Abbildung der Taxon-Antworten.
 *
 * Arbeitet mit **echten, gespeicherten Antworten** aus dem Testshop
 * (tests/Fixtures), damit die Tests nicht gegen eine ausgedachte Struktur
 * laufen.
 */
#[CoversClass(TaxonMapper::class)]
#[CoversClass(Taxon::class)]
#[CoversClass(ApiResponseReader::class)]
final class TaxonMapperTest extends TestCase
{
    private TaxonMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new TaxonMapper();
    }

    public function testTaxonWithChildrenIsMappedCompletely(): void
    {
        $taxon = $this->mapper->mapTaxon($this->fixture('taxon-with-children'));

        self::assertSame('t_shirts', $taxon->code);
        self::assertSame('T-shirts', $taxon->name);

        // Der Slug ist hierarchisch und wird später das Routing tragen (#16).
        self::assertSame('category/t-shirts', $taxon->slug);
        self::assertNotSame('', $taxon->description);

        // Die Kinder stehen in der Antwort nur als Adressen.
        self::assertSame(['mens_t_shirts', 'womens_t_shirts'], $taxon->childCodes);
        self::assertTrue($taxon->hasChildren());
        self::assertFalse($taxon->hasLoadedChildren(), 'Ohne Nachladen ist der Unterbau unbekannt.');
        self::assertSame([], $taxon->children());
    }

    public function testLeafTaxonHasNoChildren(): void
    {
        $taxon = $this->mapper->mapTaxon($this->fixture('taxon-leaf'));

        self::assertSame('mens_t_shirts', $taxon->code);
        self::assertSame('t-shirts/men', $taxon->slug);
        self::assertFalse($taxon->hasChildren());
    }

    public function testRootCollectionKeepsTheOrderOfTheShop(): void
    {
        $data = $this->fixture('taxons-root');

        /** @var array<int, mixed> $members */
        $members = $data['hydra:member'];
        $taxons = $this->mapper->mapTaxons($members);

        $codes = \array_map(static fn (Taxon $taxon): string => $taxon->code, $taxons);

        // Die Reihenfolge stammt aus der Pflege im Shop und wird nicht sortiert.
        self::assertSame(['t_shirts', 'caps', 'dresses', 'jeans'], $codes);
    }

    public function testRecordedGermanAnswerDiffersFromTheEnglishOne(): void
    {
        // Die beiden Aufzeichnungen stammen aus demselben Shop, nur mit
        // unterschiedlichem `Accept-Language`. Sie halten fest, woran die
        // Sprachumschaltung überhaupt erkennbar ist: an `dresses`. Die übrigen
        // Wurzeln heissen in beiden Sprachen gleich, und Produktnamen sind in
        // allen acht Sprachen identisch.
        $english = $this->taxonsByCode('taxons-root');
        $german = $this->taxonsByCode('taxons-root-de');

        self::assertSame('Dresses', $english['dresses']->name);
        self::assertNotSame($english['dresses']->name, $german['dresses']->name);
        self::assertNotSame($english['dresses']->slug, $german['dresses']->slug);
    }

    public function testEntriesThatAreNotArraysAreSkipped(): void
    {
        $taxons = $this->mapper->mapTaxons([['code' => 'caps'], 'kaputt', null]);

        self::assertCount(1, $taxons);
        self::assertSame('caps', $taxons[0]->code);
    }

    public function testMissingFieldsBecomeDefaults(): void
    {
        $taxon = $this->mapper->mapTaxon(['code' => 'caps']);

        self::assertSame('', $taxon->name);
        self::assertSame('', $taxon->slug);
        self::assertSame('', $taxon->description);
        self::assertSame([], $taxon->images);
        self::assertSame([], $taxon->childCodes);
        self::assertNull($taxon->mainImage());
    }

    public function testTaxonWithoutCodeIsRejected(): void
    {
        $this->expectException(SyliusApiException::class);
        $this->expectExceptionMessageMatches('/code/');

        $this->mapper->mapTaxon(['name' => 'Ohne Code']);
    }

    public function testImagesAreMappedLikeProductImages(): void
    {
        // Der Testbestand kennt keine Kategoriebilder; die Form ist dieselbe
        // wie bei Produkten und wird deshalb hier ausdrücklich abgesichert.
        $taxon = $this->mapper->mapTaxon([
            'code' => 'caps',
            'images' => [
                ['path' => 'media/image/nebensache.webp', 'type' => 'thumbnail'],
                ['path' => 'media/image/hauptbild.webp', 'type' => 'main'],
                ['type' => 'main'],
            ],
        ]);

        self::assertCount(2, $taxon->images, 'Ein Bild ohne Pfad ist nicht darstellbar.');
        self::assertEquals(new ProductImage('media/image/hauptbild.webp', 'main'), $taxon->mainImage());
    }

    public function testEmbeddedChildrenWouldAlsoBeUnderstood(): void
    {
        // Heute liefert die API Adressen. Sollte eine spätere Fassung die
        // Kinder einbetten, darf der Baum nicht stillschweigend leer werden.
        $taxon = $this->mapper->mapTaxon([
            'code' => 't_shirts',
            'children' => [['code' => 'mens_t_shirts'], ['code' => 'womens_t_shirts']],
        ]);

        self::assertSame(['mens_t_shirts', 'womens_t_shirts'], $taxon->childCodes);
    }

    /**
     * Die Wurzel-Taxons einer aufgezeichneten Sammelantwort, nach Code.
     *
     * @return array<string, Taxon>
     */
    private function taxonsByCode(string $fixtureName): array
    {
        /** @var array<int, mixed> $members */
        $members = $this->fixture($fixtureName)['hydra:member'];

        $byCode = [];

        foreach ($this->mapper->mapTaxons($members) as $taxon) {
            $byCode[$taxon->code] = $taxon;
        }

        return $byCode;
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        $content = \file_get_contents(__DIR__ . '/../Fixtures/' . $name . '.json');
        self::assertIsString($content);

        /** @var array<string, mixed> $decoded */
        $decoded = \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
