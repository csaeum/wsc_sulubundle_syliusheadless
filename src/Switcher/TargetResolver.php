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

namespace WSC\SuluSyliusHeadlessBundle\Switcher;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopAbsoluteUrlResolver;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;

/**
 * Findet die Seite im Ziel, die der laufenden Seite entspricht (#33).
 *
 * Reihenfolge, und jede Stufe fällt auf die nächste zurück — nie ins Leere:
 *
 * 1. **Shop-Seite** (Produkt, Kategorie): Der Code ist sprachneutral. Im Zielkanal wird über
 *    dessen **eigene** API-Adresse der Slug in der Sprache des Ziels geholt. Kennt der Zielkanal
 *    den Artikel nicht (404) oder ist er nicht erreichbar, gibt es keine Entsprechung.
 * 2. **Redaktionelle Seite**: im selben Webspace dieselbe Ressource in der Zielsprache; in einem
 *    anderen Webspace gibt es keine Zuordnung — dort zählt nur dieselbe Adresse, falls es sie gibt.
 * 3. **Startseite des Ziels.**
 *
 * Ein Fehlschlag im Zielkanal darf die laufende Seite nie mitreissen: Er kostet nur diesen Eintrag
 * die genaue Entsprechung und ist im Protokoll vermerkt.
 */
final readonly class TargetResolver
{
    /**
     * @param array<string, array{locales: array<string, string>}> $channels
     *                                                                       Zuordnung aus `wsc_sulu_sylius_headless.channels`
     */
    public function __construct(
        private TargetShopFactory $shops,
        private ShopAbsoluteUrlResolver $urls,
        private WebspaceManagerInterface $webspaceManager,
        private RouteRepositoryInterface $routes,
        private array $channels,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function resolve(
        DomainEntry $target,
        CurrentPage $page,
        string $currentWebspace,
        string $host,
        string $scheme,
    ): ?SwitchTarget {
        $url = match (true) {
            $page->isShop() => $this->shopUrl($target, $page, $host, $scheme),
            $page->isEditorial() => $this->editorialUrl($target, $page, $currentWebspace, $host, $scheme),
            default => null,
        };

        if (null !== $url) {
            return new SwitchTarget($target, $url, true);
        }

        $home = $this->webspaceManager->findUrlByResourceLocator(
            '/',
            null,
            $target->locale,
            $target->webspace,
            $host,
            $scheme,
        );

        return null === $home ? null : new SwitchTarget($target, $home, false);
    }

    private function shopUrl(DomainEntry $target, CurrentPage $page, string $host, string $scheme): ?string
    {
        $type = $page->shopType;
        $code = $page->shopCode;

        if (null === $type || null === $code) {
            return null;
        }

        $localeCode = $this->channels[$target->webspace]['locales'][$target->locale] ?? null;

        if (null === $localeCode) {
            $this->logger->warning(
                'Switcher: Für "{webspace}/{locale}" ist keine Sylius-Sprache zugeordnet.',
                ['webspace' => $target->webspace, 'locale' => $target->locale],
            );

            return null;
        }

        try {
            $shop = $this->shops->forEntry($target);
            $channel = $shop->channels->current();

            if ($channel->code !== $target->channelCode) {
                $this->logger->warning(
                    'Switcher: Ziel "{id}" erwartet Channel "{expected}", die API antwortet mit "{actual}". '
                    . 'Hostname der api_base_url prüfen.',
                    ['id' => $target->id, 'expected' => $target->channelCode, 'actual' => $channel->code],
                );

                return null;
            }

            if (!$channel->supportsLocale($localeCode)) {
                $this->logger->warning(
                    'Switcher: Channel "{channel}" gibt die Sprache "{locale}" nicht aus.',
                    ['channel' => $channel->code, 'locale' => $localeCode],
                );

                return null;
            }

            $context = new CatalogCacheContext($channel->code, $localeCode, $channel->baseCurrencyCode);
            $slug = ShopResourceType::Taxon === $type
                ? $shop->taxons->findByCode($code, $context)->slug
                : $shop->products->findByCode($code, $context)->slug;
        } catch (SyliusApiException | ShopContextException $exception) {
            // Auch ein 404 landet hier: Der Zielkanal führt den Artikel nicht — keine Entsprechung.
            $this->logger->info(
                'Switcher: Keine Entsprechung für "{code}" im Ziel "{id}": {reason}',
                ['code' => $code, 'id' => $target->id, 'reason' => $exception->getMessage()],
            );

            return null;
        }

        return $this->urls->resolve($type, $slug, $target->webspace, $target->locale, $host, $scheme);
    }

    private function editorialUrl(
        DomainEntry $target,
        CurrentPage $page,
        string $currentWebspace,
        string $host,
        string $scheme,
    ): ?string {
        $resourceKey = $page->resourceKey;
        $resourceId = $page->resourceId;

        if (null === $resourceKey || null === $resourceId) {
            return null;
        }

        if ($target->webspace !== $currentWebspace) {
            // Zwei Webspaces sind zwei getrennte Seitenbäume; es gibt keine Zuordnung zwischen ihren Seiten.
            return null;
        }

        $route = $this->routes->findOneBy([
            'resourceKey' => $resourceKey,
            'resourceId' => $resourceId,
            'locale' => $target->locale,
            'webspace' => $target->webspace,
        ]);

        if (null === $route || $route->isHistory()) {
            return null;
        }

        return $this->webspaceManager->findUrlByResourceLocator(
            $route->getSlug(),
            null,
            $target->locale,
            $target->webspace,
            $host,
            $scheme,
        );
    }
}
