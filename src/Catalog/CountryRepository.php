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

namespace WSC\SuluSyliusHeadlessBundle\Catalog;

use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\ShippingCountry;

/**
 * Liest die Länder, in die der Channel des Kontexts liefert (#34).
 *
 * `GET /countries` ist in der Shop-API **kanalbasiert**: Es liefert die am Channel
 * freigegebenen Länder, und nur wenn der Channel keine einschränkt, alle aktiven (so im
 * Sylius-Code, `ChannelBasedExtension`). Das Bundle pflegt die Liste deshalb nicht selbst —
 * eine zweite Liste wäre eine Stelle, an der sie von Sylius abweichen könnte.
 */
final readonly class CountryRepository
{
    private const string COUNTRIES_PATH = 'countries';

    /** Obergrenze der abgerufenen Seiten; kein Shop hat mehr als ein paar hundert Länder. */
    private const int MAX_PAGES = 10;

    private const int PAGE_SIZE = 100;

    public function __construct(
        private CachedCatalogClient $catalog,
    ) {
    }

    /**
     * Die Lieferländer, nach Name sortiert.
     *
     * @return list<ShippingCountry>
     */
    public function findAll(CatalogCacheContext $context): array
    {
        $countries = [];
        $page = 1;

        do {
            $result = $this->catalog->getCollection(
                self::COUNTRIES_PATH,
                $context,
                ['page' => $page, 'itemsPerPage' => self::PAGE_SIZE],
            );

            foreach ($result->items as $item) {
                $code = $item['code'] ?? null;
                $name = $item['name'] ?? null;

                if (\is_string($code) && '' !== $code) {
                    $countries[] = new ShippingCountry($code, \is_string($name) && '' !== $name ? $name : $code);
                }
            }

            $page = $result->nextPage;
        } while (null !== $page && $page <= self::MAX_PAGES);

        \usort($countries, static fn (ShippingCountry $a, ShippingCountry $b): int => \strcoll($a->name, $b->name));

        return $countries;
    }
}
