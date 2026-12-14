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
 * Löst die Mehrfachauswahl von Produkten auf.
 *
 * Gespeichert ist nur eine Liste von Produktcodes — in Sulu liegen keine
 * Produktdaten. Hier werden daraus „Resolvables"; geladen werden sie später
 * gebündelt vom {@see ProductResourceLoader}.
 *
 * Bewusst **ohne** Referenzen: `createResolvablesWithReferences()` würde die
 * Produkte in Sulus Referenzverwaltung eintragen. Ein Sylius-Produkt ist aber
 * keine Sulu-Ressource; Sulu könnte weder seine Verwendung prüfen noch vor dem
 * Löschen warnen, und die Einträge zeigten ins Leere.
 */
final class ProductSelectionPropertyResolver implements PropertyResolverInterface
{
    use ReadsStoredCodes;

    /**
     * @param array<string, mixed> $params
     */
    public function resolve(mixed $data, string $locale, array $params = []): ContentView
    {
        $codes = $this->readCodes($data);

        if ([] === $codes) {
            return ContentView::create([], ['codes' => [], ...$params]);
        }

        /** @var string $resourceLoaderKey */
        $resourceLoaderKey = $params['resourceLoader'] ?? ProductResourceLoader::getKey();

        return ContentView::createResolvables(
            $codes,
            $resourceLoaderKey,
            ['codes' => $codes, ...$params],
        );
    }

    public static function getType(): string
    {
        return 'wsc_sylius_product_selection';
    }
}
