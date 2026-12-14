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

namespace WSC\SuluSyliusHeadlessBundle\Sitemap;

use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteConfig;

/**
 * Findet zu einem angefragten Host die Webspaces und Sprachen, für die
 * dieses Bundle eine Sitemap führt (#23).
 *
 * Der Hostname allein sagt nichts über den Webspace — das weiss nur Sulu,
 * über die Portale. Welche Sprachen dabei zählen, sagt dagegen nicht Sulu,
 * sondern die eigene Channel-Konfiguration ({@see ShopRouteConfig}): Nur eine
 * Sulu-Sprache mit zugeordneter Sylius-Locale lässt sich überhaupt in einen
 * Shop-Kontext übersetzen. Eine Sulu-Portalsprache ohne diese Zuordnung wäre
 * eine Adresse, die dieses Bundle gar nicht bedient.
 */
final readonly class SitemapWebspaceResolver
{
    public function __construct(
        private WebspaceManagerInterface $webspaceManager,
        private ShopRouteConfig $routeConfig,
        private string $environment,
    ) {
    }

    /**
     * @return list<array{webspaceKey: string, suluLocale: string}>
     */
    public function resolve(string $host): array
    {
        $webspaceKeys = [];

        foreach ($this->webspaceManager->findPortalInformationsByHostIncludingSubdomains($host, $this->environment) as $portalInformation) {
            $webspaceKey = $portalInformation->getWebspaceKey();

            if (\is_string($webspaceKey) && $this->routeConfig->knowsWebspace($webspaceKey)) {
                $webspaceKeys[$webspaceKey] = true;
            }
        }

        $tuples = [];

        foreach (\array_keys($webspaceKeys) as $webspaceKey) {
            foreach (\array_keys($this->routeConfig->locales($webspaceKey)) as $suluLocale) {
                $tuples[] = ['webspaceKey' => $webspaceKey, 'suluLocale' => $suluLocale];
            }
        }

        return $tuples;
    }
}
