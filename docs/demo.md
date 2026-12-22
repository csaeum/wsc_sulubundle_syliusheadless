# Demo: Sulu-Shop mit Sylius im Testprojekt

Stand 2026-12-22. Beschreibt, wie die Demo im DDEV-Projekt `sulu-vorlage-shop` (Sulu) gegen `sylius-shop-23`
(Sylius 2.3.5) aufgebaut ist und wie man sie neu aufbaut. Alle Inhalte sind Beispieldaten, die Rechtstexte sind
Platzhalter.

## Was die Demo zeigt

Startseite und Shop-Seiten mit Produktlisten aus dem Shop, Menü mit zwei Ebenen, Sofortsuche mit Tippfehlertoleranz,
Warenkorb, Übergabe an die Sylius-Kasse, Kaufabschluss mit Rücksprung auf die Sulu-Dankesseite, Pflege der Seiten im
Admin.

## Aufbau

| Teil | Wo |
|---|---|
| Sulu-Projekt | `~/Entwicklungsumgebung/ddev/sulu-vorlage-shop` (Klon der Vorlage `SuluProjekt_Vorlage`, Bundles per Path-Repository unter `packages/`) |
| Shop | `~/Entwicklungsumgebung/ddev/sylius-shop-23`, Channel `FASHION_WEB`, Zahlarten Nachnahme und Überweisung |
| Theme | `Sulu-Themes/wsc_sulutheme_shopdemo`, per rsync nach `packages/wsc_sulutheme_shopdemo` |

Das Projekt hat keinen eigenen Quellordner. Die Anpassungen unten werden im Projekt selbst gemacht.

## Anpassungen im Sulu-Projekt

1. **Seitenvorlage kennt die Shop-Blöcke:** In `config/templates/pages/iw_theme_default.xml` unter `<types>` die Blöcke
   `wsc_sylius_product_list`, `wsc_sylius_recently_viewed` und `wsc_sylius_live_orders` eintragen.
2. **Seitenvorlage gibt sie aus:** Der Verteiler des Tailwind-Themes kennt nur seine eigenen Blöcke.
   `templates/pages/default.html.twig` gibt Blöcke mit `wsc_sylius_` im Typ aus dem Namensraum
   `@WSCSuluSyliusHeadless/blocks/` aus, in einem Seitencontainer; alle anderen gehen an `_blocks.html.twig` des Themes.
3. **Container für Warenkorb, Suche und Dankesseite:** `templates/base.html.twig` setzt auf `<main>` die Klasse
   `main_class`, wenn die Variable gesetzt ist. `templates/bundles/WSCSuluSyliusHeadlessBundle/layout.html.twig`
   setzt `main_class`. Ohne das kleben diese Seiten am linken Rand.
4. Danach `ddev exec bin/console cache:clear`.

## Inhalte (Webspace `website`, Sprache `de`)

| Seite | Adresse | Menü | Inhalt |
|---|---|---|---|
| Startseite | `/` | – | Text mit Überschrift, Produktlisten Caps, T-Shirts, Jeans (je 4) |
| Shop | `/shop` | `main` | Text, Listen Caps, T-Shirts, Jeans, Kleider |
| Caps, T-Shirts, Jeans, Kleider | `/shop/caps`, `/shop/t-shirts`, `/shop/jeans`, `/shop/kleider` | `main` (2. Ebene) | Text, Liste der Kategorie (12) |
| Über uns, Versand & Rückgabe, Kontakt | `/ueber-uns`, `/versand-rueckgabe`, `/kontakt` | `main` | Beispieltext |
| Impressum, Datenschutz | `/impressum`, `/datenschutz` | `footer` | Beispieltext |

Die Produktlisten holen die Produkte über die Kategorie-Codes des Shops (`caps`, `t_shirts`, `jeans`, `dresses`).
Die Menüpunkte der zweiten Ebene sind eigene Sulu-Seiten, keine Links auf `/k/…`: Shop-Kategorien sind keine
Sulu-Seiten, und Sulu-Seitenlinks zeigen nur auf Sulu-Seiten.

**Anlegen über die Admin-API** (angemeldeter Admin, im Browser-Tab per `fetch`; Passwörter nie von Hand eintippen
lassen): `PUT /admin/api/pages/{id}?locale=de&webspace=website&action=publish` für die Startseite,
`POST /admin/api/pages?locale=de&webspace=website&parentId={id}&action=publish` für neue Seiten, mit
`template`, `title`, `url`, `navigationContexts` und `blocks`. Ein Block der Produktliste:

