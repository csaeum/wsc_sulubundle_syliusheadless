# Architektur

Wie Sulu und Sylius zusammenspielen, wo die Grenze verläuft und welche Entscheidungen
mit welcher Begründung getroffen wurden.

> **Zu dieser Datei:** Sie hält **Entscheidungen samt Begründung** fest, nicht den
> Fortschritt. Mehrere zentrale Entscheidungen sind noch offen und unten als solche
> gekennzeichnet — sie werden hier nachgetragen, sobald sie im jeweiligen Issue fallen.
> Ein „offen" hier ist eine echte Lücke, keine Formalie.

---

## Grundgedanke

Sulu ist das führende System für alles, was der Besucher sieht, bis er kaufen will.
Sylius ist das führende System für alles, was mit Geld, Bestellung und Kundenkonto zu tun
hat. Dazwischen liegt genau eine Schnittstelle: die Shop-API unter `/api/v2/shop`.

| Bereich | System | Begründung |
|---|---|---|
| Redaktionelle Seiten, Navigation, Seiten-SEO | Sulu | Kernkompetenz des CMS, nativ vorhanden |
| Katalog-, Produkt- und Kategorieseiten | Sulu (Daten aus der API) | Shop-Seiten sollen sich wie der Rest der Website anfühlen und mit Inhalt kombinierbar sein |
| Shop-SEO (Canonical, Robots, Sitemap, hreflang) | dieses Bundle | Die Seiten entstehen in Sulu, also muss auch ihr SEO dort entstehen |
| Warenkorb: Anzeige und Bedienung | Sulu | Kein Bruch im Erscheinungsbild vor dem Kauf |
| Warenkorb: Zustand | Sylius | Preise, Rabatte und Bestände dürfen nur an einer Stelle berechnet werden |
| Checkout, Zahlung, Bestellung, Konto | Sylius-Storefront | Rechtlich und fachlich heikel; nichts davon wird nachgebaut |

