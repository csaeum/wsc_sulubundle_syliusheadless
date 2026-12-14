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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopAvailability;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Holt die Produkte zu den in einer Seite gespeicherten Codes.
 *
 * Sulu ruft diesen Lader einmal je Seitenaufbau mit allen Codes auf, statt
 * Feld für Feld nachzufragen. Zurück kommt eine Karte Code → Produkt.
 *
 * **Ein fehlendes Produkt fehlt einfach in der Karte.** Damit ist „gelöschtes
 * Produkt bricht die Seite nicht" kein Sonderfall, den ein Template abfangen
 * müsste, sondern die normale Wirkungsweise: Was der Shop nicht mehr kennt,
 * erscheint nicht.
 */
final readonly class ProductResourceLoader implements ResourceLoaderInterface
{
    public const string RESOURCE_LOADER_KEY = 'wsc_sylius_product';

    public function __construct(
        private ProductRepository $products,
        private ShopContextResolver $contextResolver,
        private ShopAvailability $availability = new ShopAvailability(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param array<int, string|int> $ids    Produktcodes
     * @param array<string, mixed>   $params
     *
     * @return array<string, Product>
     */
    public function load(array $ids, ?string $locale, array $params = []): array
    {
        if ([] === $ids) {
            return [];
        }

        try {
            $context = $this->contextResolver->resolveForLocale($locale ?? '');
        } catch (ShopContextException | SyliusApiException $exception) {
            // Der Shop ist nicht da. Eine redaktionelle Seite darf daran nicht
            // scheitern — sie zeigt ihren übrigen Inhalt weiter, und der
            // Merker sorgt dafür, dass die leere Stelle erklärt wird (#20).
            $this->availability->markUnavailable($exception->getMessage());

            return [];
        }

        $products = [];

        foreach ($ids as $id) {
            $code = (string) $id;

            try {
                $products[$code] = $this->products->findByCode($code, $context);
            } catch (SyliusApiNotFoundException) {
                // Im Shop entfernt oder ausser Betrieb. Kein Grund, die ganze
                // Seite scheitern zu lassen — die Redaktion sieht es daran,
                // dass das Produkt nicht mehr erscheint.
                $this->logger->notice(
                    'Produkt "{code}" ist im Shop nicht mehr vorhanden und wird nicht angezeigt.',
                    ['code' => $code],
                );
            } catch (SyliusApiException $exception) {
                // Störung mitten in der Liste: Der Rest der Seite bleibt
                // stehen, die Lücke wird erklärt.
                $this->availability->markUnavailable($exception->getMessage());

                break;
            }
        }

        return $products;
    }

    public static function getKey(): string
    {
        return self::RESOURCE_LOADER_KEY;
    }
}
