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
use WSC\SuluSyliusHeadlessBundle\Catalog\Model\Taxon;
use WSC\SuluSyliusHeadlessBundle\Catalog\TaxonRepository;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

/**
 * Liefert den Kategoriebaum für den Sulu-Admin.
 *
 * Bedient zwei Stellen mit denselben Daten: das Auswahlfeld für Kategorien
 * (#14) und die Datenquelle des Produktlisten-Blocks (#15).
 *
 * **Der ganze Baum kommt in einer Antwort.** Sulus Baum-Darstellung könnte
 * ebenenweise nachfragen (`parentId`), aber `TaxonRepository::findTree()` baut
 * den Baum ohnehin am Stück, und Kategorien zählt man in Dutzenden. Ein
 * Nachladen je Ebene wäre mehr Aufwand für weniger Antwortzeit.
 */
final readonly class TaxonSelectionController
{
    public const string RESOURCE_KEY = 'wsc_sylius_taxons';

    /**
     * Ebenen, die der Auswahl-Dialog zeigt. Tiefer verschachtelte Kategorien
     * sind im Handel die Ausnahme; die Grenze hält die Zahl der Aufrufe im
     * Rahmen, falls ein Katalog es doch übertreibt.
     */
    private const int MAX_DEPTH = 4;

    public function __construct(
        private TaxonRepository $taxons,
        private ShopContextResolver $contextResolver,
    ) {
    }

    public function listAction(Request $request): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (ShopContextException $exception) {
            return $this->problem($exception->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            $tree = $this->taxons->findTree($context, self::MAX_DEPTH);
        } catch (SyliusApiException $exception) {
            return $this->problem($exception->getMessage(), Response::HTTP_BAD_GATEWAY);
        }

        $codes = $this->readIds($request);

        if (null !== $codes) {
            // Die Mehrfachauswahl fragt ihre gespeicherten Einträge über die
            // Liste ab. Gesucht wird im bereits geladenen Baum, statt je Code
            // erneut beim Shop nachzufragen.
            return new JsonResponse($this->represent($this->findInTree($tree, $codes)));
        }

        return new JsonResponse($this->represent(\array_map(
            fn (Taxon $taxon): array => $this->toRow($taxon),
            $tree,
        )));
    }

    /**
     * Eine einzelne Kategorie.
     *
     * Die Einzelauswahl lädt ihren Wert über diese Route, nicht über die Liste.
     * Fehlt sie, bleibt die Seitenbearbeitung im Admin weiss — dieselbe Falle
     * wie bei den Produkten.
     */
    public function detailAction(string $id, Request $request): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (ShopContextException $exception) {
            return $this->problem($exception->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            return new JsonResponse($this->toRow($this->taxons->findByCode($id, $context)));
        } catch (SyliusApiNotFoundException) {
            // Sulu wertet genau diesen Status aus und leert das Feld.
            return $this->problem(
                \sprintf('Die Kategorie "%s" gibt es im Shop nicht mehr.', $id),
                Response::HTTP_NOT_FOUND,
            );
        } catch (SyliusApiException $exception) {
            return $this->problem($exception->getMessage(), Response::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * Eine Zeile des Baums.
     *
     * `hasChildren` steuert das Aufklapp-Dreieck; die Kinder stehen unter
     * `_embedded` und werden von Sulus Baum-Darstellung von dort gelesen.
     *
     * @return array<string, mixed>
     */
    private function toRow(Taxon $taxon): array
    {
        $row = [
            'id' => $taxon->code,
            'code' => $taxon->code,
            'name' => '' !== $taxon->name ? $taxon->name : $taxon->code,
            'slug' => $taxon->slug,
            'hasChildren' => $taxon->hasChildren(),
        ];

        if ([] !== $taxon->children()) {
            $row['_embedded'] = [
                self::RESOURCE_KEY => \array_map(fn (Taxon $child): array => $this->toRow($child), $taxon->children()),
            ];
        }

        return $row;
    }

    /**
     * Sucht die genannten Codes im geladenen Baum, ohne Verschachtelung.
     *
     * @param list<Taxon>  $tree
     * @param list<string> $codes
     *
     * @return list<array<string, mixed>>
     */
    private function findInTree(array $tree, array $codes): array
    {
        $found = [];

        foreach ($codes as $code) {
            foreach ($tree as $root) {
                $taxon = $root->findByCode($code);

                if (null !== $taxon) {
                    $row = $this->toRow($taxon);
                    unset($row['_embedded']);
                    $found[] = $row;

                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function represent(array $rows): array
    {
        $total = \count($rows);

        return (new PaginatedRepresentation($rows, self::RESOURCE_KEY, 1, \max(1, $total), $total))->toArray();
    }

    /**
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

    /**
     * Die Codes bereits ausgewählter Kategorien; `null`, wenn der Parameter
     * ganz fehlt und damit der Baum gemeint ist.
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

    private function problem(string $detail, int $status): JsonResponse
    {
        return new JsonResponse(['detail' => $detail], $status);
    }
}
