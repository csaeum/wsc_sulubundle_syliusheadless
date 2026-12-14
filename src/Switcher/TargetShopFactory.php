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
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Catalog\CountryRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonMapper;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Context\ChannelProvider;

/**
 * Liefert den Lesezugang zum Shop eines Ziels.
 *
 * Ohne eigene `api_base_url` gilt der Standard-Shop (derselbe wie für die laufende Seite).
 * Mit eigener Adresse entsteht ein zweiter Zugang, der je Adresse nur einmal gebaut wird.
 */
final class TargetShopFactory
{
    /** @var array<string, TargetShop> */
    private array $shops = [];

    public function __construct(
        private readonly TargetShop $default,
        private readonly string $defaultBaseUrl,
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $catalogCache,
        private readonly ProductMapper $productMapper,
        private readonly TaxonMapper $taxonMapper,
        private readonly float $timeout = 5.0,
        private readonly float $maxDuration = 10.0,
        private readonly int $ttl = 3600,
        private readonly bool $cacheEnabled = true,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly bool $debug = false,
        private readonly float $slowCallMs = 1000.0,
    ) {
    }

    public function forEntry(DomainEntry $entry): TargetShop
    {
        $baseUrl = $entry->apiBaseUrl;

        if (null === $baseUrl || \rtrim($baseUrl, '/') === \rtrim($this->defaultBaseUrl, '/')) {
            return $this->default;
        }

        $key = \rtrim($baseUrl, '/');

        return $this->shops[$key] ??= $this->build($key);
    }

    private function build(string $baseUrl): TargetShop
    {
        $client = new SyliusApiClient($this->httpClient, $baseUrl, $this->timeout, $this->maxDuration, $this->logger, $this->debug, $this->slowCallMs);
        $catalog = new CachedCatalogClient($client, $this->catalogCache, $this->ttl, $this->cacheEnabled, $this->logger, $this->debug);

        return new TargetShop(
            new ChannelProvider($client, $this->catalogCache, $this->ttl, $this->logger),
            new ProductRepository($catalog, $this->productMapper),
            new TaxonRepository($catalog, $this->taxonMapper),
            new CountryRepository($catalog),
        );
    }
}
