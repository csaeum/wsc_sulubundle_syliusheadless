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

namespace WSC\SuluSyliusHeadlessBundle\Routing;

use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;

/**
 * Baut die absolute Adresse einer Shop-Seite in einer bestimmten Sprache,
 * ohne dass dafür eine laufende Website-Anfrage vorliegen muss.
 *
 * Gebraucht von Sitemap (#23) und Hreflang (#24): Beide kennen Schema und
 * Host als Wert, nicht als Anfrage, und beide brauchen die Adresse für
 * Sprachen, die gerade **nicht** die der laufenden Anfrage sind — dafür reicht
 * {@see ShopUrlGenerator::slugPath()} allein nicht, denn dessen Ergebnis trägt
 * kein Sprach- oder Portalpräfix.
 *
 * Genau das liefert {@see WebspaceManagerInterface::findUrlByResourceLocator()}
 * — derselbe Weg, über den Sulu selbst die Canonical-Adresse einer echten
 * Seite bildet. Bewusst **nicht** über
 * {@see \Sulu\Route\Application\Routing\Generator\RouteGeneratorInterface}:
 * Dessen Auflösung hängt an der `RequestContext`/`RequestStack` der laufenden
 * Anfrage — in einem Sitemap- oder Hreflang-Aufruf für eine fremde Sprache ist
 * das keine verlässliche Grundlage.
 */
final readonly class ShopAbsoluteUrlResolver
{
    public function __construct(
        private WebspaceManagerInterface $webspaceManager,
        private ShopPathParser $pathParser,
    ) {
    }

    /**
     * Liefert `null`, wenn Sulus Portalkonfiguration für diese Kombination aus
     * Webspace, Sprache und Host keine Adresse kennt — etwa ein Webspace ohne
     * passendes Portal. Das ist eine Fehlkonfiguration, kein Programmfehler:
     * Aufrufer lassen den Eintrag in diesem Fall aus, statt abzubrechen.
     */
    public function resolve(
        ShopResourceType $type,
        string $slug,
        string $webspaceKey,
        string $suluLocale,
        string $host,
        string $scheme,
    ): ?string {
        $path = $this->pathParser->build($webspaceKey, $suluLocale, $type, $slug);

        return $this->webspaceManager->findUrlByResourceLocator($path, null, $suluLocale, $webspaceKey, $host, $scheme);
    }
}
