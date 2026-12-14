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

namespace WSC\SuluSyliusHeadlessBundle\Content\PropertyResolver;

use Sulu\Content\Application\ContentResolver\Value\ContentView;
use Sulu\Content\Application\PropertyResolver\Resolver\PropertyResolverInterface;
use WSC\SuluSyliusHeadlessBundle\Content\ResourceLoader\ProductResourceLoader;

/**
 * Löst die Auswahl eines einzelnen Produkts auf.
 *
 * Gleiche Grundsätze wie bei der Mehrfachauswahl
 * ({@see ProductSelectionPropertyResolver}); gespeichert ist ein Produktcode.
 */
final class SingleProductSelectionPropertyResolver implements PropertyResolverInterface
{
    /**
     * @param array<string, mixed> $params
     */
    public function resolve(mixed $data, string $locale, array $params = []): ContentView
    {
        if (!\is_string($data) || '' === $data) {
            return ContentView::create(null, ['code' => null, ...$params]);
        }

        /** @var string $resourceLoaderKey */
        $resourceLoaderKey = $params['resourceLoader'] ?? ProductResourceLoader::getKey();

        return ContentView::createResolvable(
            $data,
            $resourceLoaderKey,
            ['code' => $data, ...$params],
        );
    }

    public static function getType(): string
    {
        return 'wsc_sylius_single_product_selection';
    }
}