```json
{"type": "wsc_sylius_product_list", "settings": {}, "headline": "Caps", "source": "automatic",
 "automatic": {"dataSource": "caps", "includeSubFolders": false, "limitResult": 4,
               "sortBy": "", "sortMethod": "asc", "presentAs": ""}, "manual": []}
```

`dataSource` ist der Kategorie-Code des Shops, nicht der Slug (`t_shirts`, nicht `t-shirts`).

## Theme

Die Links der Spalte „Shop“ in der Fußzeile bekamen die dunkle Standardfarbe der Links. Die Klasse `text-secondary-200`
steckt nicht im gebauten CSS (das Demo-Theme baut kein eigenes Tailwind), deshalb setzt `_footer.html.twig`
`style="color: inherit"`.

## Prüfstand 2026-12-22 (im Chrome)

- Startseite, alle Seiten mit 200 und genau einem `h1`, Menü klappt auf (Desktop).
- Sofortsuche: „cpas“ liefert 17 Caps, Enter führt zu `/shop-suche?q=cpas`, Treffer-Links 200. Esc leert das Feld
  (Verhalten des Suchfelds im Browser).
- Admin: Seitenformular mit Vorschau, Produktlisten-Block, Auswahl von Produkten und Kategorien (Admin-Routen
  antworten), Tabs „Cookie Consent“ und „WalkerOS“ sichtbar. Es gibt nur die Rolle „User“.
- Kauf: 2 × Cap in den Warenkorb, Kasse in Sylius (Adresse, UPS, Nachnahme), Bestellung 000000035 (Zustand `new`,
  Zahlung `awaiting_payment`, Summe 131,21 USD), Rücksprung auf `/cart/thanks`, Warenkorb danach leer.
- Collector, erster Lauf (vor #15): `page view`, `product add`, `cart view`, `cart checkout`, `order start`, `checkout step`,
  **kein** `order complete`.
- Nach #15 (Bestellungen 000000036 und 000000037, beide Nachnahme): Mit Einwilligung genau ein `order complete`
  (`id` `SO-000000036`, Summe, Steuer, Versand, Währung, Position mit Produkt-Code). Neuladen der Dankesseite zeigt
  „keine neue Bestellung“ und sendet nichts. Ohne Einwilligung sendet die Sulu-Dankesseite nichts.

## Bekannte Grenzen

- **Einwilligung gilt je Domain:** Wird sie auf der Sulu-Seite widerrufen, bleibt die frühere Einwilligung auf der Shop-Domain
  bestehen, und die Checkout-Ereignisse (`order start`, `checkout step`) laufen weiter (beim Test 2026-12-22 beobachtet,
  Ursache nicht untersucht).
- **`pagetype`** fehlt in den Globals der Sulu-Seiten, weil das Layout des Demo-Projekts `wsc_elb_globals` nicht mit `pagetype` aufruft.
- **`order complete`** kommt seit #15 von der Sulu-Dankesseite. Schließt der Kunde den Tab vor der Rückkehr, fehlt das Ereignis bei unbezahlten Bestellungen.
- **Steuer:** Mit Lieferland Deutschland zeigt die Kasse 0,00 USD Steuern, mit der Voreinstellung der Beispieldaten
  25,78 USD. Die Beispieldaten kennen nur eine US-Steuerzone; die Produktseite zeigt „zzgl. MwSt.“.
- **Kategorie „Kleider“** hat im Sulu keine Adresse unter `/k/…` (404), die Liste im Menü funktioniert.
- **Nicht geprüft:** Menü auf schmaler Breite, Redakteursrolle mit eingeschränkten Rechten, zweite Sprache.
- Sylius #8, Preisfilter (Sylius #12, Sulu #3) und die Issues #4–#7 folgen nach der Demo.

## Neu aufbauen

1. Beide DDEV-Projekte starten (`sulu-vorlage-shop`, `sylius-shop-23`), Collector `walkeros-local` und die zwei Container
   `walkeros-local-walkerOS`, `walkeros-local-walker` laufen lassen.
2. Anpassungen oben einspielen, Cache leeren.
3. Im Admin anmelden und die Seiten der Tabelle anlegen.
4. Test-Bestellung nur mit erfundenen Daten (E-Mail mit Endung `.invalid`) und Zahlart Nachnahme. Die Bestellung bleibt
   in der Testkopie `sylius-shop-23`.
