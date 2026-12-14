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

namespace WSC\SuluSyliusHeadlessBundle\Context;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopUnavailableException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiServerException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiTimeoutException;

/**
 * Fragt den Shop, mit welchem Channel er antwortet.
 *
 * `GET /channels` liefert nicht alle Channels des Shops, sondern **den einen**,
 * den die API für den angefragten Hostnamen verwendet. Genau das macht diesen
 * Aufruf wertvoll: Er sagt, in welchem Channel die Preise entstehen, die gleich
 * ausgeliefert werden — statt zu wiederholen, was in der Konfiguration steht.
 *
 * Der Aufruf geht **direkt** an den {@see SyliusApiClient} und nicht über den
 * zwischenspeichernden Katalog-Zugang: Dessen Methoden verlangen bereits einen
 * Kontext, und der soll hier erst entstehen. Zwischengespeichert wird trotzdem,
 * im selben Pool, damit `wsc:sylius:cache:clear` auch diesen Eintrag trifft.
 */
class ChannelProvider implements ResetInterface
{
    private const string CHANNELS_PATH = 'channels';

    /**
     * Kennzeichen aus Sylius, wenn sich zum Hostnamen kein Channel finden
     * lässt. Ändert sich die Formulierung in einer späteren Fassung, geht
     * dadurch nur die genauere Meldung verloren, nicht die Richtigkeit.
     */
    private const string NO_CHANNEL_MARKER = 'sylius_api_channel';

    /**
     * Merker für die laufende Anfrage. Deshalb ist diese Klasse als einzige
     * nicht `readonly`: Der Kontext wird pro Seitenaufbau mehrfach gebraucht,
     * und jedes Mal den Cache zu befragen und zu entpacken wäre Aufwand ohne
     * Gegenwert.
     */
    private ?ChannelInfo $resolved = null;

    /**
     * Merker für einen Ausfall in der laufenden Anfrage (#63). Ein hängender
     * Shop kostet je Versuch die volle `api.timeout`; ohne diesen Merker
     * würde jeder Shop-Block der Seite sie erneut abwarten. Gemerkt wird nur
     * der **Ausfall**: Eine {@see ShopContextException} ist Fehlkonfiguration
     * und kostet keine Wartezeit.
     */
    private ?ShopUnavailableException $failure = null;

