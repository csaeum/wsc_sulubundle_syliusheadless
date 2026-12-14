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

namespace WSC\SuluSyliusHeadlessBundle\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;

/**
 * Die Einstellungen des Widgets "aktuelle Bestellungen" (#47), so wie das Skript sie braucht.
 *
 * Der Abrufpunkt ist eine feste Route, die das Projekt einhängt (`config/routing_live_orders.yaml`).
 * Fehlt sie, ist die Adresse leer und das Widget wird nicht ausgegeben. Seiten, deren Pfad einen der
 * konfigurierten Ausschlüsse enthält, bekommen es ebenfalls nicht; Warenkorb und Dankeseite des
 * Bundles tragen zusätzlich eine Markierung, die das Skript respektiert.
 */
final class LiveOrdersExtension extends AbstractExtension
{
    public const string ROUTE = 'wsc_sylius.live_orders';

    /**
     * @param list<string> $excludePaths
     */
    public function __construct(
        private readonly UrlGeneratorInterface $router,
        private readonly RequestStack $requests,
        private readonly ShopRequestContext $requestContext,
        private readonly bool $enabled,
        private readonly string $layout,
        private readonly string $corner,
        private readonly int $displaySeconds,
        private readonly int $pauseSeconds,
        private readonly bool $showImage,
        private readonly array $excludePaths,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [new TwigFunction('wsc_sylius_live_orders_settings', $this->settings(...))];
    }

    /**
     * @return array{enabled: bool, endpoint: string, webspace: string, locale: string, layout: string, corner: string, display: int, pause: int, image: bool}
     */
    public function settings(): array
    {
        try {
            $endpoint = $this->router->generate(self::ROUTE);
        } catch (RouteNotFoundException) {
            $endpoint = '';
        }

        $request = $this->requests->getCurrentRequest();
        $path = null === $request ? '' : \strtolower($request->getPathInfo());
        $excluded = false;

        foreach ($this->excludePaths as $fragment) {
            if ('' !== $fragment && \str_contains($path, \strtolower($fragment))) {
                $excluded = true;
            }
        }

        return [
            'enabled' => $this->enabled && '' !== $endpoint && !$excluded,
            'endpoint' => $endpoint,
            'webspace' => null === $request ? '' : ($this->requestContext->webspace($request) ?? ''),
            'locale' => $request?->getLocale() ?? '',
            'layout' => $this->layout,
            'corner' => $this->corner,
            'display' => $this->displaySeconds,
            'pause' => $this->pauseSeconds,
            'image' => $this->showImage,
        ];
    }
}
