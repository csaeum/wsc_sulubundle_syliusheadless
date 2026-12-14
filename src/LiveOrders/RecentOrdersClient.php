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

namespace WSC\SuluSyliusHeadlessBundle\LiveOrders;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use WSC\SuluSyliusHeadlessBundle\Cart\HandoverSigner;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Holt die anonymisierte Liste der letzten Bestellungen aus Sylius (#47, Gegenstück: #17 im Sylius-Bundle).
 *
 * Der Aufruf ist signiert und kommt vom Server, nie aus dem Browser; das Geheimnis ist dasselbe wie bei der
 * Übergabe an den Checkout. Die Antwort liegt für `cacheTtl` Sekunden im Zwischenspeicher, sodass das
 * Widget den Shop nicht belastet, egal wie viele Besucher es laden. Ein Fehler wird kurz gemerkt
 * ({@see FAILURE_TTL}), damit ein gestörter Shop nicht bei jedem Seitenaufruf neu abgefragt wird.
 *
 * Fehler führen nie zu einer Ausnahme nach aussen: Das Widget ist Zierde und bleibt dann leer.
 */
final readonly class RecentOrdersClient
{
    private const int MIN_SECRET_LENGTH = 32;
    private const int FAILURE_TTL = 30;
    private const int MAX_ENTRIES = 50;

    public function __construct(
        private HttpClientInterface $httpClient,
        private SyliusApiClient $api,
        private CacheInterface $cache,
        private ClockInterface $clock,
        private ?string $secret,
        private string $path = '/wsc/sulu/recent-orders',
        private int $cacheTtl = 60,
        private float $timeout = 3.0,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function isConfigured(): bool
    {
        return null !== $this->secret && \strlen($this->secret) >= self::MIN_SECRET_LENGTH;
    }

    /**
     * @return list<LiveOrder>
     */
    public function recent(string $channelCode): array
    {
        if (!$this->isConfigured() || 1 !== \preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $channelCode)) {
            return [];
        }

        $key = 'wsc_live_orders_' . \hash('sha256', $this->api->baseUrl() . '|' . $channelCode);

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->cache->get($key, function (ItemInterface $item) use ($channelCode): array {
            $rows = $this->fetch($channelCode);

            $item->expiresAfter(null === $rows ? self::FAILURE_TTL : $this->cacheTtl);

            return $rows ?? [];
        });

        $orders = [];

        foreach ($rows as $row) {
            $order = LiveOrder::fromArray($row);

            if (null !== $order) {
                $orders[] = $order;
            }
        }

        return \array_slice($orders, 0, self::MAX_ENTRIES);
    }

    /**
     * @return list<mixed>|null null bei einer Störung
     */
    private function fetch(string $channelCode): ?array
    {
        $origin = $this->origin();

        if (null === $origin || null === $this->secret) {
            return null;
        }

        $path = \rtrim($this->path, '/') . '/' . $channelCode;
        $timestamp = $this->clock->now()->getTimestamp();

        try {
            $response = $this->httpClient->request('GET', $origin . $path, [
                'headers' => [
                    'Accept' => 'application/json',
                    'X-WSC-Timestamp' => (string) $timestamp,
                    'X-WSC-Signature' => (new HandoverSigner($this->secret))->sign('GET', $path, '', $timestamp),
                ],
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout * 2,
                'max_redirects' => 0,
            ]);

            $status = $response->getStatusCode();
            $content = 200 === $status ? $response->getContent() : '';
        } catch (ExceptionInterface $exception) {
            $this->logger->error('Live orders: shop not reachable ({type}).', ['type' => $exception::class]);

            return null;
        }

        if (200 !== $status) {
            $this->logger->error('Live orders: shop answered with status {status}.', ['status' => $status]);

            return null;
        }

        $data = \json_decode($content, true);
        $orders = \is_array($data) ? ($data['orders'] ?? null) : null;

        return \is_array($orders) ? \array_values($orders) : null;
    }

    private function origin(): ?string
    {
        $parts = \parse_url($this->api->baseUrl());
        $scheme = \is_array($parts) ? ($parts['scheme'] ?? null) : null;
        $host = \is_array($parts) ? ($parts['host'] ?? null) : null;

        if (!\is_string($scheme) || !\is_string($host)) {
            return null;
        }

        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
