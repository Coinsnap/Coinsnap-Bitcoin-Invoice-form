#!/bin/bash
# Admin and BTCPay-connect checks over HTTP, against a THROWAWAY WordPress with this plugin active:
#   BASE=http://localhost:8461 WP=/path/to/wp-cli-wrapper bash tests/admin-e2e-test.sh
#
# BASE: the site's address, reachable with curl from here. WP: a command that runs wp-cli on that site.
# The site needs an administrator admin / admin-pass-test, a subscriber sub / sub-pass-test, and these
# mu-plugins: the shared fake Coinsnap API (_shared/fake-coinsnap-mu-plugin.php: store STORE1, key
# TESTKEY_abcd1234), tests/fixtures/mu/fake-btcpay-mu-plugin.php (https://btcpay.fake.test, store
# BTCSTORE1) and tests/fixtures/mu/net-guard-mu-plugin.php (records requests, blocks everything else); the two
# fixtures act only with define( 'COINSNAPBIF_TEST_FAKES', true ) in wp-config.php.
# It overwrites the bif_settings option (restored to the test values at the end), never a real store.
#
# It drives the plugin only through what a browser does (wp-admin pages, options.php, admin-ajax.php,
# admin-post.php, the BTCPay callback URL, public pages), so it runs unchanged on 1.1.3 and after the
# move to coinsnap-core. Each check names its row in the parity ledger in brackets.
# Written for bash 3.2 (macOS): JSON is kept in variables, never inline in a quoted $( ... ).

BASE=${BASE:?set BASE}
WP=${WP:?set WP}
TMP=$(mktemp -d)
PASS=0
FAIL=0
t() { # t "name" <0|1> [detail]
	if [ "$2" = "0" ]; then echo "PASS $1"; PASS=$((PASS + 1)); else echo "FAIL $1${3:+ -- $3}"; FAIL=$((FAIL + 1)); fi
}
yes_if() { if "$@"; then echo 0; else echo 1; fi; }
json_get() { # json_get <php expression on $j> < json
	php -r '$j = json_decode(stream_get_contents(STDIN), true); $v = '"$1"'; echo is_scalar($v) ? $v : json_encode($v);'
}
setting() { $WP option pluck bif_settings "$1" 2>/dev/null; }
# Requests to the payment providers only (WordPress itself may ask wordpress.org for updates on admin pages).
http_log_count() { $WP option get e2e_http_log --format=json 2>/dev/null | json_get 'is_array($j) ? count(array_filter($j, function ($r) { return in_array($r[1], array("app.coinsnap.io", "btcpay.fake.test"), true); })) : 0'; }

PERMS4='["btcpay.store.canviewinvoices:BTCSTORE1","btcpay.store.cancreateinvoice:BTCSTORE1","btcpay.store.canviewstoresettings:BTCSTORE1","btcpay.store.webhooks.canmodifywebhooks:BTCSTORE1"]'
KEYS='{"BTCKEY_fake5678":'$PERMS4',"BTCKEY_good2":'$PERMS4',"BTCKEY_wide":["btcpay.server.canmodifyserversettings","btcpay.store.canviewinvoices:BTCSTORE1"],"BTCKEY_two":["btcpay.store.canviewinvoices:BTCSTORE1","btcpay.store.cancreateinvoice:BTCSTORE1","btcpay.store.canviewstoresettings:BTCSTORE1","btcpay.store.webhooks.canmodifywebhooks:BTCSTORE1","btcpay.store.canviewinvoices:OTHERSTORE"]}'
S0='{"payment_provider":"coinsnap","coinsnap_store_id":"STORE1","coinsnap_api_key":"TESTKEY_abcd1234","coinsnap_api_base":"https://app.coinsnap.io","btcpay_host":"https://btcpay.fake.test","btcpay_api_key":"BTCKEY_fake5678","btcpay_store_id":"BTCSTORE1","log_level":"error"}'
reset_settings() { $WP option update bif_settings "$S0" --format=json >/dev/null; }
$WP option update fake_btcpay_keys "$KEYS" --format=json >/dev/null
$WP option delete e2e_http_throw >/dev/null 2>&1
reset_settings

login() { # login <user> <password> <cookie jar>
	curl -s -c "$3" -b "$3" -o /dev/null "$BASE/wp-login.php"
	curl -s -c "$3" -b "$3" -o /dev/null --data-urlencode "log=$1" --data-urlencode "pwd=$2" -d 'wp-submit=Log+In&testcookie=1' "$BASE/wp-login.php"
}
ADMIN=$TMP/admin.jar
SUB=$TMP/sub.jar
login admin admin-pass-test "$ADMIN"
login sub sub-pass-test "$SUB"

