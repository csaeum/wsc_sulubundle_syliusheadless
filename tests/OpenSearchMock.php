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

namespace WSC\SuluSyliusHeadlessBundle\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Ein OpenSearch, der nur in den Tests existiert.
 *
 * Zuordnung über Methode und Pfad wie beim {@see ShopApiMock}, nicht über die
 * Reihenfolge: Ob vor dem Umhängen eines Alias erst nachgesehen wird, welche
 * Indizes daran hängen, ist eine Frage der Umsetzung und soll die Tests nicht
 * brechen.
 *
 * Unbekannte Pfade antworten mit 404 — genau das tut ein OpenSearch, bei dem
 * der Index noch nicht angelegt wurde.
 */
final class OpenSearchMock
{
    public const string BASE_URL = 'http://opensearch.example:9200';

    /** @var array<string, MockResponse> */
    private array $handlers = [];

    /**
     * Antworten, die zusätzlich vom Inhalt der Anfrage abhängen.
     *
     * Gebraucht für die Suche: Beide Gruppen fragen denselben Pfad und
     * unterscheiden sich nur im Filter. Über die Reihenfolge zu unterscheiden
     * wäre eine Zusicherung darüber, welche Gruppe zuerst gefragt wird — genau
     * das soll offen bleiben.
     *
     * @var array<string, list<array{needle: string, response: MockResponse}>>
     */
    private array $bodyHandlers = [];

    /** @var list<array{method: string, path: string, body: string, headers: list<string>}> */
    private array $requests = [];

    /**
     * @param array<string, mixed>|string $body
     */
    public function on(string $method, string $path, array|string $body = [], int $status = 200): self
    {
        $payload = \is_string($body) ? $body : \json_encode($body, \JSON_THROW_ON_ERROR);

        $this->handlers[$this->key($method, $path)] = new MockResponse($payload, [
            'http_code' => $status,
            'response_headers' => ['Content-Type' => 'application/json'],
        ]);

        return $this;
    }

    public function httpClient(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $path = (string) \parse_url($url, \PHP_URL_PATH);
            $body = $options['body'] ?? '';

            /** @var list<string> $headers */
            $headers = \is_array($options['headers'] ?? null) ? \array_values($options['headers']) : [];

            $this->requests[] = [
                'method' => $method,
                'path' => $path,
                'body' => \is_string($body) ? $body : '',
                'headers' => $headers,
            ];

            $matched = $this->matchByBody($method, $path, \is_string($body) ? $body : '');

            if (null !== $matched) {
                return $matched;
            }

            return $this->handlers[$this->key($method, $path)] ?? new MockResponse(
                '{"error":{"reason":"no such index","type":"index_not_found_exception"},"status":404}',
                ['http_code' => 404, 'response_headers' => ['Content-Type' => 'application/json']],
            );
        });
    }

    /**
     * @return list<array{method: string, path: string, body: string, headers: list<string>}>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    /**
     * @return list<string> Methode und Pfad je Anfrage, für knappe Zusicherungen
     */
    public function calls(): array
    {
        return \array_map(
            static fn (array $request): string => $request['method'] . ' ' . $request['path'],
            $this->requests,
        );
    }

    /**
     * Der zuletzt gesendete Rumpf zu Methode und Pfad, bereits dekodiert.
     *
     * @return array<string, mixed>
     */
    public function lastBody(string $method, string $path): array
    {
        foreach (\array_reverse($this->requests) as $request) {
            if ($request['method'] === $method && $request['path'] === $path) {
                /** @var array<string, mixed> $decoded */
                $decoded = \json_decode($request['body'], true, 512, \JSON_THROW_ON_ERROR);

                return $decoded;
            }
        }

        return [];
    }

    /**
     * Der zuletzt gesendete Rumpf als Rohtext — für den Bulk-Endpunkt, dessen
     * Inhalt zeilenweises JSON ist und kein JSON-Dokument.
     */
    public function lastRawBody(string $method, string $path): string
    {
        foreach (\array_reverse($this->requests) as $request) {
            if ($request['method'] === $method && $request['path'] === $path) {
                return $request['body'];
            }
        }

        return '';
    }

    /**
     * Die Kopfzeilen der letzten Anfrage zu Methode und Pfad.
     *
     * Gebraucht für den Bulk-Endpunkt: Er verlangt einen eigenen Inhaltstyp,
     * und mit dem falschen lehnt OpenSearch die Anfrage ab.
     *
     * @return list<string>
     */
    public function lastHeaders(string $method, string $path): array
    {
        foreach (\array_reverse($this->requests) as $request) {
            if ($request['method'] === $method && $request['path'] === $path) {
                return $request['headers'];
            }
        }

        return [];
    }

    /**
     * Antwort für Anfragen, deren Rumpf `$needle` enthält.
     *
     * @param array<string, mixed>|string $body
     */
    public function onBodyContaining(
        string $method,
        string $path,
        string $needle,
        array|string $body = [],
        int $status = 200,
    ): self {
        $payload = \is_string($body) ? $body : \json_encode($body, \JSON_THROW_ON_ERROR);

        $this->bodyHandlers[$this->key($method, $path)][] = [
            'needle' => $needle,
            'response' => new MockResponse($payload, [
                'http_code' => $status,
                'response_headers' => ['Content-Type' => 'application/json'],
            ]),
        ];

        return $this;
    }

    private function matchByBody(string $method, string $path, string $body): ?MockResponse
    {
        foreach ($this->bodyHandlers[$this->key($method, $path)] ?? [] as $handler) {
            if (\str_contains($body, $handler['needle'])) {
                return $handler['response'];
            }
        }

        return null;
    }

    private function key(string $method, string $path): string
    {
        return \strtoupper($method) . ' ' . $path;
    }
}