**Wichtigste Festlegung:** In Sulu werden **keine Produktdaten gespeichert**.
Content-Types halten nur Referenzen (Code oder ID). Grund: Zwei Datenbestände für dieselbe
Sache laufen unweigerlich auseinander, und die Pflege liegt fachlich im Shop. Folge, die
mitgetragen werden muss: Ein im Shop gelöschtes Produkt darf eine Sulu-Seite nicht
zerstören — jede Auflösung einer Referenz muss den Fall „gibt es nicht mehr" behandeln
(#13, #14, #20).

---

## Datenfluss

```
Besucher
   │
   ▼
Sulu-Website ──► Cache (Katalogdaten) ──► API-Client ──► Sylius Shop-API
   │                                                          │
   │  Warenkorb-Aktionen (nie gecacht) ──────────────────────►│
   │                                                          │
   └──► Checkout-Übergabe ──► Sylius-Storefront ──────────────┘
                                   │
                                   ▼
                          Zahlung, Bestellung
                                   │
                                   ▼
                        Rückkehr auf eine Sulu-Seite
```

Jeder Aufruf an die API läuft mit aufgelöstem Channel, Locale und Währung. Diese Auflösung
passiert an **einer** Stelle, dem `ShopContextResolver`, den alle anderen Teile benutzen.
Grund: Preise sind das Einzige, was man nicht „ungefähr" richtig anzeigen darf.

---

## Shop-Kontext: Channel, Sprache, Währung

`ShopContextResolver` (`src/Context/ShopContextResolver.php`) macht aus einem Sulu-Webspace
und dessen Sprache einen `CatalogCacheContext`. Zwei Wege hinein: `resolve()` für den
Website-Betrieb (liest Webspace und Sprache über Sulus `RequestAnalyzer`) und
`forWebspace()` für Admin und Konsole, wo keine Anfrage einen Webspace mitbringt.

### Der Channel folgt dem Hostnamen — nicht der Konfiguration

Das ist die Festlegung, die alles andere bestimmt. Sylius ermittelt den Channel über den
**Hostnamen der Anfrage** (`HostnameBasedRequestResolver`). Der einzige andere Weg,
`?_channel_code=`, wird ausschliesslich bei `kernel.debug` registriert und ist für den
Betrieb keiner. Folgen:

- Welcher Channel antwortet, entscheidet `api.base_url` — nicht der Eintrag
  `channel_code` in der Konfiguration dieses Bundles.
- **Mehrere Channels brauchen mehrere Basis-URLs.** Das Bundle kennt heute eine; ein
  zweiter Channel ist damit noch nicht bedienbar.

Damit diese Grenze nicht still wirkt, ist `channel_code` trotzdem Pflicht — aber als
**Erwartung, die geprüft wird**: Nennt die API einen anderen Channel, bricht die Auflösung
ab und benennt beide Codes. Ohne diese Prüfung würden bei einer falschen Basis-URL einfach
die Preise eines fremden Channels erscheinen, ohne dass irgendwo ein Fehler auftaucht.

### Die Währung wird erfragt, nicht konfiguriert

`GET /channels` liefert nicht alle Channels, sondern **den einen**, den die API für den
Hostnamen verwendet — samt `baseCurrency`, `defaultLocale` und den freigegebenen `locales`.
Die Währung stammt deshalb aus dem Shop. Ein zweiter Ort, an dem sie gepflegt werden
müsste, wäre ein Ort, an dem sie veralten kann — und eine veraltete Währung ist genau der
Fehler, den niemand bemerkt, weil die Zahl plausibel aussieht.

Der Aufruf geht direkt an den `SyliusApiClient` statt über den `CachedCatalogClient`:
Dessen Methoden verlangen bereits einen Kontext, und genau der entsteht hier erst.
Zwischengespeichert wird trotzdem, im selben Pool — `wsc:sylius:cache:clear` erfasst den
Eintrag also mit.

### Vier Prüfungen, in dieser Reihenfolge

| # | Prüfung | Abbruch nennt |
|---|---|---|
| 1 | Webspace in `channels` konfiguriert? | den Webspace und die konfigurierten |
| 2 | Sulu-Sprache einer Sylius-Locale zugeordnet? | Webspace, Sprache, vorhandene Zuordnungen |
| 3 | Antwortet die API mit dem erwarteten Channel? | beide Codes und den Hinweis auf den Hostnamen |
| 4 | Gibt der Channel diese Sprache aus? | Sprache und die freigegebenen Sprachen |

Erst die Konfiguration, die der Betreiber in der Hand hat, dann der Abgleich mit dem, was
der Shop tatsächlich tut. Prüfung 4 ist die aus #11 gelernte: Eine am Channel nicht
freigegebene Sprache beantwortet die API mit HTTP 200 und den Texten der Standardsprache.

`ShopContextException` erbt bewusst **nicht** von `SyliusApiException`. Wer Störungen des
Shops abfängt, um eine Seite bedienbar zu halten (#20), darf eine Fehlkonfiguration nicht
mitverschlucken: Eine Störung geht vorüber, ein falsch zugeordneter Channel liefert
dauerhaft falsche Preise.

---

## Zugriff auf die Shop-API

Aller Verkehr zwischen Sulu und Sylius läuft über `SyliusApiClient`
(`src/Client/SyliusApiClient.php`). Eine Stelle, damit Zeitgrenzen, Fehlerbehandlung,
Sprache und Protokollierung nicht an mehreren Orten verschieden gehandhabt werden.

**Festlegungen und ihre Gründe:**

| Punkt | Entscheidung | Warum |
|---|---|---|
| Format | `Accept: application/ld+json` | Erst JSON-LD liefert `hydra:totalItems` und `hydra:view`; ohne sie gäbe es keine Paginierung |
| Paginierung | `PaginatedResult` wertet `hydra:view` aus | Sonst müsste jeder Aufrufer die Hydra-Struktur selbst zerlegen |
| Rückgabe | dekodierte Arrays | Die Abbildung auf typisierte Objekte ist #10, nicht Sache des Clients |
| PATCH | `Content-Type: application/merge-patch+json` | Geprüft: Mit `application/json` antwortet Sylius mit `415 content-type not supported` |
| Zugangsdaten | keine | Katalog und Warenkorb sind anonym erreichbar; Kundenkonten laufen in der Storefront |

**Fehlerfälle** bekommen je eine eigene Ausnahme, damit Aufrufer unterschiedlich reagieren
können (`src/Exception/`):

| Ausnahme | Fall | Gedacht für |
|---|---|---|
| `SyliusApiNotFoundException` | HTTP 404 | Entferntes Produkt abfangen, Seite bedienbar halten (#20) |
| `SyliusApiServerException` | 5xx und übrige 4xx | Statuscode und Meldung des Shops fürs Log |
| `SyliusApiTimeoutException` | keine Antwort erhalten | Shop nicht erreichbar — bei schreibenden Zugriffen bleibt offen, ob die Anfrage doch ausgeführt wurde |

### Stolperfalle: Eine unbekannte Sprache erzeugt keinen Fehler

`?localeCode=xx_XX` mit einer frei erfundenen Sprache beantwortet Sylius mit **HTTP 200**
und Standardinhalten. Eine falsche Zuordnung fällt also nicht auf — sie liefert still die
falschen Texte. Geprüft werden muss die Zuordnung deshalb an ihrer Quelle, der
Konfiguration aus #12.

Der Grund dafür ist inzwischen bekannt: Die API prüft nicht gegen die Sprachen der Welt,
sondern gegen die **am Channel freigegebenen** Sprachen — und fällt auf dessen
Standardsprache zurück, sobald die angefragte nicht dazugehört.

### Stolperfalle: Bei Taxons wirkt nur `Accept-Language`

Der Client gibt die Sprache doppelt mit, als Query `localeCode` und als Header
`Accept-Language`. Das ist kein Gürtel-und-Hosenträger, sondern nötig: Am Taxon-Endpunkt
wird der **Query-Parameter ignoriert**, nur der Header wirkt. Gemessen am Testshop liefert
`/taxons/dresses?localeCode=de_DE` den englischen Namen, derselbe Aufruf mit
`Accept-Language: de_DE` den deutschen. Bei Produkten greifen beide Wege.

Wer die Sprache also künftig nur noch über den Query mitgibt, bekommt eine
englischsprachige Navigation über einem deutschen Katalog — ohne jede Fehlermeldung.

### Berichtigung: Übersetzungen im Testshop

Eine frühere Fassung dieser Datei hielt fest, der Testshop habe „nur englische
Übersetzungen". Das war falsch. Der Testbestand enthält **alle 11 Taxons in acht
Sprachen**, Deutsch eingeschlossen (`caps_with_pompons`: englisch „With pompons", deutsch
„dicta rem deleniti"). Was fehlte, war die **Freigabe am Channel**: `sylius_channel_locales`
führte für beide Channels ausschliesslich `en_US`, weshalb die API unabhängig von der
Anfrage englisch antwortete.

Seit #11 ist `de_DE` am Channel `FASHION_WEB` freigegeben (siehe `docs/setup.md`); die
Sprachumschaltung ist damit im Testshop beobachtbar und wird im Smoke-Test geprüft.

> Produktnamen taugen dafür übrigens nicht: Die Sylius-Fixtures vergeben in allen acht
> Sprachen denselben Produktnamen. Sichtbar wird der Wechsel nur an den Taxons.

### Protokollierung

Jeder Aufruf geht mit Methode, Pfad, Statuscode und Dauer auf `debug` in den eigenen
Log-Kanal `wsc_sylius`, Transportfehler auf `error`. **Der Query-String wird bewusst nicht
protokolliert** — dort stünden später Warenkorb-Tokens (#25). Der Ausbau zur Diagnose
inklusive Cache-Treffern ist #36.

---

## Katalogdaten: Abbildung auf eigene Objekte

Die API-Antworten werden nicht in die Templates durchgereicht, sondern in eigene Objekte
abgebildet (`src/Catalog/`). Grund: Ein Twig-Template, das in Hydra-Arrays greift, bricht
bei jeder API-Änderung — und man merkt es erst im Frontend.

**Grundsatz beim Abbilden:** Ein fehlendes Feld darf die Seite nicht zerstören. Alles ausser
dem Code bekommt einen sinnvollen Standardwert; ein unvollständig gepflegtes Produkt ist im
Alltag der Normalfall. Ohne `code` wird der Datensatz dagegen abgelehnt — er liesse sich
weder nachladen noch in den Warenkorb legen.

**Preise tragen ihre Währung.** Die API liefert nur eine Ganzzahl in der kleinsten Einheit;
die Währung steht nirgends in der Antwort, sie ergibt sich aus dem Channel. `Price` hält
beides zusammen, damit im Template nie ein Betrag ohne Währung landet.

### Zwei Eigenheiten der Shop-API, die das Design bestimmen

**`defaultVariantData` spart den Variantenabruf.** Jede Produktantwort enthält Preis,
Originalpreis und Verfügbarkeit der Standardvariante eingebettet. Listen kommen damit ohne
einen einzigen Zusatzaufruf aus — eine Kategorieseite mit 24 Produkten kostet einen Aufruf,
nicht 25.

**Varianten kommen gesammelt.** `variants` enthält nur Adressen. Statt sie einzeln zu
holen, liefert `/product-variants?product=<volle Adresse des Produkts>` alle Varianten auf
einmal: 15 Varianten in einem Aufruf statt in fünfzehn.

> **Stolperfalle:** Der Filter braucht die **vollständige Adresse**
> (`/api/v2/shop/products/<code>`). Mit dem blossen Code wird er von der Shop-API
> **stillschweigend übergangen** — die Antwort enthält dann sämtliche Varianten des Shops
> (im Testbestand 537 statt 15) und sieht auf den ersten Blick richtig aus. Dieselbe
> Fehlerklasse wie beim `localeCode`: Die API sagt nicht Nein, sie antwortet nur anders.

Deshalb wird der Unterschied zwischen „keine Varianten vorhanden" und „Varianten noch nicht
geladen" im Objekt sichtbar gehalten (`hasLoadedVariants()`) — sonst zeigt ein Template
stillschweigend eine leere Auswahl.

**Optionswerte** werden als Codepaare abgebildet (`dress_size` → `dress_s`), geparst aus der
Adresse. Der lesbare Name der Kombination steckt bereits im Variantennamen („S Petite"). Die
Anzeigenamen der Optionsgruppen kosten je einen weiteren Aufruf und kommen mit der
Variantenauswahl auf der Produktseite (#17).

### Der Kategoriebaum entsteht durch Nachladen

`/taxons` liefert **nur die obersten Kategorien** — im Testbestand vier, `hydra:totalItems`
sagt entsprechend 4 und nicht 11. Die Unterkategorien stehen dort lediglich als Adressen in
`children`. Einen Aufruf, der den ganzen Baum auf einmal liefert, gibt es nicht, und der
Endpunkt kennt auch keine Filter, über die man sich einen bauen könnte.

`TaxonRepository::findTree()` setzt den Baum deshalb aus mehreren Aufrufen zusammen: die
Wurzelliste, dann je Zweig einen Aufruf pro Kategorie. Vertretbar ist das aus zwei Gründen —
die Kategoriestruktur ändert sich selten und läuft über denselben Zwischenspeicher wie die
Produkte, und die Menge ist von Natur aus klein (Kategorien zählt man in Dutzenden, nicht in
Tausenden).

**Die Tiefe ist begrenzt** (voreingestellt drei Ebenen). Das ist nicht nur eine Frage der
Aufrufzahl: Verweisen die Daten wider Erwarten im Kreis, endet der Aufbau trotzdem. Ein
zweiter Riegel verfolgt keinen Code weiter, der auf dem Weg dorthin schon vorkam.

Wie bei den Varianten bleibt der Unterschied zwischen „hat keine Unterkategorien" und
„Unterkategorien noch nicht geladen" sichtbar (`hasChildren()` gegenüber
`hasLoadedChildren()`). An der Tiefengrenze werden die Kinder deshalb bewusst **nicht** als
leere Liste gesetzt — sonst verschwände ein halber Navigationsbaum lautlos.

**Der Slug ist hierarchisch** (`category/t-shirts`, `t-shirts/men`) und nicht bloss der
letzte Abschnitt. Für das Routing (#16) heisst das: Der Pfad kommt fertig aus dem Shop und
wird nicht aus Codes zusammengesetzt.

**Die Reihenfolge der API bleibt unangetastet.** Sie entspricht der Pflege im Shop; eine
Sortierung im Bundle würde die Redaktion im Shop wirkungslos machen.

---

## Content-Types: Produkte in einer Sulu-Seite

Ein Redakteur wählt Produkte aus, gespeichert wird **nur der Produktcode**. In Sulu liegen
keine Produktdaten — das ist die Regel aus `Projekt.md`, und sie gilt bis in die Datenbank.

### Kein JavaScript im Bundle

Sulu erlaubt über `sulu_admin.field_type_options` neue Feldtypen, die auf den **vorhandenen**
React-Komponenten `Selection` und `SingleSelection` aufsetzen; Sulus eigene Bundles machen
es genauso (`tag_selection`, `contact_selection`). Gebraucht werden deshalb nur PHP-Teile:

| Teil | Aufgabe |
|---|---|
| `ProductSelectionController` | Listen-Endpunkt in der Form, die Sulus Listen erwarten |
| `ProductListMetadataLoader` | die Spalten Bild, Produkt, Code, Preis |
| `prependExtension()` | meldet die beiden Feldtypen und die Listen-Route an |

Ein eigener Admin-Build entfällt damit vollständig — samt der Pflicht, ihn bei jedem
Sulu-Update nachzuziehen.

Die Spalten entstehen in PHP und nicht als Listen-XML: Sulus XML-Format ist auf den
Doctrine-ListBuilder zugeschnitten und verlangt zu jeder Spalte `entity-name` und
`field-name`. Für eine Fremd-API stünden dort Werte, die nichts bedeuten.

`list_overlay` statt `auto_complete`, weil erst die Liste Bild, Code und Preis nebeneinander
zeigt. Bei 87 ähnlich benannten Produkten („Aurora Surge T-Shirt", „Adventurous Aurora Cap")
ist der Name allein keine eindeutige Zuordnung.

### Auflösen und Laden sind getrennt

Sulu 3 trennt beides, und das kommt dem Shop-Fall entgegen:

1. Der **PropertyResolver** macht aus den gespeicherten Codes Aufträge — er spricht den Shop
   nicht an.
2. Der **ResourceLoader** bekommt sie **gebündelt** je Seitenaufbau und liefert eine Karte
   Code → Produkt.

Daraus folgt der Umgang mit gelöschten Produkten: **Was der Shop nicht mehr kennt, fehlt in
der Karte.** Es braucht keine Sonderbehandlung im Template und keinen Platzhalter — das
Produkt erscheint nicht, die Seite bleibt bedienbar. Geprüft mit einem erfundenen Code in
einer echten Seite: Frontend und Vorschau antworten weiter mit 200, der Eintrag fällt weg.

### Keine Einträge in Sulus Referenzverwaltung

Sulu bietet `createResolvablesWithReferences()` an, um Verweise nachverfolgbar zu machen.
Für Sylius-Produkte wird das **bewusst nicht** benutzt: Ein Produkt ist keine Sulu-Ressource.
Sulu könnte weder seine Verwendung prüfen noch vor dem Löschen warnen, und die Einträge
zeigten ins Leere.

### Stolperfalle: `list` allein genügt nicht

Eine Auswahl braucht in `sulu_admin.resources` **beide** Routen. Die Mehrfachauswahl lädt
die bereits gewählten Einträge über die Liste (`?ids=`), die **Einzelauswahl** dagegen über
die Detail-Route. Fehlt `detail`, wirft `resourceRouteRegistry` beim Aufbau des Formulars —
die Seitenbearbeitung bleibt **weiss**, und der Grund steht nur in der Browser-Konsole, nicht
im Symfony-Log.

Der 404 der Detail-Route ist dabei kein Fehler, sondern die Auskunft „gibt es nicht mehr":
Sulus `SingleSelectionStore` fängt genau diesen Status ab und leert das Feld.

### Der Kontext im Admin

Der Listen-Endpunkt läuft ohne Website-Request, also ohne Webspace. `resolveForLocale()`
nimmt deshalb den Webspace aus der Anfrage, wenn es einen gibt, und sonst den einzigen
konfigurierten; bei mehreren bricht es ab, statt zu raten. Die **Vorschau** braucht das
nicht: `PreviewRenderer` baut einen vollständigen Request-Kontext samt Webspace auf, dort
greift `resolve()` wie im Frontend.

### Stolperfalle: Der Suchfilter heisst `translations.name`

Gemessen am Testshop liefern `?search=cap` und `?name=Cap` **alle 87** Produkte — beide
Parameter werden stillschweigend übergangen. Gefiltert wird ausschliesslich über
`?translations.name=`. Dieselbe Fehlerklasse wie beim Variantenfilter und beim `localeCode`.

Verlässliche Quelle ist `hydra:search` in jeder Listenantwort: Dort nennt die API die
Filter, die sie tatsächlich auswertet. Ein Filter nach Produktcode steht **nicht** darunter
— die bereits ausgewählten Produkte werden deshalb einzeln geholt (zwischengespeichert).

---

## Kategorien auswählen: derselbe Weg, aber als Baum

Die Kategorie-Auswahl (`wsc_sylius_taxon_selection`, `wsc_sylius_single_taxon_selection`)
folgt dem Muster der Produkte — Controller, Spalten-Metadaten, zwei Feldtypen,
PropertyResolver und ResourceLoader. Gespeichert wird auch hier **nur der Code**.

Was sich unterscheidet, ist die Darstellung: Adapter `tree_table` statt `table`. Sulu klappt
damit Unterkategorien auf, wenn die Zeile das anbietet:

| Feld der Zeile | Wirkung |
|---|---|
| `hasChildren` | schaltet das Aufklapp-Dreieck |
| `_embedded.wsc_sylius_taxons` | die Kinder, gleich mitgeliefert |

**Der ganze Baum kommt in einer Antwort.** `/taxons` liefert nur die Wurzeln (siehe oben),
der Baum entsteht ohnehin durch Nachladen — die Kinder dann einzeln auf Zuruf zu liefern,
würde dieselben Aufrufe über mehrere Anfragen verteilen und den Zwischenspeicher schlechter
nutzen. Bei elf Kategorien ist der Baum klein; `MAX_DEPTH = 4` begrenzt ihn, falls ein Shop
das anders sieht.

Was sich Produkt- und Kategorie-Liste teilen, steht in der gemeinsamen Basis
`Admin\ListMetadataLoader`. Sie ist der einzige Ort, an dem Spalten gebaut werden — eine
zweite Fassung derselben Schleife wäre die nächste Stelle, die beim nächsten Sulu-Update
vergessen wird.

---

## Der Produktlisten-Block

Der Wunsch war ausdrücklich **nicht** „zeige Artikel X und Y", sondern „zeige die Artikel
der Kategorie Z" — und das als Block, der sich zwischen die Blöcke des Projekt-Themes
setzen lässt, nicht als festes Feld einer Sondervorlage.

### Ein globaler Blocktyp, kein Feld in einer Vorlage

Sulu 3 kennt wiederverwendbare Blocktypen. Das Bundle meldet ein Verzeichnis an:

```php
'templates' => ['block' => ['directories' => [... => __DIR__ . '/../config/templates/blocks']]]
```

Jede Seitenvorlage greift den Typ dann mit einer Zeile ab:

```xml
<block name="blocks" default-type="text">
    <types>
        <type ref="text"/>
        <type ref="wsc_sylius_product_list"/>
    </types>
</block>
```

Damit liegt die Entscheidung, wo eine Produktliste steht, bei der Redaktion und nicht in
einer Vorlage, die ein Entwickler pflegt.

### SmartContent als Oberfläche — ohne Doctrine

`SmartContentProviderInterface` ist Sulus Schnittstelle für „Inhalte nach Kriterien". Sulus
eigene Umsetzungen arbeiten gegen Doctrine, **die Schnittstelle selbst tut es nicht**: Sie
verlangt `countBy()`, `findFlatBy()` und `getResourceLoaderKey()`, sonst nichts. Der
`ProductSmartContentProvider` bedient sie gegen die Shop-API.

Der Gewinn: Kategorieauswahl, Sortierung und Anzahl kommen aus Sulus vorhandener
Oberfläche. `enableDatasource()` hängt den Kategoriebaum aus dem Abschnitt darüber als
Datenquelle an — derselbe Endpunkt, der auch das Auswahlfeld füllt.

Übersetzt wird dabei:

| SmartContent | Shop-API |
|---|---|
| `dataSource` (gewählte Kategorie) | `productTaxons.taxon.code` |
| `sortBys` | `order[createdAt]`, `order[price]`, `order[translation.name]` |
| `offset` / `limit` | `page` / `itemsPerPage` |

Die Sortierspalten stammen aus `hydra:search` des Shops. Was dort nicht steht, wird gar
nicht erst mitgeschickt — mitgeschickt und übergangen sähe im Frontend wie ein Erfolg aus.

**Ohne Tags und Kategorien:** `enableTags()` und `enableCategories()` meinen Sulus eigene
Schlagwörter. Ein Sylius-Produkt kennt sie nicht; die Filter wären wirkungslos, und ein
Filter, der nichts tut, ist schlimmer als keiner.

**Ohne Blättern:** `enablePagination()` verlangt `max_per_page` in der Blockdefinition, und
dieser Wert **verdrängt** in Sulu die vom Redakteur eingestellte Anzahl
(`$filters['limit'] = $maxPerPage ?? $limit`). Beim Ausprobieren erschienen dadurch 17
Produkte statt der eingestellten 8. Eine blätterbare Liste gehört auf die Kategorieseite
(#18), nicht in einen Inhaltsblock.

**`includeSubFolders` bleibt unbeachtet.** Der Filter der Shop-API trifft genau die
Kategorie, der ein Produkt zugewiesen ist. Ob Unterkategorien mitzählen, entscheidet die
Pflege im Shop — ein Schalter, der das verspricht, hielte es nicht.

### Zwei Quellen, ein Feld im Template

| Feld | Typ | Sichtbar wenn |
|---|---|---|
| `headline` | `text_line` | immer |
| `source` | `single_select` (`automatic` / `manual`) | immer |
| `automatic` | `smart_content`, Provider `wsc_sylius_products` | `source != 'manual'` |
| `manual` | `wsc_sylius_product_selection` | `source == 'manual'` |

Beide Wege enden beim **gleichen** `ProductResourceLoader` aus der manuellen Auswahl. Das
Template unterscheidet sie deshalb in einer Zeile und behandelt danach nur noch Produkte.

### Leer heisst leer

Ohne Treffer gibt der Block **nichts** aus — kein leeres Raster, keine Überschrift ohne
Inhalt. Eine falsch gepflegte Kategorie hinterlässt damit eine Lücke, nicht eine Ruine.

---

## Die Produktseite: Auswahl ohne Nachladen

Eine Produktseite zeigt eine **Ausführung** — eine Grösse, eine Länge, eine Farbe. Wie die
Auswahl funktioniert, ist eine Entscheidung mit Folgen für Geschwindigkeit und Bedienbarkeit.

**Alle Ausführungen stehen beim Seitenaufbau im Markup.** Die Shop-API liefert sämtliche
Varianten eines Produkts in einem einzigen Aufruf, mit Preis und Verfügbarkeit. Das Umschalten
braucht deshalb weder einen Seitenwechsel noch eine Nachfrage beim Server.

Zum Vergleich: In Shopware ist jede Variante ein eigenes Produkt mit eigener Adresse, der
Wechsel also ein Seitenwechsel — schnell nur, solange der HTTP-Cache die Zielseite fertig
vorhält. Sylius kennt keine Variantenadressen, und genau das erlaubt hier den kürzeren Weg.

**Ohne JavaScript bleibt alles bedienbar.** Die Auswahl ist ein echtes Formular mit
Radiogruppen je Auswahlgruppe; der Knopf „Auswahl übernehmen" führt über
`?option[<gruppe>]=<wert>` zum selben Ergebnis. Das Skript blendet diesen Knopf nur aus und
nimmt dem Benutzer den Seitenaufbau ab. Damit ist die Tastaturbedienung kein Zusatz, sondern
der Normalfall: Es sind gewöhnliche Formularelemente mit Beschriftung.

Der Preisbereich trägt `aria-live="polite"`, damit eine Änderung auch angesagt wird, wenn
niemand hinsieht.

### Was der Shop getrennt führt und was das kostet

| Was | Wie es zu holen ist |
|---|---|
| Auswahlgruppen des Produkts | `options` am Produkt — nur Adressen, keine Namen |
| Name einer Gruppe | `GET /product-options?productCode={code}` — **ein** Aufruf für alle Gruppen des Produkts |
| Name eines Wertes | `GET /product-option-values?productCode={code}` — **ein** Aufruf für alle Werte; jeder Wert nennt seine Gruppe in `option` |
| Angaben (Material, Marke) | `GET /products/{code}/attributes` — **ein** Aufruf, fertig übersetzt. Am Produkt selbst gibt es dafür kein Feld |

Der Filter `productCode` (#56) ersetzt die frühere Kette aus je einem Aufruf je Gruppe und je Wert.
Eine Produktseite kostet dadurch beim **ersten** Aufruf sechs Shop-Anfragen (Channel, Produkt,
Varianten, Gruppen, Werte, Angaben) und danach **null** — unabhängig davon, wie viele Gruppen und
Werte das Produkt hat. Vorher waren es bei fünf Grössen zehn. Die Antwort enthält alle Werte der
Gruppe; angezeigt werden nur die, die in den Varianten dieses Produkts vorkommen. Beide Listen
werden über `hydra:next` bis zum Ende gelesen, höchstens 20 Seiten.

**Warum die Wertnamen nicht abgeleitet werden:** Bei den T-Shirts steht im Variantennamen „S" —
verlockend, aber trügerisch. Sobald ein Produkt zwei Gruppen hat, steht dort „S Petite", und in
einem gepflegten Shop steht dort, was die Redaktion hineinschreibt. Ein Name, der meistens
stimmt, ist schlechter als einer, der immer stimmt.

### Optionen sind nicht Attribute

Beides beschreibt ein Produkt, aber nur **Optionen** machen es auswählbar — und nur nach ihnen
kann die Shop-API filtern (`?optionValues[]=…`, UND-verknüpft). Attribute kommen ausschliesslich
als Liste zum einzelnen Produkt; **ein Filter nach Attributen existiert nicht.** Was filterbar
sein soll (Farbe, Material), gehört im Shop deshalb in eine Option oder eine Kategorie, nicht in
ein Attribut. Für die geplanten Variantenlisten (#42, #43) ist das die entscheidende Weiche.

### Es gibt immer eine Antwort

Der `VariantSelector` beantwortet jede Auswahl: Eine unvollständige („Grösse M", Länge offen)
trifft die erste passende Ausführung, eine unbekannte fällt auf die Standardvariante zurück.
Eine Produktseite, die an einem fremden Adresszusatz zerbricht, wäre das schlechtere Verhalten —
solche Adressen entstehen im Alltag durch Verweise und Werbeanhängsel.

**Alternativtexte** liefert Sylius nicht. Das Template setzt den Produktnamen ein und nummeriert
weitere Bilder. Das ist ehrlicher als ein leeres `alt`, ersetzt aber keine gepflegten Texte.

---

## Die Kategorieseite: der Zustand steht in der Adresse

Blättern, Sortieren und die Auswahl einer Unterkategorie stehen vollständig in der Adresse —
nicht in der Sitzung, nicht in einem Cookie:

```
/k/t-shirts?taxon[]=mens_t_shirts&sort=price&page=2
```

Damit ist jede Ansicht teilbar, mit dem Zurück-Knopf erreichbar und für eine Suchmaschine
auffindbar. Jeder Bedienweg ist ein echter Verweis oder ein echtes Formular; das Skript im
Template spart nur den Knopfdruck, es ist nicht die Bedienung.

### Was die Produktliste der Shop-API kann — gemessen, nicht gelesen

`hydra:search` in jeder Listenantwort nennt die unterstützten Parameter. Was davon **wirkt**,
wurde am laufenden Shop nachgemessen:

| Parameter | Befund |
|---|---|
| `order[translation.name]`, `order[price]`, `order[createdAt]` | wirken, auch zusammen mit Filter und Seite |
| `productTaxons.taxon.code` | wirkt — und **schliesst den Unterbaum ein** |
| `productTaxons.taxon.code[]` mehrfach | **ODER**-verknüpft |
| `taxon=` | braucht die vollständige Adresse; mit dem blossen Code 0 Treffer |
| `price[gt]`, `price[lt]` | **wirkungslos** — es gibt keinen Preisfilter |
| `page=0`, `page=-1`, `page=abc` | **HTTP 400**, nicht 404 |
| Seite jenseits der letzten | HTTP 200 mit leerer Liste |

**Der Unterbaum-Befund trägt die ganze Seite.** Ein Produkt, das ausschliesslich an
`mens_t_shirts` hängt, wird von `productTaxons.taxon.code=t_shirts` gefunden; die vier
Wurzelkategorien ergeben zusammen genau den Katalog (23 + 17 + 30 + 17 = 87). Eine
Kategorieseite braucht deshalb **eine** Abfrage, nicht eine je Unterkategorie — und
`/k/t-shirts` ist nicht leer, obwohl an dieser Kategorie direkt kein Produkt hängt.

### Kein Preisfilter, und kein nachgebauter

Die Angabe „von 20 bis 50 Euro" liesse sich nur herstellen, indem der Katalog vollständig
geladen und in PHP geschnitten wird. Das stimmt bei 87 Produkten und bricht bei 10 000 — samt
falscher Trefferzahlen und falscher Seitenzahl. Ein Filter, der bei kleinen Beständen richtig
aussieht und bei grossen lügt, ist schlimmer als keiner. Der Filter gehört als eigener
API-Filter ins Gegenstück `wsc_syliusbundle_suluintegration`; bis dahin gibt es ihn nicht.

Ebenso fehlt der Filter nach Optionswerten („T-Shirts in XXL"): Nach `optionValues` filtert nur
`/product-variants`, und diese Liste kennt keinen Kategoriebezug. Eine solche Seite braucht zwei
Abfragen und eine Schnittmenge — das ist Phase 10 (#43), nicht die Kategorieseite.

### Nichts aus der Adresse erreicht die Shop-API ungeprüft

Der `ListingQueryFactory` ist die einzige Stelle, an der Adresszusätze zu Daten werden:

- Die Seite wird auf mindestens 1 geklemmt — sonst würde `?page=0` zum Serverfehler, weil die
  Shop-API dort mit **400** antwortet.
- Die Sortierung muss eine bekannte sein; sonst gilt die Reihenfolge des Shops.
- Eine Unterkategorie muss ein **Kind der aufgerufenen Kategorie** sein. Ohne diese Prüfung
  zeigte `/k/caps?taxon[]=jeans` Jeans unter der Überschrift „Caps".

Gelesen wird durchweg über `all()`, nie über `get()`: `InputBag::get()` wirft bei einem
Array-Wert, `?page[]=3` endete also mit HTTP 400 statt mit der ersten Seite.

### Warum Seite 2 in den Index gehört

Die Seiten einer Kategorie zeigen **verschiedene** Waren. Ein Canonical von Seite 2 auf Seite 1
ist der klassische Fehler, der den halben Katalog unsichtbar macht; deshalb zeigt jede Seite auf
sich selbst, dazu `rel=prev`/`rel=next`.

Eine gefilterte oder umsortierte Ansicht dagegen enthält **dieselben** Waren in anderer
Anordnung. Sie bleibt bedienbar und verweisbar, bekommt aber `noindex,follow`. Die Blätterei
allein gilt dabei nicht als Abweichung — nur Filter und Sortierung.

Eine Seitenzahl jenseits der letzten beantwortet die Seite mit **404**. Die Shop-API täte es
nicht: Sie liefert dort 200 mit leerer Liste, und eine Suchmaschine sammelte beliebig viele
leere Adressen ein.

### Die Naht zum Projekt-Layout

Canonical, `rel=prev/next` und die Robots-Angabe stehen im Twig-Block `head`. Ersetzt ein
Projekt das Layout des Bundles, muss es `{{ block('head') }}` selbst ausgeben — sonst
verschwinden die Angaben stillschweigend. Jede Seitenvorlage des Bundles bringt den Block mit,
auch leer: Twig bricht ab, wenn `block()` einen Block nennt, den es auf der Seite nicht gibt.

---

## Caching

Zwei Ebenen, dieselbe Trennlinie:

| | gecacht | nie gecacht |
|---|---|---|
| Anwendungs-Cache (#8) | Produkte, Varianten, Taxons, Attribute | Warenkorb, alles Kundenbezogene |
| HTTP-Cache / Varnish (#28) | Katalogseiten | Warenkorb- und personalisierte Bereiche |

### Die Trennung liegt in der Bauweise, nicht in einer Regel

`CachedCatalogClient` (`src/Cache/CachedCatalogClient.php`) kann ausschliesslich lesen: Es
gibt dort kein `post`, `patch` oder `delete`. Wer den Warenkorb anspricht, nimmt den
`SyliusApiClient` direkt. Damit ist "der Warenkorb wird nie zwischengespeichert" eine
Eigenschaft der Klasse und hängt nicht daran, dass jemand eine Pfadliste pflegt. Zusätzlich
weist der Dienst Pfade unter `orders`, `customers` und `account` mit einer Ausnahme ab —
die zweite Sicherung für den Fall, dass die Klasse später erweitert wird.

### Cache-Schlüssel

Jeder Schlüssel enthält Pfad, sortierte Abfrage sowie **Channel, Sprache und Währung**
(`CatalogCacheContext`). Ohne diese drei bekäme ein Besucher die Preise eines anderen
Channels zu sehen. Die Abfrage wird vor dem Hashen sortiert, damit dieselben Parameter in
anderer Reihenfolge nicht zu einem zweiten Eintrag führen.

Die Lebensdauer wird **je Eintrag** gesetzt, nicht am Pool. Grund: `prependExtension()`
meldet den Pool an, läuft aber vor der Auflösung der Bundle-Konfiguration — die
konfigurierte Dauer wäre dort nicht verlässlich verfügbar.

### Entschieden: Bei Shop-Ausfall keine veralteten Daten

Fällt der Shop aus, liefert der Cache seine Einträge nur innerhalb ihrer Lebensdauer.
Danach schlägt der Aufruf mit `SyliusApiTimeoutException` fehl und die Seite zeigt eine
Störung (#20).

**Warum so:** Ein Preis, den der Shop nicht mehr bestätigt, ist rechtlich heikel — er
würde spätestens im Warenkorb zurückgewiesen, und der Kunde stünde vor einem anderen
Betrag als auf der Produktseite. Eine ehrliche Störungsmeldung wiegt weniger schwer als
falsche Preise. Der Schalter `cache.stale_on_error` ist vorbereitet, steht auf `false` und
sollte nur mit einem sichtbaren Hinweis im Frontend eingeschaltet werden.

Geleert wird gezielt mit `bin/console wsc:sylius:cache:clear` — nur der eigene Pool
`wsc_sulu_sylius_headless.catalog`, nicht der übrige Sulu-Cache.

Wie personalisierte Bereiche behandelt werden, steht im Abschnitt „HTTP-Cache: Regeln (#28)"
weiter unten.

---

## Warenkorb und Übergabe an den Checkout

Das ist die kritischste Stelle des gesamten Vorhabens — und seit dem Prototyp (#9) keine
Annahme mehr, sondern gemessen.

### Befund: Die Storefront übernimmt einen API-Warenkorb nicht

Am 2026-09-15 real durchgespielt gegen Sylius 2.2.9:

| Schritt | Ergebnis |
|---|---|
| Warenkorb per Shop-API anlegen und füllen | 3 Stück, Summe 23433 (USD) |
| In frischer Browser-Sitzung `/en_US/cart/` aufrufen | **leer** |
| `/en_US/checkout/` aufrufen | Weiterleitung **zurück auf den leeren Warenkorb** |

**Warum:** Die Storefront sucht den Warenkorb über die Sitzung, nicht über den Token.
`CartSessionStorage` legt unter dem Schlüssel `<name>.<channelCode>` die **Order-ID** ab;
die API adressiert dieselbe Bestellung über `tokenValue`. Zwei getrennte Zugriffswege auf
dieselben Daten. In den Storefront-Routen gibt es keine, die einen Token entgegennimmt.

Ein blosser Link zur Kasse führt den Kunden also auf einen leeren Warenkorb. **Der
Übergabe-Endpunkt im Sylius-Bundle ist damit zwingend**, nicht optional.

### Befund: Der Übergabe-Endpunkt trägt

Ein Wegwerf-Controller, der genau eine Zeile Kern enthält, wurde einmal durchgespielt und
danach wieder entfernt:

```php
$cart = $orderRepository->findCartByTokenValueAndChannel($tokenValue, $channel);
$cartStorage->setForChannel($channel, $cart);   // der eigentliche Übergang
```

| Schritt | Ergebnis |
|---|---|
| Warenkorbseite vor der Übergabe | leer |
| Warenkorbseite nach der Übergabe | „Adventurous Aurora Cap", Summe **$234.33** — exakt der API-Warenkorb |
| Checkout-Einstieg danach | führt bis zur **Adresseingabe** |

Sylius bringt mit `findCartByTokenValueAndChannel()` und `CartStorageInterface` alles mit,
was gebraucht wird. Die Umsetzung in `wsc_syliusbundle_suluintegration` (#5–#7) kann darauf
aufbauen.

### Sicherheit: Der Token darf nicht in die URL

Ebenfalls gemessen: Wird derselbe Token aus einer **zweiten, fremden Sitzung** an den
Endpunkt geschickt, übernimmt auch diese den Warenkorb. Zwei Besucher teilen sich dann
einen Warenkorb — wer den Token kennt, sieht und ändert den fremden Einkauf.

Der Token selbst ist mit 64 Zeichen aus `[A-Za-z0-9_~-]` nicht zu erraten. Das Problem ist
nicht die Erratbarkeit, sondern die **Übertragbarkeit**: Eine URL landet im Verlauf, im
Referrer, im Proxy-Log, in einer weitergeleiteten Nachricht.

Daraus folgt für die Umsetzung (#30 und `suluintegration` #5–#7):

- In die URL gehört **nicht** der Order-Token, sondern ein eigenes Übergabe-Merkmal, das
  beide Seiten aus einem gemeinsamen Geheimnis ableiten
- **Einmalige Verwendung** — nach dem ersten Einlösen ungültig
- **Kurze Gültigkeit**, Grössenordnung Minuten
- An den Channel gebunden, in dem der Warenkorb entstand
- Keine Tokens in Logs (der API-Client protokolliert bereits ohne Query-String)

## Routing der Shop-Seiten

Eine Shop-Adresse besteht aus zwei Teilen:

```
/p/  winter-cap
 │        └── Slug aus Sylius, unverändert
 └─────────── Marker, je Sprache einstellbar
```

| Beispiel | Bedeutung |
|---|---|
| `/p/winter-cap` | Produkt |
| `/k/t-shirts/men` | Kategorie mit ihrer Ebene, deutscher Marker |
| `/c/t-shirts/men` | dieselbe Kategorie auf Englisch |
| `/impressum` | redaktionelle Seite, unberührt |

### Shop-Adressen liegen an der Wurzel, nicht unter einer Seite

**Ein Produkt hat genau eine Adresse** — unabhängig davon, in wie vielen Kategorien es
geführt wird und ohne dass eine Sulu-Seite davorsteht. Das ist die einfachste Regel, die
sich einem Menschen erklären lässt.

Eine vollständig gewählte Ausführung bekommt zusätzlich eine eigene, teilbare Zweitadresse
(`/p/winter-cap-l`, siehe #21 unten) — sie teilt sich den Marker mit dem Produkt und bleibt
damit eine Regel, keine Ausnahme. Die Canonical-Angabe der Produktseite fängt diese
Zweitadresse wieder ein: Sie zeigt unabhängig von der gewählten Ausführung immer auf die
reine Produktadresse.

Redaktionelle Seiten behalten ihren gewohnten Slug (`/impressum`, `/agb`) und können mit
Shop-Adressen nicht kollidieren, weil sie nie mit einem Marker beginnen. Eine frühere
Fassung hängte die Shop-Seiten unter eine Sulu-Einstiegsseite (`/shop/p/…`); das erzeugte
doppelte Wegstücke wie `/shop/k/shop-chris` und wurde verworfen.

### Die Marker sind der Grund, warum ein 404 nichts kostet

Jede Shop-Adresse beginnt mit ihrem Marker-Segment (`p` für Produkte, `k`/`c` für
Kategorien). Damit erkennt der `ShopPathParser` an einer reinen Zeichenkettenprüfung, ob das
Bundle zuständig ist. Ein Tippfehler in einer beliebigen Adresse löst deshalb **weder** eine
Datenbank- **noch** eine Shop-Anfrage aus — am laufenden System nachgemessen: null Aufrufe im
Log.

Ohne Marker müsste jeder unbekannte Pfad beim Shop nachgefragt werden, denn ein
Kategorie-Slug ist von einem Tippfehler nicht zu unterscheiden.

Der Marker zählt **nur am Anfang**: `/impressum/p/winter-cap` ist kein Produkt, sondern
nichts.

### Reihenfolge: Sulu zuerst, Shop zuletzt

`RouteCollectionForRequestLoaderInterface` ist Sulus Einhängepunkt für zusätzliche Routen.
Der `CmfRouteProvider` fragt die Loader der Reihe nach und nimmt die **erste nicht-leere**
Antwort. Sulus eigener Loader hat Priorität 100, unserer 10.

Daraus folgt unmittelbar, dass eine redaktionelle Seite von einer Shop-Adresse **nicht
verdeckt werden kann** — das ist keine Regel, an die sich jemand halten muss, sondern eine
Eigenschaft des Aufbaus. Innerhalb unseres Loaders gilt dieselbe Ordnung nach Kosten: erst
Zeichenketten, dann der Shop.

### Slug-Auflösung: sprachgebunden, und das ist erwünscht

Der Shop löst Slugs selbst auf: `products-by-slug/{slug}` und `taxons-by-slug/{pfad}` antworten
mit einer Weiterleitung auf die Adresse mit dem Code. Beide arbeiten **je Sprache**: Ein
deutscher Slug wird in englischer Sprache nicht gefunden, sondern mit 404 beantwortet. Genau
so soll es sein — eine Seite darf nicht unter der Adresse einer fremden Sprache erscheinen.

> **Stolperfalle:** Beim Folgen der Weiterleitung fällt der Query-Parameter `localeCode` weg,
> weil die Zieladresse keine Query trägt. Wirksam bleibt `Accept-Language`. Ein Sprachfehler
> zeigt sich hier also nicht am Statuscode, sondern erst am **Namen** in der Antwort;
> `SlugLookupSmokeTest` prüft deshalb den Namen.

### Weiterleitung: Sulu kann, was Sylius nicht kann

Sylius führt **keine** Slug-Historie — ein geänderter Slug ist dort sofort unbekannt. Sulu
dagegen bringt beides mit: Ändert man den `slug` eines Eintrags in der Route-Tabelle, legt
`RouteChangedUpdater` die Historie an, und `RouteHistoryDefaultsProvider` beantwortet die alte
Adresse ab dann dauerhaft weiterleitend.

Der `ShopRouteRegistrar` nutzt das, ohne einen Abgleich-Lauf zu brauchen:

| Lage | Was geschieht |
|---|---|
| Adresse zum ersten Mal ausgeliefert | Eintrag anlegen |
| Adresse unverändert | nichts — nur ein Vergleich |
| Slug im Shop geändert | Eintrag aktualisieren → Sulu legt die Historie an → 301 |

Gemerkt wird **beim Ausliefern**, nicht beim Auflösen: Was jemand anfragt, ist nicht der Rede
wert; was als Seite erschienen ist, schon. Gespeichert werden ausschliesslich Adresse und Code
— Name, Preis und Bild bleiben beim Shop, die Regel aus `Projekt.md` gilt unverändert.

**Befund aus der Prüfung:** Wird ein Slug im Shop geändert und später zurückgenommen, blockiert
der eigene Historie-Eintrag die Rückkehr — Webspace, Sprache und Slug sind in `ro_routes`
eindeutig (`Duplicate entry … for key 'ro_routes_unique'`). Ohne Behandlung bliebe eine
Weiterleitung stehen, die im Kreis zeigt. Der Registrar räumt deshalb vor dem Schreiben eine
frühere Weiterleitung **auf genau diese Adresse und genau diese Ware** weg; fremde Adressen
bleiben unangetastet.

Dieselbe Mechanik trägt auch eine **Änderung des Adressschemas**: Beim Umstellen von der
früheren Fassung auf die heutige wanderten die gemerkten Adressen beim ersten Aufruf von
`/shop/p/…` auf `/p/…`, und die alten Adressen leiten seither dorthin. Der allererste Aufruf
einer alten Adresse ist dabei der Umzug selbst — ab dem zweiten stimmt die Kette.

**Ein entferntes Produkt löscht seinen Eintrag nicht.** Ein 404 kann auch eine Störung sein,
und ein gelöschter Eintrag nähme der Historie ihre Kette. Aufräumen ist Sache eines späteren
Befehls (#20).

### Was bei einer Störung geschieht

Ein unbekannter Slug ist kein Fehler, sondern eine Adresse, die es nicht gibt — Sulu zeigt
seine gewohnte 404-Seite. Eine **Störung** des Shops wird dagegen bewusst nicht in ein 404
verwandelt: Sie bricht mit Fehler ab, damit nicht ein Ausfall stillschweigend den halben
Katalog aus dem Index nimmt. Eine verständliche Störungsseite folgt mit #20.

### Vorlagen

Die Seiten liegen unter `templates/pages/` im Bundle und erben von
`@WSCSuluSyliusHeadless/layout.html.twig`. Diese eine Datei ist die Nahtstelle zum
Projekt-Theme: Eine gleichnamige Datei unter `templates/bundles/WSCSuluSyliusHeadlessBundle/`
im Projekt gewinnt und erbt dort vom Layout des Themes. Adressen entstehen in Templates
ausschliesslich über `wsc_sylius_product_url()` und `wsc_sylius_taxon_url()` — ein Template
muss das Schema nicht kennen, auch ein überschriebenes nicht.

---

## Shop-SEO

- **Konfigurationswerte werden an genau einer Stelle gelesen.** Stolperfalle aus
  `SW-Plugins/wsc_swplugin_aiseotools`: Dort lasen die Sitemap-Klassen einen Schalter per
  Raw-SQL und verglichen gegen einen einzelnen String, während je nach Schreibpfad `"true"`
  oder `"1"` in der Datenbank stand. Ein Wert, zwei Auswertungen, ein schwer auffindbarer
  Fehler.

---

## Canonical und Variantenadressen (#21)

Die Auswahl einer Ausführung (Farbe, Grösse, …) steckt allein in der Adresse
(`?option[dress_size]=dress_s`); es gibt keine eigene Seite je Ausführung, sondern immer
dieselbe Produktseite mit einer anderen Vorauswahl. Ohne Gegenmassnahme wäre jede Kombination
eine eigene, indexierbare Adresse mit demselben Inhalt — klassischer Duplicate Content.

### Entscheidung: Canonical bleibt am Hauptartikel

Zwei Wege standen zur Wahl: die Variantenadresse selbst indexierbar machen, oder sie
existieren und teilbar lassen, aber per Canonical auf die Hauptartikel-Seite zurückführen.
Entschieden wurde für **Letzteres** — eine Ausführung ist es selten wert, eigenständig in der
Suche zu stehen, das Produkt dagegen schon. Die Canonical-Angabe zeigt deshalb unabhängig von
der gewählten Ausführung immer auf die reine Produktadresse:

```twig
<link rel="canonical" href="{{ wsc_sylius_product_url(product, absolute: true) }}">
```

### Entscheidung: Slug aus den Optionswert-Labels, nicht aus dem Variantennamen

Die naheliegende Quelle für den Adress-Anhängsel wäre `ProductVariant::$name` gewesen. Der
Praxistest an einem echten Produkt widerlegte das: Je nach Shop-Konfiguration setzt Sylius
dort **nicht** nur die gewählten Werte ("S Petite"), sondern den vollen Produktnamen samt
Wert ("BMW Leder | Oregon blau"). Eine Slugifizierung des Namens hätte den Produktnamen in
der Adresse verdoppelt (`bmw-leder-oregon-bmw-leder-oregon-blau`).

`VariantSlugGenerator` löst deshalb jeden `optionValue` der Variante über das bereits
geladene `ProductOptionRepository` in sein **Label** auf und verkettet nur diese Labels mit
Bindestrich — unabhängig davon, wie der Shop den Variantennamen zusammensetzt. Live geprüft
an genau diesem Produkt: `blau`, `beige`, `schwarz`.

### Eine Adresse, kein zweiter Ressourcentyp in der Datenbank

`ro_routes` hat nur eine Ressourcen-ID-Spalte je Zeile. Statt einen echten dritten
`resourceKey` für Varianten zu führen, teilt sich eine Variantenadresse den Marker mit dem
Produkt (`ShopResourceType::Variant` steht **nach** `Product` in der Enum-Deklaration, damit
eine gemeinsame Marker-Auflösung im Zweifel auf `Product` fällt) und kodiert Produkt- und
Variantencode in einer einzigen Zeichenkette (`ShopRouteDefaults::variantResourceId()` /
`splitVariantResourceId()`, Trenner `::`). `ShopPathParser` weist einem Marker deshalb immer
`ShopResourceType::Product` zu; ob eine konkrete Adresse tatsächlich ein Produkt oder eine
Ausführung meint, klärt erst `ShopRouteLoader` beim Shop.

### Das eigentliche Risiko: die nie ausgelieferte Variantenadresse

Wie jede Shop-Adresse in diesem Bundle wird eine Variantenadresse erst gemerkt, wenn sie
tatsächlich ausgeliefert wurde — nicht im Voraus für jede mögliche Kombination (bei drei
Farben und fünf Grössen wären das fünfzehn Adressen, von denen die meisten nie jemand
aufruft).

Das allein wäre harmlos, hätte es nicht diese Konsequenz: Eine Suchmaschine, die eine
Variantenadresse aus einer früheren Sitzung noch kennt, oder ein Aufruf direkt nach einem
geleerten Cache, träfe ohne Weiteres auf ein **echtes** 404 — obwohl es Produkt und Ausführung
im Shop weiterhin gibt. Der Fehler wäre unser eigener; die Meldung in der Search Console
träfe trotzdem den Shop, und niemand dort könnte den Unterschied erkennen.

`ShopRouteLoader::resolveVariant()` fängt das ab: Schlägt der volle Slug als Produkt fehl,
wird er an jedem Bindestrich zerlegt — vom **längsten** Präfix zum kürzesten, weil ein
Produkt-Slug selbst Bindestriche enthalten kann (`beach-bonfire-beauty-s-petite`: erst beim
dritten von vier Versuchen passt das Präfix). Passt ein Präfix zu einem echten Produkt, wird
nur **dessen** Ausführungen gegen den Rest geprüft; ein kürzeres Präfix, das zufällig auch zu
einem Produkt passen würde, wird nicht mehr versucht. Passt eine Ausführung, liefert die
Seite aus **und** merkt sich die Adresse — ab dem zweiten Aufruf entsteht keine zusätzliche
Shop-Anfrage mehr.

**Live nachgestellt** (das genaue Szenario des Berichts): Alle `ro_routes`-Einträge zum
Produkt gelöscht, Katalog-Cache geleert, direkt `/p/bmw-leder-oregon-schwarz` aufgerufen —
`200` statt des zu erwartenden `404`, und die Adresse war danach korrekt gemerkt.

Ändert sich das Label eines Optionswerts, verhält sich die Variantenadresse wie ein
geänderter Produkt-Slug: Die alte Adresse leitet dauerhaft auf die neue weiter (siehe
"Weiterleitung: Sulu kann, was Sylius nicht kann" oben), statt ins Leere zu laufen.

---

## Robots-Meta-Tag für Shop-Seiten (#22)

### Entscheidung: Attribut statt neuem Sylius-Feld

Die Vorlage (`SW-Plugins/wsc_swplugin_aiseotools`, Modul 3) liest die Ebene "Hauptartikel"
aus einem eigenen Shopware-Custom-Field. Ein Äquivalent in Sylius hätte eine Änderung an
`wsc_syliusbundle_suluintegration` verlangt, nur um einen einzigen Wert durchzureichen —
und damit eine Abhängigkeit zwischen zwei Repositories für etwas, das Sylius bereits ohne
Codeänderung kann: ein gewöhnliches Produktattribut. `RobotsResolver::ATTRIBUTE_CODE`
(`wsc_seo_robots`) ist deshalb ein reservierter, aber ganz normaler Attributcode, den ein
Shop-Redakteur im Sylius-Admin selbst anlegt. `ProductRepository::findAttributes()` holt
ihn ohnehin schon für die Produktangaben — es entsteht kein Zusatzaufruf.

### Entscheidung: keine eigene Ebene für die Variante

Die Vorlage kennt drei Ebenen (Variante → Hauptartikel → global). In Sylius hat eine
`ProductVariant` serienmässig kein eigenes Attribut, nur das `Product`. Eine echte
Variantenebene hätte entweder eine Änderung an `wsc_syliusbundle_suluintegration`
gebraucht (#10) oder eine Zweitablage in Sulu — beides widerspricht dem Grundsatz "keine
Produktdaten in Sulu speichern" bzw. "eine Stelle pro Konfigurationswert". Die Ebene
"Hauptartikel" gilt deshalb bewusst für die Produktseite **und** für jede ihrer
Variantenadressen (#21) gleich: `RobotsResolver::forVariant()` bekommt denselben Override
wie `forProduct()`. Das deckt sich mit dem Verhalten der Vorlage, wenn dort die Variante
selbst "erben" gewählt hat — nur bleibt hier das Erben die einzige Möglichkeit, es gibt
keinen abweichenden Wert zu erben von.

Eine Sylius-seitige Erweiterung um ein echtes Varianten-Attribut ist damit nicht
ausgeschlossen, nur (noch) nicht gebraucht — bislang gibt es keinen Fall aus dem Betrieb,
der eine Variantenadresse anders behandeln müsste als ihren Hauptartikel.

### Die eingebaute Voreinstellung ist kein Konfigurationswert

Ohne Override auf Hauptartikel- oder globaler Ebene entscheidet eine feste Regel:
`index,follow` für den Hauptartikel, `noindex,follow` für eine Variantenadresse. Das steht
bewusst **nicht** als weiterer Konfigurationsschlüssel zur Wahl — die Begründung für das
Verhalten selbst (Canonical auf den Hauptartikel, siehe #21) gilt unabhängig vom Betreiber.
Was konfigurierbar bleibt, ist ausschliesslich der Fall, in dem jemand ausdrücklich davon
abweichen will.

Ausgegeben wird das Ergebnis **immer**, auch als `index,follow`: Ein fehlendes Tag bedeutet
per Browser-Standard zwar dasselbe, aber nicht jede Suchmaschine liest ein Fehlen
zuverlässig als bewusste Entscheidung — und genau darauf verlässt sich dieses Bundle nicht.

Eine abweichende Kategorieansicht (`ListingQuery::isNarrowed()`) folgt derselben Logik ohne
eigene Override-Ebene: `noindex,follow` ist dort keine Einstellung, sondern eine Eigenschaft
der Situation — jede Filter-/Sortierkombination zeigt dieselben Produkte in anderer
Anordnung, ein Widerruf per Konfiguration ergäbe beliebig viele Indexeinträge mit
gleichem Inhalt.

## Sitemap für Produkte und Kategorien (#23)

`ProductSitemapProvider` und `TaxonSitemapProvider` (`src/Sitemap/`) implementieren Sulus
`SitemapProviderInterface` — je ein Anbieter pro Repository, mit eigenem Alias
(`wsc_sylius_products`, `wsc_sylius_taxons`), passend zur bestehenden Trennung zwischen
`ProductRepository` und `TaxonRepository`. Eine Variante bekommt keinen eigenen Eintrag:
Sie ist keine eigenständige Seite mit eigenem Inhalt (#21), sondern derselbe Hauptartikel
mit anderem Preis.

### Entscheidung: Webspace und Sprache aus der eigenen Konfiguration, nicht aus Sulus Portal

`SitemapWebspaceResolver` übersetzt den angefragten Host über
`WebspaceManagerInterface::findPortalInformationsByHostIncludingSubdomains()` in einen
Webspace — das ist der einzige Weg, aus einem blossen Hostnamen überhaupt einen Webspace zu
finden. Welche **Sprachen** dabei zählen, sagt danach aber nicht Sulus Portal, sondern
`ShopRouteConfig::locales()` — dieselbe Zuordnung, aus der auch `ShopContextResolver` den
Sylius-Kontext bildet. Eine Sulu-Portalsprache ohne Eintrag in dieser Zuordnung liesse sich
ohnehin nicht in einen Shop-Kontext übersetzen; sie würde nie eine Katalogseite tragen.

### Stolperfalle: der erste Entwurf war korrekt begründet, aber falsch — und darüber ein zweiter Fehler entstanden

Der erste Entwurf liess die Adresse über `ShopUrlGenerator::forProduct(...,
UrlGeneratorInterface::ABSOLUTE_URL)` entstehen — dieselbe Methode, die das Canonical-Tag
(#21) sichtbar korrekt ausgibt. Live im DDEV-Testshop scheiterte das für die Sitemap mit
`WebspaceUrlNotFoundException: No url found for "/p/<slug>" in locale "de" and site
"website"`, während genau dieselbe Adresse im Browser einwandfrei lud.

Die Diagnose damals — Sulus `RouteGeneratorInterface` bräuchte für `ABSOLUTE_URL` eine
bereits **persistierte** Route, die `ShopRouteLoader` (#16) nie ablegt — war **falsch**, wie
sich beim Vorbereiten von #24 herausstellte: Ein Blick in
`PageWebspaceRouteGenerator::generate()` (Sulu-Quellcode) zeigt, dass sie letztlich nur
`WebspaceManagerInterface::findUrlByResourceLocator()` aufruft — reine Auflösung über die
konfigurierten Portale, ganz ohne Datenbank. Die tatsächliche Ursache des ursprünglichen
Absturzes wurde nicht weiter verfolgt, weil sich ein Weg fand, der die ganze Fehlerklasse
umgeht: `RouteGeneratorInterface` hängt an Symfonys **geteiltem** `RequestContext`/
`RequestStack` der laufenden Anfrage — für eine echte Seite passend gesetzt, für einen
Sitemap-Aufruf keine verlässliche Grundlage.

Der erste Fix — `ShopUrlGenerator::slugPath()`, das den Pfad rein aus Marker und Slug baut,
ohne jeden Nachschlag — vermied den Absturz, kannte aber selbst **kein Sprachpräfix**.
Solange nur einsprachige Webspaces im Einsatz waren, blieb das unbemerkt. Das reale
Testprojekt-Webspace `website` ist aber zweisprachig (`en` ohne Präfix, `de` mit `/de`) —
`SitemapWebspaceResolver` lieferte dafür korrekt zwei Sprach-Tupel, aber `slugPath()` baute
für beide dieselbe, präfixlose Adresse: **jedes Produkt und jede Kategorie stand doppelt in
der Sitemap**, einmal korrekt (`en`) und einmal mit fehlendem `/de` (falsch, identisch zur
`en`-Adresse). Ein Regressionsfehler in bereits gemergtem Code, unentdeckt bis zur
Vorbereitung von #24 — die "176 Adressen" aus der #23-Abnahme waren tatsächlich 88
eindeutige Produkte, doppelt gezählt.

**Der eigentliche Fix**: `ShopAbsoluteUrlResolver` (`src/Routing/`) ruft
`WebspaceManagerInterface::findUrlByResourceLocator()` **direkt** auf, mit Host und Schema
als Wert übergeben statt aus einer ambienten Anfrage geraten — derselbe Mechanismus, der die
Canonical-Adresse einer echten Seite korrekt mit Sprachpräfix liefert (live geprüft für
`en` ohne und `de` mit `/de`), nur ohne die Abhängigkeit von `RouteGeneratorInterface`s
geteiltem Zustand. `ProductSitemapProvider` und `TaxonSitemapProvider` nutzen ihn jetzt
statt `slugPath()`; liefert er `null` (keine passende `PortalInformation` für diese
Kombination), entfällt nur dieser eine Eintrag, die Sitemap bricht nicht ab. Derselbe
Resolver trägt jetzt auch die Hreflang-Alternativen (#24, siehe dort).

### Entscheidung: echte Blätterung nur beim Produkt-Anbieter

`ProductSitemapProvider` holt über `ProductRepository::findAll()` nur die Produkte, die die
angefragte Sitemap-Seite tatsächlich braucht — anders als Sulus eigene Anbieter
(`PagesSitemapProvider`, `ArticlesSitemapProvider`), die stets den ganzen Bestand laden
und `getMaxPage()` deshalb immer mit `1` beantworten. Die Blockgrösse gegen die Shop-API
(`ITEMS_PER_API_PAGE = 50`) ist unabhängig von der Sitemap-Seitengrösse
(`SitemapProviderInterface::PAGE_SIZE = 50000`) — letztere ist über den Konstruktor
überschreibbar, einzig damit ein Test die Blättergrenze mit einer Handvoll Produkten statt
50000 echten prüfen kann.

`TaxonSitemapProvider` blättert dagegen nur über einen bereits vollständig geladenen Baum:
Die Shop-API kennt keinen Weg, nur einen Ausschnitt der Kategoriestruktur zu laden
(`TaxonRepository::findTree()` holt ohnehin alles). Bei der Grössenordnung üblicher
Kategoriebäume ist das unbedenklich.

### Entscheidung: Robots-Prüfung über den bestehenden Resolver, kein eigener Massstab

Ob eine Seite in der Sitemap erscheint, entscheidet derselbe `RobotsResolver` wie das
Robots-Tag (#22), ergänzt um `RobotsDirective::isIndexable()`. Eine Produktseite mit einem
Attribut-Override auf `noindex,*` kostet dabei einen Zusatzaufruf pro Produkt
(`ProductRepository::findAttributes()`) — bei einem grossen Katalog N zusätzliche Aufrufe,
die über den Katalog-Zwischenspeicher aber nur einmal pro Zwischenspeicher-Lebensdauer
wirklich anfallen. Der einzige Weg, Sitemap, Canonical und Robots nicht in Widerspruch
zueinander geraten zu lassen (Abnahmekriterium aus #23).

## Hreflang für Shop-Seiten (#24)

### Was Sulu schon selbst kann — und was nicht

Sulu bringt ein fertiges Präsentations-Partial mit
(`@SuluWebsite/Extension/seo.html.twig`, Block `urls`), das aus einem einfachen
`localizations`-Array (`{locale, url, alternate?}`) die `<link rel="alternate">`-Tags
rendert. Es wird nirgends automatisch eingebunden — ein Projekt bindet es selbst ein — und
es arbeitet auf reinen Daten, nicht auf Sulu-Seiten. Für virtuelle Shop-Seiten ist es damit
grundsätzlich nutzbar, aber die Daten (welche Sprache hat welche Adresse) liefert niemand
automatisch. Dieses Bundle rendert die Tags deshalb, wie schon Canonical und Robots (#21,
#22), von Hand im eigenen Template — ein zweiter Rendering-Weg neben der etablierten
Head-Block-Konvention wäre kein Gewinn.

### Woher die Adresse je Sprache kommt

`HreflangResolver` (`src/Seo/`) iteriert `ShopRouteConfig::locales($webspaceKey)` — alle
Sulu-Sprachen desselben Webspace — und baut je Sprache die Adresse über denselben
`ShopAbsoluteUrlResolver`, der auch die Sitemap korrigiert (siehe oben). Zwei Entscheidungen
darin:

- **Nachschlag über den Code, nie über den Slug.** Der Slug ist Teil der Übersetzung und
  unterscheidet sich zwischen Sprachen tatsächlich (#23: `t-shirts` auf Deutsch,
  `category/t-shirts` auf Englisch, dieselbe Kategorie). Um das Produkt oder die Kategorie
  in einer **anderen** Sprache wiederzufinden, dient deshalb der stabile, sprachneutrale
  `code` als Schlüssel — mit dem lässt sich `ProductRepository::findByCode()` /
  `TaxonRepository::findByCode()` erneut aufrufen, diesmal mit dem Kontext der Zielsprache.
- **Kein eigener Übersetzungs-Fallback.** Live gegen den Testshop geprüft: Fehlt eine
  Übersetzung, liefert die Shop-API selbst die der Sprachfamilie (`de_CH` → `de_DE`-Text)
  oder, ohne jeden Treffer, die der Channel-Standardsprache (`fr` → Englisch). Eine zweite
  Fallback-Logik hier wäre eine Stelle, an der sie von Sylius' eigenem Verhalten abweichen
  könnte.

Eine Fehlkonfiguration einer einzelnen Sprache (etwa am Channel nicht freigegeben) fängt
`HreflangResolver` ab und lässt nur deren Alternate entfallen — anders als beim
Haupt-Kontext einer Seite (`ShopContextResolver`, der bewusst hart abbricht) darf eine
SEO-Zusatzangabe die ganze Seite nicht mitreissen.

### Woher Host und Webspace kommen: der Controller, nicht Twig

`ProductPageController` und `CategoryPageController` berechnen die Alternates in
`templateVariables()` und übergeben sie als fertige Variable — wie `robots`, nicht als
Twig-Funktion mit eigenem `RequestStack`. Begründung: Der Controller hat mit `Request
$request` bereits Host und Schema der laufenden Anfrage; ein zweiter Weg dorthin, über einen
in `ShopUrlExtension` injizierten `RequestStack`, wäre eine Stelle mehr, an der beide
auseinanderlaufen könnten, ohne dass es auffiele.

### Bewusste Grenze: eine Domain, ein Sylius-Channel

Abgedeckt sind nur Sprachen **innerhalb eines** Webspace (Sprachpräfix, ein Sylius-Channel).
Ein Aufbau mit einer eigenen Domain je Land (`.de`/`.at`/`.ch`, je eigener Sylius-Channel für
Währung/Steuerzone) bräuchte mehrere Sylius-API-Basis-URLs: `ChannelProvider::current()`
bestimmt den Channel ausschliesslich über den Hostnamen von
`wsc_sulu_sylius_headless.api.base_url` — ein einzelner Skalar in der Konfiguration dieses
Bundles. Das ist ausdrücklich die Aufgabe des Domain-Switchers aus Phase 7 (#32–#34), nicht
dieser Funktion; hreflang über mehrere Domains bräuchte zusätzlich eine explizite Zuordnung
"welcher Artikel auf Domain A entspricht welchem auf Domain B", da unterschiedliche
Sylius-Channels unterschiedliche Kataloge führen können — anders als mehrere Sprachen
desselben Channels, wo derselbe `code` in jeder Sprache dasselbe Produkt meint.

## Tracking mit walkerOS (#68, ersetzt #35)

Der frühere Weg (DataLayer und Adapter-Schnittstelle von `wsc_sulubundle_consentanalytics`,
#35) entfällt; `consentanalytics` wird archiviert. Es gibt nur noch das Consent-Bundle
(`wsc_sulubundle_orestbidacookieconsent`) und das walkeros-Bundle (`wsc_sulubundle_walkeros`).
Verbindlich für Namen und Felder ist dessen `docs/events.md` (Abschnitt „Shop-Events").

**Stand:** Festgelegt, **noch nicht umgesetzt** — die Umsetzung steht in #68, die
Warenkorb-Ereignisse hängen an #26 bis #28.

### Regeln für dieses Bundle

- **Nur Attribute ausgeben.** Keine Einwilligungsabfrage, kein Cookie, kein Skript, kein
  eigener Tracking-Speicher, kein eigenes GA4-, Meta- oder Pinterest-Skript, kein DataLayer.
  Ohne Einwilligung sind die Attribute totes HTML; `walker.js` ist dann nicht geladen.
- **Abhängigkeit nur in eine Richtung.** Dieses Bundle darf das walkeros-Bundle nutzen, wenn
  es installiert ist, und läuft ohne es unverändert (HTML ohne `data-elb`). Das walkeros-Bundle
  bekommt nur einfache Arrays, keine Klassen von hier. Weil Twig nicht prüfen kann, ob eine
  Funktion existiert, gibt eine eigene Twig-Erweiterung nur dann weiter, wenn dessen Dienst
  vorhanden ist (optionale Service-Referenz).
- **Beträge in Einheiten mit Punkt, brutto** (`119.90`). Dieses Bundle rechnet intern in Cent;
  `11990` würde als falscher Umsatz gemeldet. Die Umrechnung gibt es genau **einmal**
  (`Price`), die Templates rechnen nicht selbst.
- **`id` ist der Produkt-Code**, `variant` der Varianten-Code nur bei gewählter Variante,
  `category` der Name des Haupt-Taxons, `position` zählt ab 1. Keine personenbezogenen Daten.
- **Listen:** je Kasten nur `product click`, nie `load:view` (sonst feuert jede Box ein
  `product view`). `pagetype` je Seite genau einer.
- **Cache:** Produkt- und Kategorieseiten dürfen gecacht werden; alles mit Warenkorbbezug
  (Warenkorbseite, Mini-Warenkorb, Positionsmengen) bleibt ungecacht (#28).
- **Layout:** Dieses Bundle besitzt den `<body>` (`templates/layout.html.twig`). Loader
  (`wsc_elb_loader()` nach `wsc_cookie_consent()`) und `wsc_elb_globals` gehören ins
  **Projekt-Layout** und werden hier nur dokumentiert, nicht fest eingebaut.

### Zuständigkeit der Ereignisse

Hier entstehen `product view`, `list view`, `product click`, `product add`, `product remove`,
`cart view` und `cart checkout`. `order start`, `checkout step` und `order complete` entstehen
im Sylius-Checkout bzw. serverseitig — eine Sulu-Dankesseite sieht nur, wer zurückkehrt;
Käufe, bei denen der Tab geschlossen wird, fehlten sonst samt Umsatz.

**Abweichung zu #35:** `cart view` und `product remove` liegen im Sulu-Warenkorb, nicht im
Sylius-Warenkorb (Projekt.md). `cart checkout` wird nicht auf `begin_checkout` gemappt
(das meldet `order start`), sonst zählt jede Kasse doppelt.

### Übergang in den Shop

Links in den Shop laufen über `wsc_shop_url(...)` des walkeros-Bundles (ungecachte Route
`/shop-uebergang`, 302 mit Besucher-Token `wsc_t`). Der Token steht **nicht** im HTML-Link,
sonst bekäme jeder Besucher aus dem HTTP-Cache den des ersten. **Der Order-Token des
Warenkorbs darf dabei nie in einer URL stehen** (#25, #30): Die Warenkorb-Übergabe braucht ein
eigenes, einmaliges, kurzlebiges Merkmal, und das Besucher-Token `wsc_t` und dieses Merkmal
sind zwei getrennte Dinge.

Die Einwilligung (Analyse **oder** Marketing laden `walker.js`) und die dabei gesetzten
Cookies sind in `wsc_sulubundle_walkeros` → `docs/consent.md` beschrieben und nicht hier.

**Offen (#45):** Ob „zuletzt angesehen" in der Sitzung oder im Cookie abgelegt wird. Ohne
Einwilligung darf kein Cookie gesetzt werden; ob die Sitzungsvariante ohne Einwilligung
rechtlich trägt, ist für den Einsatzfall zu entscheiden und hier zu begründen.

---

## Suchindex (#58)

Die Site-Suche liegt **nicht** auf der Shop-API und nicht auf Sulus eigener Suche, sondern
auf einem eigenen Index in OpenSearch. Der Index ist ein **abgeleiteter Zwischenspeicher**:
Er ist jederzeit aus Shop und Sulu neu aufbaubar, und er hält **keine Preise** — die kommen
zur Anzeige live aus der API. Damit bleibt die Regel „keine Produktdaten in Sulu pflegen"
gewahrt.

### Warum nicht der einfachere Weg

Gemessen am 2026-09-15, die Einzelheiten stehen in #58 und #19:

| Weg | Warum er nicht reicht |
|---|---|
| Shop-API (`translations.name`) | Teilzeichenkette ohne Tippfehlerausgleich und ohne Relevanz; „jens" findet keine „Jeans" |
| Seal mit Elasticsearch/OpenSearch | `SearchCondition` trägt nur den Suchbegriff; der Adapter setzt **kein** Fuzziness-Feld |
| Seal mit Loupe (Sulus Standard) | Toleranz eingebaut, aber Schwellen nicht durchgereicht: `blauh` ✔, `jens` ✘ |
| Sylius-Plugins (BitBag & Co.) | ersetzen die Storefront-Route samt Twig — headless kommt davon nichts an |

Tempo war dabei nie das Problem: Der Textfilter kostet 0,2 % der Antwortzeit. Die
Suchmaschine ändert nicht, *wie schnell*, sondern *was* gefunden wird.

### Ein Index je Webspace und Sprache

Der Analyzer steht im Mapping fest und ist sprachgebunden. Ein gemeinsamer Index könnte
deutsche Stammformen deshalb nur für eine Sprache liefern. Welche Kombinationen es gibt,
wird aus `channels[*].locales` abgeleitet (`SearchTargets`) — dieselbe Zuordnung, die auch
der Shop-Kontext benutzt. Eine eigene Liste für die Suche wäre eine zweite Stelle, an der
eine neue Sprache vergessen wird.

### Gesucht wird über einen Alias, geschrieben in einen Index mit Zeitstempel

```
wsc_search_website_de          → Alias, auf den die Suche zeigt
wsc_search_website_de_20260917182108  → der Index dahinter
```

`IndexManager` trennt deshalb `create()` und `publish()`: anlegen, befüllen, **erst dann**
den Alias umhängen. Der Neuaufbau (#58, Schritt 5) schiebt nur das Befüllen dazwischen; die
Suche läuft währenddessen auf dem alten Stand weiter statt auf einem halb gefüllten Index.
Das Umhängen geschieht in **einer** Anfrage an `_aliases` — zwei Anfragen wären ein
Zeitraum, in dem die Suche ins Leere zeigt. Der abgelöste Index wird danach gelöscht; er
ist jederzeit neu aufbaubar.

Namen werden normalisiert (Kleinschreibung, nur `a–z0–9_`): OpenSearch lehnt
Grossbuchstaben in Indexnamen ab, und ein Webspace `Shop-DE` erzeugte sonst eine
Fehlermeldung, die auf den Namen zeigt statt auf dessen Herkunft.

### Das Mapping

| Feld | Typ | Zweck |
|---|---|---|
| `type` | keyword | `product`, `page`, `article` — trennt die Gruppen der Suchseite |
| `reference`, `code` | keyword | Produktcode bzw. Sulu-UUID, exakt |
| `title`, `teaser`, `body`, `categories` | text, Analyzer der Sprache | die durchsuchten Felder |
| `url`, `imageUrl` | keyword, `index: false` | wird angezeigt, nie durchsucht |
| `indexedAt` | date | wann das Dokument geschrieben wurde |

Die Dokument-Kennung ist `type:reference` (`product:winter-cap`). Dadurch überschreibt ein
zweiter Lauf, statt zu verdoppeln, und ein Produktcode kann nicht mit einer Sulu-UUID
kollidieren.

**`dynamic: strict`** ist Absicht: Ein unbekanntes Feld bricht den Indexlauf ab, statt
stillschweigend ein Feld anzulegen. Sonst fiele ein Tippfehler im Indexer erst auf, wenn
die Suche nichts findet. **`number_of_replicas: 0`**, weil eine Kopie auf einem Knoten
nirgends abgelegt werden kann — der Index bliebe sonst dauerhaft „yellow", und man sucht
den Fehler an der falschen Stelle.

### Die Abfrage steht neben dem Mapping, nicht anderswo

Beides gehört in dieselbe Klasse (`IndexSchema`): Eine Feldgewichtung ist nur sinnvoll,
wenn die Felder so analysiert werden, wie die Abfrage es annimmt.

```
multi_match: fields [title^5, teaser^2, categories^2, body], type best_fields,
             fuzziness AUTO, operator and   (+ Filter auf "type")
```

`operator: and` verlangt alle Wörter der Eingabe — sonst spült ein Allerweltswort die
Trefferliste voll. Die Art ist ein **Filter**, keine Bedingung: Sie soll die Rangfolge
innerhalb einer Gruppe nicht verschieben.

**Am laufenden Index geprüft (2026-09-17)**, Dokumente „Blaue Jeans für Herren" (Produkt)
und „Über uns" (Seite):

| Eingabe | Ergebnis |
|---|---|
| `jeans`, `jens` | Produkt ✔ (Tippfehler) |
| `blau`, `blauh` | Produkt ✔ (Tippfehler) |
| `blaue`, `blauer`, `blaues` | Produkt ✔ (Stammform) |
| `herr` → „Herren" | Produkt ✔ (Stammform) |
| `blaue jeans` | Produkt ✔ |
| `blaue mütze` | 0 Treffer ✔ (`operator: and`) |
| `kleidung` mit Filter `page` / `product` | Seite ✔ / 0 Treffer ✔ |
| `uns`, `über` | 0 Treffer — Stoppwörter des deutschen Analyzers |

Die Gewichtung ist messbar: Derselbe Suchbegriff bringt 0,65 als Treffer im Titel und 0,51
als Treffer im Teaser.

### Produkte indexieren

Der Durchlauf steht in `ProductIndexer`: Kategoriezuordnung holen, Produkte seitenweise
lesen, Dokumente in Blöcken zu 50 schreiben, auffrischen. Geschrieben wird immer in einen
**ausdrücklich genannten** Index, nie in den Alias — sonst füllte der Lauf genau den Stand,
der gerade ausgeliefert wird.

Alle Texte stammen aus der **Listenantwort** der Shop-API: `name`, `slug`, `description`,
`shortDescription` und `images` stehen dort bereits drin. Ein Zusatzaufruf je Produkt ist
nicht nötig.

#### Die Kategorien kommen von der anderen Seite

Am Produkt nennt die API ihre Kategorien nur als Adressen
(`productTaxons: ["/product-taxons/73", …]`). Jede Auflösung ist ein eigener Aufruf und
nennt den Taxon wiederum nur als Adresse. **Gemessen am 2026-09-17:** 164 ms je Zuordnung,
bei rund 174 Zuordnungen etwa 29 Sekunden.

Stattdessen läuft es andersherum: je Kategorie **eine** gefilterte Produktliste
(`productTaxons.taxon.code`, 290 ms für 23 Treffer). Bei 11 Kategorien sind das rund
3 Sekunden. Der Filter arbeitet dabei auf dem **Unterbaum**, ein Herren-T-Shirt bekommt
dadurch auch „T-Shirts" zugeordnet — erwünscht, denn genau danach wird gesucht.

#### Der Indexer liest am Katalog-Cache vorbei

Für die Suche gibt es eine zweite `CachedCatalogClient`-Instanz mit abgeschaltetem
Zwischenspeicher (`enabled: false`) und darauf eigene Repositories. Sonst bildete ein
nächtlicher Lauf den Stand von vor bis zu einer Stunde ab, ohne dass es jemandem auffiele.
Der Cache der Website bleibt davon unberührt.

#### Laufzeit

**Gemessen am 2026-09-17** im Testbestand (87 Produkte, 11 Kategorien): **4,1 s je
Sprache**. Der Löwenanteil sind die 11 gefilterten Listen; der Produktdurchlauf selbst sind
zwei Aufrufe, das Schreiben zwei Bulk-Anfragen.

#### Abbruch lässt die Suche unverändert

Scheitert irgendetwas — Shop nicht erreichbar, Dokument abgelehnt —, wird der Alias nicht
angefasst und der halbfertige Index entfernt. Die Suche liefert weiter den letzten
vollständigen Stand. Genau dafür sind `create()` und `publish()` getrennt.

### Sulu-Inhalte indexieren

Seiten und Artikel liegen im **selben** Index wie die Produkte, unterschieden durch `type`.
Gelesen wird über Sulus eigene Repositories (`PageRepositoryInterface`,
`ArticleRepositoryInterface`) und `ContentManagerInterface::resolve()` — nicht über die
Datenbank und nicht über Sulus Seal-Index.

Aufgenommen wird nur, was öffentlich auffindbar sein soll: `stage: live` und kein
`seoNoIndex`. Wer im Admin „nicht indexieren" setzt, meint die Suche; dass das für
Suchmaschinen gilt, aber nicht für die eigene Sitesuche, würde niemand erwarten.
`seoHideInSitemap` bleibt unbeachtet — eine Aussage über die Sitemap, nicht über die
Auffindbarkeit. Ein Inhalt ohne Route fällt ebenfalls heraus: Das wäre ein Treffer, den
niemand anklicken kann.

#### Der ganze redaktionelle Text zählt — die Einstellungen des Themes nicht

Titel und Teaser allein fänden einen Absatz mitten auf einer Landingpage nie. Der Text wird
deshalb aus `getTemplateData()` zusammengetragen. Dabei steht in den Blockdaten aber
Technik gleichberechtigt neben dem Text:

```
/blocks[]/headline        = 'Alle Caps'        ← Text
/blocks[]/marginTop       = 'mt-5'             ← Einstellung
/blocks[]/style           = 'one_column'       ← Einstellung
/blocks[]/manual[]        = 'Apollo_T_Shirt'   ← Produktcode
```

Beim ersten Lauf landete all das im Index, und „left" fand jede Seite. Eine Ausschlussliste
wäre bei jedem neuen Block wieder unvollständig; `ContentDocumentFactory` arbeitet deshalb
mit einer **Positivliste**. Ein Wert kommt auf drei Wegen hinein: bekannter Textschlüssel
(`title`, `text`, `headline`, `caption`, …), Auszeichnung im Wert (Rich-Text-Feld) oder
mindestens drei Wörter. Die letzten beiden Regeln fangen Blöcke fremder Bundles ab, ohne
dass deren Feldnamen bekannt sein müssen. Listen erben den Schlüssel ihres Elternknotens —
sonst gälte jeder Produktcode unter `manual` als Text.

#### Seiten kennen ihren Webspace, Artikel nicht

`PageRepository` filtert nach `webspaceKey`. Artikel tragen ihren Webspace am Inhalt
(`getMainWebspace()`); ist keiner gesetzt, gilt der Artikel überall und steht damit im
Index jedes Webspace derselben Sprache. Das ist Sulus Datenmodell, keine Entscheidung
dieses Bundles.

Das Article-Repository wird **optional** injiziert: Fehlt das Bundle im Projekt, indexiert
der Lauf nur Seiten, statt beim Start zu scheitern.

#### `--only` frischt auf, statt neu zu bauen

Ein Neuaufbau mit nur einer Quelle ergäbe einen Index ohne die andere — beim Ausprobieren
waren nach `--only=content` prompt alle Produkte verschwunden. Mit `--only` schreibt der
Lauf deshalb in den Index, auf den der Alias bereits zeigt; gleiche Kennung, gleiches
Dokument, also überschreibt er sauber. Der Preis dafür: Eine Teilaktualisierung **entfernt
nichts**. Was gelöscht oder auf `seoNoIndex` gesetzt wurde, verschwindet erst beim vollen
Neuaufbau.

#### Ein angelegter Index wird immer aufgeräumt

Das Entfernen des halbfertigen Index hängt nicht mehr am `catch`, sondern an einem
`finally`: Als Sulu beim Laden der Inhalte unerwartet abbrach, blieb sonst ein verwaister
Index mit 87 Dokumenten stehen.

### Aktuell gehalten wird der Index über Ereignisse

Entschieden am 2026-09-17: **ereignisgesteuert**, mit einem geplanten Neuaufbau als
Sicherheitsnetz. Ein reiner Zeitplan wäre entweder zu selten (eine gerade veröffentlichte
Seite fehlt stundenlang) oder zu teuer (voller Durchlauf im Minutentakt).

| Quelle | Auslöser |
|---|---|
| Sulu-Inhalte | Sulus eigene Ereignisse: `publish`, `unpublish`, Löschen von Inhalt oder Übersetzung |
| Produkte | Meldung des Shops an `POST /_wsc/search/products` |
| alles | `wsc:sylius:search:reindex`, geplant als Sicherheitsnetz |

Geschrieben wird dabei in den Index **hinter dem Alias** — also in den Stand, der gerade
ausgeliefert wird. Für eine Einzeländerung ist das richtig: Ein frischer Index wäre leer,
und bis zu seinem Ende fände die Suche nichts.

#### Der Index darf den Betrieb nie aufhalten

`DocumentWriter` fängt jeden Fehler, protokolliert ihn und macht weiter. Eine Seite zu
veröffentlichen muss auch dann gelingen, wenn OpenSearch gerade steht — der Index ist
abgeleitet, und der nächste Neuaufbau holt alles nach. Aus demselben Grund fängt der
Listener auch unerwartete Fehler beim Auflösen des Inhalts ab.

#### Der Inhalt wird beim Ereignis neu geladen

Die Entität aus dem Ereignis trägt nicht zwingend alles, was das Dokument braucht: Ohne die
Select-Gruppe der Website fehlt ihr die **Route**. Beim Ausprobieren verschwand die Seite
dadurch lautlos aus dem Index, statt aktualisiert zu werden — das Dokument hatte keine
Adresse und wurde deshalb verworfen. `ContentIndexer::documentForPage()` lädt die Seite
deshalb selbst über das Repository, mit `GROUP_SELECT_PAGE_WEBSITE`.

Findet es dort keinen veröffentlichten Stand mehr, wird das Dokument entfernt statt
geschrieben. Dieselbe Regel gilt für `seoNoIndex`: Was nicht hineingehört, muss auch wieder
herauskommen.

#### Die Meldung des Shops ist signiert, nicht nur geheim

Signiert wird **Zeitstempel und Rumpf zusammen** mit einem gemeinsamen Geheimnis
(HMAC-SHA256, Vergleich mit `hash_equals`). Der Zeitstempel gehört in die Signatur, sonst
liesse sich eine abgefangene Meldung beliebig oft erneut einspielen; älter als fünf Minuten
wird sie abgewiesen. Ohne hinterlegtes Geheimnis ist der Endpunkt **aus** und antwortet mit
404 — ein 403 verriete, dass es hier etwas zu holen gibt.

Die Meldung nennt nur Produktcodes, nie Inhalte: Was ein Produkt heute heisst, holt der
Indexer selbst aus der Shop-API. Kennt der Shop einen gemeldeten Code nicht mehr, wird das
Dokument entfernt — eine Änderung, die ins Leere zeigt, ist eine Löschung.

**Offen:** Der Sender existiert noch nicht; im Sylius-Bundle ist er als eigenes Issue
erfasst. Bis dahin halten der geplante Neuaufbau und `--only=products` die Produkte
aktuell.

### Der Zugang läuft über `symfony/http-client`

Kein `opensearch-project/opensearch-php`. Die gebrauchten Aufrufe sind eine Handvoll
HTTP-Anfragen, und mit demselben Client wie beim Shop laufen die Tests im selben Muster —
gegen einen Mock, ohne laufenden Dienst. Ein zusätzliches Paket samt Abhängigkeiten würde
dafür nichts beitragen.

Ein nicht erreichbarer Index ist ein **Betriebszustand**, kein Programmfehler, und hat
deshalb eine eigene Ausnahme (`SearchIndexUnavailableException`). Die Suchseite kann sie
auffangen, ohne jeden anderen Fehler mit zu verdecken. Ist überhaupt keine Adresse
hinterlegt, gilt die Suche als nicht eingerichtet — der Katalog läuft unverändert weiter.

Der Bulk-Endpunkt antwortet auch bei abgelehnten Dokumenten mit `200`; `bulkIndex()` wertet
deshalb `errors` und die einzelnen `items` aus. Wer nur den Statuscode prüft, hält einen
halben Index für einen vollen.

### Abgrenzung

Sulus eigene Suche im Admin bleibt unangetastet auf Seal/Loupe. Dieser Index ist
ausschliesslich die Site-Suche.

---

## Die Suchseite (#19)

Die Seite kennt die Suchmaschine nicht. Sie spricht ausschliesslich mit `Searcher`, und der
spricht über `OpenSearchClient` mit dem Index — geprüft wird sie deshalb gegen gespeicherte
Antworten, ohne laufenden Dienst.

### Die Adresse steht in derselben Konfiguration wie die der Shop-Seiten

`routes.search` liegt neben `routes.product` und `routes.category`, weil es dieselbe Sache
beschreibt: eine vom Bundle bediente Adresse. Anders als dort ist der Wert aber der
**ganze Slug** und kein Marker-Segment — die Suche ist eine einzelne Seite, keine Art von
Seiten. Deshalb hat sie einen eigenen Route-Loader: `SearchRouteLoader` vergleicht eine
Zeichenkette und braucht weder Shop noch Datenbank.

Beide Loader laufen mit **Priorität 10**, also nach Sulus eigenem (100). Eine
redaktionelle Seite unter demselben Slug gewinnt damit — gewollt, und im Testprojekt real
eingetreten: Dort liegt unter `/search` bereits eine Seite des Theme-Bundles.

### Zwei Gruppen, zwei Seitenzahlen

Produkte und Inhalte erscheinen getrennt und blättern unabhängig (`page` und `cpage`).
Eine gemeinsame Rangfolge wäre eine Scheingenauigkeit: Der Punktwert eines Produkttitels
und der eines Blogabsatzes entstehen aus verschiedenen Feldern und verschiedenen
Textmengen. Die Trennung geschieht über einen **Filter** auf das Typfeld, nicht über zwei
Abfragen auf zwei Indizes — und als Filter, nicht als Bedingung, damit die Art die
Rangfolge innerhalb der Gruppe nicht verschiebt.

`SearchQuery` übernimmt das Muster von `ListingQuery`, ist aber nicht dieselbe Klasse:
Sortierung und Kategoriefilter haben in einer Suche nichts zu suchen. Geteilt wird die
Rechenarbeit — `Pagination` ist dieselbe wie bei der Kategorieseite.

### Kein Preis in der Trefferliste — gemessen, nicht geschätzt

Der Index führt keine Preise (#58). Die Trefferliste könnte sie also nur live nachladen,
und dafür bräuchte es einen Aufruf mit mehreren Produktcodes. Den gibt es nicht: Am
2026-09-17 am laufenden Shop geprüft, beantwortet die Shop-API `?code=Apollo_T_Shirt`,
`?code[]=A&code[]=B` und `?code[in][]=…` mit unverändert **allen 87 Produkten** — der
Filter wird stillschweigend übergangen, obwohl `hydra:search` ihn nennt. Einzelabrufe
kosten bei kaltem Katalog-Cache rund 150 ms je Treffer, bei zwölf Kacheln also fast zwei
Sekunden für eine Zahl, die einen Klick weiter live und richtig steht.

### Der Fliesstext kommt nicht zurück, der Ausschnitt schon

`_source.excludes` lässt `body` weg — der Text einer Landingpage kann sehr lang sein,
gebraucht wird davon nur die getroffene Stelle. Die liefert `highlight`, und nur bei einem
echten Treffer im Text (`no_match_size: 0`). Angezeigt wird der Ausschnitt ausschliesslich
dort, wo **kein** gepflegter Teaser existiert.

Die Hervorhebung ist **abgeschaltet** (`pre_tags`/`post_tags` leer): Mit `<em>` müsste das
Template Inhalt aus dem Index als HTML ausgeben. Ein Ausschnitt ohne Markierung ist der
kleine Preis dafür.

### Adressen entstehen in der Anzeige

Im Dokument steht der Slug, nie ein fertiger Link. `wsc_sylius_search_result_url()`
entscheidet anhand der Art: ein Produkt über `ShopUrlGenerator` und sein Marker-Segment,
eine Seite über Sulus `RouteGenerator`. Ein Treffer ohne gültige Art oder ohne Slug wird
**ausgelassen statt geraten** — ein Produkt als Seite zu verlinken erzeugt eine Adresse,
die es nicht gibt.

### Ein Ausfall wird nicht verschluckt

Beim **Schreiben** in den Index wird jeder Fehler protokolliert und verschluckt: Der
Betrieb darf daran nicht hängen. Beim **Lesen** gilt das Gegenteil. Der `Searcher` reicht
`SearchIndexException` durch, die Seite antwortet mit **503** und einer Störungsmeldung.

Eine leere Trefferliste würde behaupten, es gäbe nichts — und wer das glaubt, sucht kein
zweites Mal. Der Statuscode hält ausserdem Suchmaschinen davon ab, die Störung als Inhalt
zu übernehmen.

**Kosten im Ausfall:** Bei gestopptem Dienst antwortet die Seite nach rund **3,2 s** —
Verbindungsversuch bis `search.timeout` (Standard 2,0 s). Wer schneller scheitern will,
setzt den Wert herunter.

### Die Sofortsuche liegt unter der Suchseite (#60)

Der Endpunkt der Vorschläge ist eine **Geschwisteradresse**: `<such-slug>/suggest`,
erkannt vom selben `SearchRouteLoader`. Damit läuft er durch dieselbe Auflösung wie die
Seite und kennt Webspace und Sprache, ohne sie zu erfragen. Eine feste Symfony-Route —
wie beim Webhook aus #58 — hätte diesen Kontext nicht; sie müsste den Webspace aus dem
Hostnamen ableiten und wäre damit die zweite Stelle, an der derselbe Wert entsteht.

Das Segment `suggest` ist bewusst **nicht** einstellbar. Es ist keine sichtbare Adresse,
sondern eine Schnittstelle, die nur das eigene Skript aufruft; jeder Schalter mehr wäre
eine Stelle, an der Skript und Server auseinanderlaufen.

Die Antwort trägt die Adresse jedes Treffers bereits fertig — dieselbe Auflösung wie im
Template, über `SearchResultUrls`. Vorher entschied die Twig-Extension selbst, welcher
Weg für welche Art gilt; mit dem zweiten Aufrufer wäre das die zweite Stelle gewesen, an
der eine neue Dokumentart vergessen wird.

**Kein Cache, und das ist keine Nachlässigkeit.** Suchbegriffe sind ein langer Schwanz aus
Einzelfällen: Ein Zwischenspeicher träfe fast nie und hielte dafür Tippfehler fest. Die
Antwort ist `private` und `no-store` — was jemand tippt, gehört nicht in einen fremden
Proxy.

**Ein Ausfall bleibt im Seitenkopf unsichtbar.** Der Endpunkt antwortet dann mit `503` und
einer gültigen, leeren Antwort; das Skript blendet das Overlay einfach nicht ein. Das ist
der Unterschied zur Suchseite: Dort ist die Störung die Auskunft, hier wäre sie ein
Fehlerbild an einer Stelle, an der niemand gesucht hat.

### Das Skript: einmal je Seite, delegiert und ohne Build

Das Suchformular steht auf der Suchseite zweimal — im Kopf und im Inhalt. Der Merker im
Skript (`window.wscSyliusSearchOverlay`) verhindert die doppelte **Ausführung**, nicht die
doppelte Übertragung: Acht Kilobyte lagen dadurch zweimal im Quelltext. Twig kann das
nicht selbst lösen, weil eine Variable aus einem Include nicht zurückwirkt — die
Entscheidung trifft deshalb `SearchScriptExtension`, ein Merker für die Dauer **einer**
Anfrage. `ResetInterface` ist die Versicherung für Betriebsarten, in denen der Container
zwischen Anfragen stehen bleibt; ohne sie bekäme dort nur die erste Seite ihr Skript.

Das Skript hängt seine Ereignisse ans Dokument, nicht an ein Formular. Ein Satz Listener
bedient dadurch jedes Formular auf der Seite — auch eines, das später nachgeladen wird.

Drei Festlegungen, die nicht verhandelbar sind:

- **Gerendert wird über `textContent`**, nie über `innerHTML`. Was im Index steht, ist
  Text und wird als Text ausgegeben.
- **Nur Adressen, die mit `/` beginnen**, landen in einem `href`. Sie kommen zwar vom
  eigenen Server, aber die Prüfung kostet nichts.
- **Eine überholte Anfrage wird abgebrochen** (`AbortController`), sonst überschriebe ihre
  späte Antwort die neuere.

Kein Framework, kein Build-Schritt: Ein Sulu-Bundle soll sich einbinden lassen, ohne dass
jemand dafür eine Werkzeugkette aufsetzt.

### Was die Seite nicht tut

Sie wirft **kein 404** für eine Seite hinter der letzten. Die Begründung der
Kategorieseite — eine unbegrenzte Menge leerer, indizierbarer Seiten — entfällt hier,
weil jede Ergebnisseite `noindex,follow` trägt. Wer mit einem alten Verweis auf Seite 9
landet, soll weitersuchen können statt auf einer Fehlerseite zu stehen.

---

## Fehlerbilder (#20)

Der Shop ist eine fremde Gegenstelle und fällt irgendwann aus. Die Frage ist nicht, ob
etwas schiefgeht, sondern **wie es aussieht, wenn es schiefgeht** — und wer den Schaden
trägt.

### Ausgangslage: gemessen, nicht vermutet

Mit gestopptem `sylius-shop` und geleertem Katalog-Cache lieferte das Bundle vorher:

| Seite | vorher | Bewertung |
|---|---|---|
| Produktseite | `404` | falsch — die Adresse verschwindet aus dem Index |
| Kategorieseite | `500` | falsch — sieht nach Programmfehler aus |
| redaktionelle Seite mit Produktblock | `500` | falsch — der Shop reisst Inhalt mit, der ihn nichts angeht |

Der 404 hatte eine konkrete Ursache: Ein gestoppter Sylius antwortet auf
`GET /channels` mit **404**, und ein 404 der Shop-API hiess bis dahin „gibt es nicht".

### Entscheidung 1: Der Channel-Abruf kennt keinen 404

Ein Fehlschlag beim Channel-Abruf ist **immer** ein Ausfall — als 404, als 500 oder als
ausbleibende Antwort. Die Begründung steht in der Sache: Der Channel ist die Wurzel jedes
Shop-Aufrufs; ohne ihn gibt es weder Währung noch Sprache noch Preise. Ein einzelnes
gelöschtes Produkt kann das nicht gewesen sein.

Die eine Ausnahme bleibt erhalten: Antwortet Sylius mit `sylius_api_channel not found`,
ist der Hostname keinem Channel zugeordnet. Das ist Fehlkonfiguration und wird weiterhin
als solche gemeldet — mit dem Hinweis, wo sie zu beheben ist. Sie verschwindet nicht
hinter einer Störungsmeldung, denn sie geht von allein nicht weg.

Dafür gibt es eine eigene Ausnahme, `ShopUnavailableException`. Sie erbt von
`SyliusApiException` und nicht von `ShopContextException`: Ein Ausfall ist kein
Konfigurationsfehler, und wer beides zusammen fängt, sucht später an der falschen Stelle.

### Entscheidung 2: 503 mit Retry-After statt 404 oder 500

Auf den Seiten des Bundles wird daraus ein **HTTP 503** mit `Retry-After: 120`.

| Antwort | Wirkung auf den Index |
|---|---|
| `404` | Adresse wird ausgelistet; sie zurückzuholen kostet Wochen |
| `500` | Crawl-Rate sinkt, die Ursache bleibt unklar |
| `503` + `Retry-After` | Besuch wird verschoben, Index und Rang bleiben stehen |

Die 120 Sekunden sind eine Angabe, keine Zusage. Sie sind bewusst kurz: Ein
Neustart des Shops dauert Sekunden, und ein zu langer Wert hielte den Crawler länger fern
als nötig. Der Wert steht als Konstante im Basis-Controller, an **einer** Stelle für alle
Shop-Seiten.

Der echte 404 bleibt: Ein Produkt, das der Shop nicht mehr führt, ist nach wie vor 404.
Unterschieden wird nicht nach Statuscode der API, sondern nach der Frage, **welcher**
Aufruf gescheitert ist — der Channel (Ausfall) oder das einzelne Objekt (weg).

### Entscheidung 3: Der Ausfall bleibt im Shop-Teil

Eine redaktionelle Seite mit einem Produktblock darf nicht am Shop hängen. Die drei
Stellen, an denen Shop-Daten in eine fremde Seite kommen — Resource-Loader für Produkte,
für Kategorien und der Smart-Content-Provider — fangen den Ausfall deshalb ab und liefern
eine leere Menge. Die Seite wird ausgeliefert.

Eine stille Lücke wäre aber von „hier ist nichts gepflegt" nicht zu unterscheiden. Deshalb
gibt es `ShopAvailability`: einen Merker für die laufende Anfrage, den diese drei Stellen
setzen und den der Produktlisten-Block über `wsc_sylius_shop_available()` abfragt. Ist er
gesetzt und die Liste leer, erklärt ein Satz die Lücke.

Der Merker fragt den Shop **nie selbst**. Ein Aufruf, dessen einziger Zweck eine
Statusanzeige wäre, würde bei einer Zeitüberschreitung die Wartezeit verdoppeln — die
Anzeige würde die Störung verschlimmern, die sie meldet. Er weiss nur, was in dieser
Anfrage bereits geschehen ist.

`ShopAvailability` implementiert `ResetInterface` und ist mit `kernel.reset` verdrahtet:
Ohne das bliebe ein einmal gesetzter Merker im Worker-Betrieb für alle folgenden Anfragen
stehen — der Shop wäre nach der ersten Störung dauerhaft „weg".

Der Merker meldet den Ausfall **einmal je Anfrage**, nicht einmal je Block: Eine Seite mit
sechs Produktlisten soll sechs Lücken zeigen, aber nicht sechs Zeilen schreiben.

Auch der Channel-Abruf merkt sich den Ausfall für die Dauer der Anfrage (#63): `ChannelProvider`
hält neben dem erfolgreichen Ergebnis auch die `ShopUnavailableException` und wirft sie bei jedem
weiteren Aufruf sofort, ohne neuen HTTP-Versuch und ohne zweite Protokollzeile. Vorher kostete
ein *hängender* Shop jeden Block die volle Wartezeit; gemessen mit drei Blöcken und einem
Zeitlimit von 1 s: 3,0 s vorher, 1,0 s nachher. Gemerkt wird nur der Ausfall. Eine
`ShopContextException` ist Fehlkonfiguration, kostet keine Wartezeit und wird nicht gemerkt.
Wie `ShopAvailability` implementiert die Klasse `ResetInterface` und ist mit `kernel.reset`
verdrahtet, damit eine überstandene Störung im Worker-Betrieb nicht an der nächsten Anfrage klebt.

### Entscheidung 4: Die Fehlerseite ist Sache des Projekts

Das Bundle liefert keine Fehlerseiten mit. Sulu wählt sie über den Webspace
(`<template type="error-503">`), und wie sie aussieht, gehört zum Theme — ein Bundle, das
hier eine eigene Gestaltung mitbrächte, müsste sie gegen jedes Theme durchsetzen.
Beispiele für beide Fälle stehen im [Handbuch](../README.md); im Testprojekt sind sie
eingerichtet.

Zwei Eigenheiten sind dabei aufgefallen und stehen dort ausdrücklich:

- Der `meta`-Block des Sulu-Skeletons setzt auf jeder Seite `index,follow` samt Canonical
  auf die aufgerufene Adresse — auf einer Fehlerseite ist beides falsch. Er wird
  überschrieben, nicht ergänzt.
- Das Suchformular des Bundles darf auf der 404-Seite stehen: Es löst nur die Adresse der
  Suchseite auf und ruft die Shop-API nicht auf. Es funktioniert also gerade dann, wenn
  der Shop nicht antwortet.

### Was dabei sichtbar wurde

Die Suche überlebt den Ausfall vollständig: Sie liest den OpenSearch-Index, nicht den
Shop. Eine Ergebnisliste zeigt deshalb auch bei gestopptem Shop Treffer — die dahinter
liegenden Produktseiten antworten dann mit 503. Das ist gewollt: Ein Index, der nur
funktioniert, solange auch die Quelle läuft, wäre kein Index, sondern ein Umweg.

Der Katalog-Cache verlängert die Schonfrist. Solange er gefüllt ist, merkt der Besucher
von einem gestoppten Shop **nichts** — beim Nachmessen liefern die Shop-Seiten erst nach
`cache:pool:clear` einen 503. Für den Betrieb heisst das: Eine kurze Störung bleibt
unsichtbar, und der 503 erscheint erst, wenn sie wirklich anhält.

---

## Warenkorb: Anlegen und Token in der Session (#25)

Grundlage für alle Warenkorb-Funktionen (`src/Cart/`). Der Zustand liegt in Sylius, in Sulu
steht nur der **Order-Token** in der Session.

| Klasse | Aufgabe |
|---|---|
| `CartTokenStorage` | legt den Token in der Sulu-Session ab, **je Channel getrennt** |
| `CartRepository` | `find()` stellt wieder her, `getOrCreate()` legt bei Bedarf an, `forget()` vergisst |
| `Cart` | schmales Abbild: Token, Sprache, Zwischensumme, Summe, Anzahl Positionen |

### Entscheidungen (warum so)

- **Angelegt wird erst bei Bedarf** (`getOrCreate()`), nie beim blossen Seitenaufruf.
  `find()` legt nichts an. Sonst füllt jeder Suchmaschinen-Besuch den Shop mit leeren
  Warenkörben und startet eine Session.
- **Ungültiger Token → neuer, leerer Warenkorb, kein Fehler.** Verworfen wird bei 404 **oder
  403** des Shops (nur beim Abruf des Warenkorbs selbst, nie bei Schreibpfaden) und bei
  `state` ≠ `cart` (bestellt oder storniert; die API liefert eine bestellte Bestellung unter
  demselben Token weiter aus, ein Token allein beweist also keinen offenen Warenkorb).
- **Warum auch 403 (#9).** Sylius antwortet auf `GET orders/{token}` für unbekannte Token und
  für Token, die auf `~` enden, mit 403 statt 404 (gemessen an 2.2.9 und 2.3.5, Sylius-Bundle #13).
  Schreibzugriffe auf einen solchen Warenkorb gelingen dagegen (`POST orders/{token}/items` → 201).
  Ohne Gegenmaßnahme nähme er Artikel an und würde beim nächsten Abruf verworfen. Deshalb ersetzt
  `create()` einen Warenkorb mit Token auf `~` sofort durch einen neuen (höchstens drei Versuche,
  dann gilt der letzte, mit Warnung im Log ohne Token). Ein 403 auf Schreibpfaden bleibt eine
  Ausnahme: Dort ließe sich ein echter Berechtigungsfehler nicht von einem verlorenen Warenkorb
  unterscheiden.
- **Ein Shop-Ausfall verwirft den Token nicht.** 5xx und Zeitüberschreitung kommen als
  Ausnahme beim Aufrufer an; der Token bleibt. Wer den Warenkorb wegen eines Shop-Fehlers
  vergisst, verliert ihn zu Unrecht (dieselbe Fehlerklasse wie beim Channel-Abruf in #20).
- **Token je Channel getrennt.** Ein Token gilt nur im Channel, in dem der Warenkorb
  entstand; mit mehreren Domains (Phase 7) hätte ein Besucher mehrere Warenkörbe.
- **Nie über den Zwischenspeicher.** `CartRepository` hängt am `SyliusApiClient`, nicht am
  `CachedCatalogClient` — dieser kann baulich nur lesen und ist für Kataloge gedacht.
- **Ohne Session passiert nichts** (Konsole, Tests): lesen liefert `null`, schreiben wird
  ignoriert.

### Der Token steht in keinem Log

Der Token steckt im **Pfad** (`orders/{token}`), nicht in der Query — die bisherige Regel
„Query-String nicht protokollieren" reichte deshalb nicht. Drei Stellen sind betroffen, und
die erste fiel erst im Betrieb auf:

1. **Der gemeinsame `http_client` von Symfony** schreibt im Log-Kanal `http_client` jede
   Anfrage und Antwort mit **vollständiger Adresse** (`Request: "GET …/orders/<token>"`).
   Das Bundle nutzt deshalb einen **eigenen** HTTP-Client ohne Logger
   (`wsc_sulu_sylius_headless.http_client`). Gemessen im Testprojekt: Mit dem gemeinsamen
   Client standen 38 Zeilen mit Token im Log, danach 0 bei 104 neuen Zeilen. Ein Unit-Test
   mit Mock-Client fängt das **nicht** — der Eintrag entsteht in der Symfony-Schicht, die
   im Test fehlt.
2. **Eigene Log-Zeilen** (`wsc_sylius`): `SyliusApiClient::redactPath()` ersetzt den Token
   durch `{token}`.
3. **Ausnahmen**: Pfad und Meldung sind geschwärzt, und die Meldung eines Transportfehlers
   (`Could not resolve host for "https://…/orders/<token>"`) läuft durch `redactText()`.
   Die ursprüngliche Ausnahme wird **nicht** als Vorgänger weitergegeben, weil Logger die
   ganze Kette ausgeben.

Folge: Die Aufrufe des Bundles stehen, geschwärzt, im Kanal `wsc_sylius` — nicht mehr im
Panel „HTTP-Client" des Symfony-Profilers. Der Preis für die Dichtheit.

### Bewusst noch offen

- **Sprachwechsel mit vorhandenem Warenkorb:** Ein Warenkorb behält die Sprache, in der er
  angelegt wurde. Ob er beim Wechsel angepasst oder neu angelegt wird, ist mit #26 zu klären.
- **HTTP-Cache** der Seiten, die den Warenkorb anzeigen: #28.
- **Positionen** (`items`) und Stückzahlen: #26. `Cart::$positionCount` zählt Positionen,
  nicht Stück.
- Das Repository hat noch **keinen Aufrufer im Frontend**; das Überstehen von Seitenwechseln
  ist damit bisher auf Session-Ebene getestet, nicht über echte Seitenaufrufe. Das kommt mit
  der ersten Bedienung (#26).


---

## Warenkorb: Positionen hinzufügen, ändern, entfernen (#26)

Aufbauend auf #25. Die Aktionen laufen über `CartRepository::addItem()`, `changeQuantity()`
und `removeItem()`; Oberfläche sind die Warenkorbseite und drei Aktionen darunter.

### Adressen: Seite und Aktionen als Geschwister

Wie bei der Sofortsuche (#60) liegen die Aktionen **unter** der Seite und nicht als feste
Symfony-Routen: `/warenkorb` (GET), `/warenkorb/add`, `/warenkorb/update`,
`/warenkorb/remove` (je POST). Nur so löst Sulu Webspace und Sprache aus der Adresse auf; eine
feste Route müsste beides aus dem Hostnamen raten. Der Slug ist je Sprache konfigurierbar
(`routes.cart`, Standard `cart`); die Aktionsnamen sind bewusst fest, es sind Schnittstellen der
eigenen Formulare. `CartRouteLoader` läuft mit Priorität 10, also nach Sulus Loader: Eine
redaktionelle Seite unter `/warenkorb` gewinnt.

### Entscheidungen (warum so)

- **Ohne JavaScript vollständig bedienbar.** Jede Aktion ist ein Formular; die Antwort ist eine
  Weiterleitung (**303**) auf die Warenkorbseite, der Hinweis reist als Flash-Meldung in der
  Session. 303, damit ein Neuladen die Aktion nicht wiederholt.
- **Mit JavaScript ohne Neuladen.** Dieselbe Adresse, `Accept: application/json`; die Antwort
  trägt Hinweis, Zähler und auf Wunsch (`X-WSC-Fragment: cart`) den **fertig gerenderten**
  Warenkorb. Es gibt genau eine Darstellung (`cart/_content.html.twig`), das Skript tauscht sie
  nur aus und entscheidet nichts.
- **Schutz gegen Mehrfach-Absenden:** Das Skript sperrt den Knopf, solange ein Abruf läuft, und
  verwirft ein zweites Absenden desselben Formulars; ohne Skript fängt die Weiterleitung das
  Neuladen ab. **Grenze:** Zwei echte, gleichzeitige Absendungen ohne Skript sind nicht
  ausgeschlossen — Sylius führt gleiche Varianten zusammen, die Menge würde sich addieren. Ein
  serverseitiger Einmal-Wert bräuchte ein Merkmal im HTML, und die Produktseite ist
  zwischenspeicherbar (#28).
- **Kein CSRF-Token im Formular**, aus demselben Grund: Er stünde im HTML einer gecachten Seite
  und wäre für alle gleich. Stattdessen weist der Controller `Sec-Fetch-Site: cross-site` mit
  403 ab; dazu kommt `SameSite` des Session-Cookies. Das Risiko ist begrenzt: Eine fremde Seite
  könnte allenfalls einen Artikel in den Warenkorb legen, nichts bestellen.
- **422 vom Shop ist eine Auskunft, kein Fehler.** Menge ausserhalb 1–9999 oder eine Variante,
  die es nicht mehr gibt, kommt als `CartRejectedException` an; der Text des Shops (in der
  Sprache der Anfrage) wird dem Besucher gezeigt. Ausfälle (5xx, Zeitüberschreitung) bleiben
  Ausnahmen und werden als 503 gemeldet — der Token bleibt dabei erhalten.
- **Eingaben werden vor dem Shop geprüft**: Menge nur Ziffern, 1–9999 (bei `update` zusätzlich
  0 = entfernen, siehe unten); Positions-id nur positive Ganzzahl; Variante nicht leer. Alles
  andere erreicht den Shop nie.
- **`update` ohne Menge rät nicht** (kein stilles „1"); `update` mit Menge 0 entfernt die
  Position, weil „0" im Mengenfeld genau das meint.
- **Positions-ids sind nicht stabil.** Beim Hinzufügen einer Variante, die schon im Warenkorb
  liegt, führt Sylius beide zusammen und kann der Position eine **neue id** geben (einmal so
  gemessen). Ändern und Entfernen lesen deshalb zuerst den Warenkorb: Gibt es die Position nicht
  mehr, wird nichts verändert und der aktuelle Stand zurückgegeben — die Seite zeigt dann, wie
  es wirklich aussieht. Eine bereits entfernte Position gilt als entfernt, kein Fehler.
- **Nie gecacht, nie im Index:** Seite und Aktionen antworten mit `private, no-store`; die Seite
  trägt `noindex,nofollow`. Das ist die Pflicht aus #28, hier schon eingehalten.
- **Die Produktseite bleibt zwischenspeicherbar.** Das Formular enthält nur die Variante und die
  Aktions-Adresse, nichts, das einem Besucher gehört. Das Skript hält die versteckte Variante
  beim Umschalten der Auswahl aktuell und sperrt den Knopf bei nicht lieferbaren Ausführungen.

### Eine Preisumrechnung

`Price::toDecimalString()` ist die **einzige** Stelle, an der Cent in Einheiten umgerechnet
werden (`11990` → `119.90`): ganzzahlig, locale-unabhängig, mit Punkt. `toDecimal()` leitet sich
davon ab; das Makro der Produktseite rechnete früher selbst `amount / 100`. Grund: Für walkerOS
(#68) wäre `11990` ein falscher Umsatz, und zwei Umrechnungen laufen irgendwann auseinander.

### Bekannte Grenzen

- **Bestand:** Die Testdaten führen keinen Bestand, die Shop-API nahm 9999 Stück ohne Einwand an
  (gemessen). Die Meldung „nur noch n verfügbar" ist deshalb **nicht real geprüft**, nur über
  einen nachgebildeten 422-Fall getestet.
- **Positionen tragen keinen Produkt-Code**, nur die Variante (`variant`). Für Tracking (#68)
  muss der Produkt-Code gesondert beschafft werden.
- **Gutscheine** folgen mit #29; die Warenkorbseite zeigt keine Versand- oder Steuerzeilen,
  nur die Zwischensumme und den Hinweis, dass beides an der Kasse berechnet wird.

## Warenkorb: Mini-Warenkorb und Warenkorbseite (#27)

### Das Problem: Seiten aus dem Cache kennen keinen Besucher

Der Mini-Warenkorb sitzt im Kopfbereich **jeder** Seite, auch der gecachten Katalogseiten. Steht
dort die Anzahl im HTML, sieht der nächste Besucher den Warenkorb des vorigen (oder zumindest
einen veralteten Stand).

### Entscheidung: Platzhalter im HTML, Stand per Abruf

- `cart/mini.html.twig` gibt nur `<div data-wsc-sylius-mini-cart data-url="…/mini"><a>Warenkorb</a></div>`
  aus — **für alle Besucher gleich** und damit cachebar. Es steht nie ein Stand darin.
- Ein Skript ruft `GET <cart-slug>/mini` auf (`CartMiniController`) und setzt die Antwort
  (`cart/_mini_content.html.twig`) in den Platzhalter. Die Antwort ist `private, no-store`.
- Aktualisiert wird beim Laden, nach jeder Warenkorb-Aktion (`wscSyliusMiniCartRefresh()`) und
  beim Zurück-Knopf (`pageshow` mit `persisted`).
- Bei Ausfall des Shops antwortet der Abruf mit 503 ohne Zahlen; das Skript lässt den Platzhalter
  stehen. Lieber keine Zahl als eine falsche — und nie ein Warenkorb als „leer" ausgegeben, der
  nur nicht erreichbar war.
- Ohne JavaScript bleibt der Verweis auf die Warenkorbseite; dort ist alles bedienbar.
- Der Abruf legt **keinen** Warenkorb an. `total` kommt zusätzlich als Dezimalzeichenkette
  (`Price::toDecimalString()`, "64.98"), damit #68 keine zweite Umrechnung braucht.

Warum nicht Edge-Side-Includes oder ein Cache-Vary auf die Session: beides setzt Varnish voraus
und verhindert den Cache der Katalogseiten für jeden mit Cookie. Der Abruf funktioniert mit und
ohne Varnish gleich (Einzelheiten und Messung: #28).

### Warenkorbseite

Positionen, Zwischensumme und der Hinweis „Versand und Steuern werden an der Kasse berechnet"
standen schon (#26). Neu ist **Weiter zur Kasse**. Das Ziel liefert die Übergabe an Sylius (#30);
bis dahin ist die Schaltfläche sichtbar, aber ohne Verweis (`aria-disabled`). Die Seite reicht
`checkoutUrl` an die Vorlage durch — mit #30 wird nur dieser eine Wert gesetzt. **Der Order-Token
darf auch dort in keiner URL stehen.**

### Überschreiben im Projekt

`cart/mini.html.twig`, `cart/_mini_content.html.twig`, `pages/cart.html.twig`,
`cart/_content.html.twig` unter `templates/bundles/WSCSuluSyliusHeadlessBundle/`.

### Nicht real geprüft

Das Skript lief in keinem Browser (kein Browser verfügbar). Geprüft ist der Abruf: zwei
Cookie-Sitzungen per curl, die eine mit zwei Stück im Warenkorb (`quantityTotal` 2, `total`
154.68), die andere leer.

---

## HTTP-Cache: Regeln (#28)

Die klassische Fehlerquelle bei Shops hinter einem Seiten-Cache: Ein Besucher bekommt den
Warenkorb eines anderen ausgeliefert. Hier ist das ausgeschlossen, weil **zwei Arten von
Antworten** nie dieselbe Cache-Regel haben und die Freigabe an genau einer Stelle steht.

### Ausgangslage (gemessen, vor #28)

Produkt-, Kategorie- und Suchseiten lieferten `Cache-Control: no-cache, private` — das ist
Symfonys Voreinstellung für eine Antwort ohne Angabe. Sie wurden also **gar nicht** gecacht;
der Warenkorb war richtig ungecacht, der Katalog aber ebenfalls. Das Kriterium „Katalogseiten
kommen nachweislich aus dem Cache" war damit nicht erfüllt.

### Regeln

| Antwort | Cache-Control | Wer setzt es |
|---|---|---|
| Produktseite, Kategorieseite (200) | `public, max-age=0, s-maxage=<page_ttl>` | `CatalogPageCacheListener` |
| Warenkorbseite, Aktionen, Mini-Warenkorb | `private, no-store, must-revalidate` | `AbstractCartController::uncached()` |
| Suche, Sofortsuche | unverändert privat | — (siehe unten) |
| 301, 404, 503 der Katalogseiten | nicht freigegeben | Listener prüft auf 200 |

`page_ttl` (Standard 300 Sekunden, `0` schaltet das Freigeben ab) ist die Lebensdauer im
**gemeinsamen** Cache. `max-age=0` hält den Browser bewusst kurz: Er fragt jedes Mal nach, der
Cache davor antwortet.

### Entscheidungen (warum so)

- **Eine Stelle, ein Listener.** Statt in beide Seiten-Controller einen Wert hineinzureichen,
  entscheidet `CatalogPageCacheListener` auf `kernel.response` über die Freigabe. Ein neuer Weg
  im Bundle bleibt damit standardmässig **privat**: Freigegeben wird per Ausnahme, nicht
  gesperrt per Ausnahme.
- **Der Listener gibt nur frei, wenn alles stimmt:** Antwort 200, GET/HEAD, kein `Set-Cookie`, keine
  gestartete Session, kein vorhandenes `no-store` oder `s-maxage`. Ein 503 bei Shop-Ausfall landet
  so nie im Cache — sonst würde der Cache die Störung festhalten, nachdem der Shop wieder da ist.
  Auf `private` lässt sich nicht prüfen: Symfony meldet es bei jeder Antwort ohne Angabe von
  selbst. Startet doch einmal eine Session, macht Symfony die Antwort ohnehin privat.
- **Warum die Seiten für alle gleich sein dürfen:** Der Channel folgt dem Hostnamen, die Sprache
  steht in der Adresse, der Listenzustand in der Query — alles steckt im Cache-Schlüssel (Host und
  vollständige URL). Im HTML steht nichts Persönliches: Das Formular „In den Warenkorb" trägt
  bewusst kein CSRF-Token (#26), der Mini-Warenkorb ist ein Platzhalter (#27).
- **Nachladen statt ausnehmen.** Personalisierte Bereiche (nur der Mini-Warenkorb) werden per
  Abruf nachgeladen, nicht per ESI oder `Vary: Cookie`: beides verlangt Varnish und würde bei jedem
  Besucher mit Session-Cookie den Cache für alle Katalogseiten umgehen.
- **Suche bleibt privat.** Suchbegriffe sind ein langer Schwanz mit kaum Wiederholungen; ein Cache
  brächte wenig und der Index ändert sich per Webhook laufend (siehe Abschnitt Suche).
- **Keine Aufhebung per Hand.** Es gibt kein Purge: Geänderte Preise sind nach höchstens
  `page_ttl` Sekunden sichtbar, zusätzlich zur Lebensdauer der Katalogdaten (`catalog_ttl`,
  3600). Die Seitenlebensdauer ist deshalb absichtlich kurz und kleiner als `catalog_ttl`.
  Wer Sofort-Aktualisierung braucht, setzt `page_ttl` auf `0` oder ergänzt ein Purge (eigenes Issue).

### Nachweis

Geprüft ist das auf drei Wegen:

1. **Symfonys echter `HttpCache`** (`tests/Cache/HttpCacheBehaviourTest.php`) — dieselbe Klasse, die
   Sulu in `prod` vorschaltet: Drei Besucher rufen eine Produktseite ab, die Anwendung baut sie
   **einmal** (auch bei Besuchern mit Session-Cookie). Vier Aufrufe des Mini-Warenkorbs erreichen
   die Anwendung **viermal**, und jeder bekommt genau seinen Stand; Besucher A sieht nie den
   von B. Ein 503 wird nicht festgehalten.
2. **Regeln des Listeners** (`CatalogPageCacheListenerTest`): Warenkorb, Suche und fremde
   Controller werden nie freigegeben; Cookie, Session, Fehlerstatus und POST ebenso nicht.
3. **Live im Testprojekt** per curl: Produktseite `public, max-age=0, s-maxage=300` ohne
   `Set-Cookie`, auch für einen Besucher mit Warenkorb-Session; `/cart` und `/cart/mini`
   `no-store, private`; Suche `no-cache, private`.

### Mit und ohne Varnish

- **Ohne Varnish** (Standard): Sulus Symfony-Cache (`sulu_http_cache.proxy_client.symfony`, nur in
  `prod` aktiv) beachtet `Cache-Control` und die Cookie-Regel: Eine ausdrücklich `public`
  gekennzeichnete Antwort wird auch Besuchern mit Cookie aus dem Cache geliefert.
- **Mit Varnish:** Das Bundle gibt nur Header aus, Varnish richtet sich danach. Die mitgelieferte
  Standard-Konfiguration vieler Varnish-Setups reicht Anfragen mit `Cookie` **am Cache vorbei**
  (`pass`). Das ist unschädlich (der Warenkorb bleibt privat), kostet aber bei jedem Besucher mit
  Warenkorb den Cache aller Katalogseiten. Abhilfe in der VCL: Session-Cookies für Katalog-Adressen
  vor dem Cache entfernen und Antworten mit `private`/`no-store` nie speichern.

### Nicht geprüft

- **Sulus `prod`-Kernel und Varnish selbst:** Das Testprojekt läuft in `dev`, dort ist der
  HTTP-Cache aus. Geprüft sind Header und das Verhalten von Symfonys `HttpCache`, nicht ein
  laufender `prod`-Betrieb und nicht Varnish.
- **Kategorieseite live:** Im Testprojekt kein Kategorielink gefunden; abgedeckt durch denselben
  Listener und seinen Test, nicht durch einen Live-Aufruf.
- **JavaScript des Mini-Warenkorbs:** weiterhin ohne Browser (siehe #27).

---

## Warenkorb: Gutscheincodes (#29)

### Was die Shop-API tut (gemessen gegen den Testshop, Sylius 2.2.9)

| Wunsch | Aufruf | Ergebnis |
|---|---|---|
| Code einlösen | `PUT orders/{token}` mit `{"couponCode": "…"}` | 200, `promotionCoupon.code` gesetzt, `orderPromotionTotal` negativ |
| Code entfernen | `PUT orders/{token}` mit `{"couponCode": null}` | 200, `promotionCoupon` null |
| Code abgelehnt | wie oben | **422** `couponCode: Coupon code is invalid.` |

- **PUT, nicht PATCH.** `PATCH orders/{token}` antwortet mit 405 (`Allow: GET, PUT, DELETE`). Der
  `SyliusApiClient` hat dafür jetzt `put()`.
- **Eine Meldung für jede Ursache.** Falscher Code, nicht erfüllte Bedingung (der Testgutschein
  verlangt mindestens 6 Artikel) — der Shop antwortet gleich. Die Seite nennt deshalb alle
  Möglichkeiten („ungültig, abgelaufen oder nicht anwendbar, zum Beispiel wegen einer
  Mindestmenge"), statt eine zu behaupten, und zeigt **nicht** die englische Rohmeldung mit
  Feldnamen.
- **Der Shop behält einen Code, dessen Bedingung später nicht mehr stimmt.** Wird die Menge nach dem
  Einlösen gesenkt, bleibt `promotionCoupon` stehen, aber `orderPromotionTotal` fällt auf 0 — ohne
  Meldung. `Cart::couponIsEffective()` erkennt das, die Seite sagt „Der Gutschein ist eingetragen,
  wirkt aber gerade nicht" und gibt ihn nicht als Ersparnis aus.

### Entscheidungen (warum so)

- **Aktionen `coupon` und `coupon-remove`** unter der Warenkorbseite, wie `add`/`update`/`remove`:
  POST, 303 ohne JavaScript, JSON mit JavaScript, `private, no-store`. Eingabegrenzen nur gegen
  Unsinn (leer, über 100 Zeichen, Steuerzeichen) — **welche Codes gelten, entscheidet der Shop**,
  keine eigene Zeichenregel.
- **Kein Warenkorb nur für einen Code.** Ohne Warenkorb oder ohne Artikel gibt es eine Meldung und
  keinen Shop-Aufruf; `applyCoupon()` legt nichts an.
- **Der Rabattbetrag steht nur dort, wo er stimmt (#75).** `orderPromotionTotal` ist der Rabatt auf die Preise, wie der
  Shop sie führt. Die Positionszeilen zeigen `item.total`, und das enthält den Rabatt schon verteilt; eine abziehende
  Rabattzeile würde ihn also doppelt zählen. Deshalb nennt die Seite den Betrag als Hinweis („Gutschein eingerechnet: Sie
  sparen X“), und nur, wenn der Shop bei keinem Artikel Steuer aufschlägt (`Cart::savings()`). Gemessen:
  - **Brutto-Kanal** (`WEB_EUR`, 19 % im Preis enthalten) und `FASHION_WEB` mit nur steuerhaltigen Artikeln: Ersparnis =
    `|orderPromotionTotal|` (155,22 bei `itemsTotal` 456,54 → 301,32); es gilt `itemsTotal = itemsSubtotal +
    orderPromotionTotal + taxExcludedTotal`.
  - **Gemischter Warenkorb** (Kappen mit aufgeschlagener Steuer): Der Rabatt ist netto (−157,35), die Summe brutto
    (540,13 → 356,48), und die aufgeschlagene Steuer sinkt mit dem Rabatt mit. Die tatsächliche Ersparnis (183,65) steht
    nirgends in der Antwort; sie zu nennen hieße zu rechnen. Dort bleibt es beim Vermerk ohne Betrag.
- **Der Code bleibt beim Checkout erhalten, weil er am Warenkorb im Shop hängt**, nicht in Sulu.
  Die Übergabe (#30) muss dafür nichts tun; sie sollte es beim Bauen gegenprüfen.
- **Der Code wird nicht protokolliert.** Er ist kein Geheimnis wie der Token, aber auch kein
  Grund für einen Logeintrag.

### Nicht geprüft

- Die Gutschein-Formulare im Browser (kein Browser verfügbar): geprüft ist der Server (Formularweg
  und JSON per curl, gerenderter HTML-Text).
- Nutzungsgrenzen und Ablaufdatum: Der Testgutschein läuft bis 2026-12-24, die Ablehnung nach
  Ablauf ist nicht nachgestellt — der Shop meldet dieselbe 422.

### Aufgefallen: Preisbasis netto/brutto (nicht Teil von #29)

Im Testshop sind `unitPrice`/`itemsSubtotal` **netto**, `total`/`itemsTotal` **brutto**
(6 × 64,45 = 386,70 netto, 464,04 mit 20 % Steuer). Die Warenkorbseite zeigt den Einzelpreis
(netto) neben der Zwischensumme (brutto). Ob das in einem Shop mit Bruttopreisen anders aussieht,
ist offen — eigenes Issue.


## Übergabe an den Sylius-Checkout (#30)

**Ablauf:** Die Schaltfläche „Weiter zur Kasse" sendet `POST <warenkorb>/checkout`. `CheckoutHandover`
ruft serverseitig `POST /wsc/sulu/handover` am Shop-Host auf (Body `{cartToken, channelCode}`, Header
`X-WSC-Timestamp`, `X-WSC-Signature`), bekommt eine Übergabe-Adresse mit Einmal-Schlüssel und leitet
den Browser per 303 dorthin. Sylius übernimmt den Warenkorb in die Storefront-Sitzung und leitet in den
Checkout (siehe `wsc_syliusbundle_suluintegration`, `docs/architecture.md`).

**Entscheidungen:**

- **Serverseitig signiert, nicht im Browser.** Der Order-Token verlässt Sulu nur im Body eines
  signierten Serveraufrufs, nie in einer Browser-URL. Der Browser sieht nur den Einmal-Schlüssel.
- **Dieselbe Signatur auf beiden Seiten** (HMAC-SHA256 über Zeitstempel, Methode, Pfad, Body-Hash).
  `HandoverSigner` hier und `RequestSigner` in Sylius müssen dieselbe Zeichenkette bilden; der Test
  rechnet sie unabhängig nach.
- **Die Antwort wird geprüft, bevor der Browser ihr folgt:** Die Adresse muss mit dem Origin der
  Shop-API beginnen. Sonst wäre eine kompromittierte oder falsch konfigurierte Gegenstelle eine
  offene Weiterleitung. Ebenso `max_redirects: 0` — der Serveraufruf folgt keiner Weiterleitung.
- **Ohne Geheimnis keine Schaltfläche** statt eines Knopfes, der nur scheitern kann. Ein Geheimnis
  unter 32 Zeichen gilt als nicht eingerichtet — wie auf der Sylius-Seite.
- **Scheitern verliert nichts:** Der Warenkorb bleibt unverändert, der Besucher bleibt auf der
  Warenkorbseite. Nur wenn Sylius den Warenkorb nicht mehr kennt (404), wird der Token vergessen,
  damit der nächste Artikel einen frischen Warenkorb anlegt. 401, 5xx, Zeitüberschreitung oder
  eine unbrauchbare Antwort gelten als „Kasse nicht erreichbar" — die Meldung nennt die Ursache
  nicht, das Protokoll schon (ohne Token, Schlüssel, Adresse).
- **Rückweg bei Fehlern in Sylius:** `?wsc_handover=failed` an der Warenkorbseite. Der Grund steht
  nicht in der Adresse, damit sich daraus nichts über vorhandene Schlüssel ablesen lässt.
- **Das Formular ist bewusst kein `data-wsc-sylius-cart-form`:** Es wird nicht per Skript abgefangen;
  der Browser folgt der Weiterleitung zu einer fremden Adresse selbst. Per JSON liefert dieselbe
  Aktion `redirect`.

**Geprüft im DDEV (`sulu-bundles` → `sylius-shop`):** 8 Stück mit Gutschein `CHRISTMAS_SALE` im
Sulu-Warenkorb (Zwischensumme 408,36 USD), Übergabe, Checkout in Sylius zeigt Rabatt −175,30 $ und
Gesamtsumme 410,67 $ (= 408,36 + 2,31 Versand). Derselbe Schlüssel in einem anderen Browser führt
zurück nach Sulu (`/de/cart?wsc_handover=failed`), die Warenkorbseite zeigt den Hinweis und den
unveränderten Warenkorb. Nicht real geprüft: JavaScript-Weg (`redirect` im JSON) im Browser.

## Rückkehr aus dem Checkout (#31)

Gegenstück im Shop: `wsc_syliusbundle_suluintegration` #8 (`docs/architecture.md` dort).

**Ablauf:** Bricht der Kunde ab, leitet Sylius von seiner Warenkorbseite auf den Sulu-Warenkorb
zurück; der Warenkorb ist unverändert, weil er in der Bestellung liegt. Nach dem Kauf leitet Sylius auf
`<warenkorb>/thanks?wsc_order=<Nummer>`. Die Seite `OrderCompleteController` holt die Bestellung mit dem
**eigenen** Token der Sulu-Sitzung aus der Shop-API und verwirft den Token danach.

**Entscheidungen:**

- **Die Nummer in der URL ist nur eine Gegenprobe.** Maßgeblich ist der Token in der Sitzung; wer eine
  fremde Nummer in die URL schreibt, sieht nichts davon. Abweichende Nummern werden protokolliert und
  ignoriert.
- **Genau einmal geliefert.** Mit dem Verwerfen des Tokens ist der Warenkorb leer („nach dem Kauf leer"),
  ein Neuladen zeigt nur den Hinweis ohne Bestellung. Das verhindert zugleich ein zweites
  `purchase`-Ereignis beim Neuladen. Bei einem Ausfall der Shop-API antwortet die Seite mit 503 und
  **behält** den Token, damit ein erneutes Laden noch funktioniert.
- **Keine personenbezogenen Daten.** Die Shop-API liefert für bestellte Bestellungen E-Mail und
  Adressen; `CompletedOrder` übernimmt sie nicht. Die Seite zeigt Nummer, Positionen und Summe.
- **Bestelldaten fürs Tracking als JSON-Block** (`<script type="application/json" data-wsc-sylius-purchase>`):
  Transaktions-ID, Währung, Wert, Versand, Steuer, Gutschein, Positionen (Dezimalbeträge). Der Block
  sendet nichts; Einwilligung und Laden von `walker.js` liegen bei den anderen Bundles.
- **Die Seite ist `noindex` und ungecacht** (#22, #28).
- **Ereignis `order complete` auf dieser Seite (Sulu #15).** Das Sylius-Bundle sendet das Browser-Ereignis auf der
  Sylius-Dankesseite. Die wird nie ausgeliefert, weil der Rücksprung sofort nach Sulu umleitet, und das
  Server-Ereignis kommt nur bei „bezahlt“. Nachnahme und Überweisung blieben deshalb ohne Kauf im Tracking
  (gefunden beim Kauftest am 2026-12-22, Bestellung 000000035). Jetzt steht in der Seite ein verstecktes Element
  mit `data-elb="order"` (`wsc_sylius_elb_order_complete`, Aktion `load:complete`) und je Position ein `product`.
  `id` ist `<Vorsatz><Nummer>` (Einstellung `tracking.order_id_prefix`, Vorgabe `SO-`, derselbe Wert wie im
  Sylius-Bundle, sonst zählt der Stack doppelt; ohne Nicht-Ziffer macht `walker.js` aus `000000035` die Zahl 35).
  Positionen: Produkt-Code in `id`, Varianten-Code in `variant`, Einzelpreis brutto aus Positionssumme / Menge.
  Der Stack zählt eine Bestellung je Ziel einmal, wenn zusätzlich das Server-Ereignis kommt. Höchstens ein Ereignis
  je Bestellung, weil die Seite die Bestellung nur einmal zeigt. Einwilligung und `walker.js` liegen weiter beim
  walkeros-Bundle (Schalter `order_complete`); der JSON-Block bleibt unverändert als Information.
  **Grenze:** Schließt der Kunde den Tab, bevor er auf die Sulu-Dankesseite zurückkehrt, fehlt das Ereignis bei
  unbezahlten Bestellungen. Abhilfe wäre ein serverseitiges Ereignis bei Bestelleingang im Sylius-Bundle.

**Geprüft im DDEV:** kompletter Kauf (2 Stück) von Sulu über die Sylius-Storefront (Adresse, Versand,
Zahlung, Abschluss) bis `…/de/cart/thanks?wsc_order=000000024`: erste Antwort zeigt Nummer, Position,
Summe 157,10 USD und den JSON-Block ohne Name, Adresse und Mailadresse; zweite Antwort nur der Hinweis;
Warenkorbseite danach leer. Abbruch (Sylius-Warenkorbseite) führt in den Sulu-Warenkorb. **Nicht real
geprüft:** zwei Channels (nur Test), JavaScript im Browser, `prod`-Kernel und Varnish.

## Domain-Switcher (#32, #33)

**Aufbau:** `domain_groups` (Konfiguration) → `DomainGroups` (welche anderen Ziele sind von hier aus
erreichbar) → `TargetResolver` (welche Adresse hat die Entsprechung der laufenden Seite dort) →
Twig-Funktion `wsc_sylius_domain_switcher()` mit überschreibbarem Template.

**Entscheidungen:**

- **Gruppen in der Konfiguration, nicht aus Sulu abgeleitet.** Welche Domains zusammengehören, ist
  eine geschäftliche Entscheidung (`.de`/`.at`/`.ch`, internationale Fassung), keine technische
  Eigenschaft der Webspaces. Eine Kombination aus Webspace und Sprache darf nur in einer Gruppe
  stehen; die Konfiguration bricht sonst beim Start ab, statt später zufällig eine Auswahl zu zeigen.
- **Stillgelegt wird per `enabled: false`.** Sulu kennt keinen Wartungsmodus je Webspace; ein Ziel,
  das in Sulu fehlt (Webspace oder Sprache), wird übersprungen — ein Link ins Leere wäre schlimmer
  als ein fehlender.
- **Shop-Seiten melden ihren Artikel selbst.** `ShopPageController` setzt das Request-Attribut
  `_wsc_sylius_resource` (Typ und Code). Die Twig-Funktion liest es; sie hängt so nicht am
  Controller, steht aber auf jeder Seite, auch auf redaktionellen. Das weicht bewusst von der
  Regel bei `hreflang` ab (fertige Variable aus dem Controller): Der Switcher steht in der Kopfzeile
  jeder Seite, nicht nur auf Shop-Seiten.
- **Die Entsprechung im Zielkanal kommt über den Code.** Der Slug unterscheidet sich je Sprache und
  Channel; nur der Code ist sprachneutral. Der Zielkanal wird über seine **eigene** API-Adresse
  gefragt (`TargetShopFactory`), weil in Sylius der Hostname den Channel bestimmt. Ohne eigene
  Adresse gilt der Standard-Shop. Vor dem Nachschlagen wird der erwartete Channel gegen die Antwort
  der API geprüft — ein falscher Hostname führt auf die Startseite, nicht zum Artikel eines fremden
  Channels.
- **Fehler im Ziel sind Rückfall, nie Abbruch.** 404, Zeitüberschreitung, falscher Channel, nicht
  freigegebene Sprache: die Auswahl zeigt den Eintrag mit der Startseite und dem Hinweis
  „(zur Startseite)". Die laufende Seite kostet das nichts; der Grund steht im Protokoll.
- **Redaktionelle Seiten nur innerhalb eines Webspace zuordnen.** Über die Sulu-Route derselben
  Ressource in der Zielsprache. Zwischen zwei Webspaces gibt es keine Zuordnung; eine Zuordnung über
  gleiche Adressen wäre geraten.

**Geprüft im DDEV** (zweiter Webspace `website_at` unter eigenem Hostnamen): Produkt `de` → AT und
zurück auf dasselbe Produkt, redaktionelle Startseite `de` → `en` (gleiche Seite, ohne Hinweis) und →
AT (Startseite mit Hinweis), Auflösung mit stillgelegtem Ziel. **Nicht real geprüft:** zwei echte
Sylius-Channels mit eigenem Hostnamen (der Testshop hat einen), Kategorie live (der Testshop liefert
für `de_DE` keinen eigenen Slug), Bedienung per Tastatur und Screenreader im Browser.

## Lieferländer-Hinweis (#34)

- **Die Länder kommen aus Sylius, nicht aus der Konfiguration.** `GET /countries` ist in der Shop-API
  kanalbasiert (im Sylius-Code: `ChannelBasedExtension` — gemessen am Testshop: ein Channel mit
  eingeschränkter Länderliste liefert genau diese, der Channel am anderen Hostnamen seine). Eine eigene
  Liste im Bundle wäre eine Stelle, an der sie von Sylius abweichen könnte; die Akzeptanzvorgabe
  „stimmt mit der Sylius-Konfiguration überein" ist so von selbst erfüllt.
- **Nur Länder anzeigen, die etwas ändern.** Die Alternative wird um die Länder gekürzt, die der
  aktuelle Shop selbst beliefert; entfällt dadurch alles, verschwindet auch der Eintrag. Ein Hinweis, der
  nur wiederholt, was ohnehin geht, würde Kundinnen verwirren statt helfen.
- **Der Hinweis kommt als Variable aus dem Controller** (`deliveryNotice`), wie `robots` und `alternates`,
  nicht als Twig-Funktion: Er gehört genau auf die Warenkorbseite, nicht ins Fragment, das das Skript
  austauscht, und er hängt nicht am Inhalt des Warenkorbs. Fehler beim Zusammenstellen werden im
  Controller abgefangen — die Warenkorbseite scheitert nie am Hinweis.
- **Länder im Katalog-Cache, Warenkorb nie.** Die Länderliste ist Katalogwissen (ein bis eine Stunde
  Verzögerung bei Änderungen); sie enthält nichts Kundenbezogenes.
- **Text überschreibbar über die Vorlage.** Die Vorgabe aus dem Issue („über die Übersetzungen") ist
  durch das Muster des Bundes ersetzt: Es nutzt nirgends den Übersetzer, sondern überschreibbare
  Twig-Vorlagen. Ein zweiter Mechanismus nur hier wäre ein Bruch.

**Geprüft im DDEV** (Testshop mit zweitem Channel `WEB_EUR` unter eigenem Hostnamen, Länder je Channel
eingeschränkt): Hinweis zeigt die Länder des aktuellen Shops mit deutschen Namen und Österreich mit seinen
zusätzlichen Ländern; die Alternative `en` im selben Shop entfällt; ohne Länderunterschied erscheint
nichts. **Nicht real geprüft:** Anzeige im Browser (Erweiterung nicht verbunden), Verhalten bei
tatsächlichem Ausfall des Ziel-Shops im laufenden System (nur im Test).

## Diagnose der API-Aufrufe (#36)

- **Zwei Stufen statt einer.** Was Aufmerksamkeit braucht (Serverfehler, langsame Aufrufe) steht
  immer im Log, jeder einzelne Aufruf nur mit `api.debug`. Ein reiner Debug-Schalter hätte
  „ein langsamer Aufruf ist im Log erkennbar" nur im Debug-Betrieb erfüllt — dort, wo man ihn am
  wenigsten braucht.
- **Treffer und Aufruf getrennt.** Der Cache-Client protokolliert den Treffer selbst (Feld `cache`),
  der API-Client den Aufruf; ein Treffer hat damit nie einen API-Eintrag. Der Rückruf des Caches läuft
  nur beim Fehlgriff — daran wird der Fehlgriff erkannt, ohne in den Cache zu schauen.
- **Warenkorb-Pfade tragen den Token, deshalb schwärzt der Client** (`redactPath`) schon, bevor er
  protokolliert; die Katalog-Pfade im Cache-Client sind nie `orders/…` (zweite Sicherung dort).
- **Kein Profiler-Collector.** Der Kanal `wsc_sylius` erscheint im Log-Reiter des Profilers; ein
  eigener Collector bräuchte eine zusätzliche Abhängigkeit (`symfony/web-profiler-bundle` ist im
  Produktivbetrieb nicht da) für dieselbe Auskunft.

**Geprüft im DDEV:** Produktseite zweimal abgerufen, `slow_call_ms: 50`: langsame Aufrufe als
Warnung mit Dauer, Fehlgriff beim ersten und Treffer beim zweiten Abruf. Das Fehlen des Tokens ist im Unit-Test belegt **und** live gegengeprüft
(Position hinzugefügt, Warenkorbseite geladen, `debug: true`): im Log nur `orders/{token}`, keine
Zeile des Symfony-`http_client`.

## Tracking mit walkerOS (#68)

- **Abhängigkeit nur in eine Richtung, ohne Klassenbindung.** `ShopTracker` bekommt die Twig-Erweiterung
  des walkeros-Bundles als optionale Service-Referenz (`@?…WalkerOSExtension`) und ruft ihre Methoden
  über ein Callable auf. Ist das Bundle nicht da, ist die Referenz `null` und alles bleibt leer. Ein
  Typ auf die Klasse hätte PHPStan und die Installation ohne walkeros-Bundle gebrochen.
- **Einwilligung bleibt draußen.** Dieses Bundle gibt nur Attribute aus (Regel aus #68); Consent und
  Skript-Laden gehören den beiden anderen Bundles.
- **`id` ist der Produkt-Code, auch im Warenkorb.** Eine Warenkorbposition kennt nur die Variante; der
  `ProductCodeResolver` holt das Produkt über `product-variants/{code}` (Katalog-Cache, nach dem ersten
  Mal ohne API-Aufruf). Sonst stünde im Warenkorb ein anderer Wert als im Produkt-Feed.
- **Beträge** gehen über `Price::toDecimal()` (aus Cent per Ganzzahlrechnung), nie als Cent.
- **Je Seite genau ein `list view`.** Die Kategorieseite setzt ihn an die Überschrift, jeder Kasten
  nur `product click`; sonst feuerte jede Box ein eigenes `product view`.
- **Menge im Formular:** Die Menge steht zunächst als `1` im Attribut; das Warenkorb-Skript schreibt sie
  beim Tippen ins Mengenfeld um (`input`-Ereignis). Es sendet selbst nichts.
- **Ungecacht:** Warenkorbseite und -fragment werden ungecacht ausgeliefert (#28); damit landet kein
  Warenkorb-Event in einer gemeinsamen Antwort. Produkt- und Kategorieseiten tragen für alle Besucher
  dieselben Attribute und dürfen in den Cache.
- **Fehler brechen nie eine Seite:** Jede Funktion fängt alles ab und gibt dann nichts aus (Warnung im
  Kanal `wsc_sylius`).

**Geprüft im DDEV** (echtes walkeros-Bundle, Tagging an): Produktseite (`product view` mit Produkt-Code,
Variante, Preis `64.45`, Kategorie; Formular mit `quantity:1`), Kategorieseite (ein `list view`, `product
click` mit `position` bis 17, kein `load:view` je Kasten), Warenkorb (`cart view`, `product remove` mit
Produkt-Code über die Variante, `cart checkout`); mit Tagging aus 0 Attribute.

**Geprüft mit lokalem Collector (2026-12-05, Browser, Stack `analytics-walkeros` aus `dev/`):** Alle sieben Events
kommen mit ihren Feldern an. Ohne Einwilligung und nach Widerruf geht keine Anfrage an `walker.js` und `/collect`.
`walker.js` arbeitet nach dem Austausch des Warenkorb-Fragments weiter, die Mengen-Nachführung wirkt im echten
Browser. Über `/shop-uebergang` trägt der Shop dieselbe `user.device` wie Sulu; ohne Einwilligung setzt er
`a0m0` und lädt kein `walker.js`. Der Kauf-Pfad im Shop (`order start`, `checkout step`, `order complete`) und das
serverseitige `order complete` stehen in `STATUS.md` und in `wsc_syliusbundle_walkeros`.

**Voraussetzungen im Projekt (beim Test aufgefallen, kein Fehler des Bundles):**
- **`internal_hosts`** im walkeros-Bundle muss den Shop-Host enthalten, sonst zählt der Link in den Shop als
  `link outbound`.
- **`pagetype`** in den Globals setzt das Projekt-Layout (`wsc_elb_globals({pagetype: wsc_pagetype})`). Das
  mitgelieferte Layout dieses Bundles tut das; ein Theme, das das Layout ersetzt, muss es selbst tun (im
  Demo-Theme `shopdemo` fehlt es bisher).
- **Dienst `walkeros`** muss im Cookie-Banner in der Kategorie Analyse stehen, sonst zählt Analyse als abgewählt
  und der Token trägt keine Einwilligung.

**Offen:** Die Preisbasis — die Produktseite zeigt den Preis, den der Shop liefert (`64.45`, jetzt mit „zzgl. MwSt.“), die
Warenkorbsumme ist brutto (`value:154.68` bei zwei Stück); `price` und `value` bleiben auf unterschiedlicher Basis (siehe
„Produktseite (#75)“ unten).

**Entscheidung: Die Kasse läuft über `/shop-uebergang` (2026-12-05).** „Weiter zur Kasse“ (#30) holt weiter die
Übergabe-Adresse mit dem Einmal-Schlüssel vom Shop. Danach führt `ShopTransition` sie über `wsc_shop_url` des
walkeros-Bundles: Der Browser geht zuerst auf `/shop-uebergang?ziel=<Übergabe-Adresse>`, bekommt dort den Token
angehängt (Query und Schlüssel der Adresse bleiben erhalten) und landet über die Übergabe im Shop. Grund: Sonst
verliert genau der Kauf, der wichtigste Fall, die Kennung. Ohne walkeros-Bundle, bei abgeschaltetem Übergang oder
einem Host außerhalb der Allowlist bleibt die Adresse unverändert; die Kasse scheitert nie an der Kennung.
Geprüft im Browser: Warenkorb in Sulu, „Weiter zur Kasse“, Shop zeigt `checkout/address` mit dem Warenkorb,
`elbDeviceId` ist dieselbe wie in Sulu, `wsc_walkeros_consent=a1m1`, `wsc_t` ist aus der Adresse entfernt.

## Browser-Prüfung (#37, 2026-11-14)

Mit Chrome gegen die DDEV-Projekte geprüft: Alle Warenkorb-Aktionen laufen ohne Neuladen (Fragment-Austausch,
Summe wird neu berechnet, die neuen Zeilen tragen frische Tracking-Attribute), die Menge im Tracking-Attribut folgt
dem Mengenfeld, der Gutschein verhält sich in allen drei Fällen wie beschrieben, die Kassenübergabe führt in die
Sylius-Adressstufe mit dem Warenkorb, und eine Testbestellung (Adresse, Versand, Nachnahme) endet auf der Dankeseite
mit Bestellnummer. Die Switcher-Links sind per Tab in sinnvoller Reihenfolge erreichbar, mit sichtbarem Fokus.

**Preisbasis (#75, gemessen 2026-12-05 am Testshop, Sylius 2.2.9):** Die Basis hängt am **Steuersatz der Steuerkategorie**, nicht am
Kanal. `clothing_sales_tax_7` ist „im Preis enthalten“ (`included_in_price`): Einzelpreis und Summe sind gleich, der Warenkorb
widerspricht sich nicht (taxIncludedTotal). `sales_tax_20` (Kategorie `other`, im Testshop die Kappen) ist es nicht: `unitPrice` und
`subtotal` sind netto (64,45), `total` der Position ist brutto (77,34); `itemsTotal` ist brutto, `itemsSubtotal` netto,
`taxExcludedTotal` ist die aufgeschlagene Steuer. Ein Warenkorb kann beides mischen. Die Seite zeigt deshalb, was der Shop meldet:
Artikel mit aufgeschlagener Steuer tragen „zzgl. MwSt.“ am Einzelpreis (`total > subtotal`), unter der Zwischensumme steht die
aufgeschlagene Steuer (`taxExcludedTotal`). Nichts wird im Bundle gerechnet.

**Produktseite (#75, 2026-12-06):** Die Shop-API nennt an der Variante keine Steuer. Deshalb fragt `PriceBasisClient` das
Sylius-Bundle (`wsc_syliusbundle_suluintegration` #27, `GET /wsc/sulu/price-basis/{channel}/{productCode}`, signiert wie die
Übergabe) und bekommt je Variante `includedInPrice`. Nur ein ausdrückliches `false` setzt „zzgl. MwSt.“ hinter den Preis;
`true`, `null` und jede Störung lassen den Preis ohne Zusatz stehen — lieber nichts behaupten. Das Skript der Seite schaltet den
Zusatz mit der gewählten Ausführung um (`taxOnTop` je Variante im Datenblock). Die Antwort liegt 300 s im Zwischenspeicher,
ein Fehler 30 s; der Aufruf kann die Seite nie scheitern lassen. Im Testshop gemessen: Kappe (`other`, 20 %) zeigt den Zusatz,
T-Shirt (`clothing`, 7 %, enthalten) nicht.

**Zweiter Testkanal (2026-12-06):** Im Testshop (`sylius-shop`) gibt es neben `FASHION_WEB` (Steuersätze der Zone `US`, Kappen
aufgeschlagen) den Kanal `WEB_EUR` (EUR, Zone `WORLD`). Er hat Steuersätze `world_vat_19_*_gross` (19 %, im Preis enthalten,
für beide Kategorien) und den Gutschein `christmas`. Ergebnis im Brutto-Kanal: Der Endpunkt meldet `includedInPrice: true`
auch für die Kappe, die Produktseite zeigt keinen Zusatz (66,52 EUR), im Warenkorb gilt `unitPrice × Menge = subtotal =
total`, `taxExcludedTotal` ist 0, mit Gutschein „Sie sparen 148,31 EUR“ bei Zeilen 263,42 + 24,49 = Zwischensumme 287,91.
Der Kanal folgt dem Hostnamen der API-Adresse. Zum Prüfen im Sulu-Testprojekt: Hostnamen der beiden Kanäle in Sylius
tauschen, in `wsc_sulu_sylius_headless.yaml` den `channel_code` auf `WEB_EUR` setzen, danach den Pool
`wsc_sulu_sylius_headless.catalog` leeren (`bin/console cache:pool:clear`), sonst meldet der Schutz gegen fremde Kanäle
einen 503. Danach alles zurückstellen.

**Grenze (bewusst nicht gelöst):** Das Tracking-Feld `price` bleibt der Preis, den der Shop liefert, bei aufgeschlagener Steuer
also netto, während `value` im Warenkorb brutto ist. Anheben auf brutto hieße, im Bundle zu rechnen (`price × (1 + Satz)`); das
verbietet die Regel, dass Beträge nur vom Shop kommen. Auswertungen müssen die beiden Basen auseinanderhalten, bis der Shop selbst
einen Bruttopreis je Variante liefert.

**Befund zu Steuern (#75, früher):** Der Warenkorb zeigt brutto (5 Stück: 386,70 USD), die Sylius-Kasse rechnet für eine
**deutsche** Lieferadresse **ohne** Steuer (Bestellung: 324,56 USD). Die Dankeseite nennt, was Sylius speichert; der
Preis im Warenkorb ist eine Schätzung, bis die Lieferadresse feststeht. Die Hinweiszeile „Versand und Steuern werden
an der Kasse berechnet“ im Warenkorb deckt das ab, die Beträge im Tracking (`value` brutto) können aber von der
Bestellung abweichen.

## Varianten im Listing (#42)

**Entscheidung: ein gesammelter Aufruf je Listingseite, abschaltbar, Standard aus.**
`ProductRepository::findListingPage()` ruft zuerst `findAll()` und lädt danach die Varianten aller Produkte
der Seite über `/product-variants?product[0]=…&product[1]=…` (Verteilung über das Feld `product` jeder
Variante, Blättern über `nextPage`, höchstens fünf Seiten à 200).

**Warum so:**
- Die Shop-API nimmt mehrere Produkte als **Liste** (`product[]`, ODER) an, gemessen: 24 Produkte, 140 Varianten, ein Aufruf.
  Mit Komma statt Liste wird der Filter **stillschweigend übergangen** und es kommen alle Varianten des Shops zurück,
  deshalb prüft ein Test die Schreibweise.
- Standard aus, weil nicht jedes Template die Varianten braucht und es je Seite einen Aufruf kostet.
- Nur die Kategorieseite nutzt es. Suchindex, Sitemap und Admin rufen weiter `findAll()` auf und zahlen nichts.
  Der Produktlisten-Block liefert SmartContent-Daten und hat keine Produktobjekte; er ist bewusst nicht angebunden.
- Der Zwischenspeicher ist derselbe wie sonst (`CachedCatalogClient`, Schlüssel mit Channel, Sprache und Währung);
  ein eigener Cache für das Listing ist nicht nötig.

## Kategorie auf Variantenebene (#43)

**Entscheidung: alle Produkte der Kategorie holen, Varianten gesammelt nachladen, im Speicher sortieren und blättern.**
`VariantListingBuilder` holt die Produkte der Kategorie (Unterbaum eingeschlossen) in Seiten à 100, lädt ihre Varianten
über `ProductRepository::attachVariants()` (`product[]`, 40 Produkte je Aufruf, #42), macht daraus Kacheln und rechnet
Sortierung, Blättern und Trefferzahl auf dieser Liste.

**Warum so:**
- Die Shop-API hat keinen Kategoriefilter auf Varianten und sortiert nicht nach Variantenname oder -preis. Eine
  Seitenabfrage auf Variantenebene ist deshalb nicht möglich, ohne die Trefferzahl zu verfälschen.
- Die Obergrenze (300 Produkte) ersetzt eine halbe Antwort: Darüber gibt es `null`, der Controller zeigt die Hauptartikel
  und schreibt eine Warnung. Eine stillschweigend abgeschnittene Liste wäre ein falscher Katalog.
- Alle Abfragen laufen durch den Katalog-Zwischenspeicher; die zweite Ansicht derselben Kategorie (Seite 2, andere
  Sortierung) kostet keinen Shop-Aufruf.
- Der Schalter liegt am Taxon im Shop und kommt mit der Taxon-Antwort (`variantListing`), nicht in der Sulu-Konfiguration:
  Der Redakteur im Shop entscheidet je Kategorie, ohne Deployment.
- **SEO:** Die Kachel verlinkt auf die Produktseite mit `?option[…]=…`. Deren Canonical zeigt auf den Hauptartikel, die Sitemap
  kennt nur Hauptartikel. Damit stehen Listing, Canonical und Sitemap nicht im Widerspruch; für Suchmaschinen bleibt der
  Hauptartikel die Seite, die zählt.
- Tracking (`data-elb`) meldet auf den Kacheln den Hauptartikel; eine Variantenebene im Tracking ist nicht Teil dieses Issues.

## Preisfilter der Kategorieseite (#3)

Gegenstück zu `wsc_syliusbundle_suluintegration` #12 (`price[gte]`/`price[lte]` in Cent an `/products`).

**Entscheidungen (warum so):**
- **Der Filter wirkt in Sylius, nicht in Sulu.** Ein Schnitt in PHP hiesse den Katalog zu laden und stimmte weder bei Trefferzahl
  noch bei Seitenzahl. Ausnahme ist die Variantenebene: Dort liegt ohnehin die ganze Kategorie im Speicher (#43), und der Bereich
  muss für den Preis der **Variante** gelten. Ginge er an die API, fielen Produkte weg, deren Standardvariante ausserhalb
  liegt, andere Varianten aber nicht. Deshalb bekommt die API dort keinen Preis (`apiParameters(…, false)`).
- **Erkennung statt Annahme:** `ProductRepository::supportsPriceFilter()` liest `hydra:search`. Ein Shop ohne Filter bekäme den
  Parameter und zeigte still alle Produkte; ein Fehler der API zählt als „nicht unterstützt", die Seite läuft ohne Feld weiter.
- **Einheit:** Adresse und Formular tragen Währungseinheiten, `ListingQuery` und API Cent. `PriceInput` rechnet mit Zeichenketten,
  nie mit Kommazahlen (`19.99` ergibt immer `1999`).
- **Cache:** Der Bereich steht in der Abfrage und damit im Schlüssel des Katalog-Zwischenspeichers; zwei Bereiche teilen keine Antwort.
- **Robots:** `isNarrowed()` schliesst den Bereich ein, die Ansicht ist `noindex,follow`; Canonical und Hreflang zeigen auf die ungefilterte Kategorie.

**Geprüft (2026-12-22, `sulu-vorlage-shop` gegen `sylius-shop-23`):** `/k/t-shirts` 23 Produkte; 20 bis 40 → 5, 20 bis 50 → 7,
ab 9999 → 0 mit Hinweis; jeweils gleich der Zahl direkt an der Shop-API. „50 bis 20" wird zu 20 bis 50. Im Chrome: Felder, Wert in
der Adresse, „Preis zurücksetzen". Nicht live geprüft: Variantenebene (keine Kategorie im Demo hat den Schalter, Tests decken sie ab) und
ein Shop ohne Filter (Test `testWithoutThePriceFilterOfTheShopNeitherTheFormNorTheParameterAppears`).

## Produktlisten-Block: Unterkategorien (#4)

Der Kategoriefilter der Shop-API (`productTaxons.taxon.code`) arbeitet auf dem **Baum**: Wer im Block „T-Shirts“
wählt, bekommt auch die Produkte aus „Men“ und „Women“. Gemessen am Testshop (2026-09-15): `Stellar_Drift_T_Shirt` hängt
nur an `mens_t_shirts` und wird von `t_shirts` trotzdem gefunden; die vier Wurzelkategorien ergeben zusammen genau den Katalog.

**Entscheidung:** So lassen und im Admin benennen (Hinweistext am Feld „Kategorie und Umfang“). Ein Schalter „ohne
Unterkategorien“ wäre nur durch nachträgliches Filtern auf `mainTaxon` möglich; damit passten Trefferzahl und Limit des
Blocks nicht mehr zusammen. Ein eigener Filter im Sylius-Bundle wäre für den Randfall unverhältnismäßig. `includeSubFolders`
von Sulus Smart-Content bleibt unbeachtet, weil es nur das Gegenteil versprechen könnte.

## Zuletzt angesehen (#45, #46)

**Entscheidung: Verlauf nur im Browser; mit Einwilligung (`comfort`) dauerhaft, sonst nur im Tab.**

**Warum im Browser und nicht in der Sitzung oder einem Cookie:** Eine Sulu-Sitzung auf Produktseiten würde das
HTTP-Caching dieser Seiten abschalten (`CatalogPageCacheListener` gibt nur Antworten ohne Sitzung und Cookie frei, #28).
Ein Server-Cookie hätte denselben Effekt. Im Browser bleibt die Seite für alle gleich und cachebar; der Server sieht den
Verlauf nur als Codes in einem Abruf, der nie zwischengespeichert wird.

**Warum diese Einwilligungsstufe:** Ein Merken über Besuche hinweg ist eine Komfortfunktion (`comfort`), keine
Notwendigkeit; dafür braucht es die Einwilligung. Innerhalb eines Tabs ist es technisch ein reiner Zustand der gerade
bedienten Seite (`sessionStorage`, endet mit dem Tab, wird nie gesendet). Das Bundle trifft hier **keine Rechtsaussage**:
Ob das Merken im Tab ohne Einwilligung für einen konkreten Einsatz trägt, entscheidet der Betreiber; es lässt sich mit
`recently_viewed.enabled: false` ganz abschalten.

**Verhalten bei Wechsel der Einwilligung:** Erteilt → der Tab-Verlauf wird in den dauerhaften übernommen und zusammengeführt.
Abgelehnt oder widerrufen → der dauerhafte Verlauf wird gelöscht. Solange noch niemand entschieden hat (Banner nicht
geladen), wird nichts gelöscht — sonst ginge der Verlauf wiederkehrender Besucher beim Laden verloren.

**Stolperfallen, am laufenden System gefunden:**
- Das Consent-Skript ist `defer` und läuft erst nach dem Dokument; das Skript hier startet deshalb erst bei
  `DOMContentLoaded`. Vorher sah jede Seite „keine Einwilligung" und schrieb in den Tab-Speicher.
- Der Baustein steht meist unterhalb des Skripts; auch er ist erst nach `DOMContentLoaded` im Dokument.
- Die Shop-API ignoriert einen Filter `code`/`code[]` auf `/products` **stillschweigend** (liefert alle 88 Produkte).
  Der Abrufpunkt holt die Produkte deshalb einzeln über `products/{code}` (Katalog-Cache, höchstens 24).
- Sulu und Entwicklungsleisten legen einen HTML-Rahmen um Antworten; das Skript übernimmt nur das Fragment-Element.

**Abrufpunkt** (`/_wsc/recently-viewed`, öffentlich): prüft Webspace und Sprache, nimmt höchstens 24 Codes aus
`[A-Za-z0-9_.-]` (alles andere wird übergangen), antwortet 204 ohne Treffer, 503 bei Shop-Störung, immer
`private, no-store`.

## Aktuelle Bestellungen (#47)

**Entscheidung: Sulu ruft Sylius serverseitig und signiert ab; der Browser spricht nur mit Sulu.** Der Browser bekommt ein
fertiges, maskiertes HTML-Fragment von `/_wsc/live-orders`, keine Rohdaten. So steht der Shop-Endpunkt nie offen im
Netz, und die Bestelltabelle wird höchstens alle `cache_ttl` Sekunden berührt, egal wie viele Besucher kommen
(Cache in Sulu; zusätzlich im Shop, #17).

**Entscheidung: Anonymisierung zweifach.** Der Shop liefert nur fünf Werte (#17); `LiveOrder` übernimmt nur diese und
verwirft alles Weitere. Selbst ein künftig geschwätzigerer Shop-Endpunkt könnte so nichts in die Seite tragen.

**Warum ein Fehler kurz gemerkt wird (30 s):** Sonst würde ein gestörter Shop bei jedem Seitenaufruf neu abgefragt und
jeder Aufruf bis zum Timeout warten. Das Widget ist Zierde; es bleibt dann einfach leer.

**Warum das Fragment `public` cachefähig ist:** Es enthält nichts über den Besucher, ändert sich nur alle paar Minuten
und gehört deshalb nicht zu den Antworten, die nach #28 nie freigegeben werden dürfen. Der Testmodus ist davon ausgenommen.

**Warum Warenkorb und Kasse über eine Markierung ausgeschlossen werden:** Das Widget steht meist im Layout des Themes,
das die Seitenvorlagen des Bundles nicht kennt. Die Seiten tragen deshalb `data-wsc-no-live-orders`, das Skript
respektiert es. Weitere Seiten über `exclude_paths` (Teil des Pfades, serverseitig).

**Der Schliessen-Zustand** (`sessionStorage`, nur diesen Tab) ist eine reine Bedienungs-Einstellung, nichts über den
Besucher und nichts zum Server; er braucht deshalb keine Einwilligung.