# --------------------------------------------------------------------------------------- settings page
curl -s -b "$ADMIN" "$BASE/wp-admin/admin.php?page=coinsnapbif-settings" -o "$TMP/settings.html"
t '[8.1e, core 1.1.0 API key fields, core 1.1.0 settings page] the settings page opens for the administrator' "$(yes_if grep -q 'bif_settings\[coinsnap_api_key\]' "$TMP/settings.html")"
t '[8.1e, core 1.1.0 API key fields, core 1.1.0 settings page] neither saved API key is printed on the settings page' "$(yes_if sh -c "! grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678 '$TMP/settings.html'")"
t '[8.1e] the page shows only the last 4 characters of the saved keys' "$(yes_if sh -c "grep -q 1234 '$TMP/settings.html' && grep -q 5678 '$TMP/settings.html'")"
ONONCE=$(sed -n 's/.*name="_wpnonce" value="\([0-9a-f]*\)".*/\1/p' "$TMP/settings.html" | head -1)
ANONCE=$(tr -d '\n' < "$TMP/settings.html" | grep -o -E '(coinsnapbif_ajax|CoinsnapCoreAdmin) = \{[^}]*' | grep -o -E '"nonce":"[0-9a-f]+"' | head -1 | cut -d'"' -f4)
t 'setup: options.php nonce and admin AJAX nonce found on the settings page' "$(yes_if test -n "$ONONCE" -a -n "$ANONCE")" "options=$ONONCE ajax=$ANONCE"

save_settings() { # save_settings <btcpay_host> <btcpay_api_key> <coinsnap_api_key> [btcpay_store_id]
	curl -s -b "$ADMIN" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/options.php" \
		-d option_page=coinsnapbif_settings_group -d action=update --data-urlencode "_wpnonce=$ONONCE" \
		--data-urlencode "_wp_http_referer=/wp-admin/admin.php?page=coinsnapbif-settings" \
		-d 'bif_settings[payment_provider]=coinsnap' -d 'bif_settings[coinsnap_store_id]=STORE1' \
		--data-urlencode "bif_settings[coinsnap_api_key]=$3" --data-urlencode "bif_settings[btcpay_host]=$1" \
		--data-urlencode "bif_settings[btcpay_api_key]=$2" --data-urlencode "bif_settings[btcpay_store_id]=${4:-BTCSTORE1}" \
		-d 'bif_settings[log_level]=error'
}
code=$(save_settings https://btcpay.fake.test '' '')
t '[8.1e, core 1.1.0 API key fields] saving with empty key fields keeps both stored keys' "$(yes_if test "$code" = 302 -a "$(setting coinsnap_api_key)" = TESTKEY_abcd1234 -a "$(setting btcpay_api_key)" = BTCKEY_fake5678)" "HTTP $code"

# ------------------------------------------------------------------- 6.14: a new server drops the key
$WP option delete e2e_http_log >/dev/null 2>&1
save_settings https://btcpay-other.fake.test '' '' >/dev/null
OLDKEY=$(printf %s BTCKEY_fake5678 | shasum | cut -c1-40)
LOG=$($WP option get e2e_http_log --format=json 2>/dev/null)
t '[8.6g, 6.14, core 1.1.0 API key fields] a new BTCPay server URL saved with an empty key field drops the stored key' "$(yes_if test -z "$(setting btcpay_api_key)")" "key now: $(setting btcpay_api_key)"
t '[8.6g, 6.14] no request carries the old key to the new server' "$(yes_if sh -c "! printf '%s' '$LOG' | grep -q 'btcpay-other.fake.test[^]]*$OLDKEY'")"
reset_settings

# -------------------------------------------------------------- 8.6h: a pasted BTCPay key is checked
save_settings https://btcpay.fake.test BTCKEY_wide '' >/dev/null
t '[8.6h] a pasted key with server-wide rights is refused, the stored key stays' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)" "key now: $(setting btcpay_api_key)"
save_settings https://btcpay.fake.test BTCKEY_two '' >/dev/null
t '[8.6h] a pasted key for two stores is refused, the stored key stays' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)" "key now: $(setting btcpay_api_key)"
save_settings https://btcpay.fake.test BTCKEY_good2 '' >/dev/null
t '[8.6h] a pasted key limited to this store with the needed rights is saved' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_good2 -a "$(setting btcpay_store_id)" = BTCSTORE1)" "key now: $(setting btcpay_api_key)"
reset_settings

