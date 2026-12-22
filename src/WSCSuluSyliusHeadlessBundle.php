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

namespace WSC\SuluSyliusHeadlessBundle;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use WSC\SuluSyliusHeadlessBundle\Admin\ProductSelectionController;
use WSC\SuluSyliusHeadlessBundle\Admin\TaxonSelectionController;
use WSC\SuluSyliusHeadlessBundle\Search\IndexNames;
use WSC\SuluSyliusHeadlessBundle\Seo\RobotsResolver;

/**
 * Bundle-Klasse für die headless Anbindung eines Sylius-Shops an Sulu.
 *
 * Stellt die Konfiguration bereit, über die alle weiteren Bestandteile den Shop
 * erreichen: Basis-URL der Shop-API, Zeitgrenzen und die Zuordnung der
 * Sulu-Webspaces zu Sylius-Channels und -Locales.
 *
 * Der Konfigurationsschlüssel lautet `wsc_sulu_sylius_headless`; Symfony leitet
 * ihn aus dem Bundle-Namen ab.
 */
class WSCSuluSyliusHeadlessBundle extends AbstractBundle
{
    /**
     * Definiert das Konfigurationsschema des Bundles.
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('api')
                    ->addDefaultsIfNotSet()
                    ->info('Zugang zur Sylius Shop-API')
                    ->children()
                        ->scalarNode('base_url')
                            ->isRequired()
                            ->cannotBeEmpty()
                            ->info('Basis-URL der Shop-API, etwa https://shop.example.com/api/v2/shop')
                        ->end()
                        ->floatNode('timeout')
                            ->defaultValue(5.0)
                            ->min(0.1)
                            ->info('Sekunden bis zum ersten Byte der Antwort')
                        ->end()
                        ->floatNode('max_duration')
                            ->defaultValue(10.0)
                            ->min(0.1)
                            ->info('Höchstdauer eines Aufrufs in Sekunden, einschliesslich Weiterleitungen')
                        ->end()
                        ->booleanNode('debug')
                            ->defaultFalse()
                            ->info(
                                'Diagnose-Modus: jeden Aufruf (Methode, Pfad, Status, Dauer) und jeden '
                                . 'Cache-Treffer bzw. -Fehlgriff im Kanal "wsc_sylius" protokollieren. '
                                . 'Fehler und langsame Aufrufe werden auch ohne Schalter protokolliert. '
                                . 'Tokens und Zugangsdaten stehen nie im Log.',
                            )
                        ->end()
                        ->floatNode('slow_call_ms')
                            ->defaultValue(1000.0)
                            ->min(1.0)
                            ->info('Ab dieser Dauer in Millisekunden gilt ein Aufruf als langsam und wird als Warnung protokolliert')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('cache')
                    ->addDefaultsIfNotSet()
                    ->info('Zwischenspeicher für Katalogdaten; Warenkorb wird nie gecacht')
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultTrue()
                            ->info('Zum Abschalten bei der Fehlersuche')
                        ->end()
                        ->integerNode('catalog_ttl')
                            ->defaultValue(3600)
                            ->min(1)
                            ->info('Lebensdauer der Katalogdaten in Sekunden')
                        ->end()
                        ->integerNode('page_ttl')
                            ->defaultValue(300)
                            ->min(0)
                            ->info(
                                'Lebensdauer von Produkt- und Kategorieseiten im HTTP-Cache '
                                . '(Sulu-Cache oder Varnish) in Sekunden; 0 gibt sie nicht frei. '
                                . 'Warenkorb und Suche werden nie freigegeben.',
                            )
                        ->end()
                        ->booleanNode('stale_on_error')
                            ->defaultFalse()
                            ->info(
                                'Veraltete Daten weiterliefern, wenn der Shop ausfällt. '
                                . 'Bewusst aus: Ein Preis, den der Shop nicht mehr bestätigt, '
                                . 'ist heikler als eine Störungsmeldung.',
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('handover')
                    ->addDefaultsIfNotSet()
                    ->info('Übergabe des Warenkorbs an den Checkout von Sylius (#30)')
                    ->children()
                        ->scalarNode('shared_secret')
                            ->defaultNull()
                            ->info(
                                'Gemeinsames Geheimnis mit dem Sylius-Bundle (mindestens 32 Zeichen), '
                                . 'etwa %env(WSC_SULU_SHARED_SECRET)%. Ohne Wert zeigt die Warenkorbseite '
                                . 'keine Schaltfläche zur Kasse. Gehört in die Umgebung, nie ins Repository.',
                            )
                        ->end()
                        ->scalarNode('path')
                            ->defaultValue('/wsc/sulu/handover')
                            ->cannotBeEmpty()
                            ->info('Pfad der Übergabe-Schnittstelle am Shop-Host; muss zur Route im Sylius-Bundle passen')
                        ->end()
                        ->floatNode('timeout')
                            ->defaultValue(5.0)
                            ->min(0.1)
                            ->info('Sekunden bis zum ersten Byte der Antwort')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('tracking')
                    ->addDefaultsIfNotSet()
                    ->info('walkerOS-Ereignisse der Shop-Seiten (nur mit wsc_sulubundle_walkeros)')
                    ->children()
                        ->scalarNode('order_id_prefix')
                            ->defaultValue('SO-')
                            ->info(
                                'Vorsatz der Bestellnummer im Ereignis `order complete`. Muss mit dem Wert im Sylius-Bundle '
                                . '`wsc_syliusbundle_walkeros` übereinstimmen, sonst zählt der Stack eine Bestellung doppelt. '
                                . 'Ohne Nicht-Ziffer macht walker.js aus 000000035 die Zahl 35.',
                            )
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !\is_string($v) || 1 !== \preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,15}$/', $v))
                                ->thenInvalid('order_id_prefix muss mit einem Buchstaben beginnen und darf Buchstaben, Ziffern, _ und - enthalten (höchstens 16 Zeichen).')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('recently_viewed')
                    ->addDefaultsIfNotSet()
                    ->info('Zuletzt angesehene Produkte: im Browser des Besuchers gemerkt, nie auf dem Server')
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultTrue()
                            ->info('Aus: Die Produktseite merkt nichts und der Baustein zeigt nichts.')
                        ->end()
                        ->integerNode('limit')
                            ->defaultValue(12)
                            ->min(1)
                            ->max(24)
                            ->info('So viele Produkte werden höchstens gemerkt; ältere fallen heraus.')
                        ->end()
                        ->scalarNode('consent_category')
                            ->defaultValue('comfort')
                            ->cannotBeEmpty()
                            ->info(
                                'Einwilligungskategorie des Consent-Bundles. Mit Einwilligung bleibt der Verlauf '
                                . 'dauerhaft im Browser, ohne nur im geöffneten Tab (sessionStorage).',
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('live_orders')
                    ->addDefaultsIfNotSet()
                    ->info('Widget "aktuelle Bestellungen" (#47); die Daten kommen anonymisiert aus Sylius (#17 dort)')
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultTrue()
                            ->info('Aus: Das Widget wird nirgends ausgegeben.')
                        ->end()
                        ->booleanNode('demo')
                            ->defaultFalse()
                            ->info(
                                'Testmodus: erfundene Beispieldaten, der Shop wird nicht gefragt. '
                                . 'Zum Einrichten; im Betrieb ausschalten.',
                            )
                        ->end()
                        ->enumNode('layout')
                            ->values(['toast', 'persistent'])
                            ->defaultValue('toast')
                            ->info('toast: blendet kurz ein und wieder aus; persistent: bleibt stehen, der Inhalt wechselt.')
                        ->end()
                        ->enumNode('corner')
                            ->values(['bottom-left', 'bottom-right', 'top-left', 'top-right'])
                            ->defaultValue('bottom-left')
                        ->end()
                        ->integerNode('display_seconds')->defaultValue(6)->min(2)->max(60)->info('So lange bleibt ein Eintrag sichtbar.')->end()
                        ->integerNode('pause_seconds')->defaultValue(10)->min(0)->max(300)->info('Pause zwischen zwei Einblendungen (nur toast).')->end()
                        ->booleanNode('show_image')->defaultTrue()->end()
                        ->integerNode('cache_ttl')
                            ->defaultValue(60)
                            ->min(10)
                            ->max(600)
                            ->info('Sekunden, die die Liste zwischengespeichert wird; so oft fragt Sulu den Shop höchstens.')
                        ->end()
                        ->floatNode('timeout')->defaultValue(3.0)->min(0.1)->info('Sekunden bis zum ersten Byte der Antwort von Sylius')->end()
                        ->scalarNode('path')
                            ->defaultValue('/wsc/sulu/recent-orders')
                            ->cannotBeEmpty()
                            ->info('Pfad der Schnittstelle am Shop-Host; muss zur Route im Sylius-Bundle passen')
                        ->end()
                        ->arrayNode('exclude_paths')
                            ->scalarPrototype()->end()
                            ->defaultValue(['checkout', 'kasse'])
                            ->info(
                                'Seiten, deren Pfad einen dieser Teile enthält, bekommen das Widget nicht. '
                                . 'Warenkorb und Dankeseite des Bundles sind immer ausgeschlossen.',
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('catalog')
                    ->addDefaultsIfNotSet()
                    ->info('Darstellung der Katalogseiten')
                    ->children()
                        ->booleanNode('listing_variants')
                            ->defaultFalse()
                            ->info(
                                'Varianten der Produkte einer Kategorieseite für das Template '
                                . 'mitladen (ein gesammelter Aufruf je Seite). Kostet bei grossen '
                                . 'Listings Zeit; ausgeschaltet verhält sich die Seite wie zuvor.',
                            )
                        ->end()
                        ->integerNode('items_per_page')
                            ->defaultValue(24)
                            ->min(1)
                            ->info(
                                'Produkte je Seite einer Kategorie. Wirkt sich auf die '
                                . 'Zahl der Seiten und damit auf die Adressen aus — '
                                . 'eine Änderung im Betrieb entwertet vorhandene Verweise.',
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('search')
                    ->addDefaultsIfNotSet()
                    ->info('Suchindex für Produkte und Inhalte (OpenSearch)')
                    ->children()
                        ->scalarNode('base_url')
                            ->defaultNull()
                            ->info(
                                'Adresse von OpenSearch, etwa %env(WSC_SEARCH_URL)%. Ohne Wert '
                                . 'ist die Suche nicht eingerichtet; der Katalog läuft weiter. '
                                . 'Gehört in die Umgebung, nie ins Repository.',
                            )
                        ->end()
                        ->scalarNode('index_prefix')
                            ->defaultValue(IndexNames::DEFAULT_PREFIX)
                            ->cannotBeEmpty()
                            ->info(
                                'Namensanfang der Indizes. Nötig, wenn mehrere Installationen '
                                . 'denselben OpenSearch benutzen — sonst überschreiben sie sich '
                                . 'gegenseitig die Aliase.',
                            )
                        ->end()
                        ->floatNode('timeout')
                            ->defaultValue(2.0)
                            ->min(0.1)
                            ->info('Sekunden bis zum ersten Byte der Antwort')
                        ->end()
                        ->floatNode('max_duration')
                            ->defaultValue(10.0)
                            ->min(0.1)
                            ->info('Höchstdauer eines Aufrufs in Sekunden; der Neuaufbau schreibt in Blöcken')
                        ->end()
                        ->booleanNode('live_updates')
                            ->defaultTrue()
                            ->info(
                                'Sulu-Inhalte beim Veröffentlichen sofort in den Index '
                                . 'schreiben. Aus lässt nur den geplanten Neuaufbau übrig.',
                            )
                        ->end()
                        ->scalarNode('webhook_secret')
                            ->defaultNull()
                            ->info(
                                'Gemeinsames Geheimnis, mit dem der Shop seine '
                                . 'Änderungsmeldungen signiert, etwa %env(WSC_SEARCH_WEBHOOK_SECRET)%. '
                                . 'Ohne Wert ist der Empfang aus — ein offener Endpunkt wäre '
                                . 'eine Einladung, den Index zu füllen. Nie ins Repository.',
                            )
                        ->end()
                        ->integerNode('results_per_page')
                            ->defaultValue(12)
                            ->min(1)
                            ->info(
                                'Treffer je Seite und Gruppe auf der Suchseite (#19). '
                                . 'Gilt für Produkte und Inhalte gleichermassen — zwei '
                                . 'verschiedene Werte wären im Seitenwechsel nicht '
                                . 'erklärbar.',
                            )
                        ->end()
                        ->integerNode('suggestions_per_group')
                            ->defaultValue(5)
                            ->min(1)
                            ->info(
                                'Treffer je Gruppe im Overlay der Sofortsuche (#60). '
                                . 'Deutlich kleiner als "results_per_page": Das Overlay '
                                . 'soll eine Ahnung geben, nicht die Ergebnisseite ersetzen.',
                            )
                        ->end()
                        ->integerNode('webhook_tolerance')
                            ->defaultValue(300)
                            ->min(1)
                            ->info('Zulässiger Abstand des Zeitstempels zur eigenen Uhr in Sekunden')
                        ->end()
                        ->arrayNode('analyzers')
                            ->info(
                                'Sulu-Locale als Schlüssel, OpenSearch-Analyzer als Wert. '
                                . 'Der Analyzer steht im Mapping fest — eine Änderung wirkt '
                                . 'erst nach einem Neuaufbau des Index.',
                            )
                            ->useAttributeAsKey('sulu_locale')
                            ->defaultValue(['de' => 'german', 'en' => 'english'])
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('domain_groups')
                    ->info(
                        'Domain-Gruppen für den Switcher (#32): Welche Webspaces und Sprachen '
                        . 'gehören zusammen? Schlüssel ist der Gruppenname, etwa "dach".',
                    )
                    ->useAttributeAsKey('group')
                    ->arrayPrototype()
                        ->children()
                            ->arrayNode('entries')
                                ->info('Die Ziele der Gruppe; jede Kombination aus Webspace und Sprache nur einmal')
                                ->useAttributeAsKey('id')
                                ->arrayPrototype()
                                    ->children()
                                        ->scalarNode('webspace')
                                            ->isRequired()
                                            ->cannotBeEmpty()
                                            ->info('Schlüssel des Sulu-Webspace')
                                        ->end()
                                        ->scalarNode('locale')
                                            ->isRequired()
                                            ->cannotBeEmpty()
                                            ->info('Sulu-Sprache innerhalb des Webspace, etwa de')
                                        ->end()
                                        ->scalarNode('channel_code')
                                            ->isRequired()
                                            ->cannotBeEmpty()
                                            ->info('Code des Sylius-Channels dieses Ziels')
                                        ->end()
                                        ->scalarNode('country')
                                            ->defaultNull()
                                            ->info('Ländercode (ISO 3166-1 alpha-2) für Beschriftung und Flagge, etwa DE')
                                        ->end()
                                        ->scalarNode('label')
                                            ->defaultNull()
                                            ->info('Anzeigename, etwa "Deutschland"; ohne Angabe gilt der Ländercode')
                                        ->end()
                                        ->scalarNode('api_base_url')
                                            ->defaultNull()
                                            ->info(
                                                'Shop-API-Adresse dieses Ziels. Nur nötig, wenn der Channel '
                                                . 'unter einem anderen Hostnamen antwortet als "api.base_url" — '
                                                . 'der Hostname bestimmt in Sylius den Channel.',
                                            )
                                        ->end()
                                        ->booleanNode('enabled')
                                            ->defaultTrue()
                                            ->info('Auf false setzen, um ein Ziel stillzulegen (etwa im Wartungsfall)')
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->always(static function (array $groups): array {
                            $seen = [];

                            foreach ($groups as $group => $definition) {
                                foreach ($definition['entries'] ?? [] as $id => $entry) {
                                    $key = $entry['webspace'] . '/' . $entry['locale'];

                                    if (isset($seen[$key])) {
                                        throw new InvalidConfigurationException(\sprintf(
                                            'Die Kombination "%s" steht zweimal unter '
                                            . '"wsc_sulu_sylius_headless.domain_groups" (Gruppe "%s", '
                                            . 'Eintrag "%s" und Gruppe "%s"). Sie darf nur einer Gruppe '
                                            . 'angehören, sonst ist offen, welche Auswahl gezeigt wird.',
                                            $key,
                                            $group,
                                            $id,
                                            $seen[$key],
                                        ));
                                    }

                                    $seen[$key] = $group;
                                }
                            }

                            return $groups;
                        })
                    ->end()
                ->end()
                ->arrayNode('channels')
                    ->info('Zuordnung Sulu-Webspace zu Sylius-Channel und -Locale')
                    ->useAttributeAsKey('webspace')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('channel_code')
                                ->isRequired()
                                ->cannotBeEmpty()
                                ->info('Code des Sylius-Channels, etwa FASHION_WEB')
                            ->end()
                            ->arrayNode('locales')
                                ->info('Sulu-Locale als Schlüssel, Sylius-Locale als Wert, etwa de: de_DE')
                                ->useAttributeAsKey('sulu_locale')
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                            ->scalarNode('robots_default')
                                ->defaultNull()
                                ->info(
                                    'Globale Voreinstellung für das Robots-Meta-Tag dieses '
                                    . 'Webspace, etwa "noindex,follow" (#22). Ohne Wert '
                                    . 'entscheidet die eingebaute Voreinstellung von '
                                    . RobotsResolver::class . ' allein.',
                                )
                            ->end()
                            ->append($this->routingNode())
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Beschreibt, wie die Adressen der Shop-Seiten entstehen.
     *
     * Eine Shop-Adresse besteht aus dem Marker-Segment und dem Slug aus dem
     * Shop: `/p/winter-cap`, `/k/t-shirts/men`. Sie liegt damit immer an der
     * Wurzel des Webspace — ein Produkt hat genau eine Adresse, gleich in
     * wievielen Kategorien es geführt wird, und redaktionelle Seiten behalten
     * ihren gewohnten Slug.
     *
     * Die Marker sind je Sprache einstellbar, weil sie Teil der sichtbaren
     * Adresse sind: `k` für Kategorie liest sich deutsch, `c` für category
     * englisch. Aus demselben Grund steht hier auch der Slug der Suchseite
     * (#19) — sie ist die dritte vom Bundle bediente Adresse und gehört
     * deshalb an dieselbe Stelle, nicht in einen eigenen Zweig.
     */
    private function routingNode(): NodeDefinition
    {
        // getRootNode() ist hier eine ArrayNodeDefinition; der TreeBuilder sagt
        // das über seine PHPDoc zu, nicht über den Rückgabetyp.
        $node = (new TreeBuilder('routes'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->info('Adressen der Produkt-, Kategorie-, Such- und Warenkorbseiten')
            ->children()
                ->arrayNode('product')
                    ->info('Marker-Segment der Produktseiten je Sulu-Locale, etwa de: p')
                    ->useAttributeAsKey('sulu_locale')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('category')
                    ->info('Marker-Segment der Kategorieseiten je Sulu-Locale, etwa de: k')
                    ->useAttributeAsKey('sulu_locale')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('search')
                    ->info(
                        'Slug der Suchseite je Sulu-Locale, etwa de: suche. Anders als bei '
                        . 'Produkt und Kategorie ist das der vollständige Pfad im Webspace, '
                        . 'kein Marker-Segment — die Suche ist eine einzelne Seite.',
                    )
                    ->useAttributeAsKey('sulu_locale')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('cart')
                    ->info(
                        'Slug der Warenkorbseite je Sulu-Locale, etwa de: warenkorb (#26). Wie die '
                        . 'Suche der vollständige Pfad im Webspace; die Aktionen add, update und '
                        . 'remove liegen als Geschwister darunter.',
                    )
                    ->useAttributeAsKey('sulu_locale')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * Meldet einen eigenen Cache-Pool für die Katalogdaten an.
     *
     * Ein eigener Pool, damit `wsc:sylius:cache:clear` gezielt nur diese Daten
     * verwerfen kann, ohne den übrigen Sulu-Cache zu treffen. Die Lebensdauer
     * wird bewusst nicht hier gesetzt: prependExtension() läuft vor der
     * Auflösung der Bundle-Konfiguration, der Wert wäre also noch nicht
     * verlässlich verfügbar. Sie wird stattdessen je Eintrag gesetzt.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'cache' => [
                'pools' => [
                    'wsc_sulu_sylius_headless.catalog' => [
                        'adapter' => 'cache.app',
                    ],
                ],
            ],
        ]);

        $this->prependAdminConfiguration($builder);
    }

