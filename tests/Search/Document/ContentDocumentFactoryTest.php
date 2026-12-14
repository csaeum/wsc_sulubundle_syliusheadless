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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Search\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sulu\Page\Domain\Model\PageDimensionContentInterface;
use Sulu\Route\Domain\Model\Route;
use WSC\SuluSyliusHeadlessBundle\Search\Document\ContentDocumentFactory;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;

/**
 * Prüft, was von einer Sulu-Seite im Index landet.
 *
 * Schwerpunkt ist der Fliesstext: Er entsteht aus den Blockdaten der Vorlage,
 * und dabei darf weder Technik hineingeraten noch Text verloren gehen.
 */
#[CoversClass(ContentDocumentFactory::class)]
final class ContentDocumentFactoryTest extends TestCase
{
    public function testTitleTeaserAndSlugReachTheDocument(): void
    {
        $document = $this->create($this->content(
            title: 'Über uns',
            excerptDescription: 'Wer wir sind',
            slug: '/ueber-uns',
        ));

        self::assertSame('page', $document['type']);
        self::assertSame('uuid-1', $document['reference']);
        self::assertSame('/ueber-uns', $document['slug']);
        self::assertSame('Über uns', $document['title']);
        self::assertSame('Wer wir sind', $document['teaser']);
    }

    public function testEveryFieldExistsInTheMapping(): void
    {
        // `dynamic: strict` liesse sonst den ganzen Block scheitern.
        $mapped = \array_keys((new IndexSchema())->definitionFor('de')['mappings']['properties']);

        foreach (\array_keys($this->create($this->content())) as $field) {
            self::assertContains($field, $mapped, $field);
        }
    }

    public function testTextOfAllBlocksIsCollected(): void
    {
        $document = $this->create($this->content(templateData: [
            'title' => 'Willkommen',
            'blocks' => [
                ['type' => 'editor', 'text' => '<p>Wir liefern <strong>Kleidung</strong> seit 2004.</p>'],
                ['type' => 'quote', 'quote' => 'Gute Ware braucht Zeit', 'author' => 'Christian'],
            ],
        ]));

        self::assertSame(
            'Willkommen Wir liefern Kleidung seit 2004. Gute Ware braucht Zeit Christian',
            $document['body'],
        );
    }

    public function testTechnicalValuesStayOutOfTheText(): void
    {
        // Ohne diese Filter stünden Blocktypen, Medien-IDs und Adressen als
        // Wörter im Index und erzeugten Treffer, die niemand versteht.
        $document = $this->create($this->content(templateData: [
            'blocks' => [[
                'type' => 'image',
                'settings' => ['displayOption' => 'left'],
                'id' => '0e2c9a3b-8d4f-4a1e-9c7b-2f6d8e0a1b3c',
                'url' => 'https://example.com/bild.jpg',
                'href' => '/impressum',
                'caption' => 'Unsere Werkstatt',
            ]],
        ]));

        self::assertSame('Unsere Werkstatt', $document['body']);
    }

    public function testThemeSettingsStayOutOfTheText(): void
    {
        // Genau diese Werte standen beim ersten Lauf im Index: Abstände und
        // Anzeigeoptionen des Theme-Bundles. Danach fand „left" jede Seite.
        $document = $this->create($this->content(templateData: [
            'blocks' => [[
                'type' => 'wsc_sylius_product_list',
                'headline' => 'Alle Caps',
                'source' => 'automatic',
                'automatic' => ['dataSource' => 'caps', 'sortBy' => 'price', 'sortMethod' => 'ASC'],
                'titleAlignment' => 'left',
                'lateralMargins' => 'exterior',
                'style' => 'one_column',
                'marginTop' => 'mt-5',
                'paddingLateral' => 'px-5',
                'blockRadius' => 'rounded-none',
                '_id' => '97507abd',
                // Eine Liste erbt den Schlüssel ihres Elternknotens: Das hier
                // sind Produktcodes, kein Text.
                'manual' => ['Apollo_T_Shirt', 'Adventurous_Aurora_Cap'],
            ]],
        ]));

        self::assertSame('Alle Caps', $document['body']);
    }

    public function testAWholeSentenceCountsEvenUnderAnUnknownKey(): void
    {
        // Damit auch Blöcke fremder Bundles erfasst werden, ohne dass ihre
        // Feldnamen bekannt sein müssen.
        $document = $this->create($this->content(templateData: [
            'zitatDesMonats' => 'Gute Ware braucht ihre Zeit',
            'ausrichtung' => 'links',
        ]));

        self::assertSame('Gute Ware braucht ihre Zeit', $document['body']);
    }

    public function testNumbersAndVeryShortValuesAreSkipped(): void
    {
        $document = $this->create($this->content(templateData: [
            'anzahl' => '2004',
            'kuerzel' => 'ab',
            'text' => 'Gültiger Text',
        ]));

        self::assertSame('Gültiger Text', $document['body']);
    }

    public function testTitleFallsBackToTheExcerptTitle(): void
    {
        $document = $this->create($this->content(title: null, excerptTitle: 'Ersatztitel'));

        self::assertSame('Ersatztitel', $document['title']);
    }

    public function testTeaserFallsBackToTheSeoDescription(): void
    {
        $document = $this->create($this->content(excerptDescription: null, seoDescription: 'Aus dem SEO-Feld'));

        self::assertSame('Aus dem SEO-Feld', $document['teaser']);
    }

    public function testWithoutARouteTheSlugIsEmpty(): void
    {
        // Der Indexer erkennt daran, dass es einen Treffer gäbe, den niemand
        // anklicken kann.
        self::assertSame('', $this->create($this->content(slug: null))['slug']);
    }

    /**
     * @return array<string, mixed>
     */
    private function create(PageDimensionContentInterface $content): array
    {
        return (new ContentDocumentFactory())->create(
            DocumentType::Page,
            'uuid-1',
            $content,
            new \DateTimeImmutable('2026-09-17 12:04:05', new \DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<string, mixed> $templateData
     */
    private function content(
        ?string $title = 'Eine Seite',
        ?string $excerptTitle = null,
        ?string $excerptDescription = 'Ein Teaser',
        ?string $seoDescription = null,
        ?string $slug = '/eine-seite',
        array $templateData = [],
    ): PageDimensionContentInterface {
        $content = $this->createStub(PageDimensionContentInterface::class);
        $content->method('getTitle')->willReturn($title);
        $content->method('getExcerptTitle')->willReturn($excerptTitle);
        $content->method('getExcerptDescription')->willReturn($excerptDescription);
        $content->method('getSeoDescription')->willReturn($seoDescription);
        $content->method('getTemplateData')->willReturn($templateData);
        $content->method('getRoute')->willReturn(
            null === $slug ? null : new Route('pages', '1', 'de', $slug, 'website'),
        );

        return $content;
    }
}
