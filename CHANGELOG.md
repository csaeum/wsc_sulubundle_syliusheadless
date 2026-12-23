# Änderungen

Die Tags folgen dem Schema `vJJJJ-MM-X` (X zählt im Monat hoch). Die Meilensteine `v0.x`/`v1.x`
im Issue-Tracker ordnen die Inhalte; welcher Tag welchen Meilenstein trägt, steht hier.

## Unveröffentlicht

- Produktlisten-Block: Hinweistext im Admin, dass die Kategorieauswahl auch die Produkte der Unterkategorien einschließt (#4)
- Doku: Fehlerbild 403 bei Warenkorb-Token auf `~` (nginx-Regel im Shop)

## v2026-12-2 (2026-12-22)

- Kategorieseite: Preisbereich „Preis von … bis …" (`price_from`, `price_to`), serverseitig über den Preisfilter des Sylius-Bundles (dessen #12). Das Formular erscheint nur, wenn die Shop-API den Filter meldet; auf Variantenebene gilt der Bereich für den Preis der Variante (#3)
- Tracking: Die Sulu-Dankesseite sendet jetzt `order complete` (verstecktes Element mit Positionen, Vorsatz `SO-` einstellbar über `tracking.order_id_prefix`). Bisher fehlten Käufe ohne Sofortzahlung (Nachnahme, Überweisung) im Tracking, weil der Rücksprung nach Sulu die Sylius-Dankesseite überspringt (Sulu #15)
- Dankesseite setzt `pagetype` `thankyou`

## v2026-12-1 — Warenkorb-Fix und walkerOS-Abnahme (2026-12-21)

Warenkorb übersteht 403 der Shop-API (#9), walkerOS-Anbindung abgenommen (#68) und Preisbasis im Warenkorb (#75).

- Die Kasse läuft über den walkerOS-Übergang des Walkeros-Bundles, sodass Besucherkennung und Einwilligung in die Shop-Domain mitkommen (#68, #30). Ohne das Bundle bleibt die Adresse unverändert.
- „In den Warenkorb" meldet jetzt die gewählte Variante samt ihrem Preis (`product add`), nicht mehr die der Voreinstellung (#68)
- Warenkorb zeigt „zzgl. MwSt." am Einzelpreis und die enthaltene MwSt. so, wie der Shop sie meldet, ohne eigene Berechnung (#75)
- Dokumentation: geprüfter walkerOS-Aufbau samt Voraussetzungen im Projekt (`docs/architecture.md`, `README.md`), Hinweis zum fehlenden Bestell-Widget auf `/shop` (`docs/setup.md`)
- Warenkorb: Antwortet die Shop-API auf den Abruf des Warenkorbs mit 403 (Sylius tut das für Token auf `~` und für unbekannte Token), gilt der Warenkorb wie bei 404 als verloren, ein neuer wird angelegt. Bisher blieb der Besucher mit „Shop nicht erreichbar“ hängen (#9)
- Warenkorb: Ein neu angelegter Warenkorb, dessen Token auf `~` endet, wird sofort ersetzt (bis zu drei Versuche), sonst gingen seine Artikel beim nächsten Abruf verloren (#9)

**Bekannte Grenzen:** Preis für „zzgl. MwSt."-Artikel auf der Produktseite und im Tracking-Wert (`price`) hängt an `wsc_syliusbundle_suluintegration` (Preisbasis-Endpunkt, dort #10, erledigt) und #75. Bildschirmleser-Prüfung und Produktivkernel mit Varnish sind nicht skriptbar (#85).

## v2026-11-7 — Meilenstein v1.1.0 (2026-11-15)

Varianten und Widgets. Setzt für #43 (Sylius #16) und #47 (Sylius #17) das Sylius-Bundle `wsc_syliusbundle_suluintegration` mit den
jeweiligen Gegenstücken voraus.

- Varianten im Produktlisting mitgeliefert, ein gesammelter Abruf je Seite (#42)
- Kategorieseite wahlweise auf Variantenebene, gesteuert durch einen Schalter am Taxon in Sylius (#43, Sylius #16)
- Variantenlinks und Canonical-Verhalten für Variantenkacheln (#44)
- Zuletzt angesehene Produkte: Verlauf im Browser, mit Einwilligung (`comfort`) dauerhaft, sonst nur im Tab (#45)
- Baustein „Zuletzt angesehen" mit Slider, Raster und Liste, Abrufpunkt `/_wsc/recently-viewed` (#46)
- Widget „aktuelle Bestellungen": anonymisierte Daten aus Sylius, Toast oder dauerhaft, Testmodus (#47, Sylius #17)

**Beim Aktualisieren:** Zwei Routen im Sulu-Projekt einhängen (`routing_recently_viewed.yaml`, `routing_live_orders.yaml`, siehe
`docs/setup.md`); ohne sie bleiben die beiden Funktionen aus, ohne Fehlermeldung.

**Bekannte Grenzen:** Positionierung des Widgets in der Ecke, `persistent`, reduzierte Bewegung und Telefonbreite sind nur per
Code begründet, nicht im Browser geprüft (das Test-Theme hat kein Tailwind gebaut). Varianten ohne eigenes Bild: Sylius #23.

## v2026-11-6 — Meilenstein v1.0.0 (2026-11-14)

Erste Fassung, die sich veröffentlichen lässt.

- Release-Job: Ein Tag `v*` legt in Forgejo ein Release an und hängt das Paket an (#39)
- Betriebs- und Integrationsdokumentation `docs/operations.md` (#38)
- Gesamt-Verifikation im DDEV, Prüfskript `tools/verify-ddev.sh`, Browser-Prüfung (#37)
- README auf den tatsächlichen Stand gebracht, getestete Versionen benannt (#41)
- Push-Mirror nach GitHub, dort Prüf-Workflow bei Tags und Dependabot (#40)
- Sicherheits-Gates in der CI: `composer audit`, Gitleaks, Trivy, Semgrep (#40)
- Härtung: Varianten-JSON im Script-Tag der Produktseite mit `JSON_HEX_*` kodiert; Bildpfade mit
  `javascript:`, `data:` oder `vbscript:` werden verworfen

**Bekannte Grenzen** (nicht blockierend, im Tracker erfasst):

- Preisbasis im Warenkorb: netto/brutto und Steuer hängen an der Lieferadresse (#75)
- Offene Prüfungen: Bildschirmleser, `prod`-Kernel/Varnish, walkerOS gegen einen echten Collector,
  Mini-Warenkorb mit einem Theme, das ihn einbindet (#85)
- walkerOS-Anbindung: Übergang in den Shop (`/shop-uebergang`) und Collector-Abnahme stehen aus (#68)

## v2026-11-5 — Meilenstein v0.9.0

- Debug-Modus und Diagnose der API-Aufrufe, Schwelle für langsame Aufrufe (#36)
- walkerOS-Anbindung, Teil 1: Shop-Ereignisse als `data-elb`-Attribute (#68)

## v2026-11-4 — Meilenstein v0.7.0

- Domain-Gruppen, Länder- und Domain-Switcher, Lieferländer-Hinweis am Warenkorb (#32–#34)

## v2026-11-3 — Meilenstein v0.6.0

- Übergabe des Warenkorbs an die Sylius-Kasse und Rückkehr mit Dankeseite (#30, #31)

## v2026-11-2 — Meilenstein v0.5.0

- Warenkorb im Sulu-Frontend: Token in der Sitzung, Positionen, Mini-Warenkorb, Cache-Regeln,
  Gutscheine (#25–#29)

## v2026-11-1 — Meilensteine v0.1.0 bis v0.4.0

- Grundgerüst, Quality-Werkzeuge, CI, API-Client, Katalog-Cache (#2–#9)
- Katalog: Produkte, Varianten, Taxons, Channel-Kontext, Content-Types, Produktlisten-Block (#10–#15)
- Shop-Seiten: Routing, Produktseite, Kategorieseite, Suche, Fehlerbilder (#16–#20)
- Shop-SEO: Canonical für Varianten, Robots, Sitemap, hreflang (#21–#24)
