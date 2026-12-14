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
 * Ein Shop, der nur in den Tests existiert.
 *
 * Antworten werden über den **Pfad** zugeordnet, nicht über die Reihenfolge:
 * Seit dem Shop-Kontext (#12) holt jeder Ablauf zuerst den Channel, und welcher
 * Aufruf der wievielte ist, hängt am Zwischenspeicher. Eine Zuordnung nach
 * Reihenfolge wäre damit nur noch Zufall.
 *
 * Die Channel-Antwort ist voreingestellt, weil sie in jedem Ablauf vorkommt und
 * in keinem Test die Aussage ist.
 */
final class ShopApiMock
{
    public const string BASE_URL = 'https://shop.example.com/api/v2/shop';

    /** @var array<string, \Closure(string, string): MockResponse> */
    private array $handlers = [];

    /** @var list<string> */
    private array $requestedUrls = [];

    /** @var list<array{method: string, url: string, body: string}> */
    private array $calls = [];

    public function __construct()
    {
        $this->onPath('channels', fn (): MockResponse => $this->collection([[
            'code' => 'FASHION_WEB',
            'baseCurrency' => '/api/v2/shop/currencies/USD',
            'defaultLocale' => '/api/v2/shop/locales/en_US',
            'locales' => ['/api/v2/shop/locales/en_US', '/api/v2/shop/locales/de_DE'],
        ]]));
    }

    /**
     * Der Handler bekommt die Adresse und, wenn er sie braucht, als zweites die HTTP-Methode:
     * Beim Gutschein (#29) gehören GET und PUT zum selben Pfad.
     *
     * @param \Closure(string, string): MockResponse $handler
     */
    public function onPath(string $path, \Closure $handler): self
    {
        $this->handlers[$path] = $handler;

        return $this;
    }

    /**
     * Die produktbezogenen Listen für Auswahlgruppen und -werte (`?productCode=`, #56).
     *
     * @param array<string, string>                 $groups Gruppen-Code zu Name
     * @param array<string, array{0: string, 1: string}> $values Wert-Code zu [Gruppen-Code, Name]
     */
    public function productOptions(array $groups, array $values): self
    {
        $this->onPath('product-options', fn (): MockResponse => $this->collection(\array_map(
            static fn (string $code, string $name): array => ['code' => $code, 'name' => $name],
            \array_keys($groups),
            $groups,
        )));
        $this->onPath('product-option-values', fn (): MockResponse => $this->collection(\array_map(
            static fn (string $code, array $value): array => [
                'code' => $code,
                'option' => '/api/v2/shop/product-options/' . $value[0],
                'value' => $value[1],
            ],
            \array_keys($values),
            $values,
        )));

        return $this;
    }

    public function httpClient(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options = []): MockResponse {
            $this->requestedUrls[] = $url;
            $this->calls[] = ['method' => $method, 'url' => $url, 'body' => \is_string($options['body'] ?? null) ? $options['body'] : ''];

            $path = \str_replace('api/v2/shop/', '', \ltrim((string) \parse_url($url, \PHP_URL_PATH), '/'));

            return isset($this->handlers[$path])
                ? ($this->handlers[$path])($url, $method)
                : $this->notFound();
        });
    }

    /**
     * Alle angefragten Adressen, ohne die Channel-Abfrage.
     *
     * @return list<string>
     */
    public function requestedUrls(): array
    {
        return \array_values(\array_filter(
            $this->requestedUrls,
            static fn (string $url): bool => !\str_contains($url, '/channels'),
        ));
    }

    /**
     * Die Aufrufe mit Methode und Body, in der Reihenfolge — ohne die Channel-Abfrage.
     *
     * @return list<array{method: string, url: string, body: string}>
     */
    public function calls(): array
    {
        return \array_values(\array_filter(
            $this->calls,
            static fn (array $call): bool => !\str_contains($call['url'], '/channels'),
        ));
    }

    /**
     * Wie oft ein Pfad angefragt wurde.
     */
    public function countCalls(string $pathFragment): int
    {
        return \count(\array_filter(
            $this->requestedUrls,
            static fn (string $url): bool => \str_contains($url, '/' . $pathFragment),
        ));
    }

    /**
     * @param list<array<string, mixed>> $members
     */
    public function collection(array $members, ?int $total = null): MockResponse
    {
        return $this->item([
            'hydra:totalItems' => $total ?? \count($members),
            'hydra:member' => $members,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function item(array $payload): MockResponse
    {
        return new MockResponse(\json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    public function notFound(): MockResponse
    {
        return new MockResponse('{}', ['http_code' => 404]);
    }

    /**
     * Der Shop antwortet, aber mit einer Störung (#20).
     */
    public function serverError(int $status = 503): MockResponse
    {
        return new MockResponse('{}', ['http_code' => $status]);
    }
}
