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

namespace WSC\SuluSyliusHeadlessBundle\Tracking;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WSC\SuluSyliusHeadlessBundle\Cache\CachedCatalogClient;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;

/**
 * Findet zu einem Varianten-Code den Produkt-Code (#68).
 *
 * Eine Warenkorbposition nennt nur die Variante; die Auswertung (Produkt-Feed für Meta und Pinterest)
 * führt aber den **Produkt-Code** als `id`. Die Variante verweist in der Shop-API auf ihr Produkt; die
 * Antwort liegt im Katalog-Cache, die Auflösung kostet nach dem ersten Mal keinen API-Aufruf.
 */
final readonly class ProductCodeResolver
{
    public function __construct(
        private CachedCatalogClient $catalog,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function forVariant(string $variantCode, CatalogCacheContext $context): ?string
    {
        try {
            $variant = $this->catalog->get('product-variants/' . \rawurlencode($variantCode), $context);
        } catch (SyliusApiException $exception) {
            $this->logger->warning('Produkt zu Variante "{variant}" nicht aufgelöst: {reason}', [
                'variant' => $variantCode,
                'reason' => $exception->getMessage(),
            ]);

            return null;
        }

        $product = $variant['product'] ?? null;

        if (!\is_string($product) || '' === $product) {
            return null;
        }

        return \rawurldecode(\basename($product));
    }
}
