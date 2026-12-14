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

namespace WSC\SuluSyliusHeadlessBundle\Client;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiServerException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiTimeoutException;

/**
 * Die einzige Stelle, über die das Bundle mit der Sylius Shop-API spricht.
 *
 * Liefert dekodierte Antworten als Arrays; die Abbildung auf typisierte Objekte
 * ist Sache der darüberliegenden Schicht. Fehler werden nie verschluckt: Jeder
 * Fehlerfall wirft eine eigene Ausnahme, damit Aufrufer unterscheiden können,
 * ob ein Produkt fehlt oder der Shop nicht erreichbar ist.
 */
final readonly class SyliusApiClient
{
    /**
     * JSON-LD statt JSON, weil erst damit `hydra:totalItems` und `hydra:view`
     * mitgeliefert werden — ohne sie gäbe es keine Paginierung.
     */
    private const string ACCEPT = 'application/ld+json';

    /**
     * API Platform verlangt für PATCH diesen Typ; mit application/json
     * antwortet der Shop mit 415.
     */
    private const string PATCH_CONTENT_TYPE = 'application/merge-patch+json';

    private string $baseUrl;

    public function __construct(
        private HttpClientInterface $httpClient,
        string $baseUrl,
        private float $timeout = 5.0,
        private float $maxDuration = 10.0,
        private LoggerInterface $logger = new NullLogger(),
        private bool $debug = false,
        private float $slowCallMs = 1000.0,
    ) {
        $this->baseUrl = \rtrim($baseUrl, '/');
    }

    /**
     * Die Basis-URL, gegen die dieser Client arbeitet.
     *
     * Wird für Fehlermeldungen und Cache-Schlüssel gebraucht: In Sylius
     * bestimmt der Hostname dieser Adresse, welcher Channel antwortet.
     */
    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Holt eine einzelne Ressource.
     *
     * @param array<string, scalar|array<int|string, scalar>> $query
     *
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = [], ?string $localeCode = null): array
    {
        return $this->request('GET', $path, ['query' => $query], $localeCode);
    }

    /**
     * Holt eine Liste und wertet die Hydra-Paginierung aus.
     *
     * @param array<string, scalar|array<int|string, scalar>> $query
     */
    public function getCollection(string $path, array $query = [], ?string $localeCode = null): PaginatedResult
    {
        return PaginatedResult::fromHydraResponse($this->get($path, $query, $localeCode));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload = [], ?string $localeCode = null): array
    {
        return $this->request('POST', $path, [
            'json' => $payload,
            'headers' => ['Content-Type' => self::ACCEPT],
        ], $localeCode);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function patch(string $path, array $payload = [], ?string $localeCode = null): array
    {
        return $this->request('PATCH', $path, [
            'json' => $payload,
            'headers' => ['Content-Type' => self::PATCH_CONTENT_TYPE],
        ], $localeCode);
    }

    /**
     * Ersetzt eine Ressource — beim Warenkorb der Weg für den Gutschein: Die Shop-API kennt
     * für `orders/{token}` kein PATCH (405), sondern nur PUT (gemessen, #29).
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function put(string $path, array $payload = [], ?string $localeCode = null): array
    {
        return $this->request('PUT', $path, ['json' => $payload], $localeCode);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $path, ?string $localeCode = null): array
    {
        return $this->request('DELETE', $path, [], $localeCode);
    }

    /**
     * Führt die Anfrage aus und übersetzt jeden Fehlerfall in eine eigene Ausnahme.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $options, ?string $localeCode): array
    {
        $url = $this->baseUrl . '/' . \ltrim($path, '/');
        $options = $this->buildOptions($options, $localeCode);
        $startedAt = \microtime(true);
        // Ab hier nur noch der geschwärzte Pfad: Log, Meldungen und Ausnahmen
        // tragen sonst den Warenkorb-Token (#25).
        $path = self::redactPath($path);

        try {
            $response = $this->httpClient->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $exception) {
            // Es kam keine Antwort an. Bei schreibenden Zugriffen bleibt offen,
            // ob der Shop die Anfrage trotzdem ausgeführt hat.
            // Die Meldung des Transports nennt die vollständige Adresse — und damit den
            // Warenkorb-Token. Geschwärzt wird sie hier, und die ursprüngliche Ausnahme
            // wird **nicht** als Vorgänger mitgegeben: Logger geben die ganze Kette aus.
            $reason = self::redactText($exception->getMessage());
            $this->logFailure($method, $path, $startedAt, $reason);

            throw new SyliusApiTimeoutException(
                \sprintf('Shop nicht erreichbar bei %s %s: %s', $method, $path, $reason),
            );
        }

        $this->logCall($method, $path, $statusCode, $startedAt);

        if ($statusCode >= 400) {
            throw $this->createHttpException($statusCode, $path, $response);
        }

        return $this->decode($response, $method, $path);
    }

    /**
     * Ergänzt die Anfrage um Zeitgrenzen, Accept-Header und die Sprache.
     *
     * Die Sprache wird doppelt mitgegeben: als Query `localeCode`, den die
     * Sylius-Filter auswerten, und als `Accept-Language`. Achtung: Eine
     * unbekannte Sprache quittiert der Shop mit HTTP 200 und Standardinhalten,
     * nicht mit einem Fehler.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function buildOptions(array $options, ?string $localeCode): array
    {
        $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $headers['Accept'] = self::ACCEPT;

        if (null !== $localeCode) {
            $headers['Accept-Language'] = $localeCode;

            $query = \is_array($options['query'] ?? null) ? $options['query'] : [];
            $query['localeCode'] ??= $localeCode;
            $options['query'] = $query;
        }

        $options['headers'] = $headers;
        $options['timeout'] = $this->timeout;
        $options['max_duration'] = $this->maxDuration;

        return $options;
    }

    /**
     * Ersetzt den Order-Token in einem Pfad durch einen Platzhalter.
     *
     * Wer den Token kennt, kann den Warenkorb übernehmen (siehe Sicherheitsbefund
     * in docs/architecture.md). Er darf deshalb weder in Logs noch in
     * Fehlermeldungen oder Ausnahmen stehen.
     */
    public static function redactPath(string $path): string
    {
        return self::redactText($path);
    }

    /**
     * Dasselbe für beliebigen Text, der eine Adresse enthalten kann — etwa die
     * Meldung eines Transportfehlers (`Could not resolve host for "https://…/orders/<token>"`).
     */
    public static function redactText(string $text): string
    {
        return \preg_replace('#(^|/)orders/[^/?\\#"\'\s]+#', '$1orders/{token}', $text) ?? $text;
    }

    private function createHttpException(int $statusCode, string $path, ResponseInterface $response): SyliusApiException
    {
        $detail = $this->extractErrorDetail($response);

        if (404 === $statusCode) {
            return new SyliusApiNotFoundException(
                $path,
                null !== $detail ? \sprintf('Im Shop nicht gefunden: %s (%s)', $path, $detail) : '',
            );
        }

        return new SyliusApiServerException(
            $statusCode,
            $path,
            null !== $detail
                ? \sprintf('Shop antwortete mit Status %d auf %s: %s', $statusCode, $path, $detail)
                : '',
            detail: $detail,
        );
    }

    /**
     * Liest die Fehlerbeschreibung aus der Antwort, wenn der Shop eine mitschickt.
     */
    private function extractErrorDetail(ResponseInterface $response): ?string
    {
        try {
            $content = $response->toArray(false);
        } catch (ExceptionInterface) {
            return null;
        }

        foreach (['hydra:description', 'detail', 'message'] as $key) {
            if (\is_string($content[$key] ?? null) && '' !== $content[$key]) {
                return $content[$key];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response, string $method, string $path): array
    {
        // 204 und leere Antworten sind bei DELETE der Normalfall.
        if (204 === $response->getStatusCode() || '' === $response->getContent(false)) {
            return [];
        }

        try {
            return $response->toArray();
        } catch (JsonException | ExceptionInterface $exception) {
            throw new SyliusApiException(
                \sprintf('Antwort auf %s %s war kein gültiges JSON: %s', $method, $path, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * Protokolliert einen beantworteten Aufruf (#36).
     *
     * Ohne Debug-Schalter erscheint nur, was Aufmerksamkeit braucht: Serverfehler (Fehler) und
     * langsame Aufrufe (Warnung). Mit Schalter steht jeder Aufruf im Log. Der Pfad ist geschwärzt
     * und ohne Query-String; Köpfe und Bodies werden nie ausgegeben.
     */
    private function logCall(string $method, string $path, int $statusCode, float $startedAt): void
    {
        $duration = $this->elapsedMilliseconds($startedAt);
        $context = [
            'method' => $method,
            'path' => $path,
            'status' => $statusCode,
            'duration_ms' => $duration,
        ];

        if ($statusCode >= 500) {
            $this->logger->error('Sylius Shop-API antwortet mit Status {status}: {method} {path}', $context);
        } elseif ($duration >= $this->slowCallMs) {
            $this->logger->warning('Sylius Shop-API langsam ({duration_ms} ms): {method} {path}', $context);
        } elseif ($this->debug) {
            $this->logger->debug('Sylius Shop-API: {method} {path}', $context);
        }
    }

    private function logFailure(string $method, string $path, float $startedAt, string $reason): void
    {
        $this->logger->error('Sylius Shop-API nicht erreichbar: {method} {path}', [
            'method' => $method,
            'path' => $path,
            'reason' => $reason,
            'duration_ms' => $this->elapsedMilliseconds($startedAt),
        ]);
    }

    private function elapsedMilliseconds(float $startedAt): float
    {
        return \round((\microtime(true) - $startedAt) * 1000, 1);
    }
}
