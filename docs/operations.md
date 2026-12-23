# Betrieb und Fehlersuche

Für alle, die das Bundle im laufenden Betrieb verantworten. Die Einrichtung steht in
[`setup.md`](setup.md), die Begründungen in [`architecture.md`](architecture.md), die
Konfigurationsschlüssel im [`README`](../README.md#konfiguration).

---

## 1. Was beim Betrieb zu wissen ist

- Der Shop ist eine **fremde Gegenstelle**. Sulu hält keine Produktdaten, nur Referenzen
  (Code oder ID); alles andere kommt zur Laufzeit aus der Shop-API und aus einem
  Zwischenspeicher.
- Der **Warenkorb liegt in Sylius**. Sulu merkt sich nur den Token in der Sitzung.
- **Checkout, Zahlung und Bestellung** laufen in der Sylius-Storefront. Fällt Sylius aus,
  lässt sich nichts mehr kaufen, die redaktionellen Seiten laufen weiter.

## 2. Zugangsdaten und Umgebungsvariablen

Nie im Repository, immer als Umgebungsvariable.

| Variable | Zweck | Ohne Wert |
|---|---|---|
| `SYLIUS_API_BASE_URL` | Basis-Adresse der Shop-API des Haupt-Channels | Bundle startet nicht |
| `WSC_SULU_SHARED_SECRET` | Gemeinsames Geheimnis mit dem Sylius-Bundle, mind. 32 Zeichen | Warenkorbseite zeigt keine Schaltfläche zur Kasse |
| `WSC_SEARCH_URL` | Adresse von OpenSearch | Suche nicht eingerichtet, Katalog läuft |
| `WSC_SEARCH_WEBHOOK_SECRET` | Signatur der Änderungsmeldungen des Shops | Empfang der Meldungen aus |

Das Geheimnis zur Übergabe muss auf **beiden** Seiten denselben Wert haben. Wird es
getauscht, sind kurzzeitig Übergaben an die Kasse nicht möglich.

## 3. Verhalten bei Ausfall des Shops

Verbindlich so, siehe auch [`README`](../README.md#wenn-der-shop-nicht-antwortet):

| Bereich | Antwort bei Ausfall |
|---|---|
| Produkt- und Kategorieseiten | `503` mit `Retry-After: 120`, eigene Fehlerseite |
| Redaktionelle Seiten | normal (`200`) |
| Produktlisten-Blöcke | Satz „Die Produkte lassen sich gerade nicht laden" |
| Suche | läuft weiter (liest den eigenen Index) |
| Warenkorb | Meldung, kein Absturz; Mini-Warenkorb antwortet `503` ohne Zahlen |

**Keine veralteten Preise:** Ein Katalog-Eintrag wird nur innerhalb seiner Lebensdauer
(`cache.catalog_ttl`, Standard 3600 s) geliefert, danach gibt es eine Störungsmeldung statt
eines unbestätigten Preises. `cache.stale_on_error` bleibt `false`.

**Ein `503` wird nie zwischengespeichert.** Nach dem Ende der Störung antworten die Seiten
ohne weiteren Eingriff wieder.

Nachstellen: [`setup.md` §6b](setup.md).

## 4. Befehle

Im Sulu-Projekt, mit `bin/console`:

| Befehl | Wirkung |
|---|---|
| `wsc:sylius:cache:clear` | leert **nur** den Katalog-Zwischenspeicher dieses Bundles |
| `wsc:sylius:search:index-create` | legt die Suchindizes an, Aliase zeigen darauf |
| `wsc:sylius:search:reindex` | baut die Indizes neu auf und schaltet sie nach dem Füllen scharf |

Beide Suchbefehle nehmen `--webspace`, `--locale` und `--keep-old`.

**Wann den Katalog-Cache leeren:** nach Änderungen im Shop, die nicht bis zum Ablauf der
Lebensdauer warten können (Preise, Lieferländer eines Channels, Channel-Zuordnung). Das
allgemeine `cache:clear` reicht dafür **nicht**.

**Nach einem Deployment:** Migrationen ausführen, `cache:clear`, bei geänderten Content-Types
oder Admin-Dateien den Admin-Build erneuern (`bin/adminconsole sulu:build`).

## 5. Protokoll

Alle Einträge stehen im Kanal **`wsc_sylius`**.

| Ereignis | Stufe | Im Betrieb sichtbar |
|---|---|---|
| Shop antwortet mit Status ≥ 500 oder gar nicht | Fehler | ja |
| Aufruf langsamer als `api.slow_call_ms` (Standard 1000) | Warnung | ja |
| jeder Aufruf, Cache-Treffer und -Fehlgriff | Debug | nur mit `api.debug: true` |

`api.debug` im Betrieb **aus** lassen, es schreibt eine Zeile je Aufruf. Zum Aufspüren eines
hängenden Shops genügt die Schwelle für langsame Aufrufe.

**Nie im Protokoll:** Warenkorb-Token (Pfad wird zu `orders/{token}`), Query-Strings,
Kopfzeilen, Bodies, Zugangsdaten. Das gilt mit und ohne Debug. Tauchen Token doch auf, ist
das ein Fehler: im Protokoll des Frameworks (`http_client`-Kanal) nachsehen, nicht nur im
Kanal `wsc_sylius`.

## 6. HTTP-Cache

| Antwort | `Cache-Control` |
|---|---|
| Produkt- und Kategorieseite (200) | `public, max-age=0, s-maxage=<page_ttl>` (Standard 300 s; `0` = nicht freigeben) |
| Warenkorb, Aktionen, Mini-Warenkorb | `private, no-store, must-revalidate` |
| Suche, Sofortsuche | privat |
| `301`, `404`, `503` | nicht freigegeben |

Hinter Varnish oder einem anderen Seiten-Cache dürfen Warenkorb, Suche und die Dankeseite
**nie** freigegeben werden. Das Bundle sendet dafür die richtigen Köpfe, ein Cache davor darf
sie nicht überschreiben. Ob das mit dem `prod`-Kernel und einem echten Cache so ankommt, ist
noch nicht abgenommen (Issue #85).

## 7. Typische Fehlerbilder

| Beobachtung | Ursache | Abhilfe |
|---|---|---|
| Jede Produktseite `503` | Shop nicht erreichbar oder falsche `SYLIUS_API_BASE_URL` | Adresse prüfen, Protokoll `wsc_sylius`; ein Fehlschlag beim Channel-Abruf zählt immer als Ausfall |
| Falscher Preis oder falsche Währung | falscher Channel: er folgt dem **Hostnamen** der Basis-Adresse, nicht der Konfiguration | `channels.<webspace>.channel_code` und Host der Basis-Adresse prüfen |
| Änderung im Shop erscheint nicht | Katalog-Cache | `wsc:sylius:cache:clear` |
| Lieferländer-Hinweis veraltet | Länderliste liegt im Katalog-Cache | `wsc:sylius:cache:clear` |
| Neue Seitenvorlage greift nicht | Eintrag im Webspace fehlt, **ohne Meldung** | `<templates>` der Webspace-XML prüfen |
| Keine Schaltfläche „Weiter zur Kasse" | `handover.shared_secret` fehlt oder zu kurz | Wert auf beiden Seiten setzen |
| Kasse zeigt leeren Warenkorb | Übergabe-Endpunkt im Sylius-Bundle fehlt oder Geheimnis verschieden | Sylius-Bundle installiert? Geheimnisse gleich? |
| Suche liefert nichts | Index leer oder `WSC_SEARCH_URL` fehlt | `wsc:sylius:search:reindex` |
| Suche zeigt `/search` nicht | Adresse ist von einer Theme-Seite belegt | Suche liegt unter `/shop-search` |
| Alte Produktadresse `404` nach Slug-Änderung im Shop | Die Adresse wurde vorher nie ausgeliefert, also fehlt sie in Sulus Route-Tabelle; Sylius führt keine Slug-Historie | nicht nachträglich lösbar; Weiterleitungen entstehen nur für ausgelieferte Adressen (`architecture.md`, Routing) |
| Tracking-Attribute fehlen | `wsc_sulubundle_walkeros` nicht installiert oder für den Webspace aus | Bundle und Webspace-Einstellung prüfen; ohne das Bundle bleibt die Ausgabe leer, das ist gewollt |
| Widget „aktuelle Bestellungen" erscheint nie | Route `/_wsc/live-orders` nicht eingehängt, Geheimnis fehlt/zu kurz, `live_orders.enabled: false`, Seite in `exclude_paths`, Shop hat noch keine Bestellungen oder ist gestört (30 s gemerkt), Sylius-Bundle ohne #17 | Protokoll `wsc_sylius` (Fehler „Live orders: …"), `demo: true` zum Prüfen der Strecke ohne Shop |
| Zuletzt angesehen erscheint nie | Route `/_wsc/recently-viewed` nicht eingehängt (dann ist die Funktion aus, ohne Meldung) oder `recently_viewed.enabled: false` | `config/routes/wsc_recently_viewed.yaml` anlegen, siehe README |
| Artikel landen im Warenkorb, beim nächsten Abruf fehlt er; die Shop-API antwortet mit einer nginx-Seite `403` | Der Warenkorb-Token endet auf `~`, und der Webserver vor dem Shop verbietet Pfade, die auf `~` enden (Schutz vor Editor-Sicherungsdateien, so im DDEV-nginx) | Ausnahme für `/api/v2/shop/orders/` im Webserver des **Shops** (siehe `docs/setup.md` im Sylius-Bundle); das Bundle ersetzt solche Warenkörbe beim Anlegen und behandelt eine 403 als verlorenen Warenkorb |
| Warenkorbbeträge weichen von der Bestellung ab | Steuer hängt an der Lieferadresse, im Warenkorb ist sie noch geschätzt (Issue #75) | kein Fehler; Betrag der Bestellung ist maßgeblich |

## 8. Für das Theme: überschreibbare Vorlagen

Überschrieben wird im Projekt unter
`templates/bundles/WSCSuluSyliusHeadlessBundle/`, mit gleichem Pfad wie im Bundle. Standard
Symfony/Twig-Vererbung, kein Sonderweg. Alle Seitenvorlagen erben von
`@WSCSuluSyliusHeadless/layout.html.twig`.

| Vorlage | Zweck |
|---|---|
| `layout.html.twig` | Grundgerüst; setzt die Tracking-Attribute am `<body>` |
| `pages/product.html.twig` | Produktseite |
| `pages/category.html.twig` | Kategorieseite mit Liste und Blätterung |
| `pages/search.html.twig` | Suchseite |
| `pages/cart.html.twig` | Warenkorbseite |
| `pages/order_complete.html.twig` | Dankeseite nach dem Checkout |
| `cart/_content.html.twig` | Positionen, Gutschein, Summen (wird per Fragment ausgetauscht) |
| `cart/_delivery_notice.html.twig` | Hinweis zu Lieferländern |
| `cart/_script.html.twig` | JavaScript des Warenkorbs |
| `cart/mini.html.twig`, `cart/_mini_content.html.twig` | Mini-Warenkorb |
| `search/form.html.twig`, `search/overlay.html.twig` | Suchfeld und Sofortsuche |
| `switcher/switcher.html.twig` | Länder- und Sprachwahl |
| `blocks/wsc_sylius_product_list.html.twig` | Produktlisten-Block |
| `blocks/wsc_sylius_live_orders.html.twig`, `live_orders/widget.html.twig`, `live_orders/_items.html.twig` | Widget aktuelle Bestellungen (Block, Rahmen, Texte) |
| `blocks/wsc_sylius_recently_viewed.html.twig`, `recently/widget.html.twig`, `recently/_items.html.twig` | Zuletzt angesehen (Baustein, Rahmen, Kacheln) |

Beim Überschreiben **erhalten bleiben müssen**:

- die `data-wsc-sylius-*`-Attribute am Warenkorb: das mitgelieferte Skript findet seine Elemente
  darüber (`cart/_script.html.twig`),
- die `data-elb*`-Attribute, wenn Tracking gewünscht ist,
- in `{% block meta %}` der Seiten: **überschreiben, nicht ergänzen**, sonst erscheinen
  Canonical, Robots und hreflang doppelt.

## 9. Prüfen nach einer Änderung

Das Skript `tools/verify-ddev.sh` spielt den Weg vom Katalog bis zur Kassenübergabe durch
(HTTP, ohne Browser) und ist als Vorlage für eine Abnahme gedacht. Es liegt nicht im
Release-Paket. Aufruf und Voraussetzungen: [`setup.md` §7](setup.md).
