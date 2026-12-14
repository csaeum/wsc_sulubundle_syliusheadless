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

namespace WSC\SuluSyliusHeadlessBundle\Cache;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use WSC\SuluSyliusHeadlessBundle\Client\PaginatedResult;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;

/**
 * Liest Katalogdaten aus dem Shop und hält sie zwischen.
 *
 * Diese Klasse kann ausschliesslich lesen. Es gibt hier bewusst kein `post`,
 * `patch` oder `delete`: Warenkorb- und kundenbezogene Aufrufe dürfen niemals
 * zwischengespeichert werden, und diese Trennung soll von der Bauweise
 * getragen werden statt von einer Pfad-Regel, die jemand später lockert.
 *
 * Wer den Warenkorb anspricht, nimmt den {@see SyliusApiClient} direkt.
 */
final readonly class CachedCatalogClient
{
    /**
     * Pfade, die niemals in den Cache gehören.
     *
     * Die Bauweise verhindert das bereits; diese Prüfung ist die zweite
     * Sicherung für den Fall, dass die Klasse später um eine allgemeinere
     * Methode erweitert wird.
     */
    private const array FORBIDDEN_PATH_PREFIXES = ['orders', 'customers', 'account'];

    public function __construct(
        private SyliusApiClient $client,
        private CacheInterface $catalogCache,
        private int $ttl = 3600,
        private bool $enabled = true,
        private LoggerInterface $logger = new NullLogger(),
        private bool $debug = false,
    ) {
    }

    /**
     * Holt eine einzelne Katalog-Ressource, zwischengespeichert.
     *
     * @param array<string, scalar|array<int|string, scalar>> $query
     *
     * @return array<string, mixed>
     */
    public function get(string $path, CatalogCacheContext $context, array $query = []): array
    {
        $this->assertCacheablePath($path);

        if (!$this->enabled) {
            return $this->client->get($path, $query, $context->localeCode);
        }

        $missed = false;

        /** @var array<string, mixed> $result */
        $result = $this->catalogCache->get(
            $this->buildKey($path, $query, $context),
            function (ItemInterface $item) use ($path, $query, $context, &$missed): array {
                $missed = true;
                $item->expiresAfter($this->ttl);

                return $this->client->get($path, $query, $context->localeCode);
            },
        );

        // Der Rückruf läuft nur beim Fehlgriff; so lässt sich im Log ein Treffer (kein API-Aufruf)
        // von einem echten Aufruf unterscheiden (#36). Der Pfad trägt keinen Token: Katalogpfade
        // sind nie `orders/…`.
        if ($this->debug) {
            $this->logger->debug($missed ? 'Katalog-Cache verfehlt: {path}' : 'Katalog-Cache Treffer: {path}', [
                'path' => $path,
                'cache' => $missed ? 'miss' : 'hit',
            ]);
        }

        return $result;
    }

    /**
     * Holt eine Katalog-Liste samt Paginierung, zwischengespeichert.
     *
     * @param array<string, scalar|array<int|string, scalar>> $query
     */
    public function getCollection(string $path, CatalogCacheContext $context, array $query = []): PaginatedResult
    {
        return PaginatedResult::fromHydraResponse($this->get($path, $context, $query));
    }

    /**
     * Baut einen Schlüssel, der Pfad, Abfrage und Kontext eindeutig abbildet.
     *
     * Der Kontext steckt im Hash, weil Channel, Sprache und Währung
     * unterschiedliche Preise bedeuten. Das lesbare Präfix hilft beim Blick in
     * den Cache; der Hash hält den Schlüssel innerhalb der erlaubten Zeichen.
     *
     * @param array<string, scalar|array<int|string, scalar>> $query
     */
    private function buildKey(string $path, array $query, CatalogCacheContext $context): string
    {
        // Sortiert, damit dieselbe Abfrage in anderer Reihenfolge denselben
        // Schlüssel ergibt und der Cache nicht unnötig doppelt hält.
        \ksort($query);

        $fingerprint = \hash('sha256', \implode('|', [
            \trim($path, '/'),
            \json_encode($query, \JSON_THROW_ON_ERROR),
            $context->toKeyPart(),
        ]));

        return \sprintf('catalog.%s.%s', $this->keyPrefixFor($path), $fingerprint);
    }

    /**
     * Erster Pfadabschnitt als lesbarer Teil des Schlüssels, etwa `products`.
     */
    private function keyPrefixFor(string $path): string
    {
        $segment = \explode('/', \trim($path, '/'))[0];

        return \preg_replace('/[^a-zA-Z0-9_]/', '_', $segment) ?? 'unknown';
    }

    private function assertCacheablePath(string $path): void
    {
        $segment = \explode('/', \trim($path, '/'))[0];

        if (\in_array($segment, self::FORBIDDEN_PATH_PREFIXES, true)) {
            throw new \LogicException(\sprintf(
                'Der Pfad "%s" ist warenkorb- oder kundenbezogen und darf nicht zwischengespeichert werden. '
                . 'Solche Aufrufe gehören direkt an den SyliusApiClient.',
                $path,
            ));
        }
    }
}
