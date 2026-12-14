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

namespace WSC\SuluSyliusHeadlessBundle\Cart;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\CartRejectedException;
use WSC\SuluSyliusHeadlessBundle\Exception\CheckoutUnavailableException;

/**
 * Die Übergabe des Warenkorbs an den Checkout von Sylius (#30).
 *
 * Die Storefront von Sylius findet einen per Shop-API angelegten Warenkorb nicht von allein:
 * Sie sucht über Sitzung und Order-ID, die API über den Token. Deshalb fragt dieser Dienst
 * serverseitig, signiert, bei Sylius nach einer Übergabe-Adresse. Sie enthält nur einen
 * Einmal-Schlüssel, nie den Order-Token, und führt den Browser mit dem Warenkorb in den Checkout.
 *
 * Der Warenkorb bleibt, was er ist: Mengen, Gutschein und Preise hängen an der Bestellung im
 * Shop und gehen deshalb unverändert mit. Scheitert die Übergabe, ist nichts verloren — der
 * Besucher bleibt auf der Warenkorbseite und kann es erneut versuchen.
 *
 * Weder Token noch Schlüssel noch Adresse kommen ins Protokoll.
 */
final readonly class CheckoutHandover
{
    /** Das Geheimnis muss mindestens so lang sein wie auf der Sylius-Seite. */
    private const int MIN_SECRET_LENGTH = 32;

    private const string UNAVAILABLE = 'Die Kasse ist gerade nicht erreichbar. Ihr Warenkorb bleibt erhalten, bitte versuchen Sie es gleich noch einmal.';

    public function __construct(
        private HttpClientInterface $httpClient,
        private CartTokenStorage $tokens,
        private SyliusApiClient $api,
        private ClockInterface $clock,
        private ?string $secret,
        private string $path = '/wsc/sulu/handover',
        private float $timeout = 5.0,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Ob die Übergabe eingerichtet ist. Ohne Geheimnis zeigt die Seite keine Schaltfläche an,
     * statt einen Knopf anzubieten, der nur scheitern kann.
     */
    public function isConfigured(): bool
    {
        return null !== $this->secret && \strlen($this->secret) >= self::MIN_SECRET_LENGTH;
    }

    /**
     * Liefert die Adresse, auf die der Browser des Besuchers weitergeleitet wird.
     *
     * @throws CartRejectedException        wenn es keinen (gültigen) Warenkorb zu übergeben gibt
     * @throws CheckoutUnavailableException wenn die Übergabe technisch nicht möglich ist
     */
    public function start(CatalogCacheContext $context): string
    {
        if (!$this->isConfigured() || null === $this->secret) {
            $this->logger->error('Checkout handover is not configured (shared secret missing or too short).');

            throw new CheckoutUnavailableException(self::UNAVAILABLE);
        }

        $token = $this->tokens->get($context->channelCode);

        if (null === $token) {
            throw new CartRejectedException('Ihr Warenkorb ist leer.');
        }

        $origin = $this->origin();
        $body = \json_encode(['cartToken' => $token, 'channelCode' => $context->channelCode], \JSON_THROW_ON_ERROR);
        $timestamp = $this->clock->now()->getTimestamp();

        try {
            $response = $this->httpClient->request('POST', $origin . $this->path, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'X-WSC-Timestamp' => (string) $timestamp,
                    'X-WSC-Signature' => (new HandoverSigner($this->secret))->sign('POST', $this->path, $body, $timestamp),
                ],
                'body' => $body,
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout * 2,
                'max_redirects' => 0,
            ]);

            $status = $response->getStatusCode();
            $content = 201 === $status ? $response->getContent() : '';
        } catch (ExceptionInterface $exception) {
            $this->logger->error('Checkout handover failed: shop not reachable ({type}).', ['type' => $exception::class]);

            throw new CheckoutUnavailableException(self::UNAVAILABLE, 0, $exception);
        }

        return match (true) {
            201 === $status => $this->urlFrom($content, $origin),
            404 === $status => $this->cartGone($context),
            401 === $status => $this->refused('signature rejected (shared secret or clock differ between Sulu and Sylius?)'),
            default => $this->refused(\sprintf('unexpected status %d', $status)),
        };
    }

    /**
     * Nimmt die Adresse nur an, wenn sie zum Shop gehört: Eine Antwort, die auf eine fremde Seite
     * zeigt, wäre eine offene Weiterleitung — gleich, wer sie geschickt hat.
     */
    private function urlFrom(string $content, string $origin): string
    {
        $data = \json_decode($content, true);
        $url = \is_array($data) ? ($data['url'] ?? null) : null;

        if (!\is_string($url) || !\str_starts_with($url, $origin . '/')) {
            return $this->refused('response without a url on the shop host');
        }

        return $url;
    }

    private function cartGone(CatalogCacheContext $context): never
    {
        // The shop no longer knows this cart: forget the token so the next add starts a fresh one.
        $this->tokens->remove($context->channelCode);

        throw new CartRejectedException('Ihr Warenkorb ist nicht mehr verfügbar. Bitte legen Sie die Artikel erneut hinein.');
    }

    private function refused(string $reason): never
    {
        $this->logger->error('Checkout handover refused: {reason}', ['reason' => $reason]);

        throw new CheckoutUnavailableException(self::UNAVAILABLE);
    }

    /**
     * Schema, Host und Port der Shop-API — die Übergabe liegt am selben Host, nicht unter `/api/v2/shop`.
     */
    private function origin(): string
    {
        $parts = \parse_url($this->api->baseUrl());
        $scheme = \is_array($parts) ? ($parts['scheme'] ?? null) : null;
        $host = \is_array($parts) ? ($parts['host'] ?? null) : null;

        if (!\is_string($scheme) || !\is_string($host)) {
            throw new CheckoutUnavailableException(self::UNAVAILABLE);
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $scheme . '://' . $host . $port;
    }
}