    /**
     * Meldet Auswahlfelder, Blocktypen und Vorlagen im Sulu-Admin an.
     *
     * Alle Feldtypen setzen auf Sulus **vorhandene** React-Komponenten auf
     * (`Selection` und `SingleSelection`); `sulu_admin.field_type_options` ist
     * genau dafür gedacht und wird von Sulus eigenen Bundles ebenso benutzt.
     * Das Bundle braucht deshalb keinen eigenen Admin-Build und kein einziges
     * Stück JavaScript.
     *
     * `list_overlay` statt `auto_complete`, weil erst die Liste mehr als den
     * Namen zeigt — bei 87 ähnlich benannten Produkten und Kategorien, die
     * mehrfach „Men" heissen, ist der Name allein keine eindeutige Zuordnung.
     */
    private function prependAdminConfiguration(ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('sulu_admin', [
            'resources' => [
                // Jede Auswahl braucht **beide** Routen. Ohne `detail` wirft der
                // Admin beim Formularaufbau und die Seite bleibt weiss.
                ProductSelectionController::RESOURCE_KEY => [
                    'routes' => [
                        'list' => 'wsc_sylius.get_products',
                        'detail' => 'wsc_sylius.get_product',
                    ],
                ],
                TaxonSelectionController::RESOURCE_KEY => [
                    'routes' => [
                        'list' => 'wsc_sylius.get_taxons',
                        'detail' => 'wsc_sylius.get_taxon',
                    ],
                ],
            ],
            'field_type_options' => [
                'selection' => [
                    'wsc_sylius_product_selection' => $this->selectionOptions(
                        ProductSelectionController::RESOURCE_KEY,
                        'table',
                        ['label' => 'wsc_sylius.select_products'],
                        'wsc_sylius.product_selection_overlay_title',
                    ),
                    'wsc_sylius_taxon_selection' => $this->selectionOptions(
                        TaxonSelectionController::RESOURCE_KEY,
                        'tree_table',
                        ['label' => 'wsc_sylius.select_taxons'],
                        'wsc_sylius.taxon_selection_overlay_title',
                    ),
                ],
                'single_selection' => [
                    'wsc_sylius_single_product_selection' => $this->selectionOptions(
                        ProductSelectionController::RESOURCE_KEY,
                        'table',
                        ['empty_text' => 'wsc_sylius.no_product_selected'],
                        'wsc_sylius.single_product_selection_overlay_title',
                    ),
                    'wsc_sylius_single_taxon_selection' => $this->selectionOptions(
                        TaxonSelectionController::RESOURCE_KEY,
                        'tree_table',
                        ['empty_text' => 'wsc_sylius.no_taxon_selected'],
                        'wsc_sylius.single_taxon_selection_overlay_title',
                    ),
                ],
            ],
            // Globale Blocktypen: Vorlagen greifen sie über <type ref="..."/>
            // ab, so wie das Theme-Bundle seine eigenen anbietet.
            'templates' => [
                'block' => [
                    'directories' => [
                        'wsc_sylius_headless' => __DIR__ . '/../config/templates/blocks',
                    ],
                ],
            ],
        ]);
    }

