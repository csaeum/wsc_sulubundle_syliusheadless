# CI/CD – Forgejo Actions

Pipeline-Definition: `.forgejo/workflows/ci.yml`. Läuft bei jedem Push (alle Branches)
und bei Release-Tags `vJJJJ-MM-X`. Self-hosted Forgejo + Docker-Runner.

> **Stand:** `cs-check`, `phpstan` und `phpunit` laufen (#6). Der Release-Job baut das
> Paket und hängt es an ein Forgejo-Release (#39). Der Job `security` prüft Abhängigkeiten, Geheimnisse und Code. Der Mirror nach GitHub läuft als Push-Mirror in Forgejo (einmal je Repo in den Einstellungen eingerichtet), dort legt `.github/workflows/release.yml` bei einem Tag das GitHub-Release mit Paket an.

## Jobs

| Job | Wann | Zweck |
|-----|------|-------|
| `cs-check` | jeder Push | php-cs-fixer Dry-Run (`@PSR12`) **und AGPL-Header-Prüfung** |
| `phpstan` | jeder Push | statische Analyse **Level 8** gegen aufgelöstes Sulu-/Symfony-Framework |
| `phpunit` | jeder Push | Unit-Tests gegen einen Mock-HTTP-Client, ohne laufenden Sylius-Shop |
| `security` | jeder Push | `composer audit`, Gitleaks (volle Historie), Trivy, Semgrep |
| `build-release` | nur Tags `v*`, nur wenn alle vier Gates grün | Paket bauen, Release anlegen, Paket anhängen (#39) |
| Push-Mirror | in Forgejo eingerichtet (#40) | spiegelt jeden Push nach GitHub (privat); dort läuft `.github/workflows/release.yml` bei Tags |

`cs-check` installiert php-cs-fixer isoliert nach `/tmp/cs-tools` und löst **kein** Sulu
auf — Code-Style braucht das Framework nicht, das spart pro Lauf das grosse Install.
`phpstan` und `phpunit` brauchen das echte `vendor/` und laufen parallel.

Alle Jobs laufen im Container `php:8.4-cli`.

## Design-Entscheidungen (warum so)

- **Keine externen Actions** (`actions/checkout`, `actions/upload-artifact`): Der Runner
  kann sie nicht in seinen Action-Cache klonen und Artefakt-Storage ist nicht garantiert.
  Stattdessen **manueller Checkout** per `git` und **Auslieferung über die Release-API**.
- **Manueller Checkout** (in jedem Job):
  ```bash
  git init -q .
  git remote add origin "${GITHUB_SERVER_URL}/${GITHUB_REPOSITORY}.git"
  AUTH=$(printf 'x-access-token:%s' "${GITHUB_TOKEN}" | base64 | tr -d '\n')
  git -c http.sslVerify=false -c http.extraheader="Authorization: Basic ${AUTH}" \
      fetch --depth 1 origin "${GITHUB_SHA}"
  git checkout -q FETCH_HEAD
  ```
  (`sslVerify=false` für die interne Instanz mit eigenem Zertifikat.)
- **phpstan braucht das Framework:** Ohne Sulu- und Symfony-Klassen meldet phpstan
  hunderte `class.notFound` / „extends unknown class" (nicht ignorierbar). Anders als bei
  den Shopware-Plugins ist hier **kein Sonder-Require nötig** — `sulu/sulu` steht in der
  `composer.json` des Bundles, ein normales Install reicht:
  ```bash
  composer update --no-interaction --no-progress --prefer-dist
  vendor/bin/phpstan analyse --configuration=phpstan.neon --no-progress --memory-limit=1G
  ```
  Das zieht Sulu, Symfony, Doctrine und Twig als Dependencies; ein `--autoload-file` von
  aussen ist nicht nötig.
- **`composer update` statt `install`:** Das Bundle ist eine Bibliothek und committet
  keine `composer.lock` (das tun nur Anwendungen). Erwünschter Nebeneffekt: Die CI prüft
  laufend gegen aktuelle Fassungen von Sulu ^3.0 und Symfony ^7.0 statt gegen einen
  eingefrorenen Stand.
- **PHP-Erweiterungen:** Nur `zip` wird nachinstalliert. Alles andere, was die
  Abhängigkeiten fordern (`dom`, `mbstring`, `filter`, `json`, `tokenizer`, `libxml`,
  `xmlwriter`, `fileinfo`, `ctype`, `xml`), ist in `php:8.4-cli` bereits enthalten —
  insbesondere wird **kein** `intl` gebraucht.
- **PHPStan Level 8** statt Level 3: Das Bundle ist eigener Code ohne Framework-Altlasten,
  `strict_types=1` mit durchgängigen Type-Hints ist Vorgabe (Issue #5). Level 8 zwingt
  dazu, `null` aus API-Antworten explizit zu behandeln — genau die Fehlerklasse, die beim
  Mapping der Shop-API sonst spät auffällt.
- **Tests ohne Shop:** `phpunit` darf keinen laufenden Sylius benötigen. Alle API-Tests
  laufen gegen gespeicherte Antworten und einen Mock-HTTP-Client (Issue #5, #10, #11).
  Ein Job, der von einer erreichbaren Gegenstelle abhängt, wäre kein Gate, sondern ein
  Zufallsgenerator.
- **Auslieferung als Composer-Paket, nicht als Plugin-ZIP:** Ein Sulu-Bundle wird per
  Composer installiert, nicht in ein Verzeichnis entpackt. Das Release-Asset ist deshalb
  ein `git archive` des Tags — Entwicklungsdateien werden über `.gitattributes`
  (`export-ignore`) ausgeschlossen, nicht durch eine Kopierliste im Workflow:
  ```bash
  VERSION="${GITHUB_REF##*/}"
  git archive --format=zip --prefix="wsc_sulubundle_syliusheadless/" \
      -o "wsc_sulubundle_syliusheadless-${VERSION}.zip" "${GITHUB_SHA}"
  ```
  Danach legt der Job über die Forgejo-API (`curl`, `GITHUB_TOKEN`) das Release zum Tag an und
  hängt das Paket an. Gibt es zum Tag schon ein Release, wird es wiederverwendet statt doppelt
  angelegt. Als Beschreibung dient der passende Abschnitt aus `CHANGELOG.md`, sonst ein
  Standardtext. `curl -k` wie beim Checkout wegen des eigenen Zertifikats.
- **GitHub-Release:** Der Push-Mirror überträgt Code und Tags, aber keine Releases. Deshalb baut
  `.github/workflows/release.yml` bei jedem Tag `vJJJJ-MM-X` dasselbe Paket per `git archive` und
  legt das GitHub-Release an (idempotent). Für einen schon vorhandenen Tag lässt sich der Lauf in
  GitHub unter Actions mit der Eingabe `tag` von Hand starten. Codeberg wird nicht genutzt.

## Konfigurationsdateien

- `.php-cs-fixer.dist.php`: Regelset `@PSR12`, Finder auf `src/` und `tests/`, dazu
  `declare_strict_types`, `ordered_imports`, `no_unused_imports`,
  `trailing_comma_in_multiline`, `single_quote` und `array_syntax`.
  `setRiskyAllowed(true)` ist nötig, weil `declare_strict_types` als risky gilt — ohne die
  Zeile bricht der Lauf mit Exit-Code 16 ab.
  **`header_comment` prüft den AGPL-Lizenz-Header** in jeder PHP-Datei. Damit setzt die CI
  die Lizenzvorgabe durch, statt sich auf Handarbeit zu verlassen: Eine neue Datei ohne
  Header lässt `cs-check` rot werden.
  (Folge: `declare(strict_types=1);` steht auf eigener Zeile, nicht hinter `<?php`.)
- `phpstan.neon`: `level: 8`, `paths: [src]` – keine Symbol-Ignores nötig, da das
  Framework über `composer install` aufgelöst wird.
- `phpunit.xml`: Test-Suite auf `tests/`, Bootstrap `vendor/autoload.php`,
  `failOnWarning`, `failOnDeprecation` und `failOnNotice` aktiv.
- `.gitattributes`: `export-ignore` für `tests/`, `docs/`, `.forgejo/`, `.idea/` und die
  Werkzeug-Konfigurationen — steuert direkt den Inhalt des Release-Pakets.
  Geprüfter Stand: Im Paket liegen `composer.json`, `src/`, `config/`, `LICENSE` und
  `README.md`, sonst nichts.
- `.gitignore`: enthält `/.phpunit.cache/`. PHPUnit 12 legt ein **Verzeichnis** an, nicht
  die alte Datei `.phpunit.result.cache`. Ohne diesen Eintrag wandert der Test-Cache ins
  Repository und von dort ins Release-Paket — beim lokalen Durchspielen genau so
  passiert.

## Runner-Voraussetzungen (einmalig, am Runner einzurichten)

- **Label** muss zu `runs-on: ubuntu-latest` passen. In der act_runner-`config.yaml`:
  ```yaml
  runner:
    labels: ["ubuntu-latest:docker://node:20-bookworm", "docker:docker://node:20-bookworm"]
  ```
  Danach Container **neu erzeugen** (`docker compose up -d --force-recreate`, nicht nur restart).
- **Docker-Socket-Rechte:** Der Runner braucht Zugriff auf `/var/run/docker.sock`.
  GID ermitteln (`stat -c '%g' /var/run/docker.sock`) und im Compose-Service ergänzen:
  ```yaml
  group_add: ["<GID>"]
  ```
- **Mirror-Zugangsdaten** (GitHub-Token) trägt Christian beim Push-Mirror in Forgejo ein,
  niemals im Repository.

## Lokal vorab testen (Pflicht vor Push – siehe ddev.md „Definition of Done")

CI-Befehle 1:1 im DDEV nachstellen. Gearbeitet wird im Sulu-DDEV-Projekt
(`~/Entwicklungsumgebung/ddev/sulu-bundles/`), dort ist das Bundle per
Composer-Path-Repository eingebunden (Pfad siehe `docs/setup.md`):

```bash
cd ~/Entwicklungsumgebung/ddev/sulu-bundles
BUNDLE=/var/www/html/packages/wsc_sulubundle_syliusheadless

# Abhängigkeiten des Bundles auflösen (eigener vendor/, wie in der CI)
ddev exec sh -c "cd $BUNDLE && composer install --no-interaction --prefer-dist"

# php-cs-fixer
ddev exec sh -c "cd $BUNDLE && vendor/bin/php-cs-fixer fix --dry-run --diff \
  --config=.php-cs-fixer.dist.php"

# phpstan
ddev exec sh -c "cd $BUNDLE && vendor/bin/phpstan analyse \
  --configuration=phpstan.neon --memory-limit=1G"

# phpunit
ddev exec sh -c "cd $BUNDLE && vendor/bin/phpunit"
```

Der Quellcode muss vorher ins DDEV-Projekt gespiegelt werden (`rsync`, siehe
`docs/setup.md`) — dort liegt eine Kopie, kein Symlink. Eine Umgebungsvariable
`$BUNDLE_DIR` gibt es im Container **nicht**; frühere Fassungen dieser Datei nannten sie,
der Befehl bricht damit mit `unbound variable` ab.

Die Werkzeuge stehen in der `require-dev` des Bundles (`friendsofphp/php-cs-fixer`,
`phpstan/phpstan` mit `phpstan-phpunit`, `phpunit/phpunit`, `symfony/http-client` für den
Mock-Client). Kürzer geht es über die Composer-Skripte:

```bash
ddev exec sh -c "cd $BUNDLE && composer cs-check"   # bzw. cs-fix
ddev exec sh -c "cd $BUNDLE && composer phpstan"
ddev exec sh -c "cd $BUNDLE && composer test"
```

Zusätzlich vor der Fertigmeldung: `php -l` für geänderte Dateien und die betroffene
Funktion real im Sulu-Frontend gegen den `sylius-shop` durchspielen.

## Release bauen

Tag setzen und pushen → `build-release` erstellt das Paket und legt das Release an,
`mirror` spiegelt den Stand anschliessend öffentlich:
```bash
git tag -a v0.1.0 -m "Release v0.1.0"
git push origin v0.1.0
```

Nach jedem abgeschlossenen Bugfix oder Feature die Patch-Version erhöhen (`x.x.PATCH +1`).

## Sicherheitsprüfungen (Job `security`)

Werkzeugversionen stehen als `env` am Anfang des Jobs, sind mindestens zwei Wochen alt, die Binärdateien
(Gitleaks, Trivy) werden gegen eine fest eingetragene SHA256-Prüfsumme geprüft. Aktuell: Gitleaks 8.30.1,
Trivy 0.76.1, Semgrep 1.183.0. Beim Aktualisieren Prüfsumme der Release-Datei **einmalig** neu eintragen.

| Werkzeug | Befehl | Fehlalarm ausnehmen |
|---|---|---|
| `composer audit --locked` | prüft die aufgelöste Fassung (ohne `composer.lock` im Repo: `update --no-install` davor) | — |
| Gitleaks | `gitleaks git` über die ganze Historie | `.gitleaksignore`, Fingerprint mit Begründung |
| Trivy | `trivy fs --scanners vuln,misconfig`, HIGH/CRITICAL | `.trivyignore`, Regel-ID mit Begründung |
| Semgrep | `p/php` und `p/security-audit` über `src` und `templates` | `{# nosemgrep: <volle-regel-id> — Grund #}` in der Zeile davor |

Bei der Einführung gefunden und behandelt: 34 Semgrep-Treffer in den Twig-Vorlagen (generische Regeln
für `href`, ungequotete Attribute und Variablen im Script-Tag) und ein Gitleaks-Treffer (Dummy-Wert in
einem Test). Zwei davon waren echte Härtungen: Die Varianten-Daten im Script-Tag der Produktseite
werden jetzt mit `JSON_HEX_*` kodiert (wie schon die Kaufdaten der Dankeseite), und Bildpfade mit
`javascript:`, `data:` oder `vbscript:` werden beim Abbilden verworfen. Die übrigen Treffer sind begründete
Ausnahmen direkt an der Stelle.
