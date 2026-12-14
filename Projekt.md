# Projekt: WSC_SuluBundle_SyliusHeadless

Sulu-Bundle, das einen Sylius-Shop **headless** in eine Sulu-Website einbindet.
Sulu liefert Inhalt, Katalog, Produkt- und Kategorieseiten sowie den Warenkorb —
der Checkout läuft in der Sylius-Storefront.

Gegenstück auf Sylius-Seite: `Sylius-Bundles/wsc_syliusbundle_suluintegration`.

---

## Eckdaten

| Punkt | Wert |
|---|---|
| Repository | `Sulu-Bundles/wsc_sulubundle_syliusheadless` (Self-hosted Forgejo) |
| Composer-Paket | `wsc/sulu-sylius-headless-bundle` |
| Typ | `symfony-bundle` |
| Bundle-Klasse | `WSCSuluSyliusHeadlessBundle` |
| Namespace | `WSC\SuluSyliusHeadlessBundle` |
| Lizenz | AGPL-3.0-or-later |
| PHP | 8.4 |
| Sulu | ^3.0 (getestet 3.0.11) |
| Sylius (Gegenstelle) | 2.2.9, Shop-API unter `/api/v2/shop` (API Platform 4) |
| Autor | Christian Säum – Christian.Saeum@Web-SEO-Consulting.eu |

