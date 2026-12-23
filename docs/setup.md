# Setup: lokale Entwicklungsumgebung

Die Entwicklung braucht **zwei** DDEV-Projekte, die sich gegenseitig über HTTP erreichen:
vorne die Sulu-Website mit diesem Bundle, hinten der Sylius-Shop mit der Shop-API.
Erst beide zusammen bilden die komplette Strecke bis in den Checkout ab.

> **Stand:** Der Sylius-Shop läuft (Issue #2), das Sulu-Projekt existiert bereits.
> Offen ist die Zuordnung Webspace → Channel (#12) und die Einbindung des Bundles per
> Path-Repository (#3).

```
~/Entwicklungsumgebung/
├── ddev/
│   ├── sulu-bundles/     ← Sulu-Website: Testumgebung für dieses und alle weiteren WSC-Sulu-Bundles
│   └── sylius-shop/      ← Sylius-Shop: Shop-API, Storefront, Checkout
└── Forgejo/
    ├── Sulu-Bundles/wsc_sulubundle_syliusheadless   ← Quellcode dieses Bundles
    └── Sylius-Bundles/wsc_syliusbundle_suluintegration
```

**Grundregel:** Quellcode wird ausschliesslich unter `~/Entwicklungsumgebung/Forgejo/`
bearbeitet. In den DDEV-Verzeichnissen wird **nie** editiert — sie dienen nur zum Testen.

---

## 1. Sylius-Shop (`sylius-shop`)

**Läuft:** https://sylius-shop.ddev.site — Sylius **v2.2.9**, Storefront, Admin und
Shop-API erreichbar.

| | |
|---|---|
| URL | https://sylius-shop.ddev.site |
| Admin | https://sylius-shop.ddev.site/admin/login |
| Shop-API | https://sylius-shop.ddev.site/api/v2/shop |
| Admin-Benutzer | `sylius` / `sylius@example.com` (aus den Beispieldaten) |
| Channel | `FASHION_WEB`, Hostname `sylius-shop.ddev.site`, USD, `en_US` + `de_DE` |
| Bestand | 87 Produkte, 537 Varianten, 11 Taxons, 8 Locales, 20 Länder |

Passwörter stehen bewusst **nicht** in diesem Repository. Ist das Kennwort des
Admin-Benutzers unbekannt, wird es neu gesetzt:

```bash
ddev exec bin/console sylius:admin-user:change-password
```

### Deutsch am Channel freigeben (Pflicht für die Sprachtests)

Die Beispieldaten bringen alle Übersetzungen mit — 11 Taxons in acht Sprachen, Deutsch
eingeschlossen. Ausgeliefert werden sie trotzdem nicht: `sylius_channel_locales` führt nach
der Installation für jeden Channel nur `en_US`. Die API antwortet dann unabhängig von der
angefragten Sprache englisch, **ohne Fehlermeldung**. Wer das nicht weiss, sucht den Fehler
im eigenen Code.

Deshalb einmalig `de_DE` für `FASHION_WEB` freigeben:

```bash
ddev mysql -e "insert into sylius_channel_locales (channel_id, locale_id)
  select c.id, l.id from sylius_channel c, sylius_locale l
  where c.code='FASHION_WEB' and l.code='de_DE'
  and not exists (select 1 from sylius_channel_locales x
                  where x.channel_id=c.id and x.locale_id=l.id);"
ddev exec bin/console cache:clear
```

Probe — die beiden Aufrufe müssen **verschiedene** Namen liefern:

```bash
curl -sk https://sylius-shop.ddev.site/api/v2/shop/taxons/dresses -H 'Accept-Language: en_US'
curl -sk https://sylius-shop.ddev.site/api/v2/shop/taxons/dresses -H 'Accept-Language: de_DE'
```

Zwei Punkte, an denen man sonst hängenbleibt:

- Bei Taxons zählt **nur der Header**. `?localeCode=de_DE` wird an diesem Endpunkt
  stillschweigend übergangen (bei Produkten wirken beide Wege).
- **Produktnamen taugen nicht als Probe.** Die Fixtures vergeben in allen acht Sprachen
  denselben Produktnamen; sichtbar wird der Wechsel nur an den Taxons.

Ohne diesen Schritt überspringt der Smoke-Test die Sprachprüfung nicht, sondern schlägt
fehl — absichtlich, denn eine einsprachige Testumgebung würde die Sprachumschaltung
lautlos als „funktioniert" durchgehen lassen.

### So wurde der Shop aufgesetzt

```bash
mkdir -p ~/Entwicklungsumgebung/ddev/sylius-shop
cd ~/Entwicklungsumgebung/ddev/sylius-shop

ddev config \
  --project-type=symfony \
  --php-version=8.4 \
  --database=mariadb:11.8 \
  --project-name=sylius-shop
ddev start

ddev composer create-project sylius/sylius-standard
ddev exec bin/console sylius:install -n
ddev exec bin/console sylius:fixtures:load default -n   # Beispieldaten
ddev exec yarn install && ddev exec yarn build          # Assets für Admin und Storefront
```

Später nimmt dieses Projekt auch die Sylius-seitigen Bundles auf
(`wsc_syliusbundle_suluintegration`, `katalogtools`, `mengenzuschlag`).

### Stolperfallen beim Aufsetzen

Drei Dinge, die real aufgetreten sind — sie kosten sonst jeweils eine Fehlersuche:

1. **`sylius:install -n` lädt keine Beispieldaten.** Die nicht-interaktive Installation
   überspringt die Rückfrage und legt einen leeren Shop an (0 Produkte, 0 Taxons).
   Die Fixtures müssen mit `sylius:fixtures:load default -n` nachgeladen werden.
2. **Der Channel wird über den Hostnamen aufgelöst.** Die Fixtures setzen `FASHION_WEB`
   auf `localhost`. Passt kein Channel zum aufgerufenen Host, antwortet die Shop-API mit
   `500 Expected the key "sylius_api_channel" to exist.` — auffällig dabei: `/products`
   liefert trotzdem `200`, erst `/taxons` und alle Warenkorb-Aufrufe scheitern. Fix:
   ```bash
   ddev mysql -e "update sylius_channel set hostname='sylius-shop.ddev.site' where code='FASHION_WEB';"
   ddev exec bin/console cache:clear
   ```
   Für das Bundle heisst das: Jede Domain, unter der der Shop erreichbar sein soll, muss
   einem Channel zugeordnet sein — das betrifft später auch den Domain-Switcher (#32).
3. **`composer create-project` baut die Assets nicht.** Ohne `yarn install && yarn build`
   fehlt `public/build/admin/entrypoints.json`, und Admin wie Storefront antworten mit
   `500`. Die Shop-API ist davon **nicht** betroffen — sie funktioniert auch ohne Assets,
   was den Fehler leicht übersehen lässt, wenn man nur gegen die API entwickelt.

## 2. Sulu-Website (`sulu-bundles`)

Sammel-Testumgebung für **alle** WSC-Sulu-Bundles, nicht nur für dieses. So lässt sich ihr
Zusammenspiel real prüfen — etwa, ob die Shop-Events dieses Bundles nach Einwilligung
(`wsc_sulubundle_orestbidacookieconsent`) über `wsc_sulubundle_walkeros` im Collector ankommen (#68).

```bash
mkdir -p ~/Entwicklungsumgebung/ddev/sulu-bundles
cd ~/Entwicklungsumgebung/ddev/sulu-bundles

ddev config \
  --project-type=symfony \
  --php-version=8.4 \
  --database=mariadb:11.8 \
  --project-name=sulu-bundles

ddev start
ddev composer create-project sulu/skeleton
ddev exec bin/adminconsole sulu:build dev
```

**Läuft:** https://sulu-bundles.ddev.site — Sulu **~3.0.6**, ein Webspace
(`config/webspaces/website.xml`, derzeit nur die Sprache `en`). Das
Tailwind-Theme-Bundle ist dort bereits per Path-Repository unter `./packages/`
eingebunden — dasselbe Muster gilt für dieses Bundle (siehe Abschnitt 3).

| | |
|---|---|
| Website | https://sulu-bundles.ddev.site |
| Admin | https://sulu-bundles.ddev.site/admin |
| Admin-Benutzer | `admin` / `admin@example.com` (von `sulu:build dev` erzeugt) |
| Webspace | `website`, Sprache `en` |

Passwörter stehen bewusst **nicht** in diesem Repository. Ist das Kennwort unbekannt,
wird der Benutzer neu angelegt:

```bash
ddev exec bin/adminconsole sulu:security:user:create
```

### Datenbank aufbauen

`sulu:build dev` legt Schema, PHPCR-Repository, Rollen, Webspace-Knoten und den
Admin-Benutzer an. Danach hat die Datenbank rund 94 Tabellen:

```bash
ddev exec bin/adminconsole sulu:build dev
```

### Stolperfalle: leere Datenbank

Ist das Schema nicht aufgebaut, meldet die Website:

```
SQLSTATE[42S02]: Base table or view not found: 1146 Table 'db.ro_routes' doesn't exist
```

`ro_routes` gehört zum `sulu/route-bundle`. Die Meldung nennt nur diese eine Tabelle,
tatsächlich fehlt aber das **gesamte** Schema — vor dem Suchen nach einem Routing-Problem
also erst zählen:

```bash
ddev mysql -N -e "select count(*) from information_schema.tables where table_schema='db';"
```

Kommt `0` zurück, ist nichts kaputt, sondern nur nie gebaut worden: `sulu:build dev`
ausführen. Zu beachten: Bei einer **gefüllten** Datenbank ist `sulu:build` nicht harmlos —
vorher `ddev snapshot` anlegen.

Ein weiterer Punkt, der wie ein Fehler aussieht und keiner ist: `/admin/login` liefert
`404`. Sulu 3 hat keine eigene Login-Route, der Login läuft in der Admin-SPA unter
`/admin`.

### Stolperfalle: Nach `composer update` von Sulu den Admin-Build erneuern

Die Admin-Oberfläche ist gebautes JavaScript unter `public/build/admin/`. Ein
`composer update` aktualisiert nur die PHP-Seite — das JavaScript bleibt auf dem Stand des
letzten Builds. Laufen beide auseinander, rendert ein Formularfeld, das die neue
PHP-Version kennt, gegen eine Feldregistrierung, die es noch nicht kennt:

```
Error while rendering field!
Name: twoFactor/method
Exception: There is no field with key "two_factor" registered. Registered keys: …
```

Real aufgetreten nach dem Sprung auf Sulu 3.0.9: Das aktuelle
`SecurityBundle/Resources/config/forms/profile_details.xml` bringt das Feld
`twoFactor/method` mit, `fieldRegistry.add('two_factor', …)` steckte aber nur in der neuen
JS-Quelle. Die Nachbarfelder aus derselben Datei (`permissions`, `role_assignments`,
`role_permissions`) standen in der Liste der registrierten Schlüssel — das ist das
verlässliche Erkennungszeichen für einen veralteten Build und nicht für ein fehlendes
Bundle.

**Wichtig:** `npm install` allein genügt nicht. Die Sulu-JS-Quellen liegen als
`file:`-Abhängigkeiten in `assets/admin/package.json` und werden nach
`assets/admin/node_modules/sulu-*` **kopiert**. npm hält diese Kopien für aktuell und
lässt sie unangetastet — sie müssen vorher weg:

```bash
ddev exec sh -c 'cd assets/admin && rm -rf node_modules/sulu-* && npm install'
ddev exec sh -c 'cd assets/admin && npm run build'
ddev exec bin/console cache:clear
```

Danach im Browser hart neu laden (`Strg+Shift+R`) — der Dateiname des Builds enthält einen
Hash, der alte hängt sonst im Browser-Cache.

Prüfen lässt sich der Stand ohne Browser:

```bash
grep -c two_factor assets/admin/node_modules/sulu-security-bundle/index.js   # Quelle
grep -o '\.add("two_factor"' public/build/admin/main.*.js                    # Build
```

### Stolperfalle: Admin weiss oder Felder fehlen nach dem Theme-Build und -Update

Zwei Ausprägungen desselben Musters, beide real aufgetreten (2026-11-15):

- **Admin zeigt nur eine weisse Seite** (`/admin/` lädt `/main.js` aus dem Web-Root und
  bekommt 404). Das Verzeichnis `public/build/admin` fehlt. Es verschwand zeitgleich mit
  dem Tailwind-Build des Themes; vermutlich leert dieser den Ausgabeordner `public/build`
  (nicht belegt, nur der zeitliche Zusammenhang). `bin/adminconsole sulu:build dev` hilft
  **nicht**, es richtet nur die Datenbank-Ziele ein. Wiederherstellen:

  ```bash
  ddev exec sh -c 'cd assets/admin && npm run build'
  ddev exec bin/console cache:clear
  ```

  Wer das Theme neu baut, baut danach den Admin neu.

- **„There is no field with key `iw_theme_…` registered"** im Block-Formular, nachdem das
  Tailwind-Theme-Bundle aktualisiert wurde. Die neue Fassung bringt neue Admin-Felder mit
  (`iw_theme_icon_picker`, `iw_theme_title_editor` u. a.), im Build steckt aber noch die
  Kopie des Bundles unter `assets/admin/node_modules/sulu-itech-world-sulu-tailwind-theme-bundle`
  — dieselbe `file:`-Falle wie oben bei den Sulu-Paketen. Die Kopie erneuern:

  ```bash
  ddev exec sh -c 'cd assets/admin && rm -rf node_modules/sulu-itech-world-sulu-tailwind-theme-bundle && npm install'
  ddev exec sh -c 'cd assets/admin && npm run build'
  ddev exec bin/console cache:clear
  ```

  `package.json` bleibt dabei unverändert.

In beiden Fällen die Admin-Seite danach **wirklich neu laden**: Ein Wechsel nur des
Adress-Hashs lädt nichts neu, und der Browser hält sonst den alten Build
(`main.<hash>.js`) im Cache. Erkennbar am Hash im Skript-Tag der Seite gegenüber dem
Dateinamen in `public/build/admin/`.

### Stolperfalle: `routing.controllers` überschreibt präfixierte Vendor-Routen

Betrifft das MCP-Bundle (`sulu/mcp-bundle`), gilt aber für **jedes** Bundle, dessen
Controller ihre Routen per `#[Route]`-Attribut mitbringen und im Projekt unter einem
Präfix eingehängt werden.

`config/routes.yaml` des Skeletons enthält:

```yaml
controllers:
    resource: routing.controllers
```

Der `AttributeServicesLoader` (`symfony/routing`) liest damit die `#[Route]`-Attribute
**aller** als Controller getaggten Klassen — auch die aus `vendor/` — und zwar **ohne
Präfix**. Bei gleichem Routennamen gewinnt die zuletzt geladene Definition, und
`SuluKernel::configureRoutes` liest in dieser Reihenfolge:

```php
$this->import($routes, $confDir, '/{routes}/*');   // config/routes/*.yaml
$this->import($routes, $confDir, '/{routes}');     // config/routes.yaml
$this->import($routes, $confDir, '/{routes}_' . $this->context);
```

Ein Import mit `prefix: /admin`, der in `config/routes/` liegt, wird also von der
unpräfixierten Attribut-Variante aus `config/routes.yaml` überschrieben. Beim MCP-Bundle
landete der Zustimmungsdialog dadurch auf `/mcp/consent/{requestId}` statt
`/admin/mcp/consent/{requestId}`, fiel aus der Firewall `^/admin(\/|$)`, lief im
Website-Kernel ohne angemeldeten Benutzer und fand die Autorisierungsanfrage nicht mehr in
der Session. Sichtbar wurde das nur als Meldung der Admin-Oberfläche:

> Die Autorisierungsanfrage konnte nicht geladen werden. Bitte starten Sie die Verbindung
> erneut.

Auffällig: `authorize` und `token` behielten ihr Präfix, weil sie in `routing_admin.yaml`
als reine Pfad-Einträge stehen und nicht per Attribut geladen werden. Trifft ein Teil der
Routen eines Bundles das Präfix und ein anderer nicht, ist das genau dieser Effekt.

**Lösung:** Den Import in `config/routes.yaml` **unterhalb** von `controllers:` setzen,
nicht in `config/routes/`. Dann kommt die präfixierte Definition zuletzt und gewinnt. Sie
muss in *jedem* Kontext geladen werden — die Discovery-Dokumente laufen im Website-Kernel
und erzeugen die OAuth-URLs aus dem Router; eine Aufteilung in `routes_admin.yaml` /
`routes_website.yaml` quittiert das Website-Kernel mit `RouteNotFoundException`.

```bash
ddev exec bin/adminconsole debug:router | grep mcp
ddev exec bin/console debug:router | grep mcp
```

Beide Ausgaben müssen identisch sein und alle MCP-Routen unter `/admin/mcp/…` zeigen; nur
die beiden `/.well-known/…`-Routen stehen bewusst unpräfixiert.

---

## 3. Bundle einbinden (Path-Repository)

Der Quellcode bleibt unter `~/Entwicklungsumgebung/Forgejo/`, im DDEV-Projekt liegt eine
Spiegelung unter `packages/` — dasselbe Muster, nach dem dort auch das Tailwind-Theme-Bundle
eingebunden ist. Ein Path-Repository direkt auf das Forgejo-Verzeichnis funktioniert
**nicht**: DDEV mountet nur das Projektverzeichnis, ausserhalb davon ist der Pfad im
Container nicht auflösbar.

### Spiegeln

```bash
rsync -a --delete \
  --exclude .git --exclude vendor --exclude node_modules --exclude .idea \
  ~/Entwicklungsumgebung/Forgejo/Sulu-Bundles/wsc_sulubundle_syliusheadless/ \
  ~/Entwicklungsumgebung/ddev/sulu-bundles/packages/wsc_sulubundle_syliusheadless/
```

Nach jeder Änderung am Quellcode erneut ausführen. Editiert wird ausschliesslich im
Forgejo-Verzeichnis.

### Einbinden

In der `composer.json` des **Sulu-Projekts**:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "./packages/wsc_sulubundle_syliusheadless",
            "options": { "symlink": true }
        }
    ]
}
```

```bash
ddev composer require wsc/sulu-sylius-headless-bundle:@dev
```

### Admin-Routen einhängen (Pflicht für die Auswahlfelder)

Die Routen des Bundles kommen nicht von selbst — Sulu-Projekte hängen die Admin-API jedes
Bundles von Hand ein. In `config/routes/sulu_admin.yaml` des **Sulu-Projekts**:

```yaml
wsc_sylius_headless_api:
    resource: "@WSCSuluSyliusHeadlessBundle/config/routing_admin_api.yaml"
    prefix: /admin/api
```

Ohne diesen Eintrag erscheint das Auswahlfeld, bleibt aber leer: Die Liste läuft in einen
404, den der Admin nicht erklärt. Prüfen mit:

```bash
ddev exec bin/adminconsole debug:router | grep wsc_sylius
```

Es müssen **vier** Routen auftauchen — je Liste und Detail für Produkte und Kategorien:
`wsc_sylius.get_products`, `wsc_sylius.get_product`, `wsc_sylius.get_taxons`,
`wsc_sylius.get_taxon`. Fehlt eine Detail-Route, bleibt die Seitenbearbeitung im Admin
**weiss**: Die Einzelauswahl verlangt sie beim Aufbau des Formulars und bricht ab, bevor
irgendetwas gezeichnet ist — sichtbar nur in der Konsole des Browsers
(`There is no "detail" route for the resourceKey`).

### Bundle-Eintrag und Konfiguration

Der Eintrag in `config/bundles.php` entsteht beim Einbinden automatisch über ein
auto-generiertes Flex-Recipe. Anschliessend `config/packages/wsc_sulu_sylius_headless.yaml`
im Sulu-Projekt anlegen — ohne `api.base_url` bricht der Container-Bau bewusst ab.

Eine eigene Vorlage mit festen Produktfeldern braucht das Testprojekt **nicht**: Seiten
entstehen aus Blöcken. Die Auswahlfelder des Bundles werden über den Produktlisten-Block
geprüft (siehe nächster Abschnitt), nicht über eine starre Demo-Vorlage.

### Den Produktlisten-Block in einer Seitenvorlage anbieten

Der Block `wsc_sylius_product_list` kommt aus dem Bundle und steht jeder Seitenvorlage zur
Verfügung, die ihn abgreift. Im Testprojekt tut das `config/templates/pages/shop-page.xml`:

```xml
<block name="blocks" default-type="text">
    <types>
        <type ref="text"/>
        <type ref="text_images"/>
        <type ref="gallery"/>
        <type ref="separator"/>
        <type ref="wsc_sylius_product_list"/>
        <type ref="wsc_sylius_recently_viewed"/>
        <type ref="wsc_sylius_live_orders"/>
    </types>
</block>
```

Jeder Eintrag in `<types>` muss als Block-Definition existieren. Fehlt einer, bricht das
Formular der Seitenbearbeitung ab und bleibt auf dem Ladekreis stehen; die Konsole meldet
`can't resolve reference #/definitions/<name>`, die Website selbst läuft weiter. Real
aufgetreten mit `cta`: Das Tailwind-Theme-Bundle hat diesen Block in seiner neuen Fassung
nicht mehr (vorhanden sind u. a. `text`, `text_images`, `gallery`, `separator`, `cards`,
`accordion`). Nach einem Update des Theme-Bundles die Blockliste der Seitenvorlagen mit
`vendor/itech-world/sulu-tailwind-theme-bundle/config/templates/blocks/` abgleichen.

`wsc_sylius_recently_viewed` und `wsc_sylius_live_orders` bringen die Bausteine „Zuletzt
angesehen" und „Aktuelle Bestellungen" mit. Das Bestell-Widget lässt sich alternativ einmal
im Projekt-Layout einbinden (siehe README); im Testprojekt macht das das Demo-Theme in
`base.html.twig`.

Der Verteiler im Seiten-Template muss dabei **beide** Namensräume kennen. Der des
Tailwind-Themes sucht ausschliesslich unter `@ItechWorldSuluTailwindTheme/blocks/…` und
liegt im Vendor-Verzeichnis; die Projektvorlage ergänzt den Namensraum des Bundles:

```twig
{% for block in content.blocks %}
    {% set blockType = block.type %}
    {% set blockStyle = block.style|default('default') %}
    {% include [
        '@WSCSuluSyliusHeadless/blocks/' ~ blockType ~ '.html.twig',
        '@ItechWorldSuluTailwindTheme/blocks/' ~ blockType ~ '/_style_' ~ blockStyle ~ '.html.twig',
        '@ItechWorldSuluTailwindTheme/blocks/' ~ blockType ~ '/_style_'
            ~ defaultStyles[blockType]|default('default') ~ '.html.twig'
    ] ignore missing with block %}
{% endfor %}
```

Dass die verfügbaren Typen stimmen, lässt sich ohne Browser prüfen:

```bash
ddev exec bin/adminconsole debug:config sulu_admin | grep -A 20 'block'
```

**Das Block-Template überschreiben** geht auf dem Standardweg von Symfony — eine Datei
unter `templates/bundles/WSCSuluSyliusHeadlessBundle/blocks/wsc_sylius_product_list.html.twig`
im Projekt gewinnt gegen die des Bundles. Es braucht dafür keine Konfiguration.

### Adressen der Shop-Seiten

Produkt- und Kategorieseiten liegen an der Wurzel des Webspace und beginnen mit ihrem
Marker-Segment. Die Marker sind je Sprache einstellbar, in
`config/packages/wsc_sulu_sylius_headless.yaml` des Sulu-Projekts:

```yaml
wsc_sulu_sylius_headless:
    channels:
        website:
            channel_code: 'FASHION_WEB'
            locales:
                en: 'en_US'
                de: 'de_DE'
            routes:
                product:
                    en: 'p'
                    de: 'p'
                category:
                    en: 'k'
                    de: 'k'
```

Ergebnis: `/p/adventurous-aurora-cap` und `/k/category/caps`. Redaktionelle Seiten behalten
ihren Slug (`/impressum`) — sie beginnen nie mit einem Marker und können deshalb nicht
kollidieren.

> Das `category/` in `/k/category/caps` kommt aus dem Shop: Der Wurzel-Taxon des Testshops
> heisst selbst „Category", und der Slug wird unverändert übernommen. Wer kürzere Adressen
> will, benennt den Slug **im Shop** um.

Prüfen lässt sich das ohne Browser:

```bash
curl -sk -o /dev/null -w '%{http_code}\n' https://sulu-bundles.ddev.site/p/adventurous-aurora-cap
ddev mysql -e "select slug, resource_key, resource_id from ro_routes where resource_key like 'wsc_sylius%'" db
```

Die zweite Zeile zeigt die gemerkten Adressen: Sie entstehen beim ersten Ausliefern und sind
die Grundlage der Weiterleitung bei späteren Slug-Änderungen. Wird ein Marker in der
Konfiguration geändert, ziehen die Einträge beim nächsten Aufruf nach, und die alten Adressen
leiten dorthin weiter.

### Vorlagen der Shop-Seiten überschreiben

Produkt- und Kategorieseite liegen im Bundle unter `templates/pages/` und erben von
`@WSCSuluSyliusHeadless/layout.html.twig`. Im Projekt gewinnt eine gleichnamige Datei unter
`templates/bundles/WSCSuluSyliusHeadlessBundle/`. Im Testprojekt genügt dafür das Layout:

```twig
{% extends 'base.html.twig' %}

{% block meta %}
    <title>{{ block('title') }}</title>
{% endblock %}
```

Damit erscheinen die Shop-Seiten im Rahmen des Themes. Verweise gehören in Templates über
`wsc_sylius_product_url(product)` und `wsc_sylius_taxon_url(taxon)` — nie als von Hand
gebaute Pfade, sonst geht eine Schemaänderung an den überschriebenen Dateien vorbei.

### Stolperfalle: `symlink: false` friert den Stand ein

Das Theme-Bundle nutzt `"symlink": false`. Dann **kopiert** Composer das Paket nach
`vendor/` und erneuert die Kopie nur, wenn sich die Git-Referenz des Quellpakets ändert.
Uncommittete Änderungen kommen also nie an: Man spiegelt nach `packages/`, leert den
Cache und sieht trotzdem den alten Code — inklusive längst behobener Fehlermeldungen.

Für die Entwicklung deshalb `"symlink": true`. `vendor/wsc/sulu-sylius-headless-bundle`
ist dann ein Symlink auf `packages/…`, und jede Spiegelung wirkt sofort. Prüfen mit:

```bash
ls -ld vendor/wsc/sulu-sylius-headless-bundle   # muss ein Symlink sein
```

Weitere Bundles kommen nach demselben Muster als zusätzliche Path-Repositories dazu.

---

## 4. Verbindung zwischen beiden Projekten

Die Sulu-Anwendung muss den Sylius-Shop über HTTP erreichen. DDEV-Projekte erreichen
sich untereinander über ihre `*.ddev.site`-Adresse.

In `.env.local` des Sulu-Projekts (**nie im Repository**):

```
SYLIUS_API_BASE_URL=https://sylius-shop.ddev.site/api/v2/shop
```

Erreichbarkeit prüfen:

```bash
cd ~/Entwicklungsumgebung/ddev/sulu-bundles
ddev exec curl -sS -o /dev/null -w '%{http_code}\n' https://sylius-shop.ddev.site/api/v2/shop/products
```

Kommt hier keine `200`, ist alles Weitere sinnlos — erst die Erreichbarkeit klären.

**Geprüft am 2026-09-15:** Aus dem Container von `sulu-bundles` liefern
`/api/v2/shop/products` und `/api/v2/shop/taxons` jeweils `200`. Ein per API angelegter
Warenkorb (`POST /orders`) nimmt Positionen an (`POST /orders/{token}/items` → `201`,
Betrag und Channel korrekt) — die Gegenstelle ist damit für Phase 1 einsatzbereit.

### 4a. Übergabe an die Kasse (#30)

Beide Seiten teilen ein Geheimnis (mind. 32 Zeichen) und kennen die Adresse der jeweils anderen.

| Seite | Wo | Was |
|---|---|---|
| Sulu (`sulu-bundles`) | `.ddev/.env.web` | `WSC_SULU_SHARED_SECRET=<Geheimnis>` |
| Sulu | `config/packages/wsc_sulu_sylius_headless.yaml` | `handover.shared_secret: '%env(default::WSC_SULU_SHARED_SECRET)%'` |
| Sylius (`sylius-shop`) | `.ddev/.env.web` | dasselbe Geheimnis |
| Sylius | `config/packages/wsc_sylius_sulu_integration.yaml` | `return_url` = Warenkorbseite in Sulu (hier `https://sulu-bundles.ddev.site/de/cart`) |
| Sylius | `config/packages/wsc_sylius_sulu_integration.yaml` | `thank_you_url` = Dankeseite in Sulu (hier `https://sulu-bundles.ddev.site/de/cart/thanks`); je Channel überschreibbar über `channels` (#31) |

Nach Änderung an `.env.web`: `ddev restart`. Das Geheimnis steht nie im Repository und nie in Logs.
Stimmen die Geheimnisse nicht überein, antwortet Sylius mit 401 und Sulu zeigt „Die Kasse ist gerade
nicht erreichbar"; die Ursache steht im Log-Kanal `wsc_sylius`. Auch eine Uhrabweichung über 60 s
führt zu 401.

Ablauf prüfen (Warenkorb füllen, zur Kasse, Schlüssel erneut benutzen):

```bash
S=https://sulu-bundles.ddev.site
curl -sk -c jar -b jar -X POST $S/de/cart/add -H 'Accept: application/json' -d 'variant=<Variante>&quantity=2'
curl -sk -c jar -b jar -o /dev/null -D - -X POST $S/de/cart/checkout | grep -i '^location'   # → Sylius-Übergabe-Adresse
```

Rückkehr prüfen: Auf der Sylius-Warenkorbseite (Abbruch) landet der Kunde wieder im Sulu-Warenkorb,
nach dem Kauf auf `…/de/cart/thanks?wsc_order=<Nummer>`. Ein erneutes Laden dieser Seite zeigt den
Hinweis ohne Bestellung — die Bestellung wird genau einmal geliefert.

---

## 5. Zuordnung Webspace → Channel

Jeder Sulu-Webspace wird einem Sylius-Channel zugeordnet, jede Sulu-Locale einer
Sylius-Locale. Die Währung ergibt sich aus dem Channel. Ohne diese Zuordnung sind
die Preise falsch — deshalb führt eine Fehlkonfiguration bewusst zu einem Fehler und
nicht zu einem stillen Standardwert (Issue #12).

| Sulu-Webspace | Sulu-Locale | Sylius-Channel | Sylius-Locale | Währung |
|---|---|---|---|---|
| `website` | `en` | `FASHION_WEB` | `en_US` | USD (aus dem Channel) |
| `website` | `de` | `FASHION_WEB` | `de_DE` | USD (aus dem Channel) |

So sieht das im Sulu-Projekt aus (`config/packages/wsc_sulu_sylius_headless.yaml`):

```yaml
wsc_sulu_sylius_headless:
    api:
        base_url: 'https://sylius-shop.ddev.site/api/v2/shop'
    channels:
        website:
            channel_code: 'FASHION_WEB'
            locales:
                en: 'en_US'
                de: 'de_DE'
```

**Die Währung steht bewusst nicht in dieser Datei.** Sie kommt aus dem Channel, den die
API nennt (`GET /channels` → `baseCurrency`). Ein zweiter Ort zum Pflegen wäre ein Ort zum
Veralten.

Der Webspace selbst führt derzeit nur `en`. Der Eintrag `de` schadet nicht — er greift,
sobald der Webspace eine zweite Sprache bekommt, und hält bis dahin die Zuordnung
vollständig.

### Ein zweiter Channel braucht eine zweite Basis-URL

`channel_code` **wählt den Channel nicht aus** — er beschreibt nur, welcher erwartet wird.
Ausgewählt wird der Channel in Sylius über den **Hostnamen** der API-Anfrage. Wer einen
zweiten Channel anbinden will, braucht deshalb eine zweite Basis-URL mit dessen Hostnamen;
mit einer einzigen `api.base_url` ist immer nur ein Channel erreichbar.

Damit das nicht still schiefgeht, wird `channel_code` gegen die Antwort der API geprüft.
Passt beides nicht zusammen, bricht die Auflösung mit beiden Codes im Klartext ab, statt
die Preise des falschen Channels auszuliefern.

---

## 5a. Domain-Gruppen (#32)

Eine Domain-Gruppe sagt, welche Webspaces und Sprachen zusammengehören — etwa `.de`, `.at`,
`.ch` und eine internationale Fassung. Sie ist die Grundlage des Switchers (#33) und des
Lieferländer-Hinweises (#34). Ohne `domain_groups` gibt es keinen Switcher; das ist ein gültiger
Zustand.

```yaml
wsc_sulu_sylius_headless:
    domain_groups:
        dach:                          # Gruppenname
            entries:
                de:                    # Eintragsname, frei wählbar
                    webspace: 'shop_de'
                    locale: 'de'
                    channel_code: 'DE_WEB'
                    country: 'DE'
                    label: 'Deutschland'
                at:
                    webspace: 'shop_at'
                    locale: 'de'
                    channel_code: 'AT_WEB'
                    country: 'AT'
                    api_base_url: 'https://at.shop.example.com/api/v2/shop'
                ch:
                    webspace: 'shop_ch'
                    locale: 'de'
                    channel_code: 'CH_WEB'
                    country: 'CH'
                    enabled: false     # stillgelegt, etwa im Wartungsfall
```

| Feld | Pflicht | Bedeutung |
|---|---|---|
| `webspace` | ja | Schlüssel des Sulu-Webspace |
| `locale` | ja | Sulu-Sprache innerhalb des Webspace |
| `channel_code` | ja | Sylius-Channel dieses Ziels |
| `country` | nein | Ländercode (ISO 3166-1 alpha-2) für Beschriftung und Flagge |
| `label` | nein | Anzeigename; ohne Angabe gilt der Ländercode, sonst der Eintragsname |
| `api_base_url` | nein | Shop-API-Adresse dieses Ziels, wenn dessen Channel unter einem anderen Hostnamen antwortet als `api.base_url` (der Hostname bestimmt in Sylius den Channel, siehe oben) |
| `enabled` | nein | `false` legt das Ziel still; Standard `true` |

**Was der Switcher anbietet:** die anderen Ziele der Gruppe, zu der die laufende Seite gehört.
Es erscheint nicht,

- wer man selbst ist (gleicher Webspace **und** gleiche Sprache),
- was `enabled: false` trägt,
- was in Sulu nicht existiert (Webspace unbekannt oder Sprache dort nicht vorhanden). Das ist
  eine Fehlkonfiguration; ein Eintrag, der ins Leere führt, wäre schlimmer als ein fehlender.

Eine Kombination aus Webspace und Sprache darf nur in **einer** Gruppe stehen; sonst bricht die
Konfiguration beim Start mit dieser Kombination im Klartext ab.

**Wartungsmodus:** Sulu kennt keinen Wartungsmodus je Webspace. Wer ein Ziel zeitweise
ausblenden will, setzt `enabled: false`.

---

## 5b. Domain-Switcher einbauen (#33)

Der Switcher ist eine Twig-Funktion. Sie gehört in die Kopfzeile des Themes und gibt nichts
aus, solange es keine Gruppe oder kein anderes Ziel gibt:

```twig
{{ wsc_sylius_domain_switcher() }}
```

Das schlichte Layout des Bundles enthält ihn bewusst **nicht** — es ist nur der Rahmen, ohne den
eine Shop-Seite nicht lesbar wäre.

**Wohin ein Klick führt** (jede Stufe fällt auf die nächste zurück, nie ins Leere):

| Aktuelle Seite | Ziel |
|---|---|
| Produkt, Kategorie | dasselbe Produkt bzw. dieselbe Kategorie im Zielkanal, in der Sprache des Ziels. Der Code ist sprachneutral; der Slug wird über die **eigene** API-Adresse des Ziels (`api_base_url`) geholt |
| Redaktionelle Seite, gleicher Webspace | dieselbe Seite in der Zielsprache |
| Redaktionelle Seite, anderer Webspace | Startseite des Ziels — zwei Webspaces sind getrennte Seitenbäume, es gibt keine Zuordnung ihrer Seiten |
| Kein Gegenstück (Artikel im Zielkanal nicht geführt, Kanal nicht erreichbar, Sprache am Channel nicht freigegeben) | Startseite des Ziels; der Link trägt dann den Hinweis „(zur Startseite)" |

Ein Fehler im Zielkanal lässt nur diesen Eintrag auf die Startseite zurückfallen, nie die Seite
scheitern. Die Gründe stehen im Protokoll (`wsc_sylius`, Präfix „Switcher:").

**Die Ausgabe** ist ein `<nav>` mit Beschriftung („Land und Sprache wählen"), echten Links
(Tastatur und Screenreader ohne Skript), `hreflang`/`lang` je Link und dem Namen als Text.
Die Flagge ist nur Zierde (`aria-hidden`). Überschreiben im Projekt:
`templates/bundles/WSCSuluSyliusHeadlessBundle/switcher/switcher.html.twig` (Variablen `current`
und `targets`). Wer die Auswahl ganz anders aufbauen will, nimmt `wsc_sylius_domain_targets()`
(Liste mit `entry`, `url`, `exact`); der Filter `wsc_sylius_flag` macht aus `DE` ein Flaggen-Emoji.

### Stolperfallen

- **Ziele brauchen eine feste Domain.** Steht im Webspace `{host}` als URL, setzt Sulu den Host der
  **laufenden** Anfrage ein — der Link würde auf die eigene Domain zurückzeigen. Für Webspaces in
  einer Gruppe die echte Domain eintragen (`<url language="de">shop.example.at</url>`).
- **Ein neuer Webspace wird vom Sulu-Cache nicht bemerkt.** Die Webspace-Sammlung beobachtet nur die
  Dateien, die beim Erzeugen existierten. Nach einer neuen `config/webspaces/*.xml` die Dateien
  `var/cache/website/<env>/sulu/websiteWebspaceCollectionCache.php*` (und
  `var/cache/preview/…/previewwebsiteWebspaceCollectionCache.php*`) löschen; `cache:clear` reicht
  nicht. Das Symptom: Der Webspace ist per Domain erreichbar, fehlt aber im Switcher.
- **Der Webspace des Ziels braucht einen Eintrag unter `channels`** (Sprache → Sylius-Sprache und
  Adress-Marker), sonst gibt es keine Shop-Adressen dort.

---

## 5c. Lieferländer-Hinweis am Warenkorb (#34)

Der Hinweis erscheint auf der Warenkorbseite, wenn die aktuelle Seite zu einer Domain-Gruppe gehört
**und** mindestens ein anderes Ziel der Gruppe ein Land beliefert, das der aktuelle Shop nicht
beliefert. Es gibt nichts einzurichten außer den Domain-Gruppen (5a); die Länder pflegt Sylius.

**Woher die Länder kommen:** `GET /countries` der Shop-API. Der Endpunkt ist **kanalbasiert**: Er
nennt die am Channel freigegebenen Länder und, wenn der Channel keine einschränkt, alle aktiven
Länder. Der Channel folgt dem Hostnamen — deshalb braucht ein Ziel mit eigenem Channel eine eigene
`api_base_url` (5a). Die Länder je Channel stellt man in Sylius unter Konfiguration → Channels ein.

**Was angezeigt wird:** die Länder des aktuellen Shops, dazu je Alternative nur die Länder, die der
aktuelle Shop **nicht** beliefert. Der aktuelle Shop steht nie in der Liste der Alternativen. Eine
Alternative, die nichts Neues liefert, entfällt; bleibt keine übrig, entfällt der Hinweis.

**Text überschreiben:** Datei
`templates/bundles/WSCSuluSyliusHeadlessBundle/cart/_delivery_notice.html.twig` im Projekt anlegen
(Variable `notice`, siehe Kommentar in der Vorlage). Das Bundle übersetzt seine Texte sonst nirgends
über den Übersetzer, sondern über überschreibbare Vorlagen — der Hinweis folgt diesem Muster.

**Stolperfalle:** Die Länderlisten liegen im Katalog-Cache (Standard eine Stunde). Ändert man die
Länder eines Channels, erscheint das erst nach `bin/console wsc:sylius:cache:clear` oder nach Ablauf.

**Ein Ziel, das nicht antwortet, fehlt im Hinweis** — die Warenkorbseite scheitert deshalb nie. Der
Grund steht im Protokoll (`wsc_sylius`, Präfix „Lieferländer:").

---

## 6. Suchindex (OpenSearch)

Die Site-Suche (#19) läuft über einen eigenen Index, nicht über die Shop-API. Warum,
steht in [`architecture.md`](architecture.md#suchindex-58) — hier steht nur, wie er
eingerichtet und betrieben wird.

### Dienst im DDEV-Projekt

Im Sulu-Projekt `sulu-bundles` ist das Add-on `ddev/ddev-opensearch` 2.2.1 installiert.
Die Version ist in `.ddev/.env.opensearch` **festgenagelt**, damit ein Update des Add-ons
nicht unbemerkt die Engine wechselt:

```
OPENSEARCH_TAG="3.8.0"
OPENSEARCH_DASHBOARDS_TAG="3.8.0"
```

Anmeldung gibt es keine. Erreichbar ist der Dienst auf zwei Wegen:

| Von wo | Adresse |
|---|---|
| aus den Containern (so spricht ihn das Bundle an) | `http://opensearch:9200` |
| vom Rechner aus, zum Nachsehen | `https://sulu-bundles.ddev.site:9201` |
| Dashboards im Browser | `https://sulu-bundles.ddev.site:5602` |

In die Konfiguration gehört die **Container-Adresse**; die Host-Adresse ist nur zum
Nachsehen da.

```bash
cd ~/Entwicklungsumgebung/ddev/sulu-bundles
ddev exec curl -s http://opensearch:9200 | head -12
```

### Adresse hinterlegen

Die Adresse gehört in die Umgebung, **nie ins Repository**. In `.env.local` des
Sulu-Projekts:

```
WSC_SEARCH_URL=http://opensearch:9200
```

Und in `config/packages/wsc_sulu_sylius_headless.yaml`:

```yaml
wsc_sulu_sylius_headless:
    search:
        base_url: '%env(default::WSC_SEARCH_URL)%'
```

`default::` ist Absicht: Ohne gesetzte Variable ist der Wert `null`, die Suche gilt als
nicht eingerichtet und der Katalog läuft unverändert weiter. Ohne diesen Zusatz bräche
jede Installation ohne OpenSearch schon beim Bauen des Containers ab.

Weitere Schlüssel unter `search` (alle mit Vorgabewert): `index_prefix` (nötig, wenn
mehrere Installationen denselben OpenSearch benutzen), `timeout`, `max_duration` und
`analyzers` — die Zuordnung Sulu-Sprache zu OpenSearch-Analyzer, vorbelegt mit
`de: german` und `en: english`.

### Indizes anlegen

```bash
ddev exec bin/console wsc:sylius:search:index-create
```

Legt je Webspace und Sprache einen Index an und lässt den Alias darauf zeigen. Welche
Kombinationen es gibt, kommt aus `channels[*].locales` — es gibt dafür **keine** eigene
Liste. Optionen: `--webspace`, `--locale` zum Eingrenzen und `--keep-old`, um einen
abgelösten Index stehen zu lassen.

Der Befehl **füllt nichts** — er legt nur an. Gefüllt wird mit `reindex` (siehe unten).

### Index füllen

```bash
ddev exec bin/console wsc:sylius:search:reindex
```

Legt je Ziel einen neuen Index an, schreibt **Produkte und Sulu-Inhalte** hinein und hängt
**erst danach** den Alias um; der abgelöste Index wird gelöscht (`--keep-old` lässt ihn
stehen). Mit `-v` zeigt der Lauf seinen Fortschritt. Dieselben Eingrenzungen wie beim
Anlegen: `--webspace`, `--locale`.

### Nur eine Quelle auffrischen

```bash
ddev exec bin/console wsc:sylius:search:reindex --only=content   # bzw. --only=products
```

`--only` baut **nicht** neu auf, sondern schreibt in den Index, auf den der Alias bereits
zeigt — ein Neuaufbau mit nur einer Quelle ergäbe einen Index ohne die andere. Dokumente
mit gleicher Kennung werden dabei überschrieben.

**Wichtig:** Eine Teilaktualisierung **entfernt nichts**. Eine gelöschte Seite oder eine, die
gerade auf „nicht indexieren" gesetzt wurde, verschwindet erst beim vollen Neuaufbau.

**Gemessen am 2026-09-17** im Testbestand (87 Produkte, 11 Kategorien, 6 veröffentlichte
Seiten): **4,0 s je Sprache**, also rund 8 s für beide. Die Sulu-Inhalte kosten davon
0,1 s — die Zeit geht fast vollständig an die Shop-API. Eine reine Inhalts-Auffrischung
(`--only=content`) dauert entsprechend **0,1 s**.

Scheitert der Lauf — Shop nicht erreichbar, Dokument abgelehnt —, bleibt der Alias auf dem
**alten** Index stehen und der halbfertige Index wird entfernt. Die Suche liefert in dem
Fall weiter den letzten vollständigen Stand.

### Laufende Aktualisierung

Der Index wird **ereignisgesteuert** aktuell gehalten; der Voll-Neuaufbau ist das
Sicherheitsnetz, nicht der Normalfall.

**Sulu-Inhalte** aktualisieren sich von selbst: Veröffentlichen schreibt das Dokument,
Depublizieren und Löschen entfernen es. Das erledigt ein Listener auf Sulus eigene
Ereignisse, ohne Konsolenbefehl und ohne Warteschlange. Abschalten lässt es sich mit
`search.live_updates: false` — dann bleibt nur der geplante Neuaufbau.

Ist OpenSearch dabei nicht erreichbar, wird der Fehler **protokolliert und verschluckt**:
Das Veröffentlichen einer Seite darf nicht an einem abgeleiteten Zwischenspeicher
scheitern. Im Log steht der Kanal `wsc_sylius`.

**Produkte** meldet der Shop über einen Endpunkt:

```
POST /_wsc/search/products
X-WSC-Timestamp: <Unix-Zeit>
X-WSC-Signature: <HMAC-SHA256 über "<Zeit>.<Rumpf>">

{"updated": ["Winter_Cap"], "removed": ["Alte_Tasse"]}
```

Einrichtung im Sulu-Projekt — die Route wird eingehängt wie die Admin-Routen, in
`config/routes/wsc_search.yaml`:

```yaml
wsc_sylius_search:
    resource: '@WSCSuluSyliusHeadlessBundle/config/routing_search.yaml'
```

Ebenso den Abrufpunkt für „Zuletzt angesehen" (#46), `config/routes/wsc_recently_viewed.yaml`:

```yaml
wsc_sylius_recently_viewed:
    resource: '@WSCSuluSyliusHeadlessBundle/config/routing_recently_viewed.yaml'
```

Und für das Widget „aktuelle Bestellungen" (#47), `config/routes/wsc_live_orders.yaml`:

```yaml
wsc_sylius_live_orders:
    resource: '@WSCSuluSyliusHeadlessBundle/config/routing_live_orders.yaml'
```

Dazu das gemeinsame Geheimnis in die `.env.local` (**nie ins Repository**):

```
WSC_SEARCH_WEBHOOK_SECRET=<langer Zufallswert>
```

und in `config/packages/wsc_sulu_sylius_headless.yaml`:

```yaml
    search:
        webhook_secret: '%env(default::WSC_SEARCH_WEBHOOK_SECRET)%'
```

Ohne Geheimnis antwortet der Endpunkt mit **404** — nicht eingerichtet heisst: gibt es
nicht. Eine ungültige oder mehr als fünf Minuten alte Signatur ergibt **401**, ein
unsinniger Rumpf **400**, ein Fehler bei der Verarbeitung **502** (dann darf der Sender es
erneut versuchen).

Der Endpunkt lässt sich ohne den Shop prüfen — die Signatur ist eine Zeile PHP:

```php
$sig = hash_hmac('sha256', time() . '.' . $payload, $secret);
```

**Der Sender:** Das Sylius-Bundle (`Sylius-Bundles/wsc_syliusbundle_suluintegration`, Einrichtung in dessen
`docs/setup.md`, Abschnitt „Meldung an die Sulu-Suche“) meldet Änderungen, sobald dort `search_webhook` gesetzt ist.
Dasselbe Geheimnis wie hier (`WSC_SEARCH_WEBHOOK_SECRET`), Adresse `https://<sulu-host>/_wsc/search/products`. Ohne
Einrichtung dort halten ein geplanter Neuaufbau und `--only=products` die Produkte aktuell.

### Empfohlener Zeitplan als Sicherheitsnetz

Ereignisse gehen verloren — bei einem Ausfall, bei Importen an der Anwendung vorbei, nach
einer Änderung am Mapping. Deshalb zusätzlich ein nächtlicher Neuaufbau, etwa per Cron:

```
15 3 * * *  cd /pfad/zum/projekt && bin/console wsc:sylius:search:reindex
```

### Welche Sulu-Inhalte aufgenommen werden

Seiten und Artikel, aber nur **veröffentlicht** (`stage: live`) und nur ohne
**`seoNoIndex`**: Wer im Admin „nicht indexieren" setzt, meint auch die eigene Sitesuche.
`seoHideInSitemap` bleibt unbeachtet — das ist eine Aussage über die Sitemap.

Aufgenommen werden Titel, Teaser und **der gesamte redaktionelle Text der Blöcke**. Nicht
aufgenommen werden die Einstellungen des Themes; siehe Stolperfalle unten.

Seiten hängen am Webspace, Artikel nicht: Ein Artikel ohne Hauptwebspace landet im Index
**jedes** Webspace derselben Sprache. So führt Sulu es selbst.

Fehlt das Article-Bundle im Projekt, indexiert der Lauf nur Seiten, ohne zu scheitern.

### Was im Dokument steht

```
Produkt                                 Seite / Artikel
type        product                     type        page | article
reference   Produktcode                 reference   UUID
code        Produktcode                 slug        /ueber-uns
slug        adventurous-aurora-cap      title       Titel der Seite
title       Adventurous Aurora Cap      teaser      Excerpt, ersatzweise SEO-Text
teaser      Kurzbeschreibung            body        Text aller Blöcke
body        Beschreibung, ohne Markup   indexedAt   Zeitpunkt des Laufs
categories  Caps With pompons
imageUrl    Adresse des Hauptbilds
indexedAt   Zeitpunkt des Laufs
```

**Kein Preis und keine Verfügbarkeit** — beide kommen zur Anzeige live aus der Shop-API.
Auch **keine fertige Adresse**: Gespeichert wird der Slug, die Adresse entsteht erst zur
Anzeige (Begründung in `architecture.md`).

Stand prüfen:

```bash
ddev exec curl -s "http://opensearch:9200/_cat/indices/wsc_search*?h=index,docs.count,health"
ddev exec curl -s "http://opensearch:9200/_cat/aliases/wsc_search*?h=alias,index"
```

Erwartet sind Indizes mit Zeitstempel im Namen, jeweils **green**, und je ein Alias
darauf:

```
wsc_search_website_de_20260917182108 0 green
wsc_search_website_en_20260917182036 0 green
wsc_search_website_de wsc_search_website_de_20260917182108
wsc_search_website_en wsc_search_website_en_20260917182036
```

### Stolperfalle: Der deutsche Analyzer verschluckt Stoppwörter

Eine Suche nach `uns` oder `über` findet die Seite „Über uns" **nicht** — beides sind
Stoppwörter, die der Analyzer `german` beim Indizieren wie beim Suchen entfernt. Das ist
gewolltes Verhalten und kein Fehler des Mappings, sieht beim Ausprobieren aber wie einer
aus. Für Prüfungen taugen deshalb nur Begriffe, die keine Stoppwörter sind
(„kleidung", „jeans").

### Stolperfalle: Ein unbekanntes Feld bricht den Indexlauf ab

Das Mapping steht auf `dynamic: strict`. Ein Dokument mit einem Feld, das im Schema nicht
vorkommt, wird abgelehnt:

```
mapping set to strict, dynamic introduction of [preis] within [_doc] is not allowed
```

Das ist Absicht (siehe `architecture.md`). Wer ein neues Feld braucht, ergänzt es in
`IndexSchema` und baut den Index neu auf — der Analyzer und das Mapping eines bestehenden
Index lassen sich nicht nachträglich ändern.

### Stolperfalle: Sulu verlangt eager geladene Dimensionen

`ContentManager::resolve()` bricht im Debug-Modus ab, wenn die Dimensionen der Seite nicht
mitgeladen wurden:

```
Dimension contents must be eager-loaded before calling aggregate().
```

Im Betrieb lädt Sulu still nach — eine Abfrage je Seite. Richtig ist, beim Laden die
Select-Gruppe mitzugeben (`GROUP_SELECT_PAGE_WEBSITE` bzw. `GROUP_SELECT_ARTICLE_WEBSITE`);
der Indexer tut das.

### Stolperfalle: Theme-Einstellungen sehen aus wie Text

In den Blockdaten stehen `marginTop: mt-5`, `style: one_column` und `sortMethod: ASC`
gleichberechtigt neben dem redaktionellen Text. Beim ersten Lauf landeten sie im Index —
und „left" fand damit jede Seite. Der Indexer sammelt deshalb nur, was unter einem
bekannten Textschlüssel steht (`title`, `text`, `headline`, `caption`, …), was Auszeichnung
enthält oder was aus mindestens drei Wörtern besteht. Wer einen eigenen Block mit einem
ungewöhnlich benannten Textfeld baut, ergänzt den Schlüssel in `ContentDocumentFactory`.

### Stolperfalle: Der Bulk-Endpunkt meldet Fehler mit Status 200

`POST /_bulk` antwortet auch dann mit `200`, wenn einzelne Dokumente abgelehnt wurden; der
Hinweis steht in `errors` und in den einzelnen `items`. Wer nur den Statuscode prüft, hält
einen halben Index für einen vollen. `OpenSearchClient::bulkIndex()` wertet das aus und
wirft mit der Kennung des abgelehnten Dokuments.

---

## 6a. Suchseite (#19)

Die Seite bedient den Slug, der in derselben Zuordnung steht wie die Marker der
Shop-Adressen:

```yaml
# config/packages/wsc_sulu_sylius_headless.yaml
wsc_sulu_sylius_headless:
    search:
        results_per_page: 12
    channels:
        website:
            routes:
                search:
                    en: 'shop-search'
                    de: 'shop-suche'
```

Nach einer Änderung `bin/console cache:clear` — die Adresse entsteht beim Routing.

### So sieht man sie im Testprojekt

```
https://sulu-bundles.ddev.site/shop-search               # leeres Formular
https://sulu-bundles.ddev.site/shop-search?q=caps        # Produkte und Seiten
https://sulu-bundles.ddev.site/shop-search?q=jens        # Tippfehler wird ausgeglichen
https://sulu-bundles.ddev.site/shop-search?q=j           # Hinweis auf die Mindestlänge
https://sulu-bundles.ddev.site/shop-search?q=gibtesnicht # nichts gefunden
```

### Stolperfalle: `/search` ist im Testprojekt schon belegt

Dort liegt eine Seite des Tailwind-Theme-Bundles („Showing 0 results for …"). Sie ist
**keine** Symfony-Route — `debug:router` kennt sie nicht — sondern eine Sulu-Seite, und
Sulus eigener Route-Loader (Priorität 100) gewinnt gegen den des Bundles (Priorität 10).
Die Suchseite des Bundles liegt im Testprojekt deshalb auf `shop-search`.

Erkennbar ist die Verwechslung am Inhalt, nicht am Statuscode: Beide Seiten antworten mit
`200`. Die fremde Seite trägt `robots: index,follow` und beantwortet `?q[]=x` mit **400**;
die Seite des Bundles trägt `noindex,follow` und beantwortet dieselbe Adresse mit `200`.

### Stolperfalle: Der Testwebspace hat kein Sprachpräfix

Er läuft mit `en` als Portalsprache und **ohne** `/de`- oder `/en`-Präfix: `/de/…` ist
durchgehend 404, geprüft wird gegen die englischen Adressen. Ein 404 auf `/suche` bedeutet
hier also nicht, dass der Route-Loader nicht greift — sondern dass für `en` der Slug
`shop-search` gilt.

### Stolperfalle: Der deutsche Index enthält keine Inhalte

Die Sulu-Seiten des Testprojekts existieren nur auf Englisch. `wsc_search_website_de` führt
deshalb 87 Produkte und **keine** Seiten, `wsc_search_website_en` 93 Dokumente. Wer die
Inhalte-Gruppe prüfen will, muss gegen den englischen Index suchen.

### Sofortsuche im Seitenkopf (#60)

Das Testprojekt bindet das Formular **einmal** ein, im Kopf des Demo-Themes
(`partials/_header.html.twig`). Jede Seitenvorlage, die über `templates/base.html.twig` das
Layout des Demo-Themes erbt, bekommt es damit automatisch — auch `shop-page.html.twig`:

```twig
{# templates/pages/shop-page.html.twig — Kopf (mit Suche) und Fuss kommen aus dem Theme #}
{% extends 'base.html.twig' %}
```

Das auskommentierte Suchformular der Sulu-Suche in `templates/base.html.twig` ist dabei
entfallen.

**Stolperfalle: Eine Seitenvorlage, die direkt vom Tailwind-Theme erbt, umgeht das Demo-Layout.**
Bis zum 2026-12-05 erbte `shop-page.html.twig` von `@ItechWorldSuluTailwindTheme/base.html.twig`.
Damit fehlten auf `/shop` der Kopf des Demo-Themes und sein `footer`-Block — und mit ihm das
Bestell-Widget (#47), das dort eingebunden wird. Auf Start-, Produkt- und Kategorieseite war es
da, auf `/shop` nicht, ohne Fehlermeldung. Erkennbar ist es daran, dass die Seite
`data-wsc-live-orders` nicht enthält:

```bash
curl -sk https://sulu-bundles.ddev.site/shop | grep -c 'data-wsc-live-orders'   # erwartet: mehr als 0
```

Wer eine Seitenvorlage mit eigenem Layout baut, bindet das Widget selbst ein
(`{% include '@WSCSuluSyliusHeadless/live_orders/widget.html.twig' %}`) oder erbt über
`base.html.twig`.

Prüfen lässt sich beides ohne Browser:

```bash
# Endpunkt
curl -sk "https://sulu-bundles.ddev.site/shop-search/suggest?q=caps" | head -c 400

# Formular und Skript auf einer beliebigen Seite
curl -sk "https://sulu-bundles.ddev.site/" | grep -c 'data-wsc-search-suggest'

# Skript genau einmal, obwohl das Formular auf der Suchseite zweimal steht
curl -sk "https://sulu-bundles.ddev.site/shop-search?q=caps" | grep -c 'if (window.wscSyliusSearchOverlay)'
```

### Ausfall der Suche prüfen

```bash
docker stop ddev-sulu-bundles-opensearch
curl -sk -o /dev/null -w '%{http_code}\n' "https://sulu-bundles.ddev.site/shop-search?q=caps"   # 503
docker start ddev-sulu-bundles-opensearch
```

Die Seite antwortet nach rund **3,2 s** — Verbindungsversuch bis `search.timeout`
(Standard 2,0 s). Das leere Suchformular bleibt auch dann bei `200`: Ohne Begriff wird gar
nicht erst gesucht.

---

## 6b. Ausfall des Shops nachstellen (#20)

Ein Shop, der nicht antwortet, ist kein Sonderfall, sondern ein Betriebszustand. Er lässt
sich in zwei Minuten herstellen — und er **muss** hergestellt werden, wenn am Kontext, am
Routing oder an den Resource-Loadern etwas geändert wurde.

### Fehlerseiten im Testprojekt

Registriert sind sie am Webspace, nicht über `templates/bundles/TwigBundle/`:

```xml
<!-- config/webspaces/website.xml -->
<templates>
    <template type="search">search/search</template>
    <template type="error">error/error</template>
    <template type="error-404">error/error404</template>
    <template type="error-503">error/error503</template>
</templates>
```

Dazu `templates/error/error404.html.twig` und `templates/error/error503.html.twig` — der
Inhalt beider Dateien steht im [Handbuch](../README.md#wenn-der-shop-nicht-antwortet).
Fehlt der Eintrag in der Webspace-XML, bleibt die eigene Vorlage unbenutzt, **ohne jede
Meldung**.

Ansehen ohne Störung (nur im Entwicklungsbetrieb):

```
https://sulu-bundles.ddev.site/_error/404
https://sulu-bundles.ddev.site/_error/503
```

### Den Ausfall herstellen

```bash
ddev stop sylius-shop

cd ~/Entwicklungsumgebung/ddev/sulu-bundles
# Ohne diesen Schritt passiert nichts: Der Katalog-Cache liefert weiter Daten.
ddev exec bin/console cache:pool:clear --all
```

### Was herauskommen muss

```bash
ddev exec curl -s -o /dev/null -w '%{http_code} %header{Retry-After}\n' \
    http://localhost/p/adventurous-aurora-cap     # 503 120
ddev exec curl -s -o /dev/null -w '%{http_code}\n' \
    http://localhost/k/category/caps              # 503
ddev exec curl -s -o /dev/null -w '%{http_code}\n' \
    http://localhost/caps                         # 200 — redaktionelle Seite lebt weiter
ddev exec curl -s -o /dev/null -w '%{http_code}\n' \
    "http://localhost/shop-search?q=cap"          # 200 — die Suche liest den Index
```

Auf `/caps` muss in jedem Produktblock der Satz „Die Produkte lassen sich gerade nicht
laden" stehen. Fehlt er und der Block ist trotzdem leer, ist der Merker nicht angekommen —
dann sieht die Lücke aus wie ein Redaktionsfehler.

Im Protokoll (`var/log/website/dev.log`, Kanal `wsc_sylius`) stehen danach eine Zeile vom
Merker („Shop-Inhalte dieser Seite bleiben leer") und je Kontextauflösung eine vom
Channel-Abruf („ist nicht ansprechbar"). Keine davon darf ein Token oder eine
Zugangskennung enthalten.

### Aufräumen

```bash
ddev start sylius-shop
```

Danach antworten alle vier Adressen wieder mit `200`, ohne weiteren Eingriff — der Cache
füllt sich beim ersten Aufruf neu.

---

## 6c. Debug-Modus und Diagnose der API-Aufrufe (#36)

```yaml
wsc_sulu_sylius_headless:
    api:
        debug: true          # Standard: false
        slow_call_ms: 1000   # Standard: 1000
```

Alle Einträge stehen im Log-Kanal **`wsc_sylius`**.

| Ereignis | ohne `debug` | mit `debug` |
|---|---|---|
| Serverfehler (Status ≥ 500), Shop nicht erreichbar | Fehler | Fehler |
| Aufruf langsamer als `slow_call_ms` | Warnung („langsam (… ms)") | Warnung |
| normaler Aufruf (Methode, Pfad, Status, `duration_ms`) | — | Debug |
| Katalog-Cache: Treffer / Fehlgriff (`cache: hit` bzw. `miss`) | — | Debug |

**Treffer von echten Aufrufen unterscheiden:** Ein Treffer erzeugt einen Eintrag `Katalog-Cache Treffer`
und **keinen** API-Eintrag; ein Fehlgriff erzeugt erst den API-Eintrag (Status, Dauer) und danach
`Katalog-Cache verfehlt`.

**Nie im Log:** Warenkorb-Token (Pfade `orders/<token>` werden zu `orders/{token}`), Query-Strings,
Kopfzeilen, Antwort- und Anfrage-Bodies, Zugangsdaten. Das gilt mit und ohne `debug`.

**Im Betrieb** `debug` aus lassen (ein Eintrag je Aufruf); die Schwelle für langsame Aufrufe genügt
zum Aufspüren eines hängenden Shops. Der Schalter wirkt auch auf Ziele der Domain-Gruppen.

**Symfony-Profiler:** nicht umgesetzt. Der Kanal im Profiler-Log-Reiter zeigt dieselben Einträge; ein
eigener Data-Collector wäre für diese Auskunft kein vertretbarer Mehraufwand (Issue nannte ihn „soweit
mit vertretbarem Aufwand machbar").

---

## 7. Prüfung vor jeder Fertigmeldung

Zuerst den Quellcode ins DDEV-Projekt [spiegeln](#spiegeln) — dort liegt eine Kopie, kein
Symlink, und geprüft wird immer die Kopie. Dann:

```bash
cd ~/Entwicklungsumgebung/ddev/sulu-bundles
BUNDLE=/var/www/html/packages/wsc_sulubundle_syliusheadless
ddev exec sh -c "cd $BUNDLE && composer install --no-interaction --prefer-dist"
ddev exec sh -c "cd $BUNDLE && vendor/bin/php-cs-fixer fix --dry-run --diff --config=.php-cs-fixer.dist.php"
ddev exec sh -c "cd $BUNDLE && vendor/bin/phpstan analyse --configuration=phpstan.neon --memory-limit=1G"
ddev exec sh -c "cd $BUNDLE && vendor/bin/phpunit"
```

Frühere Fassungen dieser Datei nannten hier eine Umgebungsvariable `$BUNDLE_DIR`. Die ist
im Container **nicht** gesetzt; der Befehl bricht damit mit `unbound variable` ab.

Den Weg durch den Shop spielt `tools/verify-ddev.sh` per HTTP durch (Katalog, Produktseite, SEO,
Warenkorb mit Mengenänderung, zwei Sitzungen, Kassenübergabe, Entfernen); beide DDEV-Projekte müssen
laufen. Das Skript nennt am Ende selbst, was es **nicht** prüft (JavaScript, Tastatur/Bildschirmleser,
Abschluss des Sylius-Checkouts, `prod`-Kernel). Der Gutscheincode `CHRISTMAS_SALE` des Testshops wird
vom Channel `FASHION_WEB` als unanwendbar abgelehnt; die Zeile ist deshalb nur eine Information.

Zusätzlich `php -l` für geänderte Dateien und die betroffene Funktion real im
Sulu-Frontend gegen den laufenden `sylius-shop` durchspielen. Details in
[`../CICD-Actions.md`](../CICD-Actions.md).
