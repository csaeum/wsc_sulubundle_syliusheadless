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

namespace WSC\SuluSyliusHeadlessBundle\PriceBasis;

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
 * Fragt im Shop, auf welcher Steuerbasis die Preise eines Produkts stehen (#75, Gegenstück: #27 im Sylius-Bundle).
 *
 * Die Shop-API nennt an der Variante nur den Preis. Ob die Steuer darin steckt oder aufgeschlagen wird, weiss nur das
 * Sylius-Bundle `wsc_syliusbundle_suluintegration`. Der Aufruf ist signiert und kommt vom Server, das Geheimnis ist
 * dasselbe wie bei der Übergabe an den Checkout.
 *
 * Es wird nichts berechnet: Die Antwort sagt nur „zzgl." oder „inkl.", nie einen Betrag.
 *
 * Fehler führen nie zu einer Ausnahme nach aussen. Fehlt die Angabe, zeigt die Produktseite den Preis wie bisher ohne
 * Zusatz — lieber nichts behaupten. Ein Fehler wird kurz gemerkt ({@see FAILURE_TTL}), damit ein gestörter Shop nicht
 * bei jedem Seitenaufruf neu abgefragt wird.
 */
final readonly class PriceBasisClient
{
    private const int MIN_SECRET_LENGTH = 32;
    private const int FAILURE_TTL = 30;

    public function __construct(
        private HttpClientInterface $httpClient,
        private SyliusApiClient $api,
        private CacheInterface $cache,
        private ClockInterface $clock,
        private ?string $secret,
        private string $path = '/wsc/sulu/price-basis',
        private int $cacheTtl = 300,
        private float $timeout = 3.0,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function isConfigured(): bool
    {
        return null !== $this->secret && \strlen($this->secret) >= self::MIN_SECRET_LENGTH;
    }

    /**
     * Die Varianten des Produkts, bei denen der Shop die Steuer **auf** den Preis aufschlägt.
     *
     * Eine Variante, die nicht in der Liste steht, ist entweder inklusive Steuer oder unbekannt — in beiden Fällen
     * bekommt sie keinen Zusatz.
     *
     * @return list<string> Codes der Varianten
     */
    public function variantsWithTaxOnTop(string $channelCode, string $productCode): array
    {
        if (!$this->isConfigured() || !$this->isSafe($channelCode, 64) || !$this->isSafe($productCode, 255)) {
            return [];
        }

        $key = 'wsc_price_basis_' . \hash('sha256', $this->api->baseUrl() . '|' . $channelCode . '|' . $productCode);

        /** @var list<string> $codes */
        $codes = $this->cache->get($key, function (ItemInterface $item) use ($channelCode, $productCode): array {
            $codes = $this->fetch($channelCode, $productCode);

            $item->expiresAfter(null === $codes ? self::FAILURE_TTL : $this->cacheTtl);

            return $codes ?? [];
        });

        return $codes;
    }

    /**
     * @return list<string>|null null bei einer Störung
     */
    private function fetch(string $channelCode, string $productCode): ?array
    {
        $origin = $this->origin();

        if (null === $origin || null === $this->secret) {
            return null;
        }

        // Das Produkt steht im Pfad, weil die Signatur nur den Pfad abdeckt.
        $path = \rtrim($this->path, '/') . '/' . $channelCode . '/' . $productCode;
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
            $this->logger->error('Price basis: shop not reachable ({type}).', ['type' => $exception::class]);

            return null;
        }

        if (200 !== $status) {
            $this->logger->error('Price basis: shop answered with status {status}.', ['status' => $status]);

            return null;
        }

        $data = \json_decode($content, true);
        $variants = \is_array($data) ? ($data['variants'] ?? null) : null;

        if (!\is_array($variants)) {
            return null;
        }

        $codes = [];

        foreach ($variants as $code => $basis) {
            // Nur ein ausdrückliches `false` heisst „aufgeschlagen"; `null` (unbekannt) und `true` bleiben ohne Zusatz.
            if (\is_array($basis) && false === ($basis['includedInPrice'] ?? null)) {
                $codes[] = (string) $code;
            }
        }

        return $codes;
    }

    private function isSafe(string $value, int $maxLength): bool
    {
        return 1 === \preg_match('/^[A-Za-z0-9_.-]{1,' . $maxLength . '}$/', $value);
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
