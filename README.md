# WSC_SuluBundle_SyliusHeadless

Bindet einen [Sylius](https://sylius.com/)-Shop **headless** in eine
[Sulu](https://sulu.io/)-Website ein.

Sulu liefert Inhalt, Katalog, Produkt- und Kategorieseiten sowie den Warenkorb.
Der Checkout, die Zahlung, die Bestellung und das Kundenkonto laufen in der
Sylius-Storefront. Produktdaten werden **nicht** in Sulu gepflegt — sie kommen zur
Laufzeit aus der Sylius Shop-API.

> **Status:** Der Funktionsumfang ist umgesetzt und im DDEV gegen Sylius 2.2.9 durchgespielt
> (Katalog bis Testbestellung). Die walkerOS-Anbindung ist erst zum Teil fertig (#68), einige
> Prüfungen stehen aus (#85). Einzelheiten: [`CHANGELOG.md`](CHANGELOG.md) · Stand der Arbeit:
> [`STATUS.md`](STATUS.md)

## Funktionsumfang

- Produkte, Varianten und Taxons aus der Shop-API, als typisierte Objekte statt roher Arrays
- Content-Types für Produkt- und Taxon-Auswahl im Sulu-Admin sowie ein Block für Produktlisten
- Produkt- und Kategorieseiten mit eigenen, sprechenden URLs je Webspace und Sprache
- Shop-SEO: Canonical für Varianten, Robots-Steuerung, Sitemap-Provider, hreflang
- Warenkorb im Sulu-Frontend (Positionen hinzufügen, ändern, entfernen), Zustand in Sylius, Übergabe an den Sylius-Checkout, Rückkehr mit Dankeseite
- Länder- und Domain-Switcher über konfigurierbare Domain-Gruppen
- Suche über einen eigenen OpenSearch-Index mit Tippfehlertoleranz (optional)
- walkerOS-Anbindung: Die auf Sulu-Seiten entstehenden Shop-Events werden als
  `data-elb`-Attribute über `wsc_sulubundle_walkeros` ausgegeben (optional, siehe #68)

## Voraussetzungen

| | gefordert | getestet |
|---|---|---|
| PHP | ^8.4 | 8.4.24 |
| Sulu | ^3.0 | 3.0.11 |
| Symfony | ^7.0 | 7.4.23 |
| Sylius | Shop-API (`/api/v2/shop`) | 2.2.9 |
| Datenbank | — | MariaDB 11.8 |
| OpenSearch | nur für die Suche | siehe `docs/setup.md` §6 |

Im Shop wird zusätzlich das Gegenstück `wsc_syliusbundle_suluintegration` gebraucht
(Übergabe des Warenkorbs an die Kasse und Rückkehr). Ohne es zeigt die Warenkorbseite keine
Schaltfläche zur Kasse.

Die Sulu-Anwendung muss den Sylius-Shop über HTTP erreichen können.

## Installation

```bash
composer require wsc/sulu-sylius-headless-bundle
```

Bundle in `config/bundles.php` registrieren:

```php
return [
    // ...
    WSC\SuluSyliusHeadlessBundle\WSCSuluSyliusHeadlessBundle::class => ['all' => true],
];
```

Für die lokale Entwicklung wird das Bundle stattdessen per Composer-Path-Repository
eingebunden — siehe [`docs/setup.md`](docs/setup.md).

## Konfiguration

`config/packages/wsc_sulu_sylius_headless.yaml`:

```yaml
wsc_sulu_sylius_headless:
    api:
        base_url: '%env(SYLIUS_API_BASE_URL)%'
        timeout: 5.0          # Sekunden bis zum ersten Byte
        max_duration: 10.0    # Höchstdauer eines Aufrufs
    cache:
        enabled: true
        catalog_ttl: 3600      # Lebensdauer der Katalogdaten in Sekunden
        page_ttl: 300          # Produkt-/Kategorieseiten im HTTP-Cache (Sulu/Varnish), 0 = nicht freigeben
        stale_on_error: false  # keine veralteten Preise bei Shop-Ausfall
    handover:
        # Gemeinsames Geheimnis mit dem Sylius-Bundle (mind. 32 Zeichen); ohne Wert zeigt die
        # Warenkorbseite keine Schaltfläche zur Kasse.
        shared_secret: '%env(default::WSC_SULU_SHARED_SECRET)%'
        path: '/wsc/sulu/handover'   # Route im Sylius-Bundle
        timeout: 5.0
    search:
        # Ohne Adresse ist die Suche nicht eingerichtet; der Katalog läuft weiter.
        base_url: '%env(default::WSC_SEARCH_URL)%'
        index_prefix: 'wsc_search'
        # Sulu-Inhalte beim Veröffentlichen sofort in den Index schreiben
        live_updates: true
        # Geheimnis, mit dem der Shop seine Änderungsmeldungen signiert;
        # ohne Wert ist der Empfang aus.
        webhook_secret: '%env(default::WSC_SEARCH_WEBHOOK_SECRET)%'
        analyzers:
            # Sulu-Locale: OpenSearch-Analyzer
            de: 'german'
            en: 'english'
    channels:
        # Sulu-Webspace als Schlüssel
        website:
            channel_code: 'FASHION_WEB'
            locales:
                # Sulu-Locale: Sylius-Locale
                en: 'en_US'
                de: 'de_DE'
            # Optional — globale Voreinstellung des Robots-Meta-Tags (#22).
            # Ohne Angabe entscheidet die eingebaute Voreinstellung allein.
            robots_default: 'noindex,follow'
```

`api.base_url` ist Pflicht und hat bewusst keine Voreinstellung: Fehlt der Wert, bricht
schon der Container-Bau ab, statt dass zur Laufzeit ins Leere gegriffen wird. Die
Basis-URL gehört in eine Umgebungsvariable, **niemals ins Repository**.

**Eine Währung wird nirgends konfiguriert.** Sie kommt aus dem Channel, den die Shop-API
nennt. Ein zweiter Ort zum Pflegen wäre ein Ort zum Veralten — und eine veraltete Währung
fällt niemandem auf, weil die Zahl plausibel aussieht.

Der Abschnitt `search` gehört zur Site-Suche (#19): Ein Index je Webspace und Sprache,
angelegt mit `bin/console wsc:sylius:search:index-create` und gefüllt mit
`bin/console wsc:sylius:search:reindex` — Produkte (ohne Preise; die kommen zur Anzeige
live aus der API) **und** Sulu-Seiten und -Artikel im selben Index, getrennt durch ein
Typfeld. `--only=products|content` frischt eine Quelle im laufenden Index auf.

Aktuell gehalten wird der Index **über Ereignisse**: Sulu-Inhalte beim Veröffentlichen,
Produkte über die Meldung des Shops an `POST /_wsc/search/products` (signiert mit einem
gemeinsamen Geheimnis). Der geplante Neuaufbau bleibt das Sicherheitsnetz. Fällt die Suche
aus, wird das protokolliert — der redaktionelle Betrieb läuft weiter. Der Analyzer steht im Mapping
fest — eine Änderung wirkt erst nach einem Neuaufbau des Index. Einrichtung und Betrieb
stehen in [`docs/setup.md`](docs/setup.md), die Begründung in
[`docs/architecture.md`](docs/architecture.md).

`channel_code` **wählt den Channel nicht aus**: In Sylius entscheidet der Hostname der
API-Adresse, welcher Channel antwortet. Der Eintrag ist die Erwartung, die beim Auflösen
gegen die API geprüft wird. Passt beides nicht zusammen, bricht die Auflösung mit beiden
Codes im Klartext ab, statt die Preise eines fremden Channels auszuliefern.

## Shop-Kontext

`ShopContextResolver` macht aus Webspace und Sprache den Kontext, den alle Lesezugriffe
brauchen:

```php
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;

// Im Website-Betrieb: Webspace und Sprache kommen aus der Anfrage
$context = $shopContextResolver->resolve();

// Im Sulu-Admin und auf der Konsole gehört kein Webspace zur Anfrage
$context = $shopContextResolver->forWebspace('website', 'de');

$context->channelCode;   // "FASHION_WEB"
$context->localeCode;    // "de_DE"
$context->currencyCode;  // "USD" — aus dem Channel, nicht aus der Konfiguration
```

Jede Fehlkonfiguration wirft eine `ShopContextException` mit Klartext: unbekannter
Webspace, nicht zugeordnete Sprache, falscher Channel oder eine Sprache, die der Channel
gar nicht ausgibt. Die Ausnahme erbt bewusst nicht von `SyliusApiException` — wer
Shop-Störungen abfängt, soll eine Fehlkonfiguration nicht mitverschlucken.

## Zugriff auf den Shop

Der `SyliusApiClient` ist als Service verfügbar und liefert dekodierte Antworten:

```php
use WSC\SuluSyliusHeadlessBundle\Client\SyliusApiClient;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;

public function __construct(private readonly SyliusApiClient $client)
{
}

// Liste mit Paginierung
$products = $this->client->getCollection('products', ['itemsPerPage' => 24], 'de_DE');
$products->totalItems;     // Gesamtzahl über alle Seiten
$products->nextPage;       // nächste Seitennummer oder null
foreach ($products as $product) { /* ... */ }

// Einzelne Ressource, mit Fehlerbehandlung
try {
    $product = $this->client->get('products/' . $code, [], 'de_DE');
} catch (SyliusApiNotFoundException) {
    // Produkt wurde im Shop entfernt — Seite bedienbar halten
}
```

Für Katalogdaten gibt es `CachedCatalogClient`, der dieselben Lesezugriffe
zwischenspeichert — Schlüssel je Channel, Sprache und Währung. Er kann **nur lesen**;
Warenkorb-Aufrufe sind dort baulich ausgeschlossen und gehen über den `SyliusApiClient`.
Gezielt leeren:

```bash
bin/console wsc:sylius:cache:clear
```

Produkte gibt es fertig abgebildet über `ProductRepository`:

```php
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;

$context = new CatalogCacheContext('FASHION_WEB', 'de_DE', 'EUR');

// Liste: ein Aufruf, Preis und Verfügbarkeit sind ohne Variantenabruf dabei
$page = $productRepository->findAll($context, page: 1, itemsPerPage: 24);
foreach ($page as $product) {
    $product->name;
    $product->displayPrice()?->toDecimal();
    $product->mainImage()?->url;
}

// Einzelnes Produkt mit allen Varianten: zwei Aufrufe, kein N+1
$product = $productRepository->findByCode($code, $context, withVariants: true);
foreach ($product->variants() as $variant) {
    $variant->name;                      // "S Petite"
    $variant->valueCodeFor('dress_size'); // "dress_s"
    $variant->isReduced();
}
```

Die Kategorien liefert `TaxonRepository` als Baum:

```php
// Kompletter Baum, voreingestellt drei Ebenen tief
foreach ($taxonRepository->findTree($context) as $root) {
    $root->name;
    $root->slug;                 // hierarchisch: "category/t-shirts"

    foreach ($root->children() as $child) {
        // hasChildren() sagt, ob es Unterkategorien gibt;
        // hasLoadedChildren(), ob sie schon geholt wurden
        $child->hasChildren() && !$child->hasLoadedChildren();
    }
}

// Nur die obersten Kategorien, ein Aufruf
$roots = $taxonRepository->findRootTaxons($context);

// Ein einzelner Zweig, etwa für eine Kategorieseite
$taxon = $taxonRepository->findByCode('t_shirts', $context);
```

`post()`, `patch()` und `delete()` stehen für den Warenkorb bereit. Fehler werden nie
verschluckt: Jeder Fall wirft eine eigene Ausnahme aus `WSC\SuluSyliusHeadlessBundle\Exception`
(nicht gefunden, Serverfehler, Shop nicht erreichbar).

## Produkte und Kategorien in einer Seite auswählen

Vier Feldtypen für Sulu-Vorlagen, alle ohne eigenes JavaScript — sie setzen auf Sulus
vorhandene Auswahl-Komponenten auf:

| Feldtyp | Speichert |
|---|---|
| `wsc_sylius_product_selection` | eine Liste von Produktcodes |
| `wsc_sylius_single_product_selection` | einen Produktcode |
| `wsc_sylius_taxon_selection` | eine Liste von Kategorie-Codes |
| `wsc_sylius_single_taxon_selection` | einen Kategorie-Code |

Die Kategorien erscheinen dabei als aufklappbarer Baum, die Produkte als Liste mit Bild,
Code und Preis.

In der Seitenvorlage:

```xml
<property name="products" type="wsc_sylius_product_selection">
    <meta>
        <title lang="de">Produkte</title>
    </meta>
</property>
```

Im Template stehen fertige Produktobjekte:

```twig
{% for product in content.products %}
    <h3>{{ product.name }}</h3>
    {% if product.mainImage %}<img src="{{ product.mainImage.url }}" alt="{{ product.name }}">{% endif %}
    {% if product.displayPrice %}
        {{ product.displayPrice.toDecimal }} {{ product.displayPrice.currencyCode }}
    {% endif %}
{% endfor %}
```

Gespeichert wird **nur der Code** — in Sulu liegen keine Produktdaten. Ein Produkt, das der
Shop nicht mehr kennt, erscheint schlicht nicht; die Seite bleibt bedienbar, ohne dass das
Template etwas abfangen müsste.

Damit die Auswahl Daten bekommt, muss das Projekt die Admin-Routen des Bundles einhängen
(`docs/setup.md`, Abschnitt „Admin-Routen einhängen").

## Produktlisten-Block

Für den Normalfall braucht es die Feldtypen gar nicht: Der Block
`wsc_sylius_product_list` steht jeder Seitenvorlage zur Verfügung, die ihn abgreift, und
lässt sich zwischen die Blöcke des Projekt-Themes setzen.

```xml
<block name="blocks" default-type="text">
    <types>
        <type ref="text"/>
        <type ref="wsc_sylius_product_list"/>
    </types>
</block>
```

Die Redaktion wählt darin eine **Kategorie** und die gewünschte Anzahl — die Produkte
ergeben sich daraus, ohne dass einzelne Artikel angeklickt werden. Sortieren lässt sich
nach Neuheit, Preis oder Name. Wer doch bestimmte Produkte zeigen will, stellt die Quelle
auf „manuell" und wählt sie einzeln aus.

Die Oberfläche dafür ist Sulus eigene SmartContent-Maske; das Bundle liefert nur die Daten
(`ProductSmartContentProvider`). Das Template liegt unter
`templates/blocks/wsc_sylius_product_list.html.twig` und lässt sich im Projekt auf dem
Standardweg überschreiben:
`templates/bundles/WSCSuluSyliusHeadlessBundle/blocks/wsc_sylius_product_list.html.twig`.

Findet die Kategorie keine Produkte, gibt der Block **nichts** aus — kein leeres Raster und
keine Überschrift ohne Inhalt.

## Zuletzt angesehene Produkte (#45, #46)

Der Verlauf liegt **im Browser des Besuchers**, nie auf dem Server: Die Produktseite trägt den Produktcode in eine
Liste ein (`wsc_sylius_recent`), der Baustein holt für diese Codes fertige Kacheln vom Server. Gespeichert werden nur
Code und Zeitpunkt — kein Cookie, nichts zum Server, kein Kundenbezug. Die Seiten bleiben dadurch für alle Besucher
gleich und aus jedem Zwischenspeicher lieferbar.

| Einwilligung (Kategorie `comfort`) | Ablage | Wie lange |
|---|---|---|
| erteilt | `localStorage` | bleibt beim Wiederkommen erhalten |
| nicht erteilt, nicht gefragt oder Consent-Bundle fehlt | `sessionStorage` | nur dieser Tab, weg beim Schliessen |
| widerrufen oder abgelehnt | — | der dauerhafte Verlauf wird gelöscht |

Erteilt jemand die Einwilligung später, wandert der Verlauf des Tabs in den dauerhaften. Die Einwilligung wird nur
über `window.wscConsent` **abgefragt**, die Umsetzung liegt beim Consent-Bundle. Begründung: `docs/architecture.md`.

**walkerOS-Ereignis `order complete`:** Die Dankesseite sendet es (nur mit `wsc_sulubundle_walkeros`). Der Vorsatz der
Bestellnummer muss mit dem im Sylius-Bundle `wsc_syliusbundle_walkeros` übereinstimmen:

```yaml
wsc_sulu_sylius_headless:
    tracking:
        order_id_prefix: 'SO-'   # Vorgabe; beginnt mit einem Buchstaben, höchstens 16 Zeichen
```

```yaml
wsc_sulu_sylius_headless:
    recently_viewed:
        enabled: true            # Standard; false schaltet Merken und Baustein ab
        limit: 12                # 1–24, ältere Einträge fallen heraus
        consent_category: comfort
```

**Einmalig im Sulu-Projekt:** den Abrufpunkt einhängen (`config/routes/wsc_recently_viewed.yaml`):

```yaml
wsc_sylius_recently_viewed:
    resource: '@WSCSuluSyliusHeadlessBundle/config/routing_recently_viewed.yaml'
```

Fehlt die Route, bleibt die Funktion **aus** (kein Fehler, nichts wird gemerkt oder gezeigt).

**Baustein für Sulu-Seiten:** der Blocktyp `wsc_sylius_recently_viewed` (Überschrift, Anzahl 1–24, Darstellung
Schieberegler / Raster / Liste). Wie der Produktlisten-Block wird er in der Seitenvorlage unter `<types>` eingetragen:

```xml
<type ref="wsc_sylius_recently_viewed"/>
```

- Das aktuell angesehene Produkt erscheint nicht in seiner eigenen Liste.
- Produkte, die es im Shop nicht mehr gibt, fallen still heraus.
- Ohne gemerkte Produkte (oder ohne JavaScript, bei Shop-Störung) bleibt der Baustein **unsichtbar**, auch ohne Überschrift.
- Auch außerhalb eines Blocks nutzbar: `{% include '@WSCSuluSyliusHeadless/recently/widget.html.twig' with {headline: 'Zuletzt angesehen', layout: 'slider', limit: 6} %}`.
- Überschreibbar: `blocks/wsc_sylius_recently_viewed.html.twig`, `recently/widget.html.twig`, `recently/_items.html.twig`.

## Aktuelle Bestellungen als Widget (#47)

Ein unaufdringlicher Hinweis wie „Jemand aus Bremen hat vor etwa 20 Minuten … gekauft". Dieses Bundle **zeigt nur an**:
Die Daten kommen fertig anonymisiert aus dem Sylius-Bundle (`wsc_syliusbundle_suluintegration`, dort #17) — Stadt,
Produktname, Produktbild, grober Zeitabstand, sonst nichts. `LiveOrder` übernimmt genau diese fünf Werte und verwirft
alles andere; Namen, Adressen oder Bestellnummern erreichen weder die Vorlage noch den Browser.

- **Darstellung** `toast` (blendet kurz ein, Pause, nächster Eintrag) oder `persistent` (bleibt stehen, der Inhalt wechselt).
- **Einstellbar:** Ecke, Anzeigedauer, Pause, Produktbild ja/nein — in der Konfiguration, je Einbindung oder im Block.
- **Ausschluss:** Warenkorb und Dankeseite des Bundles nie; weitere Seiten über `exclude_paths` (Teile des Pfades,
  Standard `checkout`, `kasse`).
- **Testmodus** `demo: true`: erfundene Beispieldaten ohne Shop-Abfrage, zum Einrichten. Im Betrieb ausschalten.
- **Bedienung:** Schaltfläche „×" und Esc schliessen das Widget (gilt für diesen Tab); bei Mauszeiger oder Fokus im
  Widget wird nichts weggenommen; bei „reduzierte Bewegung" blendet es ohne Übergang ein. Ohne Einträge, ohne
  JavaScript oder bei Störung bleibt es unsichtbar.
- **Last:** Sulu fragt den Shop höchstens alle `cache_ttl` Sekunden (signierter Serveraufruf, Antwort im Cache; ein
  Fehler wird 30 s gemerkt). Das Fragment ist für alle gleich und `public` kurz cachefähig.

```yaml
wsc_sulu_sylius_headless:
    handover:
        shared_secret: '%env(WSC_SULU_SHARED_SECRET)%'   # dasselbe Geheimnis wie bei der Kassenübergabe
    live_orders:
        enabled: true
        demo: false
        layout: toast              # toast | persistent
        corner: bottom-left        # bottom-left | bottom-right | top-left | top-right
        display_seconds: 6
        pause_seconds: 10
        show_image: true
        cache_ttl: 60
        exclude_paths: [checkout, kasse]
```

**Einmalig im Sulu-Projekt:** Abrufpunkt einhängen (`config/routes/wsc_live_orders.yaml`) und das Widget einmal im Layout
einbinden **oder** den Blocktyp `wsc_sylius_live_orders` auf Seiten setzen:

```yaml
wsc_sylius_live_orders:
    resource: '@WSCSuluSyliusHeadlessBundle/config/routing_live_orders.yaml'
```

```twig
{% include '@WSCSuluSyliusHeadless/live_orders/widget.html.twig' %}
```

Fehlt die Route oder das Geheimnis, bleibt das Widget aus (keine Fehlermeldung). Das Sylius-Bundle muss `recent_orders`
bereitstellen (Version mit #17).

**Datenschutz:** Bei sehr geringem Bestellaufkommen kann „Stadt plus Produkt plus ungefährer Zeitpunkt" auf eine
Person zurückführen. Das Widget dann nicht einsetzen; ob es vertretbar ist, entscheidet der Betreiber.

Überschreibbar: `live_orders/widget.html.twig`, `live_orders/_items.html.twig`, `blocks/wsc_sylius_live_orders.html.twig`.

## Produkt- und Kategorieseiten

Jedes Produkt und jede Kategorie hat eine eigene Adresse. Sie beginnt mit einem
Marker-Segment und trägt dahinter den Slug aus Sylius:

```
/p/winter-cap          Produkt — eine Adresse, gleich in wievielen Kategorien es steht
/k/t-shirts/men        Kategorie mit ihrer Ebene
/impressum             redaktionelle Seite, unberührt
```

Die Marker sind je Sprache einstellbar (`k` deutsch, `c` englisch):

```yaml
wsc_sulu_sylius_headless:
    channels:
        website:
            channel_code: 'FASHION_WEB'
            locales: { de: 'de_DE', en: 'en_US' }
            routes:
                product:  { de: 'p', en: 'p' }
                category: { de: 'k', en: 'c' }
```

Ändert sich ein Slug im Shop, leitet die alte Adresse dauerhaft auf die neue weiter — dafür
merkt sich das Bundle jede ausgelieferte Adresse in Sulus Route-Tabelle (nur Adresse und Code,
keine Produktdaten). Sylius selbst führt keine Slug-Historie.

In Templates entstehen Verweise über zwei Funktionen:

```twig
<a href="{{ wsc_sylius_product_url(product) }}">{{ product.name }}</a>
<a href="{{ wsc_sylius_taxon_url(taxon) }}">{{ taxon.name }}</a>
```

Die Seitenvorlagen liegen unter `templates/pages/` und erben von
`@WSCSuluSyliusHeadless/layout.html.twig`; alle drei lassen sich im Projekt über
`templates/bundles/WSCSuluSyliusHeadlessBundle/` überschreiben.

## Was die Produktseite zeigt

Unter `/p/<slug>` entsteht eine vollständige Produktseite aus den Daten des Shops:

- **Bilder** als Galerie; ein Klick auf eine Miniatur tauscht das Hauptbild
- **Auswahl der Ausführung** je Gruppe (Grösse, Länge, …) als Radiogruppen mit Beschriftung
- **Preis und Verfügbarkeit** der gewählten Ausführung, herabgesetzte Preise durchgestrichen
- **Angaben** des Produkts (Material, Marke) als Beschreibungsliste
- **Warenkorb-Formular** mit Menge und Schaltfläche „In den Warenkorb“ (#26)

Die Auswahl schaltet **ohne Seitenwechsel und ohne Nachladen** um: Alle Ausführungen stehen
beim Seitenaufbau im Markup, weil die Shop-API sie ohnehin in einem Aufruf mitliefert. Ist
JavaScript abgeschaltet, bleibt dieselbe Auswahl als Formular bedienbar
(`?option[<gruppe>]=<wert>`) — die Bedienung per Tastatur ist deshalb kein Zusatz, sondern der
Normalfall.

Die Vorlage liegt unter `templates/pages/product.html.twig` und lässt sich im Projekt über
`templates/bundles/WSCSuluSyliusHeadlessBundle/pages/product.html.twig` ersetzen.

### Varianten im Template (#44)

Die Produktseite gibt **alle** Varianten des Produkts als `variants` ans Template — mit einem einzigen
zusätzlichen Aufruf der Shop-API, nicht einem je Variante. Ein Produkt ohne Varianten liefert eine
leere Liste, keinen Fehler. Jede Variante hat:

| Feld | Inhalt |
|---|---|
| `code` | Artikelnummer |
| `name` | Name der Variante, etwa „S Petite" |
| `price`, `originalPrice` | Preis und ursprünglicher Preis (`Price`), `isReduced()` zeigt eine Herabsetzung |
| `inStock` | verfügbar |
| `optionValues` | je Wert `optionCode` (die Auswahlgruppe) und `valueCode` |
| `valueCodeFor('gruppe')` | Wertcode zu einer Auswahlgruppe |

**Kein Bild je Variante:** Die Shop-API liefert keine Zuordnung von Bildern zu Varianten. Wer Variantenbilder
braucht, muss sie im Shop-Bundle bereitstellen (siehe Issue im Sylius-Bundle).

> **Optionen sind nicht Attribute.** Nur Optionen machen ein Produkt auswählbar, und nur nach
> ihnen kann die Shop-API filtern. Was filterbar sein soll — Farbe, Material — gehört im Sylius
> in eine Produktoption oder eine Kategorie, nicht in ein Attribut.

## Variantenadressen und Canonical (#21)

Die Auswahl einer Ausführung steht vollständig in der Adresse
(`?option[dress_size]=dress_s`) — es gibt dafür keine eigene Seite, sondern immer dieselbe
Produktseite mit einer anderen Auswahl. Ein `<link rel="canonical">` im `head`-Block zeigt
deshalb **immer** auf die reine Produktadresse, unabhängig davon, welche Ausführung gerade
gezeigt wird:

```twig
<link rel="canonical" href="{{ wsc_sylius_product_url(product, absolute: true) }}">
```

`absolute: true` gibt die Adresse mit Schema und Host aus — ohne das Argument liefert
`wsc_sylius_product_url()` weiterhin nur den Pfad, wie es die übrigen Verweise auf der Seite
brauchen.

### Eine zweite, sprechende Adresse

Zusätzlich bekommt eine vollständig gewählte Ausführung eine eigene, teilbare Adresse:

```
/p/beach-bonfire-beauty              Produkt, unverändert
/p/beach-bonfire-beauty-s-petite     dieselbe Seite, Grösse S und Länge Petite vorgewählt
```

Sie entsteht aus dem Produkt-Slug und den **Labels der gewählten Optionswerte** — nicht aus
dem Namen der Variante: Sylius setzt dort je nach Shop entweder nur die gewählten Werte
("S Petite") oder den vollen Produktnamen samt Wert ("BMW Leder | Oregon blau"). Im zweiten
Fall stünde der Produktname doppelt in der Adresse
(`/p/bmw-leder-oregon-bmw-leder-oregon-blau`); die Labels selbst sind davon nicht betroffen.

Die Seite zeigt einen Verweis auf die Adresse der gerade gezeigten Ausführung:

```twig
{% if variantUrl %}
    <a href="{{ variantUrl }}">Diese Ausführung verlinken</a>
{% endif %}
```

Ein Produkt ohne Optionen hat nur eine Ausführung; `variantUrl` bleibt dort `null`, und der
Verweis erscheint nicht.

> **Ist JavaScript aktiv**, wechselt die Auswahl Preis und Bestand ohne Seitenwechsel um. Der
> Verweis oben zeigt dabei weiterhin die Ausführung, mit der die Seite aufgebaut wurde, nicht
> die zuletzt angeklickte — er stimmt wieder, sobald die Auswahl tatsächlich abgeschickt oder
> die Seite neu aufgerufen wird. Ohne Skript und bei jedem echten Aufruf ist er immer korrekt.

### Eine Adresse entsteht erst, wenn sie einmal ausgeliefert wurde

Wie bei Produkten und Kategorien gilt: Eine Adresse wird gemerkt, wenn sie tatsächlich
gezeigt wurde — nicht im Voraus für jede mögliche Kombination. Bei einem Produkt mit drei
Farben und fünf Grössen wären das fünfzehn Adressen, von denen die meisten nie jemand
aufruft.

**Das birgt ein eigenes Risiko**, wenn die Adresse trotzdem schon verbreitet ist: Eine
Suchmaschine, die einen Verweis auf eine bestimmte Ausführung aus einer früheren Sitzung
noch kennt, oder ein geleerter Cache, nach dem die erste Adresse überhaupt neu entstehen
müsste — beide Fälle träfen ohne Weiteres auf ein **echtes** 404, obwohl es Produkt und
Ausführung im Shop weiterhin gibt. Der Fehler wäre unser eigener; die Meldung in der Search
Console träfe trotzdem den Shop.

Deshalb wird eine noch nie gemerkte Adresse **einmal versuchsweise zerlegt**: Schlägt der
volle Slug als Produkt fehl, prüft das Bundle jedes mögliche Präfix — vom längsten zum
kürzesten, weil ein Produkt-Slug selbst Bindestriche enthalten kann — gegen echte Produkte
im Shop, und den jeweiligen Rest gegen die frisch gebildeten Adress-Anhängsel seiner
Ausführungen. Passt eine, liefert die Seite aus **und** merkt sich die Adresse für alle
folgenden Aufrufe. Das kostet nur in diesem seltenen Fall ein bis wenige zusätzliche
Shop-Anfragen; eine bereits gemerkte Adresse — der Normalfall — ändert sich nicht.

Ändert sich das Label eines Optionswerts im Shop, verhält sich die Variantenadresse wie ein
geänderter Produkt-Slug: Die alte Adresse leitet dauerhaft auf die neue weiter, statt ins
Leere zu laufen.

## Robots-Meta-Tag für Shop-Seiten (#22)

Drei Ebenen entscheiden, was im `<meta name="robots">` einer Shop-Seite steht — je
spezifischer, desto stärker:

1. **Hauptartikel** — ein Sylius-Produktattribut mit dem Code `wsc_seo_robots`, im
   Shop-Admin gepflegt wie jedes andere Attribut. Gilt für die Produktseite **und** für
   jede ihrer Variantenadressen (#21) gleich — Sylius kennt kein eigenes Attribut auf der
   Variante.
2. **Global** — `robots_default` je Webspace in der Bundle-Konfiguration (siehe oben).
3. **Eingebaute Voreinstellung** — greift, wenn weder 1 noch 2 einen Wert liefern:
   `index,follow` für den Hauptartikel, `noindex,follow` für eine Variantenadresse — sie
   hat mit #21 ein Canonical auf den Hauptartikel und soll trotzdem gefunden werden können.

Das Ergebnis wird **immer** als Tag ausgegeben, auch wenn es `index,follow` ist: Ein
fehlendes Tag bedeutet zwar per Browser-Standard dasselbe, aber nicht jede Suchmaschine
liest das zuverlässig als bewusste Entscheidung.

Zulässige Werte auf beiden Ebenen: `index,follow`, `noindex,follow`, `noindex,nofollow`,
`index,nofollow`. Ein anderer oder fehlender Wert gilt als "nicht gesetzt" — die nächste
Ebene entscheidet, ohne dass irgendwo ein Fehler auftaucht.

Eine Kategorieseite mit Filter oder abweichender Sortierung
(`listing.isNarrowed`) ist unabhängig davon immer `noindex,follow`: Sonst erzeugte jede
Kombination einen eigenen Indexeintrag mit denselben Produkten. Die unveränderte Ansicht
folgt der globalen Voreinstellung wie eine Produktseite.

## Sitemap für Produkte und Kategorien (#23)

Das Bundle registriert zwei eigene Sulu-Sitemap-Anbieter, die unter der üblichen Adresse
`/sitemap.xml` erscheinen:

- `wsc_sylius_products` — jede indexierbare Produktseite (Hauptartikel, keine
  Variantenadressen — siehe #21).
- `wsc_sylius_taxons` — jede indexierbare Kategorieseite in ihrer **unveränderten**
  Ansicht (kein Filter, keine abweichende Sortierung).

Ob eine Seite erscheint, entscheidet derselbe `RobotsResolver` wie das Robots-Tag oben
(#22): Nur eine als indexierbar erkannte Seite bekommt einen Eintrag. Damit stehen
Sitemap, Canonical und Robots nie im Widerspruch zueinander.

Der Produkt-Anbieter blättert **echt**: Er holt über die Shop-API nur die Produkte, die
die angefragte Sitemap-Seite tatsächlich braucht, nicht den ganzen Katalog. Das
Robots-Attribut eines Produkts kostet dabei einen Zusatzaufruf pro Produkt — über den
Katalog-Zwischenspeicher fällt er nur einmal pro Zwischenspeicher-Lebensdauer wirklich an.
Der Kategorie-Anbieter liest dagegen den ganzen Kategoriebaum in einem Zug (die Shop-API
kennt keinen Weg, nur einen Ausschnitt zu laden) — bei der Grössenordnung üblicher
Kategoriebäume unbedenklich.

Die Adresse entsteht über Sulus eigene Portal-Auflösung
(`WebspaceManagerInterface::findUrlByResourceLocator()`) — genau der Weg, über den auch
die Canonical-Adresse einer echten Seite entsteht. Ein Webspace mit mehreren Sprachen und
eigenem Sprachpräfix (`/de`) erscheint dadurch korrekt: jede Sprache mit ihrer eigenen,
richtig präfigierten Adresse, nicht dieselbe Adresse mehrfach (siehe
`docs/architecture.md`).

## Hreflang für Shop-Seiten (#24)

Produkt- und Kategorieseite tragen im `<head>` je ein `<link rel="alternate" hreflang="…">`
für **jede Sprache desselben Webspace** — inklusive eines Selbstverweises, wie es die
Suchmaschinen erwarten. Die Übersetzung übernimmt Sylius selbst: Fehlt sie für eine
Sprache, liefert die Shop-API automatisch die der Sprachfamilie oder der
Channel-Standardsprache — dieses Bundle baut dafür keine eigene Fallback-Logik.

**Bewusste Grenze:** Abgedeckt sind nur Sprachen **innerhalb eines** Webspace
(Sprachpräfix, ein Sylius-Channel) — nicht ein Aufbau mit einer eigenen Domain je Land
(`.de`/`.at`/`.ch`), wie ihn ein Mehrländer-Shop typischerweise braucht. Das Bundle spricht
heute mit genau **einer** Sylius-API-Basis-URL; welchen Channel sie liefert, bestimmt
Sylius über den Hostnamen dieser Adresse. Mehrere Länder-Domains bräuchten deshalb mehrere
Basis-URLs — das ist die Aufgabe des Domain-Switchers aus Phase 7 (#32–#34), nicht dieser
Funktion.

### Varianten im Listing (#42)

Mit `catalog.listing_variants: true` trägt jedes Produkt einer Kategorieseite seine Varianten
(`product.variants`, Felder wie unter „Varianten im Template"). Sie kommen für **alle Produkte einer
Seite in einem gesammelten Aufruf** der Shop-API, nicht einer je Kachel (gemessen: 24 Produkte mit
140 Varianten, ein Aufruf), und liegen im selben Zwischenspeicher wie die Liste. Reicht eine Seite
nicht, wird weitergeblättert.

```yaml
wsc_sulu_sylius_headless:
    catalog:
        listing_variants: true   # Standard: false
```

Ausgeschaltet (Standard) verhält sich die Seite wie zuvor: `product.hasLoadedVariants()` ist dort
`false`. Eingeschaltet kostet es bei grossen Listings einen Aufruf mehr je Seite und etwas Speicher.

### Kategorieseite auf Variantenebene (#43)

Ist am Taxon in der Sylius-Administration der Schalter „Im Sulu-Frontend Varianten statt Hauptartikel zeigen"
gesetzt (`wsc_syliusbundle_suluintegration`, #16), zeigt die Kategorieseite **jede Variante als eigene Kachel**,
mit eigenem Preis. Ohne den Schalter bleibt alles wie zuvor.

- **Trefferzahl und Blättern** rechnen auf Variantenebene („115 Varianten"), ebenso die Sortierung nach Name und Preis.
  „Empfohlen" und „Neuheiten" behalten die Reihenfolge der Produkte.
- **Verweis:** Die Kachel führt auf die Produktseite mit vorgewählter Variante (`/p/shirt?option[grösse]=m`).
  Deren Canonical zeigt wie immer auf den Hauptartikel (#21); die Kategorieseite selbst hat ihr eigenes Canonical.
  Die Sitemap enthält weiterhin nur die Hauptartikel.
- **Bild:** das des Hauptartikels, denn die Shop-API kennt keine Variantenbilder (`wsc_syliusbundle_suluintegration` #23).
- **Template:** `variantItems` (Liste von `VariantListingItem` mit `title`, `price`, `mainImage`, `optionSelection`,
  Verweis über `wsc_sylius_variant_url(item)`); `null`, wenn die Kategorie Hauptartikel zeigt.
- **Obergrenze:** Die API filtert Varianten nicht nach Kategorie und sortiert nicht nach Variantenpreis, deshalb werden
  alle Produkte der Kategorie geholt und im Speicher sortiert. Über **300 Produkten** zeigt die Kategorie stattdessen die
  Hauptartikel; das Protokoll (`wsc_sylius`) nennt den Grund.

## Was die Kategorieseite zeigt

Unter `/k/<slug>` entsteht ein Listing aus den Daten des Shops:

- **Unterkategorien** als Umschalter, sofern die Kategorie welche hat
- **Sortierung** nach Name, Preis und Neuheit; „Empfohlen" behält die Reihenfolge des Shops
- **Preisbereich** „Preis von … bis …" (#3), siehe unten
- **Blättern** mit echten Verweisen, inklusive `rel=prev`/`rel=next`
- **Trefferzahl**, und bei leerer Kategorie ein Hinweis statt eines leeren Rasters

Der Zustand steht vollständig in der Adresse — die Ansicht ist damit teilbar und über den
Zurück-Knopf erreichbar:

```
/k/t-shirts?taxon[]=mens_t_shirts&sort=price&page=2
```

### Preisbereich (#3)

Zwei Felder „Preis von" und „bis" im Sortierformular, in ganzen Währungseinheiten oder mit Cent (`20`, `19,99`); ein leeres
Feld heisst ohne Grenze. Der Bereich steht in der Adresse (`?price_from=20&price_to=49.90`), gilt einschliesslich der Grenzen,
setzt das Blättern auf Seite 1 zurück und bleibt bei Sortierung und Unterkategorie erhalten. „Preis zurücksetzen" erscheint
nur bei gesetztem Bereich. Eine Ansicht mit Preisbereich bekommt wie jede Filteransicht `noindex,follow`.

- **Das Formular erscheint nur, wenn es wirkt.** Das Bundle fragt die Shop-API (`hydra:search` von `/products`, aus dem
  Katalog-Zwischenspeicher), ob sie `price[gte]` kennt. Das tut sie mit `wsc_syliusbundle_suluintegration` ab dem Preisfilter
  (dort #12). Sylius übergeht den Parameter sonst stillschweigend und zeigt alle Produkte.
- **Auf Variantenebene** (#43) gilt der Bereich für den Preis der Variante-Kachel und wird im Bundle angewendet; dort ist
  das Formular immer da.
- Falsche Eingaben (Text, negativ, Liste) entfallen, eine vertauschte Reihenfolge („50 bis 20") wird getauscht.

| Zusatz | Werte |
|---|---|
| `page` | Seitenzahl ab 1; kleinere oder unsinnige Werte gelten als 1, eine Seite jenseits der letzten antwortet mit 404 |
| `sort` | `recommended` (Standard), `name`, `name-desc`, `price`, `price-desc`, `newest` |
| `taxon[]` | Codes von Unterkategorien, mehrfach angebbar (ODER-verknüpft); fremde Codes werden übergangen |

Die Zahl der Produkte je Seite steht in der Konfiguration:

```yaml
wsc_sulu_sylius_headless:
    catalog:
        items_per_page: 24
```

Die Vorlage liegt unter `templates/pages/category.html.twig` und lässt sich im Projekt über
`templates/bundles/WSCSuluSyliusHeadlessBundle/pages/category.html.twig` ersetzen.

> **Ein Filter auf eine Hauptkategorie schliesst ihre Unterkategorien ein.** Die Shop-API
> arbeitet auf dem Kategoriebaum; `/k/t-shirts` zeigt deshalb auch die Produkte, die nur an
> „Men" oder „Women" hängen. Dasselbe gilt für den Produktlisten-Block.

> **Ersetzt ein Projekt das Layout des Bundles**, muss es `{{ block('head') }}` ausgeben —
> dort stehen Canonical, `rel=prev/next` und die Robots-Angabe der Shop-Seiten.

## Die Suchseite

Unter dem konfigurierten Slug — standardmässig `/search` — findet ein Suchfeld **Produkte
und Inhalte** und zeigt sie in getrennten Abschnitten. Die Treffer kommen aus dem
Suchindex, nicht aus der Shop-API: Deren einziger Textfilter ist `translations.name` als
Teilzeichenkette, ohne Tippfehlerausgleich und ohne Relevanz.

```yaml
wsc_sulu_sylius_headless:
    search:
        # Treffer je Seite und Gruppe
        results_per_page: 12
    channels:
        website:
            routes:
                # Slug der Suchseite je Sprache — der ganze Pfad, kein
                # Marker-Segment wie bei Produkt und Kategorie
                search:
                    de: 'suche'
                    en: 'search'
```

Der Zustand steht vollständig in der Adresse:

```
/suche?q=blaue+jeans&page=2&cpage=3
```

| Zusatz | Bedeutung |
|---|---|
| `q` | Suchbegriff; Steuerzeichen werden entfernt, Leerraum zusammengefasst, Länge auf 128 Zeichen begrenzt |
| `page` | Seite der **Produkte** |
| `cpage` | Seite der **Inhalte** |

**Zwei Seitenzahlen, weil es zwei Gruppen gibt.** Beim Weiterblättern in den Produkten
bleiben die Inhalte, wo sie sind. Eine gemeinsame Rangfolge über beide Arten gibt es
bewusst nicht — die Punktwerte eines Produkttitels und eines Blogabsatzes entstehen aus
verschiedenen Feldern und verschiedenen Textmengen.

Vier Zustände, jeder mit eigener Auskunft:

| Lage | Antwort |
|---|---|
| ohne Eingabe | 200, Suchformular und Hinweis |
| Eingabe kürzer als zwei Zeichen | 200, Hinweis auf die Mindestlänge |
| nichts gefunden | 200, „nichts gefunden" samt Vorschlag |
| Index nicht erreichbar | **503** und eine Störungsmeldung — ausdrücklich nicht „keine Treffer" |

Jede Ergebnisseite trägt `noindex,follow`: Eine Trefferliste ist kein eigener Inhalt,
sondern eine Sicht auf vorhandenen.

**Kein Preis in der Trefferliste.** Der Index führt keine Preise, und die Shop-API kann
eine Menge bestimmter Produkte nicht in einem Aufruf liefern — `?code=`, `?code[]=` und
`?code[in][]=` werden stillschweigend übergangen und liefern den ganzen Katalog (gemessen
am 2026-09-17). Einzelabrufe kosteten bei kaltem Katalog-Cache rund 150 ms je Treffer. Der
Preis steht einen Klick weiter auf der Produktseite, live und richtig.

### Das Suchformular einbinden

Das Formular ist ein eigenes Template und gehört nicht nur auf die Suchseite:

```twig
{% include '@WSCSuluSyliusHeadless/search/form.html.twig' %}

{# mit vorbelegtem Feld und eigener Feld-ID, wenn es zweimal auf der Seite steht #}
{% include '@WSCSuluSyliusHeadless/search/form.html.twig'
    with { term: 'jeans', id: 'suche-kopf' } only %}
```

Die Vorlagen liegen unter `templates/pages/search.html.twig` und
`templates/search/form.html.twig` und lassen sich im Projekt unter
`templates/bundles/WSCSuluSyliusHeadlessBundle/…` ersetzen.

### Sofortsuche im Seitenkopf

Das Suchformular zeigt die obersten Treffer schon beim Tippen in einem Overlay —
Produkte und Seiten getrennt, unten ein Verweis auf die vollständige Ergebnisseite.
Das Skript bringt das Formular selbst mit; nötig ist nur das `include`.

**Das Formular bleibt ein echtes GET-Formular.** Ohne JavaScript, bei langsamer
Verbindung oder wenn der Suchindex ausfällt, führt Enter weiterhin auf die Ergebnisseite.
Das Overlay spart einen Knopfdruck, es ermöglicht nichts, was sonst unmöglich wäre.

#### Einbau in den Seitenkopf

Im eigenen Layout, innerhalb des `header`-Blocks:

```twig
{# templates/base.html.twig #}
<header>
    {% block header %}
        <nav>…</nav>

        {% include '@WSCSuluSyliusHeadless/search/form.html.twig'
            with { id: 'wsc-header-search' } only %}
    {% endblock %}
</header>
```

Erbt eine Seitenvorlage vom Layout eines **Themes**, wird dessen Kopf nicht ersetzt,
sondern ergänzt:

```twig
{# templates/pages/meine-seite.html.twig #}
{% extends '@MeinTheme/base.html.twig' %}

{% block header %}
    {{ parent() }}

    <div class="container mx-auto px-4 pb-4">
        {% include '@WSCSuluSyliusHeadless/search/form.html.twig'
            with { id: 'wsc-header-search' } only %}
    </div>
{% endblock %}
```

`id` ist wichtig, sobald das Formular **zweimal** auf einer Seite steht — im Kopf und
im Inhalt, wie auf der Suchseite. Zwei gleiche IDs machen die Beschriftung mehrdeutig.

| Variable | Bedeutung |
|---|---|
| `term` | Vorbelegung des Feldes |
| `action` | Adresse der Ergebnisseite, falls dem Aufrufer bereits bekannt |
| `suggest` | Adresse der Sofortsuche; **leer schaltet das Overlay ab** |
| `id` | eigene Feld-ID |

Das Skript wird **einmal je Seite** ausgeliefert, auch wenn das Formular mehrfach
eingebunden ist. Zahl der Vorschläge je Gruppe:

```yaml
wsc_sulu_sylius_headless:
    search:
        suggestions_per_group: 5
```

#### Der Endpunkt dahinter

Die Vorschläge liefert eine Geschwisteradresse der Suchseite — liegt die Suche unter
`/suche`, liegt der Endpunkt unter `/suche/suggest`. Das ist kein Zufall, sondern die
Bedingung dafür, dass Sulu Webspace und Sprache genauso auflöst wie bei der Seite.

```json
{
  "term": "caps",
  "total": 18,
  "url": "/suche?q=caps",
  "groups": [
    {"key": "products", "label": "Produkte", "total": 17, "hits": [
      {"title": "Blissful Breeze Cap", "teaser": "…", "imageUrl": "…", "url": "/p/blissful-breeze-cap"}
    ]},
    {"key": "content", "label": "Seiten", "total": 1, "hits": [
      {"title": "Caps", "teaser": "…", "imageUrl": null, "url": "/caps"}
    ]}
  ]
}
```

Die Adressen kommen **fertig** aus dem Server: Das Skript kennt weder Marker-Segmente
noch Sprachpräfixe. Leere Gruppen fehlen ganz — im Overlay wären sie eine Überschrift
ohne Inhalt.

Die Antwort trägt `Cache-Control: no-store, private`. Ein Zwischenspeicher träfe bei
Suchbegriffen fast nie, und was jemand tippt, gehört nicht in einen fremden Proxy.

#### Eigene Gestaltung

Beide Dateien lassen sich im Projekt ersetzen:

```
templates/bundles/WSCSuluSyliusHeadlessBundle/search/form.html.twig      ← Markup
templates/bundles/WSCSuluSyliusHeadlessBundle/search/overlay.html.twig   ← Skript
```

Wer das Markup übernimmt und nur anders gestalten will, muss die Haken für das Skript
behalten: `data-wsc-search` am Formular, `data-wsc-search-suggest` mit der Adresse,
`data-wsc-search-input` am Feld und `data-wsc-search-suggestions` am Overlay-Behälter.

### Trefferzahl fürs Tracking

Der Ergebnisbereich trägt Suchbegriff und Trefferzahl als Attribute — auch bei null
Treffern, denn eine erfolglose Suche ist die wertvollste Auskunft über das Sortiment:

```html
<div id="wsc-sylius-search-results" data-wsc-search-term="jeans" data-wsc-search-hits="41">
```

> **Eine redaktionelle Seite gewinnt.** Liegt unter demselben Slug eine Sulu-Seite, wird
> sie ausgeliefert und nicht die Suchseite — Sulus eigener Route-Loader läuft vor dem des
> Bundles. Das ist gewollt: Die Redaktion hat das letzte Wort über ihre Adressen.

## Warenkorb (#25, #26)

Der Warenkorb liegt in Sylius, in Sulu steht nur der Token in der Session. Das Bundle liefert
die Warenkorbseite und die Aktionen Hinzufügen, Menge ändern und Entfernen; Checkout und
Bestellung bleiben in der Sylius-Storefront.

```yaml
wsc_sulu_sylius_headless:
    channels:
        website:
            routes:
                # Slug der Warenkorbseite je Sprache. Die Aktionen liegen darunter:
                # /warenkorb/add, /warenkorb/update, /warenkorb/remove (nur POST).
                cart:
                    de: 'warenkorb'
                    en: 'cart'
```

```twig
<a href="{{ wsc_sylius_cart_url() }}">Warenkorb</a>
<form method="post" action="{{ wsc_sylius_cart_action_url('add') }}" data-wsc-sylius-cart-form>…</form>
```

- Ohne JavaScript bedienbar (Formular, Weiterleitung), mit JavaScript ohne Neuladen. Das Skript
  liegt in `cart/_script.html.twig` und wird von Produkt- und Warenkorbseite eingebunden.
- Seite und Aktionen sind **nie gecacht** (`private, no-store`) und stehen nicht im Index.
- Der Token steht in keinem Log und in keiner URL. Das Bundle benutzt dafür einen eigenen
  HTTP-Client; die Aufrufe stehen im Log-Kanal `wsc_sylius`, nicht im `http_client`-Kanal.
- Der Shop-Hinweis bei abgelehnter Menge erscheint in der Sprache der Anfrage.

### Gutscheine (#29)

Auf der Warenkorbseite steht ein Feld für den Gutscheincode (`cart/_content.html.twig`). Die
Aktionen `coupon` und `coupon-remove` liegen unter der Warenkorbseite (nur POST). Der Code geht per
`PUT orders/{token}` an den Shop; der Shop entscheidet über Gültigkeit und Bedingungen. Eine
Ablehnung erscheint als verständliche deutsche Meldung, ein eingelöster Code lässt sich entfernen.
Der Code hängt am Warenkorb im Shop und bleibt deshalb beim Übergang in den Checkout erhalten.

### Weiter zur Kasse (#30)

Die Schaltfläche auf der Warenkorbseite ist ein Formular (`POST <warenkorb>/checkout`). Das Bundle
fragt serverseitig, signiert, bei Sylius nach einer Übergabe-Adresse und leitet den Browser per 303
dorthin. Die Adresse enthält nur einen Einmal-Schlüssel, nie den Order-Token. Gegenstück ist
`wsc_syliusbundle_suluintegration`; Einrichtung beider Seiten: `docs/setup.md`, Abschnitt 4a.

- Ist `wsc_sulubundle_walkeros` mit eingeschaltetem Shop-Übergang installiert, führt die Weiterleitung über
  `/shop-uebergang`: Der Besucher behält im Shop seine Kennung und seine Einwilligung (#68). Ohne das Bundle
  bleibt die Adresse unverändert.
- Gutschein, Mengen und Preise bleiben erhalten — sie hängen an der Bestellung im Shop.
- Scheitert die Übergabe (Shop nicht erreichbar, Geheimnis falsch, Warenkorb verschwunden), bleibt
  der Besucher auf der Warenkorbseite, sein Warenkorb ist unverändert und eine Meldung sagt, was zu
  tun ist. Ein verbrauchter oder abgelaufener Schlüssel führt von Sylius mit `?wsc_handover=failed`
  zurück; die Seite zeigt dann denselben Hinweis.
- Ohne `shared_secret` zeigt die Seite keine Schaltfläche, statt einen Knopf anzubieten, der nur
  scheitern kann.

### HTTP-Cache (#28)

Produkt- und Kategorieseiten gibt das Bundle für den HTTP-Cache frei (`public, s-maxage=<page_ttl>`),
Warenkorbseite, Aktionen und Mini-Warenkorb bleiben `private, no-store`, die Suche privat. Der
Mini-Warenkorb wird deshalb nachgeladen und steht nicht im gecachten HTML. Geänderte Preise sind
nach höchstens `page_ttl` Sekunden sichtbar; ein Purge gibt es nicht. Hintergründe, Nachweis und
Hinweise zu Varnish: `docs/architecture.md`, Abschnitt „HTTP-Cache: Regeln (#28)".

### Mini-Warenkorb (#27)

```twig
{% include '@WSCSuluSyliusHeadless/cart/mini.html.twig' %}
```

Im Kopfbereich des Layouts einbinden. Das HTML ist für alle Besucher gleich und darf deshalb
aus dem Seiten-Cache kommen; Anzahl und Summe holt ein Skript frisch von `<slug>/mini`
(`private, no-store`). Ohne JavaScript bleibt der Verweis auf die Warenkorbseite.

Vorlagen zum Überschreiben im Projekt: `pages/cart.html.twig`, `cart/_content.html.twig`,
`cart/mini.html.twig`, `cart/_mini_content.html.twig`.
Hintergründe und Grenzen: `docs/architecture.md`, Abschnitte #25, #26 und #27.

## Tracking mit walkerOS (#68)

Die Shop-Seiten geben `data-elb`-Attribute für walkerOS aus — **wenn** `wsc_sulubundle_walkeros`
installiert und das Tagging für den Webspace eingeschaltet ist. Ohne das Bundle, bei abgeschaltetem
Tagging oder Event ist das HTML identisch zu dem ohne Tracking.

Dieses Bundle fragt **keine** Einwilligung ab, liest keinen Cookie, lädt kein Skript und legt keinen
Tracking-Speicher an. Einwilligung und Laden von `walker.js` liegen bei `wsc_sulubundle_orestbidacookieconsent`
und `wsc_sulubundle_walkeros`; ohne Einwilligung sind die Attribute tote HTML-Attribute.

| Schalter im walkeros-Bundle | Event | Wo |
|---|---|---|
| `product_view` | `product view` | Produktseite beim Laden |
| `list_view` | `list view` | Kategorieseite beim Laden (einmal je Seite) |
| `product_click` | `product click` (mit `position` ab 1) | Produktkasten in Kategorieseite und Listen-Block |
| `cart_add` | `product add` (mit `quantity`) | Formular „In den Warenkorb“ |
| `cart_remove` | `product remove` (mit `quantity`) | Formular „Entfernen“ in der Warenkorbzeile |
| `cart_view` | `cart view` (`value`, `currency`) | Warenkorbseite beim Laden |
| `checkout_begin` | `cart checkout` (`value`, `currency`) | Formular „Weiter zur Kasse“ |

Nicht hier: `order start`, `checkout step`, `order complete` — die entstehen im Sylius-Checkout.
Werte: Beträge in Einheiten mit Punkt (`119.9`, nicht `11990`), `id` ist der Produkt-Code,
`variant` nur bei gewählter Ausführung, `category` der Name des Haupt-Taxons. Keine Token, keine
personenbezogenen Daten.

Eigene Layouts: Der `<body>` des mitgelieferten Layouts trägt `pagetype` (`product`, `category`,
`cart`). Ersetzt ein Projekt das Layout, ruft es `wsc_elb_globals({pagetype: wsc_pagetype})` selbst
auf und platziert den Loader `{{ wsc_elb_loader() }}` direkt nach `{{ wsc_cookie_consent() }}`; die
Seitenvorlagen setzen dafür die Variable `wsc_pagetype`. Die Twig-Funktionen dieses Bundles heißen
`wsc_sylius_elb_*` (siehe `src/Twig/TrackingExtension.php`) und lassen sich in überschriebenen
Vorlagen wie die des walkeros-Bundles verwenden.

Damit die Auswertung stimmt, braucht das Projekt drei Einstellungen im walkeros- und Consent-Bundle:
den Shop-Host in `internal_hosts` (sonst zählt der Link in den Shop als `link outbound`), `pagetype` in den
Globals des Layouts und den Dienst `walkeros` in der Kategorie Analyse des Banners. Mit `/shop-uebergang`
bleibt der Besucher im Shop derselbe; ohne Einwilligung nimmt der Shop keine Kennung an. Einzelheiten:
`docs/architecture.md`, Abschnitt „Tracking mit walkerOS“.

## Wenn der Shop nicht antwortet

Der Shop ist eine **fremde Gegenstelle**: Er kann neu starten, überlastet sein oder hinter
einer gestörten Leitung liegen. Dieses Bundle behandelt das als Betriebszustand, nicht als
Programmfehler — mit drei Regeln.

### 1. Ein Ausfall ist ein 503, kein 404 und kein 500

Auf Produkt- und Kategorieseiten antwortet das Bundle mit **HTTP 503** und einem
`Retry-After: 120`. Der Unterschied ist keine Feinheit:

| Antwort | Was eine Suchmaschine daraus macht |
|---|---|
| `404` | „Diese Seite gibt es nicht mehr" — die Adresse fliegt aus dem Index |
| `500` | „Da ist etwas kaputt" — Crawl-Rate sinkt, Ursache unklar |
| `503` + `Retry-After` | „Später wieder" — Index und Rang bleiben stehen |

Ein gestoppter Sylius antwortet auf `GET /channels` mit **404**. Ohne besondere Behandlung
wurde daraus „der Shop kennt dieses Produkt nicht mehr" und damit ein 404 auf *jeder*
Produktseite — am laufenden System so gemessen. Deshalb ist ein Fehlschlag beim
Channel-Abruf immer ein Ausfall, gleich ob er als 404, 500 oder als ausbleibende Antwort
ankommt: Ohne Channel gibt es weder Währung noch Preise, und ein einzelnes Produkt kann
das nicht gewesen sein.

Ein **echtes** 404 bleibt davon unberührt: Ein Produkt, das der Shop nicht mehr führt,
beantwortet das Bundle weiterhin mit 404.

### 2. Redaktionelle Seiten überleben den Ausfall

Eine Seite mit einem Produktblock hängt nicht am Shop — Text, Navigation und Impressum
haben mit ihm nichts zu tun. Die Produktliste bleibt deshalb leer und die Seite wird
ausgeliefert. Damit die Lücke nicht wie ein Redaktionsfehler aussieht, erklärt der Block
sie in einem Satz:

> Die Produkte lassen sich gerade nicht laden. Bitte versuchen Sie es in einigen Minuten
> erneut.

Ob dieser Satz nötig ist, entscheidet nicht der Block, sondern die Anfrage: Ein eigener
Merker hält fest, ob in dieser Anfrage ein Shop-Aufruf gescheitert ist. In Templates steht
er als Funktion zur Verfügung — nützlich für ein eigenes Layout:

```twig
{% if not wsc_sylius_shop_available() %}
    <p>Die Produktdaten sind gerade nicht abrufbar.</p>
{% endif %}
```

`wsc_sylius_shop_available()` meldet `false` **erst**, wenn in dieser Anfrage tatsächlich
ein Aufruf gescheitert ist. Die Funktion fragt den Shop nicht selbst — ein Aufruf, dessen
einziger Zweck eine Statusanzeige wäre, würde die Störung nur verdoppeln.

### 3. Der Ausfall steht im Log, nicht auf der Seite

Jeder Ausfall erzeugt eine Zeile im Kanal `wsc_sylius` mit Basis-URL und Grund — Tokens
und Zugangsdaten stehen dort nie. Auf der Seite steht nur der Satz von oben: Ein
Besucher kann mit `"Im Shop nicht gefunden: channels"` nichts anfangen.

### Fehlerseiten im Projekt

Sulu wählt die Fehlerseite über den Webspace. Ohne eigene Vorlage erscheint die
allgemeine `error/error.html.twig` — mit Vorlage eine, die zum Fall passt:

```xml
<!-- config/webspaces/website.xml -->
<templates>
    <template type="error">error/error</template>
    <template type="error-404">error/error404</template>
    <template type="error-503">error/error503</template>
</templates>
```

Die 503-Seite sagt, dass es an uns liegt und wann es sich wieder lohnt:

```twig
{# templates/error/error503.html.twig #}
{% extends 'base.html.twig' %}

{% block meta %}
    <title>Der Shop ist gerade nicht erreichbar</title>
    {# Kein Canonical und kein index: Diese Seite ist ein Zustand, keine Adresse. #}
    <meta name="robots" content="noindex,nofollow">
{% endblock %}

{% block content %}
    <h1>Der Shop ist gerade nicht erreichbar</h1>

    <p>
        Die Produktdaten lassen sich im Moment nicht laden. Das liegt an uns, nicht an
        Ihnen — bitte versuchen Sie es in einigen Minuten erneut.
    </p>

    <p><a href="{{ sulu_content_root_path() }}">Zur Startseite</a></p>
{% endblock %}
```

Die 404-Seite führt aus der Sackgasse heraus. Das Suchformular darf dort stehen: Es löst
nur die Adresse der Suchseite auf und braucht die Shop-API nicht.

```twig
{# templates/error/error404.html.twig #}
{% extends 'base.html.twig' %}

{% block meta %}
    <title>Seite nicht gefunden</title>
    <meta name="robots" content="noindex,nofollow">
{% endblock %}

{% block content %}
    <h1>Diese Seite gibt es nicht</h1>

    <p>
        Die Adresse führt ins Leere. Möglich ist auch, dass es das Produkt oder die
        Kategorie im Shop nicht mehr gibt.
    </p>

    <p><a href="{{ sulu_content_root_path() }}">Zur Startseite</a></p>

    {% include '@WSCSuluSyliusHeadless/search/form.html.twig' with { id: 'wsc-error-search' } only %}
{% endblock %}
```

> **`{% block meta %}` überschreiben, nicht ergänzen.** Der Standardblock von Sulu setzt
> `robots: index,follow` und ein Canonical auf die aufgerufene Adresse. Auf einer
> Fehlerseite ist beides falsch: Sie ist ein Zustand, keine Adresse.

### Selbst ausprobieren

Die Gestaltung lässt sich ohne Störung prüfen — Sulu liefert im Entwicklungsbetrieb eine
Vorschau jeder Fehlerseite:

```
https://sulu-bundles.ddev.site/_error/404
https://sulu-bundles.ddev.site/_error/503
```

Das Verhalten selbst braucht einen echten Ausfall. Der Katalog-Cache hält die Daten
weiter, solange er gefüllt ist — ohne ihn zu leeren zeigt sich gar nichts:

```bash
ddev stop sylius-shop
cd ~/Entwicklungsumgebung/ddev/sulu-bundles
ddev exec bin/console cache:pool:clear --all
ddev exec curl -s -o /dev/null -w '%{http_code}\n' http://localhost/p/adventurous-aurora-cap
```

## Dokumentation

| Datei | Inhalt |
|---|---|
| [`Projekt.md`](Projekt.md) | Aufteilung Sulu/Sylius, Nachbar-Repositories, DDEV-Projekte, bundle-spezifische Regeln |
| [`STATUS.md`](STATUS.md) | aktueller Stand, nächster Schritt, Stolperfallen |
| [`docs/setup.md`](docs/setup.md) | lokale Umgebung: beide DDEV-Projekte und ihr Zusammenspiel |
| [`docs/architecture.md`](docs/architecture.md) | Datenfluss, Grenzen, getroffene Entscheidungen mit Begründung |
| [`docs/operations.md`](docs/operations.md) | Betrieb: Ausfall, Befehle, Protokoll, HTTP-Cache, Fehlerbilder, überschreibbare Vorlagen |
| [`CICD-Actions.md`](CICD-Actions.md) | Forgejo-Actions-Pipeline |

## Zugehörige Bundles

| Repository | Rolle |
|---|---|
| `Sylius-Bundles/wsc_syliusbundle_suluintegration` | Gegenstück im Shop: Warenkorb-Übergabe, Rückkehr aus dem Checkout |
| `Sulu-Bundles/wsc_sulubundle_orestbidacookieconsent` | Banner und Einwilligung auf den Sulu-Seiten |
| `Sulu-Bundles/wsc_sulubundle_walkeros` | `data-elb`-Attribute und Laden von `walker.js` nach Einwilligung |
| `Sylius-Bundles/wsc_syliusbundle_katalogtools` | Katalogpflege: Variantenreihenfolge, Namen, Bilder |
| `Sylius-Bundles/wsc_syliusbundle_mengenzuschlag` | mengenabhängige Zuschläge |

## Entwicklung

```bash
composer install
vendor/bin/php-cs-fixer fix --dry-run --diff --config=.php-cs-fixer.dist.php
vendor/bin/phpstan analyse --configuration=phpstan.neon --memory-limit=1G
vendor/bin/phpunit
```

Die Tests laufen gegen einen Mock-HTTP-Client und brauchen **keinen** laufenden
Sylius-Shop. PSR-12, `declare(strict_types=1);`, PHPStan Level 8.

## Lizenz

AGPL-3.0-or-later (GNU Affero General Public License v3) — siehe [`LICENSE`](LICENSE).

## Autor

Christian Säum — <Christian.Saeum@Web-SEO-Consulting.eu>
[web-seo-consulting.eu](https://web-seo-consulting.eu)