# ------------------------------------------------------------------------- 8.6i: the BTCPay wizard asks for
curl -s -b "$ADMIN" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_btcpay_apiurl_handler \
	--data-urlencode host=https://btcpay.fake.test --data-urlencode "apiNonce=$ANONCE" -o "$TMP/wizard.json"
AUTH_URL=$(json_get '$j["data"]["url"] ?? ""' < "$TMP/wizard.json")
printf '%s' "$AUTH_URL" > "$TMP/auth_url.txt"
PERMS=$(php -r 'parse_str((string) parse_url(file_get_contents($argv[1]), PHP_URL_QUERY), $q); $p = []; foreach (explode("&", (string) parse_url(file_get_contents($argv[1]), PHP_URL_QUERY)) as $kv) { list($k, $v) = array_pad(explode("=", $kv, 2), 2, ""); if ($k === "permissions") { $p[] = urldecode($v); } } sort($p); echo implode(",", $p), "|", $q["strict"] ?? "", "|", $q["selectiveStores"] ?? "";' "$TMP/auth_url.txt")
t '[8.6i, core 1.1.0 four permissions] the wizard sends the admin to BTCPay asking for exactly the four store permissions, strict, one store' \
	"$(yes_if test "$PERMS" = 'btcpay.store.cancreateinvoice,btcpay.store.canviewinvoices,btcpay.store.canviewstoresettings,btcpay.store.webhooks.canmodifywebhooks|true|true')" "$PERMS"
CALLBACK=$(php -r 'parse_str((string) parse_url(file_get_contents($argv[1]), PHP_URL_QUERY), $q); echo $q["redirect"] ?? "";' "$TMP/auth_url.txt")
STATE=$(php -r 'parse_str((string) parse_url($argv[1], PHP_URL_QUERY), $q); echo $q["state"] ?? "";' "$CALLBACK")
t 'setup: the redirect back to the site carries a one-time state' "$(yes_if test -n "$STATE")" "$CALLBACK"

# ------------------------------------------------- 8.1c / 8.1d: the BTCPay callback (logged out, like BTCPay)
CB_PATH=$(php -r '$u = parse_url($argv[1]); parse_str($u["query"] ?? "", $q); unset($q["state"]); echo ($u["path"] ?? "/") . "?" . http_build_query($q);' "$CALLBACK")
cb() { # cb <state or ''> <apiKey>
	local url="$BASE$CB_PATH"
	if [ -n "$1" ]; then url="$url&state=$1"; fi
	curl -s -o /dev/null -w '%{http_code}' "$url" --data-urlencode "apiKey=$2" \
		-d 'permissions[]=btcpay.server.canmodifyserversettings' -d 'storeId=EVILSTORE'
}
cb '' BTCKEY_good2 >/dev/null
t '[8.1c, core 1.1.0 BTCPay callback] callback without a state: the saved key and store do not change' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678 -a "$(setting btcpay_store_id)" = BTCSTORE1)"
cb deadbeefdeadbeef BTCKEY_good2 >/dev/null
t '[8.1c, core 1.1.0 BTCPay callback] callback with a made-up state: nothing changes' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_fake5678)"
# 1.1.3 drops its pending state at any callback attempt, also a failed one; ask for a fresh one.
curl -s -b "$ADMIN" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_btcpay_apiurl_handler \
	--data-urlencode host=https://btcpay.fake.test --data-urlencode "apiNonce=$ANONCE" -o "$TMP/wizard2.json"
json_get '$j["data"]["url"] ?? ""' < "$TMP/wizard2.json" > "$TMP/auth_url2.txt"
STATE=$(php -r 'parse_str((string) parse_url(file_get_contents($argv[1]), PHP_URL_QUERY), $q); parse_str((string) parse_url($q["redirect"] ?? "", PHP_URL_QUERY), $r); echo $r["state"] ?? "";' "$TMP/auth_url2.txt")
cb "$STATE" BTCKEY_good2 >/dev/null
t '[8.1c, 8.1d, core 1.1.0 BTCPay callback] callback with the one-time state: the key is saved with the store BTCPay names, the posted permissions and store ID are ignored' \
	"$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_good2 -a "$(setting btcpay_store_id)" = BTCSTORE1 -a "$(setting payment_provider)" = btcpay)" "key=$(setting btcpay_api_key) store=$(setting btcpay_store_id)"
cb "$STATE" BTCKEY_fake5678 >/dev/null
t '[8.1c] the same state a second time is refused: the key saved before stays' "$(yes_if test "$(setting btcpay_api_key)" = BTCKEY_good2)"
reset_settings

