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
 * Die Einstellungen für "Zuletzt angesehen" (#45, #46), so wie das Skript sie braucht.
 *
 * Der Abrufpunkt ist eine feste Route, die das Projekt einhängt (`config/routing_recently_viewed.yaml`).
 * Fehlt sie, ist die Adresse leer und das Skript zeigt den Baustein schlicht nicht an.
 */
final class RecentlyViewedExtension extends AbstractExtension
{
    public const string ROUTE = 'wsc_sylius.recently_viewed';

    public function __construct(
        private readonly UrlGeneratorInterface $router,
        private readonly RequestStack $requests,
        private readonly ShopRequestContext $requestContext,
        private readonly bool $enabled,
        private readonly int $limit,
        private readonly string $consentCategory,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [new TwigFunction('wsc_sylius_recent_settings', $this->settings(...))];
    }

    /**
     * @return array{enabled: bool, limit: int, category: string, endpoint: string, webspace: string, locale: string}
     */
    public function settings(): array
    {
        try {
            $endpoint = $this->router->generate(self::ROUTE);
        } catch (RouteNotFoundException) {
            $endpoint = '';
        }

        $request = $this->requests->getCurrentRequest();

        return [
            'webspace' => null === $request ? '' : ($this->requestContext->webspace($request) ?? ''),
            'locale' => $request?->getLocale() ?? '',
            'enabled' => $this->enabled && '' !== $endpoint,
            'limit' => $this->limit,
            'category' => $this->consentCategory,
            'endpoint' => $endpoint,
        ];
    }
}
