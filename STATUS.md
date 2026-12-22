# STATUS

Übergabe-Mechanismus nach den Projektregeln: beschreibt **nur den aktuellen Moment**.
Die Geschichte steckt in Git-Commits und Issue-Kommentaren.

## Aktueller Stand — 2026-12-22

**Neue Testumgebung (2026-12-20), Entscheidung: Sylius 2.3.x statt 2.2.15, Sulu-Projektvorlage als Standard.** Zwei neue DDEV-Projekte,
die alten (`sylius-shop`, `sulu-bundles`) bleiben unberührt als Rückfallebene:
- `sylius-shop-23` (https://sylius-shop-23.ddev.site): Kopie von `sylius-shop` auf Sylius 2.3.5; Datenbank-Kopie mit angepasstem
  Channel-Hostnamen; Migrationen sind gefahren. Die drei Sylius-Bundles liefen ohne Änderung.
- `sulu-vorlage-shop` (https://sulu-vorlage-shop.ddev.site): Klon von `csaeum/SuluProjekt_Vorlage` (Sulu 3.0.13, Matomo, walkerOS, Consent,
  Altcha, Tailwind-Theme) plus `wsc/sulu-sylius-headless-bundle` und `wsc/sulu-shop-demo-theme` per Path-Repository auf Kopien unter
  `packages/`, OpenSearch als DDEV-Add-on. Name `sulu-vorlage` war bereits für dein Vorlagen-Projekt vergeben.
- Durchgespielt im Browser: Produktseite, Warenkorb, Übergabe an die Kasse (Sylius 2.3.5), Rücksprung, Suche (OpenSearch, mit Tippfehlern),
  walkerOS (Einwilligung, `walker.js`, `page view`/`product view`/`product add` im Collector) und die Übergabe mit gemeinsamer Kennung
  (`elbDeviceId` auf Sulu und Sylius gleich). Rechte und Admin-Tabs für Consent und walkerOS stehen, sechs Cookies sind dem Webspace zugeordnet.
- **Demo-Stand (2026-12-22, Einzelheiten `docs/demo.md`):** Startseite, Shop-Seiten mit Menü (zwei Ebenen) und Footer-Seiten angelegt, Sofortsuche im Chrome geprüft,
  Kauf bis Dankesseite geprüft (Bestellung 000000035, Nachnahme), Admin-Formular geprüft. **#15 behoben auf Branch `fix/order-complete-tracking`** (`order complete` von der Sulu-Dankesseite, im Chrome mit und ohne Einwilligung geprüft). Nicht geprüft: schmale Breite, Redakteursrolle, Kategorie `dresses` (404 unter `/k/…`).
  Anpassungen am Demo-Projekt (Seitenvorlage, `main_class`) und Footer-Fix im Theme-Repo (Branch `fix/footer-link-color`, nicht committet) stehen in `docs/demo.md`.
- **Neue Issues (2026-12-20):** Sylius-Bundle `wsc_syliusbundle_suluintegration` #13 (Token auf `~` → 403) und Sulu-Bundle #9 (403 wie verlorenen
  Warenkorb behandeln).
