#!/usr/bin/env bash
# This file is part of WSC_SuluBundle_SyliusHeadless.
#
# (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
#
# This source file is subject to the GNU Affero General Public License v3
# that is bundled with this source code in the file LICENSE.
#
# Gesamt-Verifikation gegen die laufenden DDEV-Projekte (#37): spielt den Weg vom Katalog bis zur
# Kassenübergabe per HTTP durch. Was ohne Browser nicht prüfbar ist (JavaScript, Tastatur,
# Bildschirmleser, Abschluss des Sylius-Checkouts mit Formularen), steht am Ende als "nicht geprüft".
#
# Aufruf (auf dem Host, beide DDEV-Projekte müssen laufen):
#   tools/verify-ddev.sh [SULU_URL] [PRODUKT_SLUG] [KATEGORIE_PFAD] [GUTSCHEINCODE]
set -u

SULU="${1:-https://sulu-bundles.ddev.site}"
PRODUCT="${2:-adventurous-aurora-cap}"
CATEGORY="${3:-/k/category/caps}"
COUPON="${4:-CHRISTMAS_SALE}"
LANG_PREFIX="/de"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

PASS=0
FAIL=0

check() { # check "Beschreibung" befehl...
    local label="$1"
    shift
    if "$@" >/dev/null 2>&1; then
        printf 'PASS  %s\n' "$label"
        PASS=$((PASS + 1))
    else
        printf 'FAIL  %s\n' "$label"
        FAIL=$((FAIL + 1))
    fi
}

get() { curl -sk -b "$TMP/$1" -c "$TMP/$1" -o "$2" -w '%{http_code}' "$3"; }
has() { grep -q -- "$2" "$1"; }
hasnot() { ! grep -q -- "$2" "$1"; }
status_is() { [ "$1" = "$2" ]; }

echo "== Katalog =="
code=$(get a "$TMP/cat.html" "$SULU$CATEGORY")
check "Kategorieseite antwortet 200 ($code)" status_is "$code" 200
check "Kategorieseite listet Produkte" has "$TMP/cat.html" '/p/'

echo "== Produktseite =="
code=$(get a "$TMP/prod.html" "$SULU/p/$PRODUCT")
check "Produktseite antwortet 200 ($code)" status_is "$code" 200
check "Preis steht auf der Seite" has "$TMP/prod.html" 'data-wsc-sylius-price'
VARIANT=$(grep -o 'name="variant" value="[^"]*"' "$TMP/prod.html" | head -1 | sed 's/.*value="//;s/"$//')
check "Ausführung ist vorgewählt ($VARIANT)" test -n "$VARIANT"

echo "== SEO =="
check "Canonical auf die reine Produktadresse" has "$TMP/prod.html" "rel=\"canonical\" href=\"[^\"]*/p/$PRODUCT\""
check "Robots-Meta ausgeschrieben" has "$TMP/prod.html" 'name="robots"'
check "hreflang mit Selbstverweis" has "$TMP/prod.html" 'rel="alternate" hreflang='
curl -sk "$SULU/sitemaps/wsc_sylius_products-1.xml" -o "$TMP/sm.xml"
check "Sitemap nennt das Produkt" has "$TMP/sm.xml" "/p/$PRODUCT"
check "Sitemap-Index verweist auf die Produkt-Sitemap" bash -c "curl -sk '$SULU/sitemap.xml' | grep -q wsc_sylius_products"

echo "== Domain-Switcher =="
check "Switcher steht im Theme der Produktseite" has "$TMP/prod.html" 'data-wsc-sylius-domain-switcher'

echo "== Warenkorb (Sitzung A) =="
code=$(curl -sk -b "$TMP/a" -c "$TMP/a" -o "$TMP/add.json" -w '%{http_code}' -X POST -H 'Accept: application/json' \
    -d "variant=$VARIANT&quantity=2" "$SULU$LANG_PREFIX/cart/add")
