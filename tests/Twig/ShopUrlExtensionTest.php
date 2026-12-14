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
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Webspace;
use Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopPathParser;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQuery;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultUrls;
use WSC\SuluSyliusHeadlessBundle\Twig\ShopUrlExtension;

/**
 * Prüft die Adressen, die Templates aus der Extension holen.
 *
 * Der Schwerpunkt liegt auf der Suchadresse: Sie entsteht ohne jede Angabe aus
 * dem Webspace der laufenden Anfrage — nur deshalb lässt sich das Suchformular
 * in den Kopf jeder Seite hängen, auch in den eines fremden Themes.
 */
#[CoversClass(ShopUrlExtension::class)]
final class ShopUrlExtensionTest extends TestCase
{
    public function testTheSearchAddressNeedsNoArguments(): void
    {
        self::assertSame('/de/suche', $this->extension()->searchUrl());
    }

    public function testASearchStateBecomesAddressParameters(): void
    {
        $query = new SearchQuery('blaue jeans', 2);

        self::assertSame('/de/suche?q=blaue%20jeans&page=2', $this->extension()->searchUrl($query));
    }

    public function testTheDefaultStateLeavesTheAddressBare(): void
    {
        // Sonst gäbe es für dieselbe Ansicht zwei Adressen.
        self::assertSame('/de/suche', $this->extension()->searchUrl(new SearchQuery()));
    }

    private function extension(): ShopUrlExtension
    {
        $config = new ShopRouteConfig([
            'website' => [
                'channel_code' => 'FASHION_WEB',
                'locales' => ['de' => 'de_DE'],
                'routes' => ['search' => ['de' => 'suche']],
            ],
        ]);

        $routeGenerator = $this->createStub(RouteGeneratorInterface::class);
        $routeGenerator->method('generate')->willReturnCallback(
            static function (string $slug, ?string $locale = null): string {
                return '/' . $locale . $slug;
            },
        );

        $webspace = new Webspace();
        $webspace->setKey('website');

        $analyzer = $this->createStub(RequestAnalyzerInterface::class);
        $analyzer->method('getWebspace')->willReturn($webspace);
        $analyzer->method('getCurrentLocalization')->willReturn(new Localization('de'));

        $urls = new ShopUrlGenerator(new ShopPathParser($config), $routeGenerator, $analyzer);

        return new ShopUrlExtension($urls, new SearchResultUrls($urls));
    }
}
