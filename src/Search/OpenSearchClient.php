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

namespace WSC\SuluSyliusHeadlessBundle\Search;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexUnavailableException;

/**
 * Die einzige Stelle, über die das Bundle mit OpenSearch spricht.
 *
 * Bewusst über `symfony/http-client` und nicht über `opensearch-project/opensearch-php`:
 * Die gebrauchten Aufrufe sind eine Handvoll HTTP-Anfragen, und mit demselben
 * Client wie beim Shop laufen die Tests im selben Muster — gegen einen
 * Mock-Client, ohne laufenden Dienst (#58).
 *
 * Ein nicht erreichbarer Index ist kein Programmfehler, sondern ein Betriebszustand:
 * Er wird als eigene Ausnahme gemeldet, damit die Suchseite ihn auffangen kann,
 * ohne jeden anderen Fehler mit zu verdecken.
 */
final readonly class OpenSearchClient
{
    private const string JSON = 'application/json';

    /**
     * Der Bulk-Endpunkt nimmt zeilenweises JSON, kein JSON-Dokument.
     */
    private const string NDJSON = 'application/x-ndjson';

    private ?string $baseUrl;

    public function __construct(
        private HttpClientInterface $httpClient,
        ?string $baseUrl,
        private float $timeout = 2.0,
        private float $maxDuration = 10.0,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        $baseUrl = null !== $baseUrl ? \rtrim($baseUrl, '/') : null;
        $this->baseUrl = '' !== $baseUrl ? $baseUrl : null;
    }

    /**
     * Ist überhaupt eine Adresse hinterlegt?
     *
     * Ohne Adresse ist die Suche nicht eingerichtet — ein Zustand, den der
     * Aufrufer erklären können soll, statt in einen Verbindungsfehler zu laufen.
     */
    public function isConfigured(): bool
    {
        return null !== $this->baseUrl;
    }

    public function baseUrl(): ?string
    {
        return $this->baseUrl;
    }

    /**
     * Antwortet der Dienst?
     *
     * @return array<string, mixed> Die Kennung des Servers, für die Ausgabe auf der Konsole
     *
     * @throws SearchIndexException
     */
    public function info(): array
    {
        return $this->send('GET', '/')['body'];
    }

    public function indexExists(string $index): bool
    {
        return 404 !== $this->send('HEAD', '/' . $index, tolerated: [404])['status'];
    }

    /**
     * @param array<string, mixed> $definition Einstellungen und Mapping, siehe {@see IndexSchema}
     *
     * @throws SearchIndexException
     */
    public function createIndex(string $index, array $definition): void
    {
        $this->send('PUT', '/' . $index, ['json' => $definition]);
    }

    /**
     * Löscht einen Index; ein bereits fehlender Index ist kein Fehler.
     *
     * @throws SearchIndexException
     */
    public function deleteIndex(string $index): void
    {
        $this->send('DELETE', '/' . $index, tolerated: [404]);
    }

    /**
     * Die Indizes, auf die ein Alias derzeit zeigt.
     *
     * @return list<string>
     *
     * @throws SearchIndexException
     */
    public function indicesForAlias(string $alias): array
    {
        $response = $this->send('GET', '/_alias/' . $alias, tolerated: [404]);

        if (404 === $response['status']) {
            return [];
        }

        return \array_map(\strval(...), \array_keys($response['body']));
    }

    /**
     * Hängt einen Alias um — in einem Schritt, damit es keine Lücke gibt.
     *
     * OpenSearch führt die Aktionen einer Anfrage gemeinsam aus. Erst entfernen
     * und dann hinzufügen wären zwei Anfragen und damit ein Zeitraum, in dem
     * die Suche ins Leere zeigt.
     *
     * @param list<array<string, mixed>> $actions
     *
     * @throws SearchIndexException
     */
    public function updateAliases(array $actions): void
    {
        if ([] === $actions) {
            return;
        }

        $this->send('POST', '/_aliases', ['json' => ['actions' => $actions]]);
    }

    /**
     * Schreibt Dokumente in einen Index.
     *
     * @param array<string, array<string, mixed>> $documents Kennung des Dokuments als Schlüssel
     *
     * @return int Zahl der geschriebenen Dokumente
     *
     * @throws SearchIndexException
     */
    public function bulkIndex(string $index, array $documents): int
    {
        if ([] === $documents) {
            return 0;
        }

        $lines = '';

        foreach ($documents as $id => $document) {
            $lines .= $this->encodeLine(['index' => ['_index' => $index, '_id' => $id]]);
            $lines .= $this->encodeLine($document);
        }

        $response = $this->send('POST', '/_bulk', [
            'body' => $lines,
            'headers' => ['Content-Type' => self::NDJSON],
        ]);

        $this->assertBulkSucceeded($response['body'], $index);

        return \count($documents);
    }

    /**
     * Schreibt ein einzelnes Dokument.
     *
     * Für die laufende Aktualisierung aus Ereignissen: Ein Bulk-Aufruf für ein
     * Dokument wäre derselbe Weg mit mehr Umschweifen — und sein Fehlerbild
     * (Status 200 trotz Ablehnung) braucht man hier nicht.
     *
     * @param array<string, mixed> $document
     *
     * @throws SearchIndexException
     */
    public function indexDocument(string $index, string $id, array $document): void
    {
        $this->send('PUT', \sprintf('/%s/_doc/%s', $index, \rawurlencode($id)), ['json' => $document]);
    }

    /**
     * Entfernt ein einzelnes Dokument.
     *
     * Ein bereits fehlendes Dokument ist kein Fehler: Wird eine Seite
     * depubliziert, die nie im Index stand, ist der gewünschte Zustand ja
     * bereits erreicht.
     *
     * @throws SearchIndexException
     */
    public function deleteDocument(string $index, string $id): void
    {
        $this->send('DELETE', \sprintf('/%s/_doc/%s', $index, \rawurlencode($id)), tolerated: [404]);
    }

    /**
     * Macht geschriebene Dokumente sofort auffindbar.
     *
     * Im Betrieb nicht nötig — OpenSearch tut das von selbst, nur eben mit
     * Verzögerung. Für den Neuaufbau und für Prüfungen ist die Verzögerung
     * aber genau das, was einen Lauf scheinbar fehlschlagen lässt.
     *
     * @throws SearchIndexException
     */
    public function refresh(string $index): void
    {
        $this->send('POST', '/' . $index . '/_refresh');
    }

    /**
     * Führt eine Suche aus.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     *
     * @throws SearchIndexException
     */
    public function search(string $index, array $body): array
    {
        return $this->send('POST', '/' . $index . '/_search', ['json' => $body])['body'];
    }

    /**
     * Führt die Anfrage aus und übersetzt jeden Fehlerfall in eine Ausnahme.
     *
     * @param array<string, mixed> $options
     * @param list<int>            $tolerated Statuscodes, die der Aufrufer selbst deutet
     *
     * @return array{status: int, body: array<string, mixed>}
     *
     * @throws SearchIndexException
     */
    private function send(string $method, string $path, array $options = [], array $tolerated = []): array
    {
        if (null === $this->baseUrl) {
            throw new SearchIndexUnavailableException(
                'Für den Suchindex ist keine Adresse hinterlegt. Sie gehört unter '
                . '"wsc_sulu_sylius_headless.search.base_url" und wird aus einer '
                . 'Umgebungsvariablen gelesen, etwa http://opensearch:9200 — nie ins Repository.',
            );
        }

        $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $headers['Accept'] = self::JSON;
        $headers['Content-Type'] ??= self::JSON;

        $options['headers'] = $headers;
        $options['timeout'] = $this->timeout;
        $options['max_duration'] = $this->maxDuration;

        $startedAt = \microtime(true);

        try {
            $response = $this->httpClient->request($method, $this->baseUrl . $path, $options);
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $exception) {
            $this->logger->error('Suchindex nicht erreichbar: {method} {path}', [
                'method' => $method,
                'path' => $path,
                'reason' => $exception->getMessage(),
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            throw new SearchIndexUnavailableException(
                \sprintf('Suchindex nicht erreichbar bei %s %s: %s', $method, $path, $exception->getMessage()),
                0,
                $exception,
            );
        }

        $this->logger->debug('Suchindex: {method} {path}', [
            'method' => $method,
            'path' => $path,
            'status' => $statusCode,
            'duration_ms' => $this->elapsedMilliseconds($startedAt),
        ]);

        if ($statusCode >= 400 && !\in_array($statusCode, $tolerated, true)) {
            throw new SearchIndexException(\sprintf(
                'Suchindex antwortete mit Status %d auf %s %s%s',
                $statusCode,
                $method,
                $path,
                null !== ($reason = $this->extractReason($response)) ? ': ' . $reason : '',
            ));
        }

        return ['status' => $statusCode, 'body' => $this->decode($response, $method, $path)];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response, string $method, string $path): array
    {
        try {
            // HEAD und Fehlerantworten tragen keinen oder keinen deutbaren
            // Inhalt; beides ist hier kein Grund abzubrechen.
            if ('' === $response->getContent(false)) {
                return [];
            }

            /** @var array<string, mixed> $decoded */
            $decoded = $response->toArray(false);

            return $decoded;
        } catch (ExceptionInterface $exception) {
            throw new SearchIndexException(
                \sprintf('Antwort auf %s %s war kein gültiges JSON: %s', $method, $path, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * OpenSearch beschreibt den Grund in `error.reason`; ohne ihn bliebe nur
     * der Statuscode, und der sagt bei einem abgelehnten Mapping nichts.
     */
    private function extractReason(ResponseInterface $response): ?string
    {
        try {
            $content = $response->toArray(false);
        } catch (ExceptionInterface) {
            return null;
        }

        $error = $content['error'] ?? null;

        if (\is_string($error) && '' !== $error) {
            return $error;
        }

        if (\is_array($error) && \is_string($error['reason'] ?? null) && '' !== $error['reason']) {
            return $error['reason'];
        }

        return null;
    }

    /**
     * Der Bulk-Endpunkt antwortet auch dann mit 200, wenn einzelne Dokumente
     * abgelehnt wurden — bei `dynamic: strict` genau der Fall, der auffallen
     * muss. Wer nur den Statuscode prüft, hält einen halben Index für einen
     * vollen.
     *
     * @param array<string, mixed> $body
     *
     * @throws SearchIndexException
     */
    private function assertBulkSucceeded(array $body, string $index): void
    {
        if (true !== ($body['errors'] ?? false)) {
            return;
        }

        $items = \is_array($body['items'] ?? null) ? $body['items'] : [];

        foreach ($items as $item) {
            $result = \is_array($item) ? ($item['index'] ?? null) : null;
            $error = \is_array($result) ? ($result['error'] ?? null) : null;

            if (\is_array($error)) {
                throw new SearchIndexException(\sprintf(
                    'Der Index "%s" hat das Dokument "%s" abgelehnt: %s',
                    $index,
                    \is_scalar($result['_id'] ?? null) ? (string) $result['_id'] : '?',
                    \is_string($error['reason'] ?? null) ? $error['reason'] : 'ohne Angabe eines Grundes',
                ));
            }
        }

        throw new SearchIndexException(\sprintf('Der Index "%s" hat Dokumente abgelehnt.', $index));
    }

    /**
     * @param array<string, mixed> $line
     */
    private function encodeLine(array $line): string
    {
        return \json_encode($line, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function elapsedMilliseconds(float $startedAt): float
    {
        return \round((\microtime(true) - $startedAt) * 1000, 1);
    }
}
