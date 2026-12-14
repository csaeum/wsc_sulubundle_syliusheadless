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
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ShippingCountry;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Stellt den Lieferländer-Hinweis zusammen (#34).
 *
 * Er soll nur erscheinen, wenn er hilft: Es gibt andere Shops in der Gruppe, **und** mindestens
 * einer beliefert ein Land, das der aktuelle nicht beliefert. Ein Shop, dessen Länder der aktuelle
 * ohnehin abdeckt, wäre Rauschen — er taucht nicht auf, und der Hinweis entfällt, wenn nichts übrig bleibt.
 *
 * Die Länder kommen aus Sylius (`GET /countries`, kanalbasiert), nie aus der Konfiguration dieses
 * Bundles. Ein Shop der Gruppe, der nicht antwortet, fehlt im Hinweis; die Seite scheitert deshalb nie.
 */
final readonly class DeliveryNotice
{
    /**
     * @param array<string, array{locales: array<string, string>}> $channels
     */
    public function __construct(
        private DomainGroups $groups,
        private TargetShopFactory $shops,
        private TargetResolver $resolver,
        private array $channels,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function forPage(string $webspace, string $locale, string $host, string $scheme): ?DeliveryNoticeData
    {
        $current = $this->groups->current($webspace, $locale);
        $alternatives = $this->groups->alternatives($webspace, $locale);
        $localeCode = $this->channels[$webspace]['locales'][$locale] ?? null;

        if (null === $current || [] === $alternatives || null === $localeCode) {
            return null;
        }

        $own = $this->countriesOf($current, $localeCode);

        if (null === $own) {
            return null;
        }

        $ownCodes = \array_map(static fn (ShippingCountry $country): string => $country->code, $own);
        $offers = [];

        foreach ($alternatives as $entry) {
            $countries = $this->countriesOf($entry, $localeCode);

            if (null === $countries) {
                continue;
            }

            $additional = \array_values(\array_filter(
                $countries,
                static fn (ShippingCountry $country): bool => !\in_array($country->code, $ownCodes, true),
            ));

            if ([] === $additional) {
                continue;
            }

            $target = $this->resolver->resolve($entry, CurrentPage::unknown(), $webspace, $host, $scheme);

            if (null !== $target) {
                $offers[] = new DeliveryAlternative($entry, $target->url, $additional);
            }
        }

        return [] === $offers ? null : new DeliveryNoticeData($current, $own, $offers);
    }

    /**
     * @return list<ShippingCountry>|null `null`, wenn der Shop nicht auskunftsfähig ist
     */
    private function countriesOf(DomainEntry $entry, string $localeCode): ?array
    {
        try {
            $shop = $this->shops->forEntry($entry);
            $channel = $shop->channels->current();

            if ($channel->code !== $entry->channelCode) {
                $this->logger->warning(
                    'Lieferländer: Ziel "{id}" erwartet Channel "{expected}", die API antwortet mit "{actual}".',
                    ['id' => $entry->id, 'expected' => $entry->channelCode, 'actual' => $channel->code],
                );

                return null;
            }

            return $shop->countries->findAll(new CatalogCacheContext($channel->code, $localeCode, $channel->baseCurrencyCode));
        } catch (SyliusApiException | ShopContextException $exception) {
            $this->logger->warning(
                'Lieferländer: Ziel "{id}" nicht auskunftsfähig: {reason}',
                ['id' => $entry->id, 'reason' => $exception->getMessage()],
            );

            return null;
        }
    }
}