# ---------------------------------------------- 8.6c / 6.5: capability and token before any side effect
N0=$(http_log_count)
c1=$(curl -s -b "$SUB" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/admin-post.php?action=coinsnapbif_register_webhook")
c2=$(curl -s -b "$ADMIN" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/admin-post.php?action=coinsnapbif_register_webhook")
c3=$(curl -s -b "$SUB" -o "$TMP/conn-sub.txt" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_connection_handler -d apiNonce=0123456789)
c4=$(curl -s -b "$ADMIN" -o "$TMP/conn-nononce.txt" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_connection_handler -d apiNonce=0123456789)
c5=$(curl -s -b "$SUB" -o "$TMP/wizard-sub.txt" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_btcpay_apiurl_handler --data-urlencode host=https://evil.example -d apiNonce=0123456789)
N1=$(http_log_count)
t '[8.6c, 6.5] "Connect webhook" as a subscriber is refused' "$(yes_if test "$c1" = 403)" "HTTP $c1"
t '[8.6c, 6.5] "Connect webhook" as the administrator without the token is refused' "$(yes_if test "$c2" = 403)" "HTTP $c2"
t '[8.6c, 6.5, core 1.1.0 connection check] connection check as a subscriber, and as the administrator with a wrong token, is refused' "$(yes_if sh -c "test $c3 -ge 400 -a $c4 -ge 400 && ! grep -q -i connected '$TMP/conn-sub.txt' '$TMP/conn-nononce.txt'")" "HTTP $c3 / $c4"
W_REFUSED=1
if [ "$c5" -ge 400 ] || grep -q '"success":false' "$TMP/wizard-sub.txt"; then W_REFUSED=0; fi
t '[8.6c, 6.5] the BTCPay wizard as a subscriber is refused and the settings do not change' "$(yes_if test "$W_REFUSED" = 0 -a "$(setting btcpay_host)" = https://btcpay.fake.test)" "HTTP $c5"
t '[8.6c, 6.5] none of these refused requests made an API call' "$(yes_if test "$N0" = "$N1")" "requests before $N0, after $N1"

# ------------------------------------------------------------- logs page: administrators only
for page in coinsnapbif-logs coinsnapbif-settings coinsnapbif-transactions; do
	c=$(curl -s -b "$SUB" -o "$TMP/sub-$page.html" -w '%{http_code}' "$BASE/wp-admin/admin.php?page=$page")
	t "[core 1.1.0 logs page, 6.5] a subscriber cannot open $page" "$(yes_if sh -c "test $c = 403 && ! grep -q -e TESTKEY -e 'webhook reason' '$TMP/sub-$page.html'")" "HTTP $c"
done

# ------------------------------------------------------------- 13.5: the connection check catches \Throwable
$WP option update e2e_http_throw 1 >/dev/null
curl -s -b "$ADMIN" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_connection_handler --data-urlencode "apiNonce=$ANONCE" -o "$TMP/conn-throw.txt"
$WP option delete e2e_http_throw >/dev/null
t '[13.5] the connection check catches a throwing provider call and says the connection is not established' "$(yes_if sh -c "grep -q '\"result\":false' '$TMP/conn-throw.txt' && grep -q 'API connection is not established' '$TMP/conn-throw.txt'")" "$(head -c 200 "$TMP/conn-throw.txt")"

# ------------------------------------------------------------- Fix 1: logged out, nothing secret
FORM=$($WP post create --post_type=coinsnapbif --post_status=publish --post_title='E2E form' --porcelain)
PAGE=$($WP post create --post_type=page --post_status=publish --post_title='E2E page' --post_content="[coinsnap_invoice_form id=\"$FORM\"]" --porcelain)
curl -s -L "$BASE/?page_id=$PAGE" -o "$TMP/page.html"
curl -s "$BASE/wp-json/coinsnapbif/v1/status/inv1" -o "$TMP/status.json"
curl -s "$BASE/wp-json/coinsnapbif/v1" -o "$TMP/index.json"
t '[Fix 1] logged out: the page with the form opens and has no key, secret or store ID' "$(yes_if sh -c "grep -q coinsnapbif '$TMP/page.html' && ! grep -q -e TESTKEY -e BTCKEY -e STORE1 -e secret '$TMP/page.html'")"
t '[Fix 1] logged out: the status route and the namespace index return no key, secret or store ID' "$(yes_if sh -c "! grep -q -e TESTKEY -e BTCKEY -e STORE1 -e '\"secret' '$TMP/status.json' '$TMP/index.json'")"
$WP post delete "$PAGE" "$FORM" --force >/dev/null

reset_settings
rm -rf "$TMP"
echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
