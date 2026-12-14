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

namespace WSC\SuluSyliusHeadlessBundle\Content\ResourceLoader;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sulu\Content\Application\ResourceLoader\Loader\ResourceLoaderInterface;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopAvailability;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Holt die Kategorien zu den in einer Seite gespeicherten Codes.
 *
 * Wie beim {@see ProductResourceLoader}: Was der Shop nicht mehr kennt, fehlt
 * in der Karte und erscheint deshalb nicht. Geladen wird die Kategorie ohne
 * ihren Unterbau — Bezeichnung und Slug sind das, was eine Seite braucht.
 */
final readonly class TaxonResourceLoader implements ResourceLoaderInterface
{
    public const string RESOURCE_LOADER_KEY = 'wsc_sylius_taxon';

    public function __construct(
        private TaxonRepository $taxons,
        private ShopContextResolver $contextResolver,
        private ShopAvailability $availability = new ShopAvailability(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param array<int, string|int> $ids    Taxon-Codes
     * @param array<string, mixed>   $params
     *
     * @return array<string, Taxon>
     */
    public function load(array $ids, ?string $locale, array $params = []): array
    {
        if ([] === $ids) {
            return [];
        }

        try {
            $context = $this->contextResolver->resolveForLocale($locale ?? '');
        } catch (ShopContextException | SyliusApiException $exception) {
            $this->availability->markUnavailable($exception->getMessage());

            return [];
        }

        $taxons = [];

        foreach ($ids as $id) {
            $code = (string) $id;

            try {
                $taxons[$code] = $this->taxons->findByCode($code, $context);
            } catch (SyliusApiNotFoundException) {
                $this->logger->notice(
                    'Kategorie "{code}" ist im Shop nicht mehr vorhanden und wird nicht angezeigt.',
                    ['code' => $code],
                );
            } catch (SyliusApiException $exception) {
                $this->availability->markUnavailable($exception->getMessage());

                break;
            }
        }

        return $taxons;
    }

    public static function getKey(): string
    {
        return self::RESOURCE_LOADER_KEY;
    }
}
