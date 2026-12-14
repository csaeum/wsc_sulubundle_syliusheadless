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

namespace WSC\SuluSyliusHeadlessBundle\Admin;

use Sulu\Component\Rest\ListBuilder\PaginatedRepresentation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Product;
use WSC\SuluSyliusHeadlessBundle\Catalog\ProductRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Liefert die Produktliste für das Auswahlfeld im Sulu-Admin.
 *
 * Antwortet in der Form, die Sulus Listen erwarten — dieselbe, die auch die
 * eigenen Listen des Systems liefern. Dadurch genügt die vorhandene
 * React-Komponente, und das Bundle braucht keinen eigenen Admin-Build.
 *
 * Die Zeilen tragen als `id` den **Produktcode**. Der ist stabil, lesbar und
 * genau das, was in der Seite gespeichert wird; die numerische Sylius-ID wäre
 * an dieser Stelle eine zweite Kennung ohne Nutzen.
 */
final readonly class ProductSelectionController
{
    /**
     * Der Schlüssel, unter dem die Einträge in der Antwort stehen. Sulu erwartet
     * ihn genau so, wie er in `sulu_admin.resources` hinterlegt ist.
     */
    public const string RESOURCE_KEY = 'wsc_sylius_products';

    /**
     * Grenze für das Nachladen bereits ausgewählter Produkte. Die Shop-API kennt
     * keinen Filter nach Code, jedes ausgewählte Produkt kostet deshalb einen
     * eigenen (zwischengespeicherten) Aufruf. Eine Auswahl jenseits dieser
     * Grösse wäre redaktionell ohnehin nicht mehr zu pflegen.
     */
    private const int MAX_SELECTED = 100;

    public function __construct(
        private ProductRepository $products,
        private ShopContextResolver $contextResolver,
    ) {
    }

    public function listAction(Request $request): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (ShopContextException $exception) {
            // Der Admin soll die Ursache sehen statt einer leeren Liste: Eine
            // fehlende Zuordnung ist ein Konfigurationsfehler, kein Zustand.
            return $this->problem($exception->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $ids = $this->readIds($request);

        try {
            return new JsonResponse(
                null !== $ids
                    ? $this->selectedProducts($ids, $context)
                    : $this->productPage($request, $context),
            );
        } catch (SyliusApiException $exception) {
            return $this->problem($exception->getMessage(), Response::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * Der Shop-Kontext zur Anfrage aus dem Admin.
     *
     * @throws ShopContextException
     */
    private function resolveContext(Request $request): CatalogCacheContext
    {
        $webspace = $request->query->get('webspace');

        return $this->contextResolver->resolveForLocale(
            (string) $request->query->get('locale', ''),
            \is_string($webspace) && '' !== $webspace ? $webspace : null,
        );
    }

    private function problem(string $detail, int $status): JsonResponse
    {
        return new JsonResponse(['detail' => $detail], $status);
    }

    /**
     * Ein einzelnes Produkt.
     *
     * Die Einzelauswahl im Admin lädt das gewählte Produkt über diesen Weg
     * ({@see SingleSelectionStore}), nicht über die Liste. Fehlt die Route,
     * bricht die Admin-Oberfläche mit einer leeren Seite ab — sie wirft dann
     * beim Aufbau des Formulars, bevor irgendetwas gezeichnet ist.
     *
     * Ein **404** ist hier kein Fehler, sondern die Auskunft „gibt es nicht
     * mehr". Sulu wertet genau diesen Status aus und leert das Feld, statt die
     * Maske scheitern zu lassen.
     */
    public function detailAction(string $id, Request $request): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (ShopContextException $exception) {
            return $this->problem($exception->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            return new JsonResponse($this->toRow($this->products->findByCode($id, $context)));
        } catch (SyliusApiNotFoundException) {
            return $this->problem(
                \sprintf('Das Produkt "%s" gibt es im Shop nicht mehr.', $id),
                Response::HTTP_NOT_FOUND,
            );
        } catch (SyliusApiException $exception) {
            return $this->problem($exception->getMessage(), Response::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * Eine Seite der Produktliste, gegebenenfalls gefiltert.
     *
     * @return array<string, mixed>
     */
    private function productPage(Request $request, CatalogCacheContext $context): array
    {
        $page = \max(1, $request->query->getInt('page', 1));
        $limit = \max(1, $request->query->getInt('limit', 10));

        $filters = [];
        $search = $request->query->get('search');

        if (\is_string($search) && '' !== $search) {
            // Achtung: Die Shop-API kennt weder `search` noch `name`. Beides
            // wird stillschweigend übergangen und liefert den ganzen Katalog.
            // Gefiltert wird ausschliesslich über `translations.name`.
            $filters['translations.name'] = $search;
        }

        $result = $this->products->findAll($context, $page, $limit, $filters);

        return $this->represent(
            \array_map(fn (Product $product): array => $this->toRow($product), $result->products),
            $page,
            $limit,
            $result->totalItems,
        );
    }

    /**
     * Die bereits ausgewählten Produkte, damit das Feld sie anzeigen kann.
     *
     * @param list<string> $codes
     *
     * @return array<string, mixed>
     */
    private function selectedProducts(array $codes, CatalogCacheContext $context): array
    {
        $rows = [];

        foreach (\array_slice($codes, 0, self::MAX_SELECTED) as $code) {
            try {
                $rows[] = $this->toRow($this->products->findByCode($code, $context));
            } catch (SyliusApiNotFoundException) {
                // Im Shop entfernt. Die Zeile fällt weg; die Auswahl bleibt
                // bearbeitbar, statt dass die Maske mit einem Fehler stehen
                // bleibt.
                continue;
            }
        }

        return $this->represent($rows, 1, \max(1, \count($rows)), \count($rows));
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function represent(array $rows, int $page, int $limit, int $total): array
    {
        return (new PaginatedRepresentation($rows, self::RESOURCE_KEY, $page, $limit, $total))->toArray();
    }

    /**
     * Eine Zeile der Liste.
     *
     * `image` hat die Form, die Sulus Spaltentyp `thumbnails` erwartet. Die
     * Adresse liefert der Shop fertig mit; zusammengebaut wird hier nichts.
     *
     * @return array<string, mixed>
     */
    private function toRow(Product $product): array
    {
        $image = $product->mainImage();
        $price = $product->displayPrice();

        return [
            'id' => $product->code,
            'code' => $product->code,
            'name' => '' !== $product->name ? $product->name : $product->code,
            'price' => $price?->toDecimal(),
            'image' => null !== $image ? ['sulu-40x40' => $image->url] : null,
        ];
    }

    /**
     * Liest die Codes bereits ausgewählter Produkte.
     *
     * Sulu schickt sie als `ids`, kommagetrennt. Fehlt der Parameter ganz, ist
     * eine gewöhnliche Listenabfrage gemeint — ein **leerer** Parameter dagegen
     * bedeutet „nichts ausgewählt" und muss eine leere Liste ergeben, nicht den
     * ganzen Katalog.
     *
     * @return list<string>|null
     */
    private function readIds(Request $request): ?array
    {
        $ids = $request->query->get('ids');

        if (!\is_string($ids)) {
            return null;
        }

        return \array_values(\array_filter(
            \array_map('\trim', \explode(',', $ids)),
            static fn (string $code): bool => '' !== $code,
        ));
    }
}