Aktueller Stand: Der Funktionsumfang bis Phase 8 ist umgesetzt, der Release-Job läuft (#39); offen sind Rest von #68 und die
Prüfungen aus #85. Änderungen je Tag: `CHANGELOG.md`, laufender Stand: `STATUS.md`.

---

## Aufteilung: Was macht Sulu, was macht Sylius

| Bereich | Wo |
|---|---|
| Redaktionelle Seiten, SEO der Seiten | Sulu (nativ) |
| Katalog, Produkt- und Kategorieseiten | Sulu, Daten aus der Shop-API |
| Shop-SEO (Canonical Varianten, Robots, Sitemap, hreflang) | dieses Bundle |
| Warenkorb (Anzeige und Bedienung) | Sulu, Zustand liegt in Sylius |
| Checkout, Zahlung, Bestellung, Kundenkonto | Sylius-Storefront |
| Consent (Banner, Einwilligung) | `Sulu-Bundles/wsc_sulubundle_orestbidacookieconsent` |
| Tracking-Attribute und Laden von `walker.js` nach Einwilligung | `Sulu-Bundles/wsc_sulubundle_walkeros` |
| Katalogpflege (Variantenreihenfolge, Namen, Bilder) | `Sylius-Bundles/wsc_syliusbundle_katalogtools` |
| Mengenabhängige Zuschläge | `Sylius-Bundles/wsc_syliusbundle_mengenzuschlag` |

**Grundsatz:** In Sulu werden keine Produktdaten gepflegt. Content-Types speichern nur
Referenzen (Code oder ID), die Daten kommen zur Laufzeit aus der Shop-API.

---

## Zusammenspiel mit anderen Repositories

| Hier | Dort |
|---|---|
| #30 Checkout-Übergabe | `wsc_syliusbundle_suluintegration` #5–#7 |
| #31 Rückkehr aus dem Checkout | `wsc_syliusbundle_suluintegration` #8 |
| #21–#23 Shop-SEO | `wsc_syliusbundle_suluintegration` #10 |
| #34 Lieferländer-Hinweis | `wsc_syliusbundle_suluintegration` #11 |
| #43 Variantenlisting je Kategorie | `wsc_syliusbundle_suluintegration` #16 |
| #47 Widget aktuelle Bestellungen | `wsc_syliusbundle_suluintegration` #17 |
| #68 walkerOS-Anbindung (ersetzt #35) | `wsc_sulubundle_walkeros` #9 und #24, `wsc_syliusbundle_walkeros` #5 und #6 (lose gekoppelt, nur eine Richtung) |

Phase 10 sieht besser aus, wenn `wsc_syliusbundle_katalogtools` vorher gelaufen ist —
ohne saubere Variantenreihenfolge und Variantenbilder zeigt das Frontend zwar korrekt an,
aber unsortiert und ohne Bilder. Kein Blocker.

---

## Lokale Testumgebung (DDEV)

Zum Testen werden unter `~/Entwicklungsumgebung/ddev/` **zwei Projekte** betrieben, die
sich gegenseitig über HTTP erreichen müssen. Sie bilden zusammen die komplette Strecke ab:
Sulu-Website vorne, Sylius-Shop hinten.

```
~/Entwicklungsumgebung/ddev/
├── sulu-bundles/     ← Sulu-Website: Testumgebung für dieses und alle weiteren WSC-Sulu-Bundles
└── sylius-shop/      ← Sylius-Shop: Gegenstelle mit Shop-API, Storefront und Checkout
```

### Sulu-Projekt (`sulu-bundles`)

Sammel-Testumgebung für alle WSC-Sulu-Bundles, nicht nur für dieses. Darin werden
`wsc_sulubundle_syliusheadless`, `wsc_sulubundle_orestbidacookieconsent`,
`wsc_sulubundle_walkeros` und kommende Bundles gemeinsam installiert, damit ihr
Zusammenspiel real geprüft werden kann — zum Beispiel, ob die Shop-Events dieses Bundles
nach Einwilligung als `data-elb`-Ereignisse im Collector ankommen.

```bash
ddev config \
  --project-type=symfony \
  --php-version=8.4 \
  --database=mariadb:11.8 \
  --project-name=sulu-bundles
```

Läuft unter https://sulu-bundles.ddev.site mit Sulu ~3.0.6. Einbindung der Bundles per
Composer-Path-Repository auf das jeweilige Quellcode-Verzeichnis unter
`~/Entwicklungsumgebung/Forgejo/Sulu-Bundles/` — das Tailwind-Theme-Bundle ist dort
bereits nach diesem Muster eingebunden.

### Sylius-Projekt (`sylius-shop`)

```bash
ddev config \
  --project-type=symfony \
  --php-version=8.4 \
  --database=mariadb:11.8 \
  --project-name=sylius-shop
```

Sylius **2.2.9** über `sylius/sylius-standard`, Beispieldaten geladen (87 Produkte,
537 Varianten, 11 Taxons). Läuft unter https://sylius-shop.ddev.site, Channel
`FASHION_WEB`. Nimmt später auch die Sylius-seitigen Bundles auf
(`wsc_syliusbundle_suluintegration`, `katalogtools`, `mengenzuschlag`).
Aufsetz-Befehle und drei reale Stolperfallen stehen in `docs/setup.md`.

### Regeln für beide

- Quellcode wird **niemals** direkt im DDEV-Verzeichnis editiert — immer unter
  `~/Entwicklungsumgebung/Forgejo/`, Deployment ins DDEV per PHPStorm oder rsync.
- Beide Projekte müssen sich gegenseitig über HTTP auflösen können; die Basis-URL der
  Shop-API wird im Sulu-Projekt über eine Umgebungsvariable gesetzt, nie im Repository.
- Zugänge und Befehle gehören nach `docs/setup.md` (Issue #2, #4).

---

## Phasen und Milestones

| Milestone | Phase | Inhalt | Issues |
|---|---|---|---|
| `v0.1.0` | 1 Grundgerüst | Testshop, Bundle-Skeleton, Doku, Qualitätswerkzeuge, CI, API-Client, Caching, Warenkorb-Prototyp | #2–#9 |
| `v0.2.0` | 2 Katalog | Produkte/Varianten, Taxons, Channel-Kontext, Content-Types, Produktlisten-Block | #10–#15 |
| `v0.3.0` | 3 Shop-Seiten | Routing, Produktseite, Kategorieseite, Suche, Fehlerbilder | #16–#20 |
| `v0.4.0` | 4 Shop-SEO | Canonical für Varianten, Robots, Sitemap, hreflang | #21–#24 |
| `v0.5.0` | 5 Warenkorb | Token in der Session, Positionen, Mini-Warenkorb, Cache-Regeln, Gutscheine | #25–#29 |
| `v0.6.0` | 6 Checkout-Übergabe | Übergabe an Sylius, Rückkehr aus dem Checkout | #30–#31 |
| `v0.7.0` | 7 Domain-Switcher | Domain-Gruppen, Switcher, Lieferländer-Hinweis | #32–#34 |
| `v0.9.0` | 8 Analytics und QA | walkerOS-Anbindung (#68, ersetzt #35), Debug-Modus, Gesamt-Verifikation, Betriebsdoku | #35–#38, #68 |
| `v1.0.0` | 9 Release | Release-Job, Mirror, Doku finalisieren | #39–#41 |
| `v1.1.0` | 10 Varianten und Widgets | Varianten im Listing, Variantenebene je Kategorie, Geschwister-Varianten, zuletzt angesehen, Bestell-Widget | #42–#47 |

Übergreifende Roadmap mit Abhängigkeiten: Issue #1.

---

## Grösstes Risiko

Die **Warenkorb-Übergabe** zwischen der API-Sitzung in Sulu und der Storefront-Sitzung in
Sylius. Ein über die Shop-API erzeugter Warenkorb hat einen Order-Token; die Storefront
arbeitet mit ihrer eigenen Session. Ein einfacher Link zur Kasse übernimmt den Warenkorb
voraussichtlich nicht.

Deshalb stand der Prototyp (#9) bewusst schon in Phase 1. **Ergebnis vom 2026-09-15:** Die
Storefront übernimmt einen per API erzeugten Warenkorb **nicht** — sie sucht ihn über die
Sitzung und die Order-ID, die API adressiert ihn über den Token. Ein Übergabe-Endpunkt im
Sylius-Bundle ist damit zwingend; er funktioniert nachweislich über
`CartStorageInterface::setForChannel()`. Einzelheiten und die Sicherheitsanforderungen
stehen in `docs/architecture.md`.

---

## Bundle-spezifische Regeln

- **Keine Produktdaten in Sulu speichern.** Content-Types halten nur Referenzen; gelöschte
  Produkte dürfen eine Seite nicht zerstören.
- **Eine Stelle pro Konfigurationswert.** Ein Wert wird nicht an zwei Orten unterschiedlich
  ausgewertet (Stolperfalle aus `wsc_swplugin_aiseotools`, siehe #21).
- **Cache-Trennung ist Pflicht.** Katalogdaten werden gecacht, alles Warenkorb- und
  kundenbezogene niemals — weder im Anwendungs- noch im HTTP-Cache (#8, #28).
- **Keine Tokens und Zugangsdaten in Logs oder URLs** (#7, #25, #36).
- **Kontext immer explizit.** Jeder API-Aufruf läuft mit aufgelöstem Channel, Locale und
  Währung; eine Fehlkonfiguration muss eine verständliche Meldung erzeugen und darf nie
  zu falschen Preisen führen (#12).
- **Alle API-Antworten in typisierte Objekte mappen**, keine rohen Arrays in Templates (#10).
- **Tests laufen ohne Sylius-Shop** gegen einen Mock-HTTP-Client (#5).
- **Consent wird hier weder abgefragt noch umgesetzt.** Die Einwilligung liegt bei
  `wsc_sulubundle_orestbidacookieconsent`, das Laden von `walker.js` danach bei
  `wsc_sulubundle_walkeros` (#68). Dieses Bundle liest nie den Cookie, lädt kein
  Tracking-Skript und legt keinen eigenen Tracking-Speicher an; es gibt nur
  `data-elb`-Attribute aus. Offen ist das nur für #45 („zuletzt angesehen“).
- Frontend mit **Tailwind CSS** und Standard-Twig-Vererbung (`{% extends %}` / `{% block %}`).
- Durchgängig `declare(strict_types=1);`, Type-Hints und Return-Types, PSR-12,
  PHPStan Level 8.

---

## Vorlagen (Ideengeber, kein Port)

| Thema | Vorlage |
|---|---|
| Canonical für Varianten, Robots-Vererbung, Sitemap-Konsistenz | `SW-Plugins/wsc_swplugin_aiseotools` |
| Domain-Gruppen, Zielseiten-Auflösung, Lieferländer-Hinweis | `SW-Plugins/wsc_swplugin_domainswitcher` |
| Varianten im Listing | `SW-Plugins/wsc_swplugin_variantenextended` |
| Zuletzt angesehene Produkte | `SW-Plugins/wsc_swplugin_recentlyviewed` |
| Widget aktuelle Bestellungen | `SW-Plugins/wsc_swplugin_liveorders` |

Die Shopware-Plugins dienen fachlich als Vorlage. Es wird **kein Code portiert** —
Architektur und Umsetzung folgen Sulu und Symfony.

---

## Dokumentation im Repository

| Datei | Inhalt |
|---|---|
| `README.md` | Zweck, Voraussetzungen, Installation, Konfiguration |
| `Projekt.md` | diese Datei — Struktur, DDEV-Projekte, bundle-spezifische Regeln |
| `AGENTS.md` / `CLAUDE.md` | Verweis auf die globalen Regeln und die Projektdateien |
| `CICD-Actions.md` | Beschreibung der Forgejo-Actions-Pipeline |
| `STATUS.md` | Übergabe-Mechanismus: aktueller Stand, nächster Schritt, Stolperfallen |
| `docs/setup.md` | beide DDEV-Projekte und ihr Zusammenspiel |
| `docs/architecture.md` | Aufteilung Sulu/Sylius, Datenfluss, Grenzen, getroffene Entscheidungen |
| `CHANGELOG.md` | Änderungen je Tag und Meilenstein |
| `docs/operations.md` | Betrieb: Ausfall, Befehle, Protokoll, Fehlerbilder, überschreibbare Vorlagen |

Entscheidungen werden **mit Begründung** festgehalten, offene Schritte im jeweiligen
Issue — nicht in dieser Datei.