    public function __construct(
        private readonly SyliusApiClient $client,
        private readonly CacheInterface $channelCache,
        private readonly int $ttl = 3600,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Der Channel, mit dem die API auf die konfigurierte Basis-URL antwortet.
     *
     * @throws ShopContextException    wenn der Shop keinen Channel nennt
     * @throws ShopUnavailableException wenn der Shop nicht antwortet (je Anfrage nur ein Versuch, #63)
     */
    public function current(): ChannelInfo
    {
        if (null !== $this->resolved) {
            return $this->resolved;
        }

        if (null !== $this->failure) {
            throw $this->failure;
        }

        try {
            /** @var array{code: string, baseCurrencyCode: string, defaultLocaleCode: string, locales: list<string>} $data */
            $data = $this->channelCache->get(
                'catalog.channel.' . \hash('sha256', $this->client->baseUrl()),
                function (ItemInterface $item): array {
                    $item->expiresAfter($this->ttl);
                    $this->logger->debug('Channel wird beim Shop erfragt.');

                    return $this->fetch();
                },
            );
        } catch (ShopUnavailableException $exception) {
            $this->failure = $exception;

            throw $exception;
        }

        return $this->resolved = new ChannelInfo(
            $data['code'],
            $data['baseCurrencyCode'],
            $data['defaultLocaleCode'],
            $data['locales'],
        );
    }

    /**
     * Vergisst Ergebnis und Ausfall, damit sie nicht in die nächste Anfrage
     * hinüberwandern (Betriebsarten mit stehendem Container).
     */
    public function reset(): void
    {
        $this->resolved = null;
        $this->failure = null;
    }

    /**
     * Macht aus einem beliebigen Fehlschlag beim Channel-Abruf einen Ausfall.
     *
     * Der Channel ist die Wurzel jedes Shop-Aufrufs: Ohne ihn gibt es weder
     * Währung noch Sprache noch Preise. Scheitert er, ist der Shop für diese
     * Anfrage nicht da — gleich ob mit 404, 500 oder gar keiner Antwort.
     */
    private function unavailable(SyliusApiException $exception): ShopUnavailableException
    {
        $this->logger->error(
            'Shop unter "{baseUrl}" ist nicht ansprechbar: {reason}',
            ['baseUrl' => $this->client->baseUrl(), 'reason' => $exception->getMessage()],
        );

        return new ShopUnavailableException(
            \sprintf('Der Shop unter "%s" ist gerade nicht erreichbar.', $this->client->baseUrl()),
            0,
            $exception,
        );
    }

    /**
     * Holt die Channel-Antwort und zerlegt sie in einfache Werte.
     *
     * Zwischengespeichert wird bewusst das Array und nicht das Objekt: So
     * bleibt ein alter Cache-Eintrag auch dann lesbar, wenn {@see ChannelInfo}
     * sich später ändert.
     *
     * @return array{code: string, baseCurrencyCode: string, defaultLocaleCode: string, locales: list<string>}
     */
    private function fetch(): array
    {
        try {
            $response = $this->client->get(self::CHANNELS_PATH);
        } catch (SyliusApiNotFoundException $exception) {
            // Der Channel-Endpunkt selbst ist nicht da. Das heisst nie „dieses
            // Produkt gibt es nicht mehr", sondern immer: falsche Basis-URL
            // oder Shop weg. Ohne diese Zeile wurde aus einem Ausfall ein 404
            // auf der Produktseite — am laufenden System so gemessen (#20).
            throw $this->unavailable($exception);
        } catch (SyliusApiTimeoutException $exception) {
            throw $this->unavailable($exception);
        } catch (SyliusApiServerException $exception) {
            if (!\str_contains($exception->getMessage(), self::NO_CHANNEL_MARKER)) {
                // Eine echte Störung des Shops bleibt eine Störung — und ist
                // damit ein Ausfall, keine Konfigurationsmeldung.
                throw $this->unavailable($exception);
            }

            throw new ShopContextException(
                \sprintf(
                    'Der Shop unter "%s" findet zu diesem Hostnamen keinen Channel. '
                    . 'In Sylius bestimmt der Hostname den Channel: Der Hostname aus '
                    . '"wsc_sulu_sylius_headless.api.base_url" muss am gewünschten Channel '
                    . 'hinterlegt sein.',
                    $this->client->baseUrl(),
                ),
                0,
                $exception,
            );
        }

        $members = \is_array($response['hydra:member'] ?? null) ? \array_values($response['hydra:member']) : [];
        $channel = $members[0] ?? null;

        if (!\is_array($channel) || !\is_string($channel['code'] ?? null) || '' === $channel['code']) {
            throw new ShopContextException(\sprintf(
                'Der Shop unter "%s" nennt keinen Channel. Ohne Channel steht die Währung '
                . 'nicht fest, und ohne Währung dürfen keine Preise angezeigt werden.',
                $this->client->baseUrl(),
            ));
        }

        return [
            'code' => $channel['code'],
            'baseCurrencyCode' => $this->codeFromIri($channel['baseCurrency'] ?? null),
            'defaultLocaleCode' => $this->codeFromIri($channel['defaultLocale'] ?? null),
            'locales' => $this->codesFromIris($channel['locales'] ?? null),
        ];
    }

    /**
     * @return list<string>
     */
    private function codesFromIris(mixed $iris): array
    {
        if (!\is_array($iris)) {
            return [];
        }

        $codes = [];

        foreach ($iris as $iri) {
            $code = $this->codeFromIri($iri);

            if ('' !== $code) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Liest den Code aus einer Adresse wie `/api/v2/shop/currencies/USD`.
     */
    private function codeFromIri(mixed $iri): string
    {
        if (!\is_string($iri) || '' === $iri) {
            return '';
        }

        $segments = \explode('/', \trim($iri, '/'));

        return (string) \end($segments);
    }
}