**Umzug (2026-12-14):** Das Repo liegt jetzt auf der neuen Forgejo-Instanz (`Sulu-Bundles/wsc_sulubundle_syliusheadless`) mit frischer
Historie (kein Tag, keine alten PRs). Push-Mirror nach GitHub läuft, Dependabot alerts sind aktiv. Die Issue-Nummern wurden neu
vergeben: offen sind #1 (mehrere Channels, alt #48), #2 (Omnibus-Preis, alt #51), #3 (Preisfilter, alt #53), #4 (Unterkategorien im
Produktlisten-Block, alt #54) und #5 (Bildschirmleser, `prod`-Kernel/Varnish, alt #85). Die 54 geschlossenen Issues der alten Instanz
stehen in `docs/changelog.md`. **Nummern ohne Vermerk weiter unten in dieser Datei sind alte Nummern.** Alte Issues #56 und #63
standen in der alten Statusdatei als unberührt, wurden dort aber geschlossen und sind erledigt.
**Aktives Issue:** #3 Preisfilter, Branch `feature/price-filter` (Sylius-Teil #12 ist gemergt). Code, Tests (726, nur der bekannte `ProductSmartContentSmokeTest` 87/88 rot), PHPStan und CS grün, im Chrome geprüft; fehlt: Commit, PR, CI, Merge.
Offen außerdem: Preisbasis-Rest (alt #75, hängt am Sylius-Bundle).
**Stand des Codes:** walkerOS-Abnahme (alt #68) abgeschlossen und auf `main`: Übergang Sulu → Shop mit derselben Kennung, Kauf-Pfad
und `order complete`, Verlauf mit Einwilligung, Widget `persistent`, Mini-Warenkorb, Kasse über den walkerOS-Übergang (alt #30),
`product add` folgt Variante und Preis, Warenkorb zeigt „zzgl. MwSt.", Warenkorb übersteht 403 der Shop-API (#9, PR #11). Einzelheiten:
`docs/architecture.md`, `CHANGELOG.md`. **Erster Tag `v2026-12-1` ist gesetzt (2026-12-22, `main` d08b2f6)**, Release mit ZIP auf Forgejo und auf GitHub.
**Beim Neustart zuerst prüfen:**
1. `git status` und `git log` auf `main`, keine offenen Branches, auch nicht auf dem Server.
2. Forgejo-MCP verbunden (`/mcp`), letzter CI-Lauf auf `main` grün.
3. DDEV-Projekte laufen: `sulu-vorlage-shop` und `sylius-shop-23` (neue Testumgebung), dazu die alten `sulu-bundles`, `sylius-shop` und
   `walkeros-local` (lokale walkerOS-Instanz, Container `walkeros-local-walker`, `walkeros-local-walkerOS`, `ddev-walkeros-local-web`
   nicht anhalten); bei 503 auf Produktseiten ist meist der Shop gestoppt.
4. Admin lädt (`https://sulu-vorlage-shop.ddev.site/admin/`, nicht weiss; nach `npm run build` der Website den Admin neu bauen).
5. Chrome offen und verbunden (`list_connected_browsers` nicht leer).

**Nächster Schritt:** Die Testumgebung abschließen (Kaufabschluss mit Dankesseite nur mit Christians Erlaubnis, walkerOS und Consent-Rechte im
Admin, Navigation und Startseite anlegen), dann entscheiden, ob sie die alten Projekte ersetzt. Danach die Issues: Sylius #10 mit
Kommentar „erledigt durch alt #27" schließen, dann Sylius #8 (Sender für Produktänderungen an die Suche), danach #4–#7 und #12
(Preisfilter, Gegenstück zu Sulu #3). Weitere Tags nur auf ausdrückliche Anforderung (Format `vJJJJ-MM-X`, nächster wäre `v2026-12-2`; vorher
`git fetch --tags` und im `CHANGELOG.md` den Abschnitt „Unveröffentlicht" nach dem Tag benennen, Release-Beschreibung kommt aus diesem Abschnitt).
**Blocker / Offene Fragen:**
- **#75 (Preisbasis):** Der Sylius-Endpunkt `GET /wsc/sulu/price-basis/{channel}/{productCode}` ist da und unter 2.3.5 geprüft (signiert 200,
  unsigniert 401); Sulu nutzt ihn (`PriceBasisClient`, `taxOnTop`). „suluintegration #26" heißt jetzt #10 und ist geschlossen
  (2026-12-20); `CHANGELOG.md` ist berichtigt. Offen: Channel `WEB_EUR` nicht gegengeprüft, Rabattbetrag im Warenkorb
  nicht angezeigt, Entscheidung zum Tracking (`price` netto oder `value` brutto).
- **#5 (alt #85):** Bildschirmleser, `prod`-Kernel mit Varnish, echte 375 px, echte getrennte Domains, erster Besuch ohne jedes Cookie
  (die Chrome-Erweiterung darf Cookies nicht per Skript löschen).
- Klick-Cookies (`_fbc`, `_fbp`, `_epik`) sind nur durch Unit-Tests abgedeckt; Wirkung von `internal_hosts` und die Kategorie-Route
  `/k/…` sind im Browser nicht belegt (Demo-Theme hat keinen Link auf eine Shop-Seite, Route im Testprojekt unbelegt).
- `SYMFONY_TRUSTED_PROXIES` ist im Testshop nicht gesetzt, `user.ip` im serverseitigen Event ist die Adresse des DDEV-Routers
  (Issue `wsc_syliusbundle_walkeros` #19).
- Angemeldeter Sylius-Kunde mit vorhandenem Storefront-Warenkorb nur per Design begründet; Sprachwechsel bei vorhandenem Warenkorb
  ungeklärt (#25).
- Im Walkeros-Bundle-Clone liegt der lokale Branch `test/walkeros-abnahme` (nur lokal, nicht mehr nötig) und eine nicht von mir
  stammende, uncommittete Änderung an `CICD-Actions.md` im Sylius-Walkeros-Clone (unangetastet). Ein Kommentar zum Cookie-Befund
  steht an `wsc_syliusbundle_walkeros` #24 und gehört in ein eigenes Issue.
**Stolperfallen:**
- **Sylius 2.3 (2026-12-20):** `sylius/sylius` ^2.3 lässt sich nur mit angehobenen Zahlungs-Plugins installieren: `sylius/paypal-plugin` 3.0
  (2.x verlangt `doctrine-migrations-extra-bundle ^0.2`, 2.3 braucht `^0.3`), `sylius/refund-plugin` 2.2 (2.1 braucht das entfernte
  `knp_gaufrette`), `flux-se/sylius-stripe-plugin` ^2.1 (2.0.2 hat die alte Signatur von `HttpResponseProviderInterface::supports()`),
  dazu Adyen 2.1 und Mollie 3.6. Befehl: `composer require "sylius/sylius:^2.3" "sylius/paypal-plugin:^3.0" -W`, danach
  `composer update sylius/refund-plugin sylius/adyen-plugin sylius/mollie-plugin -W` und das Stripe-Plugin. Die PayPal- und Core-Migrationen
  2026 sind PostgreSQL-only und werden unter MariaDB übersprungen. Sylius 2.2.15 und 2.3.5 sind beide Sicherheitsreleases (Stored XSS im Taxon-Baum).
- **`doctrine:schema:validate` im Shop meldet immer einen Fehler:** `wsc_sulu_handover_key` hat keine Entity (DBAL-Zugriff, Tabelle nur über die
  Migration); `schema:update --force` würde sie löschen. Die übrigen Abweichungen kommen von Mollie, Refund, Payment-Request und Messenger.
- **`composer audit` `sylius-shop-23`:** Am 2026-12-20 `browser-kit`/`dom-crawler` 7.4.27 und `masterminds/html5` 2.13.0 angehoben, seither keine
  Sicherheitsmeldung (nur 6 als aufgegeben markierte Pakete aus Sylius-Abhängigkeiten). Gilt nur für dieses Testprojekt, nicht für `sylius-shop`.
- **Warenkorb-Token auf `~` ergibt 403 (Sylius #13, Sulu #9):** Die Shop-API verweigert den Abruf (`GET orders/{token}`) für Token auf `~`
  (ca. 3 % aller) und antwortet für unbekannte Token ebenfalls mit 403 statt 404; Schreibzugriffe auf so einen Warenkorb gelingen (201).
  Sulu behandelt 403 beim Abruf jetzt wie 404 und ersetzt einen frisch angelegten `~`-Warenkorb sofort (PR #11, in `v2026-12-1`; gegen
  `sylius-shop-23` per Skript und im Chrome geprüft). Die Ursache im Shop ist offen (Sylius #13). Wegwerf-Warenkörbe der Tests in der Testkopie
  löschen: `state='cart'`, ohne Kunde, ohne Nummer (Stand 2026-12-21: die vom Chrome-Test sind noch nicht aufgeräumt).
- **GitHub-Release-Workflow:** Auf GitHub ist `GITHUB_TOKEN` keine Umgebungsvariable (anders als in Forgejo); der manuelle Checkout im Job
  `verify` bekam es erst durch PR #13. Ein „Re-run“ alter Läufe nimmt die alte Workflow-Datei; für `v2026-12-1` musste „Run workflow“ mit
  `tag` neu gestartet werden. Trivy kann beim Datenbank-Download an `ghcr.io` scheitern (vorübergehend): Forgejo-Lauf neu starten, Code nicht ändern.
- **walkerOS-Test lokal:** Der Collector `walkeros-local` braucht neben dem DDEV-Projekt die zwei Container `walkeros-local-walkerOS` und
  `walkeros-local-walker` (Stack `analytics-walkeros`); nach einem Neustart des Rechners stehen sie auf „Exited“, `docker start …` genügt. Das
  gemeinsame Geheimnis `WSC_WALKEROS_HANDOVER_SECRET` liegt im Sulu-Projekt in `.ddev/.env.web` (nicht in der DDEV-erzeugten `.env.local`).
- **Shop-Seiten ohne Kopf und Stylesheet:** Ein Projekt braucht `templates/bundles/WSCSuluSyliusHeadlessBundle/layout.html.twig` (erbt von
  `base.html.twig`, gibt `block('head')` aus), sonst nutzen die Shop-Seiten das Notlayout des Bundles.
- **Die README des Demo-Themes ersetzt die ganze `base.html.twig`:** In der Sulu-Vorlage würde das Firmen-Snippet, JSON-LD, Top-Leiste, Consent und
  walkerOS verwerfen. Stattdessen nur die Blöcke `header` und `footer` der Vorlage-Basis auf die Teile des Themes umstellen.
- **Rücksprung-Ziele (`return_url`, `thank_you_url`) in `wsc_sylius_sulu_integration.yaml` des Shops** müssen auf das jeweilige Sulu-Projekt zeigen
  (Vorlage-Projekt: `/cart` und `/cart/thanks`, ohne `/de`).
- **Kategorie-Slugs sind je Sprache zufällig (Testdaten):** `dresses` heißt auf Deutsch `category/et-enim-provident`, `caps` nur `caps`. Ein 404 auf
  `/k/dresses` ist kein Bundle-Fehler.
- **Vorlage und DDEV:** Der Projektname `sulu-vorlage` ist für das Vorlagen-Projekt unter `Komplett-Projekte` vergeben; Testprojekt heißt
  `sulu-vorlage-shop`. Dafür Domain im Webspace, `DEFAULT_URI` und `SULU_MCP_SERVER_URL` über `web_environment` in `.ddev/config.yaml` setzen
  (nicht in `.env.dev`). Die Vorlage nutzt MariaDB 10.6.
- **CI-Funde der neuen Gates (2026-12-05):** Das Theme-Repo braucht `vcs`-Repositories in der `composer.json` für die beiden Bundles,
  sonst scheitert `composer update`. Semgrep-Ausnahmen immer als `{# nosemgrep: <volle-regel-id> — Grund #}` in der Zeile davor.
  Im Stack hielten ungenutzte nginx-Module (`/etc/apk/world`) den alten nginx fest, `apk upgrade` allein genügte nicht.
  `.trivyignore` im Stack (node-tar im Basis-Image) läuft am 2027-02-28 ab und erzwingt die erneute Prüfung.
- **Preisbasis (#75):** Netto oder brutto hängt an Steuerkategorie und Satz (`included_in_price`), nicht am Channel. Nie selbst
  rechnen, nur die Felder des Shops zeigen (`itemsSubtotal`, `taxExcludedTotal`, `taxIncludedTotal`).
- **Übergang im DDEV:** Das Shop-Bundle verlangt `https` für `walker_url`; der lokale Collector läuft deshalb über das DDEV-Projekt
  `walkeros-local` (Dateien unter `dev/` im Stack-Repo, Anleitung `dev/README.md`). Testprojekt Sulu: `shop_handover` und
  `internal_hosts` in `wsc_sulu_walkeros.yaml`, Route `config/routes/wsc_walkeros_handover.yaml`. Der gemeinsame Schlüssel steht in beiden
  `.env.local` (nicht im Repository). Die Tabelle `wsc_walkeros_order_context` ist im Testprojekt nicht angelegt.
- **Zwei Voraussetzungen für den Test:** Der Dienst `walkeros` muss in der Cookie-Liste des Consent-Bundles stehen (Kategorie Analyse),
  sonst zählt Analyse als abgewählt (`a0m1`). Das Cookie `elbDeviceId` der Sulu-Domain entsteht nur mit einem `walker.js` aus Stack-`main`;
  `walker.js` liegt eine Stunde im Browser-Cache.
- **Das Testprojekt hat nie Migrationen gefahren** (`Current 0`, 17 offen): nie `migrate`, nur einzelne Änderungs-Migrationen per
  `doctrine:migrations:execute --up`. Die Kopie von `wsc_sulubundle_walkeros` unter `ddev/sulu-bundles/packages/` hat kein `.git`; Arbeitskopie
  liegt unter `Forgejo/Sulu-Bundles/wsc_sulubundle_walkeros`, per `rsync` gespiegelt.
- **`pagetype` im Demo-Theme:** Der `<body>` gehört dem Tailwind-Basislayout. Das Theme setzt im Fuß ein verstecktes Element mit
  `wsc_elb_globals(...)`; `walker.js` liest `data-elbglobals` von jedem Element.
- **Ohne `{{ wsc_cookie_consent() }}` im Theme gibt es kein `window.wscConsent`:** Der Verlauf bleibt dann immer im `sessionStorage`
  (gewollt: fehlende Schnittstelle = keine Einwilligung). Das Consent-Skript ist `defer`: Eigene Skripte erst bei `DOMContentLoaded` zugreifen lassen (#45).
- **Widget fehlt auf einer Seite, wenn die Vorlage nicht von `base.html.twig` erbt** (Testprojekt: `shop-page.html.twig`): Eine Seitenvorlage
  mit eigenem Layout bindet das Widget selbst ein (`docs/setup.md`).
- **Admin weiss oder Feld „not registered":** Theme-Build leert vermutlich `public/build/admin`; nach einem Update
  des Tailwind-Theme-Bundles ist dessen Kopie unter `assets/admin/node_modules` veraltet. Vorgehen in `docs/setup.md`.
- **Ein Block-Typ in `<types>` ohne Definition legt die Seitenbearbeitung lahm** (Ladekreis, Konsole:
  `can't resolve reference #/definitions/…`); das neue Theme-Bundle hat `cta` nicht mehr.
- **Geheimnis und `return_url` müssen auf beiden Seiten zusammenpassen:** `WSC_SULU_SHARED_SECRET`
  in beiden `.ddev/.env.web` (nach Änderung `ddev restart`); `return_url` im Shop ist die echte Sulu-
  Warenkorbseite (`/de/cart`, nicht `/warenkorb`) — sonst landet der Rücksprung auf einer 404.
- **Signatur über den Pfad `/wsc/sulu/handover`:** Liegt der Shop unter einem Unterpfad, stimmt sie nicht.
- `ddev exec` verschluckt Backslashes in Klassennamen → `ddev exec sh -c "…"` mit `\\` im Bash-Doppelstring.
- **PATCH `orders/{token}` gibt 405**, der Warenkorb nimmt `PUT` (Gutschein).
- **`orderPromotionTotal` ist netto, `itemsTotal` brutto** — nicht gegeneinander anzeigen.
- **Symfony meldet `private` bei jeder Antwort ohne Cache-Angabe** — darauf nicht prüfen.
- `php-cs-fixer fix` im DDEV ändert die **Kopie**; Korrekturen in den Quellcode zurückholen.
- **Ein Mock-Test fängt Logs der Framework-Schicht nicht** (Token stand im `http_client`-Log).
- `php` gibt es nur im DDEV; Skripte per `ddev exec sh < datei`.
- Forgejo-MCP: `merge_pull_request` → 422, lokal mergen (Dauerfreigabe, siehe Memory).
- **Gitleaks meldet Dummy-Geheimnisse in Test-Konstanten** (`a-test-secret-…`): Fingerprint mit Begründung in `.gitleaksignore`.
- **Shop-API ignoriert den Filter `code` auf `/products` stillschweigend:** Produkte einzeln über `products/{code}` holen.

## Streng beachten (prüft kein Test)

- Geheimnis nur als Umgebungsvariable; nie in Repository, Log oder URL. Order-Token nie in einer
  Browser-URL.
- Übergabe-Antwort nur folgen, wenn sie am Shop-Host liegt.

## Vorheriger Stand — 2026-09-21

**Aktives Issue:** keines. #24 (Hreflang für Shop-Seiten) ist umgesetzt, getestet,
dokumentiert, committet (Code und Doku getrennt), kommentiert und geschlossen; der
dabei mitgefundene Regressionsfehler aus #23 ist im selben Zug behoben. PR #67 ist
gegen `main` gemergt (CI grün, Commit `96a42e8`), der Feature-Branch
`feature/hreflang-shop-seiten` ist remote und lokal gelöscht. Milestone
`v0.4.0 Shop-SEO` ist damit komplett (#21–#24 erledigt).

**Versionierung neu begonnen:** Das Projekt hatte bisher **keinen einzigen Git-Tag**
und kein Versionsfeld — trotz laufender Arbeit seit #2. Auf Wunsch des Betreibers ist
lokal der erste Tag `v0.1.0` angelegt (`git tag -a v0.1.0 -m "Release v0.1.0"`), **noch
nicht gepusht**. Ein Push von `v*` löst laut `CICD-Actions.md` den `build-release`-Job
aus (baut das Paket, veröffentlicht es aber noch nicht, siehe #39) — braucht daher noch
die ausdrückliche Freigabe zum Push.

**Erledigt diese Sitzung:**

1. **Gefundener Fehler in #23 (live auf `main`):** Das reale Testprojekt-Webspace
   `website` ist zweisprachig (`en` ohne Präfix, `de` mit `/de`) — anders als die
   #23-Doku fälschlich annahm. `SitemapWebspaceResolver` lieferte dafür korrekt zwei
   Sprach-Tupel, aber `ShopUrlGenerator::slugPath()` kennt kein Sprachpräfix: jedes
   Produkt und jede Kategorie stand doppelt in der Sitemap, einmal korrekt (`en`) und
   einmal ohne das nötige `/de` (falsch, identisch zur `en`-Adresse). Die „176 Adressen"
   der #23-Abnahme waren tatsächlich 88 eindeutige Produkte, doppelt gezählt.
2. **Gemeinsamer Fix:** neue Klasse `ShopAbsoluteUrlResolver`
   (`src/Routing/`), die `WebspaceManagerInterface::findUrlByResourceLocator()` direkt
   aufruft — derselbe Mechanismus, über den Sulu selbst die Canonical-Adresse einer
   echten Seite bildet, nur mit Host/Schema als Wert statt aus einer ambienten Anfrage.
   `ProductSitemapProvider` und `TaxonSitemapProvider` nutzen ihn jetzt statt
   `slugPath()`.
3. **#24 Hreflang:** neue Klasse `HreflangResolver` (`src/Seo/`), die je Produkt/Kategorie
   die Adresse in jeder Sprache desselben Webspace liefert — Nachschlag über den
   stabilen `code` (nie über den Slug, der pro Sprache echt unterschiedlich ist, siehe
   #23-Fund zu Taxon-Slugs), Übersetzungs-Fallback überlässt das Bundle bewusst Sylius
   selbst (live geprüft: `de_CH` → `de_DE`-Text, `fr` → Channel-Standardsprache).
   `ProductPageController`/`CategoryPageController` berechnen die Alternates in
   `templateVariables()` (wie `robots`) und übergeben sie als `alternates` an die
   Templates, die daraus `<link rel="alternate" hreflang="…">` im `head`-Block rendern.
4. **Bewusst nicht umgesetzt:** hreflang über mehrere Domains (`.de`/`.at`/`.ch`, je
   eigener Sylius-Channel) — das Bundle spricht heute mit genau einer
   Sylius-API-Basis-URL; das ist Aufgabe des Domain-Switchers aus Phase 7 (#32–#34).
   Begründung in `docs/architecture.md` und `README.md`.

**450 Tests grün** (Test-Lücke aus #23 geschlossen: `ProductSitemapProviderTest` und
`TaxonSitemapProviderTest` laufen jetzt gegen eine echte zweisprachige Kanal-Konfiguration
mit einem `WebspaceManagerInterface`-Stub, der Sulus Präfix-Verhalten nachbildet — vorher
hätten sie den Regressionsfehler nie gefangen; neu: `HreflangResolverTest`), php-cs-fixer
und PHPStan Level 8 ohne Befund.

**Im DDEV real geprüft:**

| Prüfung | Ergebnis |
|---|---|
| `/sitemaps/wsc_sylius_products-1.xml` | 176 `<loc>`, alle **eindeutig** (88 `en` ohne Präfix + 88 `de` mit `/de`) |
| `/sitemaps/wsc_sylius_taxons-1.xml` | 20 `<loc>`, alle eindeutig |
| `/p/adventurous-aurora-cap` und `/de/p/adventurous-aurora-cap` | je zwei `<link rel="alternate">`, reziprok korrekt |
| `/k/category/t-shirts` und `/de/k/t-shirts` (echte, unterschiedliche Slugs) | Alternates verweisen korrekt aufeinander |
| `BMW_Oregon` (Übersetzungs-Fallback-Kandidat) | Alternates vorhanden, Beschreibung je Sprache unterschiedlich |

**Nächster Schritt:** Freigabe einholen, ob `v0.1.0` gepusht wird (`git push origin
v0.1.0`) — löst `build-release` in der CI aus. Danach: nächstes offenes Issue aus
Milestone `v0.5.0 Warenkorb` (#25–#29) angehen.

**Offen zu #19/#60:** Der **Artikel**-Pfad ist nicht real gelaufen (das Testprojekt hat
keine Artikel). Im Testprojekt liegt die Suchseite auf `shop-search`, weil `/search`
bereits eine Seite des Theme-Bundles ist. Die Bedienung des Overlays (Tippen, Pfeiltasten,
Escape) hat der Betreiber von Hand geprüft und für gut befunden.

**Offen zu #58:** Der **Sender** auf Sylius-Seite fehlt — als
`Sylius-Bundles/wsc_syliusbundle_suluintegration` **#18** erfasst.

**Offene Issues aus früheren Sitzungen:** #51 (Omnibus-Preis), #53 (Preisfilter, gehört ins
Sylius-Bundle), #54 (Unterkategorien im Produktlisten-Block), #56 (Optionswerte in einem
Aufruf statt einem je Wert).

**Blocker / Offene Fragen:**
- **Überholt (diese Sitzung):** Hier stand, der Sulu-Webspace führe nur `en` und eine
  zweite Sprache sei zurückgestellt. Das Webspace `website` ist inzwischen tatsächlich
  zweisprachig (`en` ohne Präfix, `de` mit `/de`) — live bestätigt bei der Recherche zu
  #24, siehe oben. Sprachabhängige Marker sind damit real geprüft, nicht nur über Tests.
- **Nur ein Channel ist erreichbar**, weil Sylius den Channel über den Hostnamen der
  API-Adresse bestimmt. Als #48 erfasst; heute bricht eine falsche Zuordnung mit Klartext ab,
  statt fremde Preise zu liefern.
- Der Registrar schreibt aus dem Website-Kernel in die Datenbank (bei Neuentdeckung und bei
  Slug-Änderung, sonst nie). Sollte das im Betrieb stören, lässt es sich hinter einen Schalter
  oder in einen Befehl verlagern, ohne dass sich am Routing etwas ändert.
- **Omnibus-Preisangabe offen (#51):** `lowestPriceBeforeDiscount` liefert die API mit, im
  Testbestand ist sie bei 0 von 100 Varianten gesetzt und kein Produkt ist reduziert. Der Issue
  hält fest, dass der Testshop dafür erst herabgesetzte Produkte braucht.
- **Preisfilter offen (#53):** Die Kategorieseite bietet ihn nicht an, weil die Shop-API ihn
  nicht kennt. Er braucht einen eigenen API-Filter im Gegenstück `wsc_syliusbundle_suluintegration`.
- **Unterkategorien im Produktlisten-Block (#54):** Der Block zeigt seit jeher auch die Produkte
  der Unterkategorien — das war bis #18 falsch dokumentiert. Ob das steuerbar sein soll, ist zu
  entscheiden.
- In `docs/architecture.md` sind mehrere Entscheidungen bewusst als **offen** markiert
  (Cache-Strategie für personalisierte Bereiche #28, Ablage „zuletzt angesehen" #45). Sie
  sind dort nachzutragen, sobald sie fallen — nicht anderswo. Das Verhalten bei
  Shop-Ausfall ist mit #20 entschieden und dort beschrieben.

**Stolperfallen:**
- **Eine frühere Diagnose in dieser Datei war falsch — und darüber entstand ein zweiter,
  unentdeckter Fehler.** Ursprünglich stand hier, `RouteGeneratorInterface::generate(...,
  ABSOLUTE_URL)` scheitere für unbesuchte Seiten, weil sie Sulus **persistierte**
  Routentabelle abfrage. Das ist falsch: Ein Blick in Sulus eigenen Quellcode
  (`PageWebspaceRouteGenerator::generate()`) zeigt, dass sie letztlich nur
  `WebspaceManagerInterface::findUrlByResourceLocator()` aufruft — reine
  Portal-Auflösung, keine Datenbank. Die echte Ursache des ursprünglichen Absturzes
  (`WebspaceUrlNotFoundException` live im Testshop) wurde nicht weiter verfolgt, weil der
  Ersatz — `ShopUrlGenerator::slugPath()` — den Absturz vermied, aber **kein
  Sprachpräfix** kennt. Das reale Testprojekt-Webspace `website` ist zweisprachig
  (`en`/`de`), und `SitemapWebspaceResolver` lieferte dafür korrekt zwei Sprach-Tupel —
  `slugPath()` baute für beide dieselbe, präfixlose Adresse: **jedes Produkt und jede
  Kategorie stand doppelt in der Sitemap**, unentdeckt bis zur Recherche für #24. Fix:
  `ShopAbsoluteUrlResolver` ruft `findUrlByResourceLocator()` jetzt direkt auf, mit
  Host/Schema als Wert übergeben statt aus einer ambienten Anfrage — trägt seit #24 auch
  die Hreflang-Alternativen. Details in `docs/architecture.md`, Abschnitte #23 und #24.
- **Test-Fixtures, die "der Wahrheit zuliebe" einsprachig sind, fangen eine
  mehrsprachige Regression nie.** `ProductSitemapProviderTest`/`TaxonSitemapProviderTest`
  liefen bis zu dieser Sitzung gegen eine Kanal-Konfiguration mit genau einer Sprache —
  der oben beschriebene Doppel-Eintrag-Fehler wäre mit dieser Testabdeckung nie
  aufgefallen. Seit dieser Sitzung laufen beide gegen eine echte zweisprachige
  Konfiguration mit einem `WebspaceManagerInterface`-Stub, der Sulus Präfix-Verhalten
  nachbildet.
- **Die Beispieldaten enthalten mehr Taxons, als die vier gepflegten Kategorien
  vermuten lassen.** Neben `t_shirts`/`caps`/`dresses`/`jeans` (Slug `category/<name>`)
  erzeugt der Fixture-Generator weitere, zufällig benannte Wurzel-Taxons — einer davon
  trägt zufällig den blossen Slug `t-shirts` (ohne `category/`-Vorsatz), eine völlig
  andere Kategorie als die gepflegte `category/t-shirts`. Beim Stichproben-Testen einer
  Sitemap-Adresse zählt deshalb der tatsächlich gemeldete Slug, nicht der aus der
  Erinnerung vertraute Kategoriename.
- **Der Variantenname verdoppelt den Produktnamen — je nach Shop-Konfiguration.** Am
  Testprodukt „BMW Leder | Oregon" liefert `ProductVariant::$name` „BMW Leder | Oregon
  blau", nicht nur „blau". Eine Slugifizierung des Namens hätte den Produktnamen in der
  Adresse verdoppelt. Die Labels der Optionswerte sind davon nicht betroffen — deshalb
  bildet `VariantSlugGenerator` aus ihnen, nie aus dem Variantennamen.
- **`ShopApiMock::onPath()` — die letzte Registrierung gewinnt.** Baut ein Test zuerst eine
  test-eigene Antwort auf einen Pfad und danach den Controller, überschreibt der
  Controller-Aufbau (der seine eigenen Standard-Mocks registriert) die Testantwort wieder
  stillschweigend. Reihenfolge: Controller zuerst bauen, danach die eigene Antwort
  überschreiben, erst dann aufrufen.
- **Eine noch nie ausgelieferte Variantenadresse ist ein echtes SEO-Risiko, kein
  Randfall.** Nach einem geleerten Cache oder mit einem von einer Suchmaschine noch
  bekannten Link träfe der bisherige Weg (nur der volle Slug als Produkt) auf ein echtes
  404 — die Search Console meldete den Fehler dem Shop, obwohl er bei uns läge. Der
  Rückweg über Präfix-Zerlegung (`ShopRouteLoader::resolveVariant()`) ist deshalb kein
  „nice to have".
- **Der Katalog-Cache verdeckt den Ausfall.** Mit gefülltem Cache liefert ein gestoppter
  Shop weiter `200` auf allen Seiten — der 503 erscheint erst nach
  `bin/console cache:pool:clear --all`. Wer das übersieht, hält die Änderung für wirkungslos.
- **Ein gestoppter Sylius antwortet mit 404, nicht mit 500.** Genau daraus wurde vorher
  „das Produkt gibt es nicht mehr". Ein 404 der Shop-API bedeutet nur beim Abruf eines
  einzelnen Objekts „weg" — beim Channel-Abruf bedeutet er „Shop weg".
- **Sulu wählt Fehlerseiten über den Webspace**, nicht über
  `templates/bundles/TwigBundle/Exception/`. Ohne `<template type="error-503">` in der
  Webspace-XML bleibt die eigene Vorlage unbenutzt, ohne jede Meldung.
- **Der `meta`-Block des Sulu-Skeletons setzt `index,follow` samt Canonical** auf die
  aufgerufene Adresse — auf einer Fehlerseite ist beides falsch. Der Block wird
  überschrieben, nicht ergänzt.
- **Fehlerseiten lassen sich im Entwicklungsbetrieb ansehen** (`/_error/404`,
  `/_error/503`); mit `debug=true` zeigt ein echter Fehler dagegen Symfonys eigene Seite.
- **Ein Twig-Include kann keine Variable zurückgeben.** Steht dasselbe Formular zweimal
  auf einer Seite, liegt auch sein Skript zweimal im Quelltext — der Merker im Skript
  verhindert nur die doppelte Ausführung. Die Entscheidung „einmal je Anfrage" braucht
  einen Dienst (`SearchScriptExtension`), und der braucht `ResetInterface`, sonst bekäme
  in Long-Running-Betriebsarten nur die erste Seite ihr Skript.
- **Rendert ein Test die echten Templates, kennt er auch jede neue Twig-Funktion.** Nach
  dem Einbau von `wsc_sylius_search_script_needed()` brachen neun Seiten-Tests ab, bis die
  Extension im Test-Twig registriert war.
- **`/search` ist im Testprojekt belegt.** Dort liegt eine Seite des Theme-Bundles
  („Showing 0 results for …") — keine Symfony-Route, sondern eine Sulu-Seite, und Sulus
  Loader (Priorität 100) gewinnt gegen den des Bundles (10). Beide antworten mit `200`;
  unterscheidbar sind sie nur am Inhalt: die fremde Seite trägt `index,follow` und
  beantwortet `?q[]=x` mit 400, die eigene `noindex,follow` und 200. Die Suchseite liegt im
  Testprojekt deshalb auf `shop-search`.
- **Überholt (Stand zur Zeit von #19/#60):** Der Testwebspace hatte damals kein
  Sprachpräfix, `/de/…` war durchgehend 404. Inzwischen ist `website` zweisprachig
  (`en` ohne Präfix, `de` mit `/de`, siehe #24) — ein 404 auf `/de/…` bedeutet seither
  wieder etwas, wenn er dort auftaucht.
- **Der deutsche Index enthält keine Sulu-Inhalte**, weil die Seiten des Testprojekts nur
  auf Englisch existieren (`…_de`: 87 Dokumente, `…_en`: 93). Die Inhalte-Gruppe lässt sich
  nur gegen den englischen Index prüfen.
- **Ein Steuerzeichen im Suchbegriff darf kein Trenner werden.** Ersetzt man es durch ein
  Leerzeichen, zerfällt `jea<NUL>ns` in „jea ns" — zwei Wörter, die es nicht gibt, und die
  Abfrage verlangt jedes davon. Zeilenumbruch und Tabulator dagegen **sind** Trenner.
- **Die Trefferadresse löst den Webspace selbst auf**, wie `wsc_sylius_product_url()` auch.
  In Tests braucht es dafür einen `RequestAnalyzer`-Stub; ohne ihn bricht das Rendern mit
  `ShopContextException` ab.
- **Die Entität aus einem Sulu-Ereignis trägt nicht alles.** Ohne die Select-Gruppe der
  Website fehlt ihr die **Route** — das Dokument hatte dann keine Adresse und wurde still
  verworfen, die Seite verschwand beim Veröffentlichen aus dem Index. Inhalte deshalb im
  Listener über das Repository neu laden, nicht aus dem Ereignis übernehmen.
- **`--only` darf keinen frischen Index anlegen** (nach dem ersten Versuch waren alle
  Produkte weg), und eine Teilaktualisierung entfernt nichts: Gelöschtes verschwindet erst
  beim vollen Lauf.
- **Sulu verlangt eager geladene Dimensionen.** `ContentManager::resolve()` bricht im
  Debug-Modus mit „Dimension contents must be eager-loaded" ab, wenn beim Laden die
  Select-Gruppe fehlt (`GROUP_SELECT_PAGE_WEBSITE` bzw. `..._ARTICLE_WEBSITE`). Im Betrieb
  lädt Sulu still nach — eine Abfrage je Seite, ohne dass es auffällt.
- **In den Blockdaten sieht Technik aus wie Text.** `marginTop: mt-5`, `style: one_column`,
  `sortMethod: ASC` und Produktcodes stehen gleichberechtigt neben dem redaktionellen Text;
  beim ersten Lauf fand „left" jede Seite. Nur eine Positivliste hilft, keine
  Ausschlussliste.
- **Ein Teil-Neuaufbau ist kein Neuaufbau.** `--only` darf keinen frischen Index anlegen,
  sonst fehlt die andere Quelle — nach dem ersten `--only=content` waren alle Produkte weg.
  Und: Eine Teilaktualisierung entfernt nichts; Gelöschtes verschwindet erst beim vollen
  Lauf.
- **Aufräumen gehört ins `finally`.** Bricht der Lauf mit einer Ausnahme ab, mit der niemand
  gerechnet hat, bleibt sonst ein angelegter, nie scharf geschalteter Index stehen — genau
  so geschehen.
- **PHPUnit 12 will Stubs statt Mocks**, wenn keine Erwartungen konfiguriert sind:
  `createStub()` statt `createMock()`, sonst meldet jeder Test eine Notice.
- **`$closure?->()` gibt es in PHP nicht.** Der Null-Safe-Operator taugt nicht zum Aufruf
  einer Closure; nötig ist `$closure?->__invoke(…)`. Der Parse-Fehler zeigt dabei auf die
  Aufrufzeile, nicht auf die Deklaration.
- **Eine Arrow-Funktion kann nicht `: void` sein.** `fn () => $io->text(…)` gibt den Wert
  des Ausdrucks zurück; mit `: void` ist es ein Fatal Error. Für Rückrufe ohne Rückgabe
  braucht es die lange Form.
- **Kategorienamen kommen nicht vom Produkt.** `productTaxons` nennt nur Adressen, deren
  Auflösung je Zuordnung einen Aufruf kostet (~29 s im Testbestand). Der Weg über je eine
  gefilterte Produktliste je Kategorie kostet ~3 s — und liefert dank Unterbaum-Filter auch
  die Elternkategorien mit.
- **Der deutsche Analyzer verschluckt Stoppwörter.** Eine Suche nach `uns` oder `über`
  findet die Seite „Über uns" **nicht** — beides entfernt `german` beim Indizieren wie beim
  Suchen. Gewolltes Verhalten, sieht beim Ausprobieren aber wie ein kaputtes Mapping aus.
  Für Prüfungen nur Begriffe nehmen, die keine Stoppwörter sind.
- **Der Bulk-Endpunkt meldet abgelehnte Dokumente mit Status 200.** Der Hinweis steht in
  `errors` und in den einzelnen `items`. Wer nur den Statuscode prüft, hält einen halben
  Index für einen vollen; `bulkIndex()` wertet das deshalb aus.
- **Analyzer und Mapping eines bestehenden Index sind nicht änderbar.** Ein neues Feld oder
  ein anderer Analyzer verlangt einen Neuaufbau — genau dafür sind Alias und
  Zeitstempel-Index da.
- **`$BUNDLE_DIR` gibt es im Container nicht.** `docs/setup.md` und `CICD-Actions.md`
  nannten diese Variable für die Prüfbefehle; im Web-Container bricht das mit
  `unbound variable` ab. Beide Dateien sind berichtigt, der Pfad lautet
  `/var/www/html/packages/wsc_sulubundle_syliusheadless`.
- **Nach `composer update` von Sulu ist der Admin-JS-Build veraltet** — und `npm install`
  allein erneuert ihn **nicht**: Die Sulu-JS-Quellen liegen als Kopien unter
  `assets/admin/node_modules/sulu-*` und werden von npm für aktuell gehalten. Erkennbar an
  „There is no field with key … registered", während Nachbarfelder derselben Formulardatei
  in der Liste stehen. Vorgehen in `docs/setup.md`.
- **`controllers: routing.controllers` überschreibt präfixierte Vendor-Routen.** Der Eintrag
  aus `config/routes.yaml` lädt die `#[Route]`-Attribute **aller** Controller-Dienste, auch
  aus `vendor/`, **ohne Präfix** — und `SuluKernel` liest `config/routes.yaml` **nach**
  `config/routes/*`. Ein Import mit `prefix: /admin` gehört deshalb in `config/routes.yaml`
  unterhalb von `controllers:`, sonst verliert ein Teil der Routen sein Präfix und fällt aus
  der Firewall `^/admin`. Beim MCP-Bundle war genau das der Grund, warum der
  Zustimmungsdialog „Die Autorisierungsanfrage konnte nicht geladen werden" meldete.
- **Sulus eigene Suche bleibt auf Seal/Loupe — die Site-Suche nicht.** Sulu 3 nutzt
  `cmsig/seal` im Kern (`AdminCategoryIndexListener` u. a.); im Testprojekt läuft dafür der
  **Loupe**-Adapter (`SEAL_DSN=loupe://…/var/indexes`). Das bleibt unangetastet. Für die
  Site-Suche reicht es **nicht**: `SearchCondition` trägt kein Fuzziness-Feld, und der
  Loupe-Adapter reicht die Typo-Schwellen nicht durch (`jens` findet keine „Jeans"). Deshalb
  der eigene OpenSearch-Index aus #58 — die Messungen dazu stehen in #58 und #19.
- **Für Sulu 3 + Sylius 2 gibt es keine fertige Integration.** Die offiziellen Repos
  `sulu/SuluSyliusConsumerBundle` (Sulu ^2.4) und `sulu/SuluSyliusProducerPlugin`
  (Sylius 1.12–1.14) sind eine Generation zurück; alle Filter- und Suchplugins auf
  addons.sylius.com bedienen das **Twig-Storefront**, nicht die Shop-API. Geprüft am
  2026-09-15, nicht erneut recherchieren.
- **`hydra:search` gilt je Endpunkt, nicht je API.** Für `/products` hatten wir es gelesen,
  für `/product-options` nicht — und deshalb bei #17 je Optionswert einen eigenen Aufruf
  gebaut. `?productCode=` liefert Gruppen **und** Werte in je einem Aufruf (#56).
- **Der Kategoriefilter der Shop-API schliesst den Unterbaum ein.** `productTaxons.taxon.code`
  arbeitet auf dem Baum, nicht auf der einzelnen Zuordnung: Ein Produkt mit genau einem
  `productTaxon` (`mens_t_shirts`) wird von `t_shirts` gefunden, und die vier Wurzelkategorien
  ergeben zusammen genau den Katalog (23 + 17 + 30 + 17 = 87). Ohne dieses Verhalten wäre
  `/k/t-shirts` leer. Mehrfach angegeben ist der Filter **ODER**-verknüpft. Der Parameter
  `taxon=` dagegen braucht die **vollständige Adresse**; mit dem blossen Code sind es 0 Treffer.
- **`page=0` beantwortet die Shop-API mit HTTP 400**, nicht mit 404 und nicht mit Seite 1 —
  ebenso `page=-1` und `page=abc`. Eine Seitenzahl aus der Adresse muss deshalb geklemmt werden,
  bevor sie den Shop erreicht. Eine Seite **jenseits** der letzten antwortet dagegen mit 200 und
  leerer Liste; den 404 macht die Kategorieseite selbst.
- **`InputBag::get()` wirft bei einem Array-Wert.** `/k/jeans?page[]=3` endete mit HTTP 400
  statt mit der ersten Seite. Adresszusätze werden deshalb über `all()` gelesen und einzeln
  geprüft, nie über `get()`.
- **`{{ block('head') }}` bricht ab, wenn die Seite den Block nicht hat.** Ersetzt ein Projekt
  das Layout des Bundles, muss es den Block ausgeben — und jede Seitenvorlage des Bundles bringt
  ihn mit, notfalls leer. Beim Nachrüsten im Testprojekt lieferten sonst **alle** Produktseiten
  HTTP 500.
- **Es gibt keinen Preisfilter.** `?price[gt]=5000` steht nicht in `hydra:search` und wird
  stillschweigend übergangen (87 statt weniger Treffer). Als #53 erfasst; er gehört als echter
  API-Filter ins Sylius-Bundle, nicht als Schnitt in PHP.
- **Sprachen hängen am Channel, nicht am Shop.** Die Beispieldaten enthalten alle
  Übersetzungen (11 Taxons in acht Sprachen), aber `sylius_channel_locales` gibt nach der
  Installation nur `en_US` frei. Die API antwortet dann englisch, egal was angefragt wird
  — ohne Fehlermeldung. Freigabe siehe `docs/setup.md`; ohne sie schlägt der Sprach-Teil
  des Smoke-Tests fehl.
- **Der Channel folgt dem Hostnamen der API-Adresse**, nicht der Konfiguration.
  `channel_code` beschreibt nur die Erwartung und wird gegen `GET /channels` geprüft.
  `?_channel_code=` gibt es nur bei `kernel.debug` und ist kein Weg für den Betrieb.
- **Produktsuche: nur `translations.name` filtert.** `?search=` und `?name=` liefern den
  ganzen Katalog (87 statt 17), werden also stillschweigend übergangen. `hydra:search` in
  jeder Listenantwort nennt die tatsächlich unterstützten Filter — **ein Filter nach
  Produktcode ist nicht dabei**, ausgewählte Produkte werden deshalb einzeln geholt.
- **Admin-Routen müssen im Projekt eingehängt werden** (`config/routes/sulu_admin.yaml`).
  Fehlt der Eintrag, erscheint das Auswahlfeld, bleibt aber leer — der Admin erklärt den
  404 nicht. Siehe `docs/setup.md`.
- **Eine Auswahl braucht `list` **und** `detail` in `sulu_admin.resources`.** Fehlt
  `detail`, wird die Seitenbearbeitung im Admin **weiss**: Die Einzelauswahl verlangt die
  Route beim Formularaufbau und wirft, bevor etwas gezeichnet ist. Der Fehler steht nur in
  der Browser-Konsole, nicht im Symfony-Log — beim Ausprobieren genau so passiert.
- **Optionen und Attribute sind zweierlei — und nur Optionen sind filterbar.** Die Shop-API
  kennt keinen Filter nach Attributen; `?optionValues[]=…` dagegen filtert und ist **UND**-
  verknüpft (Grösse S: 51 Varianten, Höhe Petite: 85, beides zusammen: 17). Was filterbar sein
  soll, gehört im Shop in eine Option oder ein Taxon.
- **Die Namen der Optionswerte kosten je einen Aufruf.** `/product-options/{code}` nennt seine
  Werte nur als Adressen, eine Liste dazu gibt es nicht (`/values` → 404). Sie aus
  `variant.name` abzulesen funktioniert nur scheinbar: Bei zwei Auswahlgruppen steht dort
  bereits „S Petite".
- **Produktangaben hängen an einem eigenen Unterpfad.** `/products/{code}/attributes` liefert
  sie fertig übersetzt; am Produkt selbst gibt es **kein** `attributes`-Feld — wer nur die
  Produktantwort ansieht, hält sie für nicht vorhanden.
- **Ein zurückgenommener Slug kollidiert mit seiner eigenen Weiterleitung.** Wird ein Slug im
  Shop geändert und später wieder zurückgesetzt, lässt `ro_routes` den Eintrag nicht auf die
  alte Adresse zurück: Webspace, Sprache und Slug sind eindeutig
  (`Duplicate entry … for key 'ro_routes_unique'`), und die Adresse gehört inzwischen dem
  Historie-Eintrag. Ohne Behandlung bleibt eine Weiterleitung stehen, die im Kreis zeigt. Der
  `ShopRouteRegistrar` räumt die **eigene** frühere Weiterleitung deshalb vorher weg; am
  laufenden System genau so aufgetreten.
- **Beim Folgen der Slug-Weiterleitung fällt `localeCode` weg.** `products-by-slug` und
  `taxons-by-slug` antworten mit 301 auf die Adresse mit dem Code, und die trägt keine Query.
  Wirksam bleibt `Accept-Language`. Ein Sprachfehler zeigt sich hier deshalb nicht am
  Statuscode, sondern erst am Namen in der Antwort.
- **`?code=` steht in `hydra:search`, filtert aber nicht.** Die Produktliste nennt `code` als
  unterstützten Filter und liefert trotzdem alle 87 Produkte. Die Auskunft der API ist also
  kein Beweis — messen, nicht lesen.
- **`max_per_page` in einer Blockdefinition verdrängt die eingestellte Anzahl.** Sulu
  rechnet `$filters['limit'] = $maxPerPage ?? $limit` — der Block lieferte dadurch 17 statt
  der eingestellten 8 Produkte. Ohne `enablePagination()` wird der Wert nicht gebraucht.
- **Eine neue Seitenvorlage erreicht einen offenen Admin-Tab nicht.** Die Oberfläche lädt
  die Liste der Templates einmal je Browser-Sitzung und hält sie im Speicher
  (`ResourceFormStore::hasInvalidType`). War der Tab vor dem Anlegen der Vorlage offen,
  meldet er „Neues Template auswählen — das Template der kopierten Seite steht in diesem
  Webspace nicht zur Verfügung", obwohl der Server sie ausliefert. **Den Dialog abbrechen**
  — eine Bestätigung ruft `changeType()` auf und tauscht die Vorlage der Seite; beim
  Speichern wären die Blöcke weg. Abhilfe ist ein harter Reload, nicht ein Cache-Lauf.
- **Der Block-Verteiler des Themes kennt nur seinen eigenen Namensraum.** Er liegt im
  Vendor-Verzeichnis und sucht ausschliesslich unter `@ItechWorldSuluTailwindTheme/blocks/…`.
  Eine Seitenvorlage, die Blöcke aus mehreren Bundles mischen soll, braucht im Projekt einen
  eigenen Verteiler mit beiden Namensräumen (`docs/setup.md`).
- **Icons müssen aus Sulus Zeichensatz stammen** (`su-tag`, `su-folder`, …). Ein
  ausgedachter Name wie `su-shopping-cart` ergibt ein leeres Feld, ohne Fehlermeldung.
- **Bei Taxons wirkt nur `Accept-Language`.** `?localeCode=de_DE` wird an diesem Endpunkt
  stillschweigend übergangen; bei Produkten greifen beide Wege. Der Client gibt deshalb
  beides mit — das ist kein Zufall und darf nicht „aufgeräumt" werden.
- **Produktnamen taugen nicht als Sprachprobe.** Die Fixtures vergeben in allen acht
  Sprachen denselben Produktnamen; ein Sprachwechsel wird nur an den Taxons sichtbar.
- `/taxons` liefert **nur die Wurzeln** (4, nicht 11) und kennt keine Filter. Der Baum
  entsteht durch Nachladen über die Adressen in `children`.
- Eine **unbekannte Sprache** (`?localeCode=xx_XX`) beantwortet die API mit HTTP 200 und
  Standardinhalten statt mit einem Fehler — dieselbe Fehlerklasse wie beim Variantenfilter:
  Die API sagt nicht Nein, sie antwortet nur anders.
- Der Variantenfilter braucht die **vollständige Adresse** (`/api/v2/shop/products/<code>`).
  Mit dem blossen Code liefert die API sämtliche Varianten des Shops (537 statt 15).
- `PATCH` verlangt `application/merge-patch+json`; mit `application/json` antwortet Sylius
  mit `415`. `PATCH /orders/{token}` gibt es in Sylius 2.2 nicht mehr (405) — Mengen
  ändert man über `PATCH /orders/{token}/items/{id}`.
- PHPUnit 12 legt seinen Cache als **Verzeichnis** `.phpunit.cache/` an, nicht als Datei
  `.phpunit.result.cache`. Stand der alte Name allein in der `.gitignore`, landete der
  Cache im Release-Paket.
- Path-Repository mit `"symlink": false` friert den Stand ein: Composer kopiert das Paket
  nach `vendor/` und erneuert es nur bei geänderter Git-Referenz, sodass uncommittete
  Änderungen nie ankommen. Für die Entwicklung `"symlink": true`, Details in
  `docs/setup.md`.
- Beim Aufsetzen des Sylius-Shops sind drei Fallen real aufgetreten, alle in
  `docs/setup.md` beschrieben: `sylius:install -n` lädt **keine** Beispieldaten; ein
  Channel ohne passenden Hostnamen lässt die Shop-API mit `500 sylius_api_channel` laufen,
  wobei `/products` trotzdem `200` liefert und nur `/taxons` und der Warenkorb scheitern;
  ohne `yarn install && yarn build` antworten Admin und Storefront mit `500`, während die
  API unbeeindruckt funktioniert.
- Warenkorb-Übergabe (#9) ist geklärt: Sie braucht zwingend den Endpunkt im Sylius-Bundle.
  **Sicherheitsbefund:** Wird derselbe Order-Token aus einer fremden Sitzung geschickt,
  übernimmt auch diese den Warenkorb. Der Token darf deshalb nie in die URL — für die
  Übergabe braucht es ein eigenes, einmalig verwendbares und kurzlebiges Merkmal
  (#30 und `suluintegration` #5–#7).
