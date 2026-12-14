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

use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopUnavailableException;

/**
 * Bestimmt, in welchem Channel, welcher Sprache und welcher Währung gelesen wird.
 *
 * Die eine Stelle, an der aus einem Sulu-Webspace ein Sylius-Kontext wird. Vorher
 * baute ihn jeder Aufrufer selbst — bei drei Aufrufern wären es drei Gelegenheiten
 * gewesen, die Währung zu raten.
 *
 * **Die Währung wird nicht konfiguriert, sondern erfragt.** Sie ergibt sich aus dem
 * Channel; ein zweiter Ort, an dem sie gepflegt werden müsste, wäre ein Ort, an dem
 * sie veralten kann.
 *
 * Fehlkonfiguration führt hier zu einem Abbruch mit Klartext, nie zu einem stillen
 * Standardwert: Ein falscher Channel bedeutet falsche Preise, und falsche Preise
 * fallen niemandem auf, solange sie plausibel aussehen.
 */
final readonly class ShopContextResolver
{
    /**
     * @param array<string, array{channel_code: string, locales: array<string, string>, routes?: array<string, mixed>}> $channels
     *                                                                                                                              Zuordnung aus `wsc_sulu_sylius_headless.channels`;
     *                                                                                                                              `routes` gehört zu den Adressen der Shop-Seiten (#16) und wird hier nicht gelesen
     */
    public function __construct(
        private array $channels,
        private ChannelProvider $channelProvider,
        private ?RequestAnalyzerInterface $requestAnalyzer = null,
    ) {
    }

    /**
     * Der Kontext der laufenden Anfrage.
     *
     * Nur im Website-Betrieb verfügbar. Im Sulu-Admin und auf der Konsole gibt es
     * keinen Webspace an der Anfrage — dort führt {@see forWebspace()} zum Ziel.
     *
     * @throws ShopContextException    bei Fehlkonfiguration
     * @throws ShopUnavailableException wenn der Shop gerade nicht antwortet
     */
    public function resolve(): CatalogCacheContext
    {
        $webspace = $this->requestAnalyzer?->getWebspace();
        $localization = $this->requestAnalyzer?->getCurrentLocalization();

        if (null === $webspace || null === $localization) {
            throw new ShopContextException(
                'Zur laufenden Anfrage gehört kein Sulu-Webspace. Das ist im Sulu-Admin '
                . 'und auf der Konsole normal: Dort muss der Kontext über '
                . 'forWebspace($webspaceKey, $suluLocale) ausdrücklich angegeben werden.',
            );
        }

        return $this->forWebspace($webspace->getKey(), $localization->getLocale());
    }

    /**
     * Der Kontext für eine Sulu-Sprache, ohne dass eine Anfrage vorliegen muss.
     *
     * Gedacht für den Sulu-Admin: Dort gehört kein Webspace zur Anfrage, die
     * Sprache dagegen schon (sie steht am Auswahlfeld). Der Webspace kommt
     * deshalb aus der Anfrage, wenn es eine gibt, und sonst aus der
     * Konfiguration — solange dort **genau einer** steht. Bei mehreren wäre
     * jede Wahl geraten, und geraten wird hier nicht.
     *
     * @throws ShopContextException    bei Fehlkonfiguration
     * @throws ShopUnavailableException wenn der Shop gerade nicht antwortet
     */
    public function resolveForLocale(string $suluLocale, ?string $webspaceKey = null): CatalogCacheContext
    {
        $webspaceKey ??= $this->requestAnalyzer?->getWebspace()?->getKey();

        if (null === $webspaceKey) {
            $configured = \array_keys($this->channels);

            if (1 !== \count($configured)) {
                throw new ShopContextException(\sprintf(
                    'Ohne Webspace lässt sich der Shop-Kontext nicht bestimmen, denn es sind %s '
                    . 'Webspaces konfiguriert: %s. Der Aufrufer muss den Webspace mitgeben.',
                    [] === $configured ? 'keine' : 'mehrere',
                    $this->listOrNone($configured),
                ));
            }

            $webspaceKey = $configured[0];
        }

        return $this->forWebspace($webspaceKey, $suluLocale);
    }

    /**
     * Der Kontext für einen ausdrücklich genannten Webspace und dessen Sprache.
     *
     * Geprüft wird in vier Schritten, und jeder bricht mit einer Meldung ab, die
     * sagt, was wo einzutragen ist. Die Reihenfolge ist nicht beliebig: Erst die
     * Konfiguration, die der Betreiber selbst in der Hand hat, dann der Abgleich
     * mit dem, was der Shop tatsächlich tut.
     *
     * @throws ShopContextException  bei Fehlkonfiguration
     * @throws ShopUnavailableException wenn der Shop gerade nicht antwortet
     */
    public function forWebspace(string $webspaceKey, string $suluLocale): CatalogCacheContext
    {
        $mapping = $this->channels[$webspaceKey] ?? null;

        if (null === $mapping) {
            throw new ShopContextException(\sprintf(
                'Für den Webspace "%s" ist kein Sylius-Channel hinterlegt. '
                . 'Konfiguriert sind: %s. Die Zuordnung steht unter '
                . '"wsc_sulu_sylius_headless.channels".',
                $webspaceKey,
                $this->listOrNone(\array_keys($this->channels)),
            ));
        }

        $localeCode = $mapping['locales'][$suluLocale] ?? null;

        if (null === $localeCode) {
            throw new ShopContextException(\sprintf(
                'Die Sulu-Sprache "%s" des Webspace "%s" ist keiner Sylius-Locale zugeordnet. '
                . 'Zugeordnet sind: %s. Ohne Zuordnung würde der Shop die Texte seiner '
                . 'Standardsprache liefern, ohne das zu melden.',
                $suluLocale,
                $webspaceKey,
                $this->listOrNone(\array_keys($mapping['locales'])),
            ));
        }

        $channel = $this->channelProvider->current();

        if ($channel->code !== $mapping['channel_code']) {
            throw new ShopContextException(\sprintf(
                'Der Webspace "%s" ist dem Channel "%s" zugeordnet, die Shop-API antwortet '
                . 'aber mit "%s". In Sylius bestimmt der **Hostname** der API-Adresse den '
                . 'Channel, nicht die Konfiguration dieses Bundles: Entweder zeigt '
                . '"api.base_url" auf den falschen Host, oder der Channel-Code stimmt nicht. '
                . 'Ohne Klärung wären die Preise die eines fremden Channels.',
                $webspaceKey,
                $mapping['channel_code'],
                $channel->code,
            ));
        }

        if (!$channel->supportsLocale($localeCode)) {
            throw new ShopContextException(\sprintf(
                'Der Channel "%s" gibt die Sprache "%s" nicht aus. Freigegeben sind: %s. '
                . 'Die Shop-API würde das nicht bemängeln, sondern still die Texte der '
                . 'Standardsprache "%s" liefern — die Sprache muss am Channel freigegeben '
                . 'werden.',
                $channel->code,
                $localeCode,
                $this->listOrNone($channel->locales),
                $channel->defaultLocaleCode,
            ));
        }

        return new CatalogCacheContext($channel->code, $localeCode, $channel->baseCurrencyCode);
    }

    /**
     * @param list<string> $values
     */
    private function listOrNone(array $values): string
    {
        return [] === $values ? '(keine)' : '"' . \implode('", "', $values) . '"';
    }
}
