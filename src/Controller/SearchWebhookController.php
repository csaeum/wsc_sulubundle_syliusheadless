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

namespace WSC\SuluSyliusHeadlessBundle\Controller;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Search\DocumentType;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\DocumentWriter;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ProductIndexer;
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\WebhookSignature;

/**
 * Nimmt die Meldung des Shops entgegen, welche Produkte sich geändert haben.
 *
 * Erwartet wird ein JSON-Rumpf mit den betroffenen Produktcodes:
 *
 * ```json
 * {"updated": ["Winter_Cap"], "removed": ["Alte_Tasse"]}
 * ```
 *
 * Gegenstück ist der Sender im Sylius-Bundle. Bis es ihn gibt, lässt sich der
 * Endpunkt mit einer selbst berechneten Signatur prüfen — die Rechnung steht in
 * `docs/setup.md`.
 *
 * **Was hier nicht passiert:** kein Voll-Neuaufbau. Diese Meldung frischt genau
 * die genannten Dokumente auf; alles andere bleibt, wie es ist.
 */
final readonly class SearchWebhookController
{
    public function __construct(
        private WebhookSignature $signature,
        private ProductIndexer $productIndexer,
        private DocumentWriter $writer,
        private IndexManager $indexManager,
        private ShopContextResolver $contextResolver,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function productsAction(Request $request): JsonResponse
    {
        if (!$this->signature->isConfigured()) {
            // Nicht eingerichtet heisst: gibt es nicht. Ein 403 verriete, dass
            // hier etwas zu holen wäre.
            return new JsonResponse(['error' => 'Nicht eingerichtet.'], Response::HTTP_NOT_FOUND);
        }

        $payload = $request->getContent();

        if (!$this->signature->verify(
            $payload,
            $request->headers->get(WebhookSignature::SIGNATURE_HEADER),
            $request->headers->get(WebhookSignature::TIMESTAMP_HEADER),
        )) {
            // Ohne Einzelheiten: Sie wären eine Anleitung zum Nachbessern. Das
            // Geheimnis und die Signatur gehören auch nicht ins Log.
            $this->logger->warning('Suchindex: Meldung mit ungültiger Signatur abgewiesen.');

            return new JsonResponse(['error' => 'Signatur ungültig.'], Response::HTTP_UNAUTHORIZED);
        }

        $codes = $this->readCodes($payload);

        if (null === $codes) {
            return new JsonResponse(
                ['error' => 'Rumpf muss {"updated": [...], "removed": [...]} enthalten.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        try {
            return new JsonResponse($this->apply($codes['updated'], $codes['removed']));
        } catch (SearchIndexException | ShopContextException | SyliusApiException $exception) {
            $this->logger->error('Suchindex: Meldung konnte nicht verarbeitet werden: {grund}', [
                'grund' => $exception->getMessage(),
            ]);

            // 502, damit der Sender es später erneut versuchen kann: Die
            // Meldung war in Ordnung, die Verarbeitung nicht.
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * @param list<string> $updated
     * @param list<string> $removed
     *
     * @return array<string, mixed>
     */
    private function apply(array $updated, array $removed): array
    {
        $result = [];

        foreach ($this->writer->targetsFor() as $target) {
            $indices = $this->indexManager->liveIndices($target);

            if ([] === $indices) {
                $result[$target->describe()] = 'kein Index';

                continue;
            }

            $context = $this->contextResolver->forWebspace($target->webspaceKey, $target->suluLocale);
            $missing = $this->productIndexer->indexCodes($indices[0], $context, $updated);

            foreach ([...$removed, ...$missing] as $code) {
                $this->writer->remove($target, DocumentType::Product->documentId($code));
            }

            $result[$target->describe()] = [
                'aktualisiert' => \count($updated) - \count($missing),
                'entfernt' => \count($removed) + \count($missing),
            ];
        }

        return $result;
    }

    /**
     * @return array{updated: list<string>, removed: list<string>}|null
     */
    private function readCodes(string $payload): ?array
    {
        try {
            $data = \json_decode($payload, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!\is_array($data)) {
            return null;
        }

        $updated = $this->stringList($data['updated'] ?? []);
        $removed = $this->stringList($data['removed'] ?? []);

        if (null === $updated || null === $removed) {
            return null;
        }

        return ['updated' => $updated, 'removed' => $removed];
    }

    /**
     * @return list<string>|null
     */
    private function stringList(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }

        $codes = [];

        foreach ($value as $code) {
            if (!\is_string($code) || '' === $code) {
                return null;
            }

            $codes[] = $code;
        }

        return $codes;
    }
}