    /**
     * Die Feldtyp-Einstellungen einer Auswahl.
     *
     * Der eine Unterschied zwischen Mehrfach- und Einzelauswahl steckt in
     * `$specific`: Die Mehrfachauswahl beschriftet ihre Schaltfläche (`label`),
     * die Einzelauswahl beschreibt den leeren Zustand (`empty_text`). Sulus
     * Schema verlangt jeweils genau das eine und weist das andere zurück.
     *
     * @param array<string, string> $specific
     *
     * @return array<string, mixed>
     */
    private function selectionOptions(
        string $resourceKey,
        string $adapter,
        array $specific,
        string $overlayTitle,
    ): array {
        return [
            'default_type' => 'list_overlay',
            'resource_key' => $resourceKey,
            'types' => [
                'list_overlay' => [
                    'adapter' => $adapter,
                    'list_key' => $resourceKey,
                    'display_properties' => ['name'],
                    // Aus Sulus eigenem Zeichensatz. Ein ausgedachter Name
                    // ergibt ein leeres Feld, ohne dass irgendwo ein Fehler
                    // auftaucht.
                    'icon' => 'su-tag',
                    'overlay_title' => $overlayTitle,
                    ...$specific,
                ],
            ],
        ];
    }

    /**
     * Legt die aufgelöste Konfiguration als Container-Parameter ab und lädt die Dienste.
     *
     * Fehlt die Basis-URL, bricht der Container-Bau mit einer verständlichen Meldung ab.
     * Das Schema allein genügt dafür nicht: Ist für das Bundle überhaupt keine
     * Konfiguration hinterlegt, wird der Knoten `api` nie erzeugt und `isRequired()`
     * greift nicht.
     *
     * @param array<string, mixed> $config
     */
    public function loadExtension(
        array $config,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        if (!isset($config['api']['base_url'])) {
            throw new InvalidConfigurationException(
                'Für "wsc_sulu_sylius_headless.api.base_url" ist kein Wert hinterlegt. '
                . 'Die Basis-URL der Sylius Shop-API muss in '
                . 'config/packages/wsc_sulu_sylius_headless.yaml gesetzt werden, '
                . 'etwa https://shop.example.com/api/v2/shop',
            );
        }

        $builder->setParameter('wsc_sulu_sylius_headless.api.base_url', $config['api']['base_url']);
        $builder->setParameter('wsc_sulu_sylius_headless.api.timeout', $config['api']['timeout']);
        $builder->setParameter('wsc_sulu_sylius_headless.api.max_duration', $config['api']['max_duration']);
        $builder->setParameter('wsc_sulu_sylius_headless.api.debug', $config['api']['debug']);
        $builder->setParameter('wsc_sulu_sylius_headless.api.slow_call_ms', $config['api']['slow_call_ms']);
        $builder->setParameter('wsc_sulu_sylius_headless.cache.enabled', $config['cache']['enabled']);
        $builder->setParameter('wsc_sulu_sylius_headless.cache.catalog_ttl', $config['cache']['catalog_ttl']);
        $builder->setParameter('wsc_sulu_sylius_headless.cache.page_ttl', $config['cache']['page_ttl']);
        $builder->setParameter('wsc_sulu_sylius_headless.cache.stale_on_error', $config['cache']['stale_on_error']);
        $builder->setParameter('wsc_sulu_sylius_headless.handover.shared_secret', $config['handover']['shared_secret']);
        $builder->setParameter('wsc_sulu_sylius_headless.handover.path', $config['handover']['path']);
        $builder->setParameter('wsc_sulu_sylius_headless.handover.timeout', $config['handover']['timeout']);
        $builder->setParameter('wsc_sulu_sylius_headless.catalog.items_per_page', $config['catalog']['items_per_page']);
        $builder->setParameter('wsc_sulu_sylius_headless.tracking.order_id_prefix', $config['tracking']['order_id_prefix']);
        $builder->setParameter('wsc_sulu_sylius_headless.recently_viewed.enabled', $config['recently_viewed']['enabled']);
        $builder->setParameter('wsc_sulu_sylius_headless.recently_viewed.limit', $config['recently_viewed']['limit']);
        $builder->setParameter('wsc_sulu_sylius_headless.recently_viewed.consent_category', $config['recently_viewed']['consent_category']);
        foreach (['enabled', 'demo', 'layout', 'corner', 'display_seconds', 'pause_seconds', 'show_image', 'cache_ttl', 'timeout', 'path', 'exclude_paths'] as $key) {
            $builder->setParameter('wsc_sulu_sylius_headless.live_orders.' . $key, $config['live_orders'][$key]);
        }
        $builder->setParameter('wsc_sulu_sylius_headless.catalog.listing_variants', $config['catalog']['listing_variants']);

        // Ohne Adresse ist die Suche nicht eingerichtet. Das ist ein gültiger
        // Zustand und kein Fehler: Der Katalog kommt ohne Index aus, und die
        // Dienste melden bei Benutzung im Klartext, was fehlt.
        $builder->setParameter('wsc_sulu_sylius_headless.search.base_url', $config['search']['base_url']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.index_prefix', $config['search']['index_prefix']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.timeout', $config['search']['timeout']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.max_duration', $config['search']['max_duration']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.analyzers', $config['search']['analyzers']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.live_updates', $config['search']['live_updates']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.webhook_secret', $config['search']['webhook_secret']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.webhook_tolerance', $config['search']['webhook_tolerance']);
        $builder->setParameter('wsc_sulu_sylius_headless.search.results_per_page', $config['search']['results_per_page']);
        $builder->setParameter(
            'wsc_sulu_sylius_headless.search.suggestions_per_group',
            $config['search']['suggestions_per_group'],
        );

        // Ohne konfigurierte Webspaces bleibt die Zuordnung leer; die Auflösung zur
        // Laufzeit (#12) entscheidet, ob das ein Fehler ist.
        $builder->setParameter('wsc_sulu_sylius_headless.channels', $config['channels'] ?? []);
        $builder->setParameter('wsc_sulu_sylius_headless.domain_groups', $config['domain_groups'] ?? []);

        $container->import('../config/services.yaml');
    }
}