check "In den Warenkorb legen ($code)" status_is "$code" 200
code=$(get a "$TMP/cart.html" "$SULU$LANG_PREFIX/cart")
check "Warenkorbseite zeigt die Position" has "$TMP/cart.html" 'data-wsc-sylius-cart-item'
ITEM=$(grep -o 'data-wsc-sylius-cart-item="[0-9]*"' "$TMP/cart.html" | head -1 | grep -o '[0-9]*')
TOTAL_BEFORE=$(grep -A1 'data-wsc-sylius-cart-total' "$TMP/cart.html" | tr -d '\n ' | grep -o 'Zwischensumme:[^<]*')
curl -sk -b "$TMP/a" -c "$TMP/a" -o /dev/null -X POST -H 'Accept: application/json' -d "item=$ITEM&quantity=3" "$SULU$LANG_PREFIX/cart/update"
get a "$TMP/cart2.html" "$SULU$LANG_PREFIX/cart" >/dev/null
TOTAL_AFTER=$(grep -A1 'data-wsc-sylius-cart-total' "$TMP/cart2.html" | tr -d '\n ' | grep -o 'Zwischensumme:[^<]*')
check "Menge ändern verändert die Summe ($TOTAL_BEFORE -> $TOTAL_AFTER)" test "$TOTAL_BEFORE" != "$TOTAL_AFTER"
curl -sk -b "$TMP/a" -c "$TMP/a" -o "$TMP/coupon.json" -X POST -H 'Accept: application/json' -d "code=$COUPON" "$SULU$LANG_PREFIX/cart/coupon"
echo "INFO  Gutschein $COUPON: $(head -c 160 "$TMP/coupon.json")"

echo "== Cache mit zwei Sitzungen =="
code=$(get b "$TMP/cartB.html" "$SULU$LANG_PREFIX/cart")
check "Sitzung B sieht den Warenkorb von A nicht" has "$TMP/cartB.html" 'data-wsc-sylius-cart-empty'
check "Warenkorbseite ist no-store/private" bash -c "curl -sk -D - -o /dev/null -b '$TMP/a' '$SULU$LANG_PREFIX/cart' | grep -i '^cache-control' | grep -qi 'no-store'"
check "Warenkorbseite ist noindex" bash -c "curl -sk -D - -o /dev/null '$SULU$LANG_PREFIX/cart' | grep -qi '^x-robots-tag: noindex'"
get a "$TMP/prodA.html" "$SULU/p/$PRODUCT" >/dev/null
get b "$TMP/prodB.html" "$SULU/p/$PRODUCT" >/dev/null
# Die Debug-Toolbar des dev-Kernels trägt je Aufruf neue Nonces und IDs; sie gehört nicht zur Seite.
strip_toolbar() { sed 's/></>\n</g' "$1" | grep -v 'sf-toolbar\|sfwdt\|sfToolbar\|_wdt\|nonce=\|sf-minitoolbar'; }
strip_toolbar "$TMP/prodA.html" >"$TMP/prodA.txt"
strip_toolbar "$TMP/prodB.html" >"$TMP/prodB.txt"
check "Produktseite ist für beide Sitzungen gleich (zwischenspeicherbar)" cmp -s "$TMP/prodA.txt" "$TMP/prodB.txt"
check "Kein Warenkorb-Token in der Produktseite" hasnot "$TMP/prodA.html" 'orders/'

echo "== Kassenübergabe =="
REDIRECT=$(curl -sk -b "$TMP/a" -c "$TMP/a" -o /dev/null -w '%{redirect_url}' -X POST "$SULU$LANG_PREFIX/cart/checkout")
check "Übergabe leitet zu Sylius weiter" bash -c "echo '$REDIRECT' | grep -q '/wsc/sulu/handover/'"
code=$(curl -skL -c "$TMP/s" -b "$TMP/s" -o "$TMP/checkout.html" -w '%{http_code}' "$REDIRECT")
check "Sylius-Kasse antwortet 200 ($code)" status_is "$code" 200
check "Schlüssel ist einmalig (zweiter Aufruf scheitert)" bash -c "[ \"\$(curl -sk -o /dev/null -w '%{redirect_url}' '$REDIRECT' | grep -c 'wsc_handover=failed')\" = 1 ]"

echo "== Entfernen =="
curl -sk -b "$TMP/a" -c "$TMP/a" -o /dev/null -X POST -H 'Accept: application/json' -d "item=$ITEM" "$SULU$LANG_PREFIX/cart/remove"
get a "$TMP/cart3.html" "$SULU$LANG_PREFIX/cart" >/dev/null
check "Position entfernen leert den Warenkorb" has "$TMP/cart3.html" 'data-wsc-sylius-cart-empty'

printf '\n%d bestanden, %d fehlgeschlagen.\n' "$PASS" "$FAIL"
cat <<'NOTE'

Nicht geprüft (braucht einen Browser oder den Shop-Abschluss):
  - JavaScript: Mini-Warenkorb, Fragment-Austausch, Gutschein-Formulare, Mengen-Nachführung fürs Tracking
  - Tastatur- und Bildschirmleser-Bedienung des Switchers
  - Abschluss der Bestellung im Sylius-Checkout (Adresse, Versand, Zahlung) und Rückkehr
  - Sulus prod-Kernel und Varnish
NOTE
[ "$FAIL" -eq 0 ]
