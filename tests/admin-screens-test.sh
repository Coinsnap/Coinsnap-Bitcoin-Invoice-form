#!/bin/bash
# Core's settings, transactions and logs screens under the plugin's menu, over HTTP, against a THROWAWAY
# WordPress with this plugin active (same site setup as tests/admin-e2e-test.sh):
#   BASE=http://localhost:8461 WP=/path/to/wp-cli-wrapper bash tests/admin-screens-test.sh
#
# The site must run with WP_DEBUG and WP_DEBUG_LOG on (PHP notices go to wp-content/debug.log); DEBUG_CAT is
# a command that prints that file (e.g. "docker exec <container> cat /var/www/html/wp-content/debug.log"). Core's
# transactions filter reads the real request (filter_input), so this is an HTTP test, not wp eval-file.
# Needs the shared fake Coinsnap API (store STORE1, key TESTKEY_abcd1234) for the "Re-register Webhook" checks.
# Written for bash 3.2 (macOS).

BASE=${BASE:?set BASE}
WP=${WP:?set WP}
TMP=$(mktemp -d)
PASS=0
FAIL=0
t() { if [ "$2" = "0" ]; then echo "PASS $1"; PASS=$((PASS + 1)); else echo "FAIL $1${3:+ -- $3}"; FAIL=$((FAIL + 1)); fi; }
yes_if() { if "$@"; then echo 0; else echo 1; fi; }
login() {
	curl -s -c "$3" -b "$3" -o /dev/null "$BASE/wp-login.php"
	curl -s -c "$3" -b "$3" -o /dev/null --data-urlencode "log=$1" --data-urlencode "pwd=$2" -d 'wp-submit=Log+In&testcookie=1' "$BASE/wp-login.php"
}
ADMIN=$TMP/admin.jar
SUB=$TMP/sub.jar
login admin admin-pass-test "$ADMIN"
login sub sub-pass-test "$SUB"

S0='{"payment_provider":"coinsnap","coinsnap_store_id":"STORE1","coinsnap_api_key":"TESTKEY_abcd1234","coinsnap_api_base":"https://app.coinsnap.io","btcpay_host":"https://btcpay.fake.test","btcpay_api_key":"BTCKEY_fake5678","btcpay_store_id":"BTCSTORE1","log_level":"error"}'
$WP option update bif_settings "$S0" --format=json >/dev/null

# Two forms and one row each (as 1.1.3 wrote them).
F1=$($WP post create --post_type=coinsnapbif --post_status=publish --post_title='Screens form one' --porcelain)
F2=$($WP post create --post_type=coinsnapbif --post_status=publish --post_title='Screens form two' --porcelain)
$WP db query "INSERT INTO wp_coinsnapbif_invoices (form_id, transaction_id, invoice_number, customer_name, customer_email, amount, currency, payment_provider, payment_invoice_id, payment_status) VALUES ($F1, 'coinsnapbif_1_screens1', 'SCR-1', 'Screens Buyer One', 'one@example.test', 12.5, 'EUR', 'coinsnap', 'scr-inv-1', 'paid'), ($F2, 'coinsnapbif_1_screens2', 'SCR-2', 'Screens Buyer Two', 'two@example.test', 7, 'EUR', 'coinsnap', 'scr-inv-2', 'unpaid')"

DEBUG_CAT=${DEBUG_CAT:?set DEBUG_CAT}
DEBUG_BEFORE=$($DEBUG_CAT 2>/dev/null | wc -c | tr -d ' ')
for page in coinsnapbif-transactions coinsnapbif-settings coinsnapbif-logs; do
	c=$(curl -s -b "$ADMIN" -o "$TMP/$page.html" -w '%{http_code}' "$BASE/wp-admin/admin.php?page=$page")
	t "$page opens for the administrator (HTTP 200)" "$(yes_if test "$c" = 200)" "HTTP $c"
	t "$page loads core's admin script and style from the running core copy (vendor/coinsnap/coinsnap-core)" \
		"$(yes_if sh -c "grep -q 'vendor/coinsnap/coinsnap-core/assets/js/admin.js' '$TMP/$page.html' && grep -q 'vendor/coinsnap/coinsnap-core/assets/css/admin.css' '$TMP/$page.html'")"
done
t 'settings: core'"'"'s settings form for the option bif_settings (group coinsnapbif_settings_group)' "$(yes_if sh -c "grep -q 'csc-settings-page' '$TMP/coinsnapbif-settings.html' && grep -q -E 'option_page.{1,3}value=.coinsnapbif_settings_group' '$TMP/coinsnapbif-settings.html' && grep -q 'bif_settings\[coinsnap_store_id\]' '$TMP/coinsnapbif-settings.html'")"
t 'settings: no saved API key in the page; the store ID is shown' "$(yes_if sh -c "! grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678 '$TMP/coinsnapbif-settings.html' && grep -q 'value=\"STORE1\"' '$TMP/coinsnapbif-settings.html'")"
t 'settings: the BTCPay "Generate API key" button and core'"'"'s script data name the plugin'"'"'s AJAX actions' "$(yes_if sh -c "grep -q 'coinsnapbif_btcpay_wizard_button' '$TMP/coinsnapbif-settings.html' && grep -q '\"btcpay_action\":\"coinsnapbif_btcpay_apiurl_handler\"' '$TMP/coinsnapbif-settings.html' && grep -q '\"connection_action\":\"coinsnapbif_connection_handler\"' '$TMP/coinsnapbif-settings.html'")"
t 'transactions: both rows written before the update are listed, with the form title as source' "$(yes_if sh -c "grep -q 'coinsnapbif_1_screens1' '$TMP/coinsnapbif-transactions.html' && grep -q 'coinsnapbif_1_screens2' '$TMP/coinsnapbif-transactions.html' && grep -q 'Screens form one' '$TMP/coinsnapbif-transactions.html'")"
FNONCE=$(grep -o 'name="_wpnonce" value="[0-9a-f]*"' "$TMP/coinsnapbif-transactions.html" | head -1 | sed 's/.*value="\([0-9a-f]*\)"/\1/')
curl -s -b "$ADMIN" -o "$TMP/filtered.html" "$BASE/wp-admin/admin.php?page=coinsnapbif-transactions&_wpnonce=$FNONCE&source_id=$F1&payment_status="
t 'transactions: filtering by form (source_id = form_id column) lists only that form'"'"'s row' "$(yes_if sh -c "grep -q 'coinsnapbif_1_screens1' '$TMP/filtered.html' && ! grep -q 'coinsnapbif_1_screens2' '$TMP/filtered.html'")"
t 'transactions: the form filter offers the plugin'"'"'s forms' "$(yes_if grep -q "<option value=\"$F2\"" "$TMP/coinsnapbif-transactions.html")"
t 'logs: core'"'"'s logs page for wp-content/uploads/bif-logs' "$(yes_if sh -c "grep -q 'Plugin Logs' '$TMP/coinsnapbif-logs.html' && grep -q 'bif-logs/bif-' '$TMP/coinsnapbif-logs.html'")"
DEBUG_NEW=$($DEBUG_CAT 2>/dev/null | tail -c +$((DEBUG_BEFORE + 1)) | grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' | grep -v -e 'wp_version_check' -e 'wp_update_' -e 'mysqli_real_connect')
t 'the three pages write no PHP warning, notice or deprecation to debug.log' "$(yes_if test -z "$DEBUG_NEW")" "$DEBUG_NEW"
for page in coinsnapbif-transactions coinsnapbif-settings coinsnapbif-logs; do
	c=$(curl -s -b "$SUB" -o "$TMP/sub.html" -w '%{http_code}' "$BASE/wp-admin/admin.php?page=$page")
	t "$page: a subscriber gets no page (HTTP 403, no rows, no store ID)" "$(yes_if sh -c "test $c = 403 && ! grep -q -e coinsnapbif_1_screens -e STORE1 '$TMP/sub.html'")" "HTTP $c"
done

# Core's "Re-register Webhook" button (AJAX coinsnapbif_reregister_webhook): administrators with the token only.
jget() { php -r '$j = json_decode(stream_get_contents(STDIN), true); $v = '"$1"'; echo is_scalar($v) || $v === null ? (string) $v : json_encode($v);'; }
ANONCE=$(tr -d '\n' < "$TMP/coinsnapbif-settings.html" | grep -o 'CoinsnapCoreAdmin = {[^}]*' | grep -o '"nonce":"[0-9a-f]*"' | cut -d'"' -f4)
$WP option delete fake_webhooks coinsnapbif_webhook >/dev/null 2>&1
WH0=$($WP option get coinsnapbif_webhook --format=json 2>/dev/null)
c1=$(curl -s -b "$SUB" -o "$TMP/rr-sub.txt" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_reregister_webhook --data-urlencode "apiNonce=$ANONCE")
c2=$(curl -s -b "$ADMIN" -o "$TMP/rr-bad.txt" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_reregister_webhook -d apiNonce=0123456789)
t 'Re-register Webhook: refused for a subscriber and for the administrator without the token; nothing registered' "$(yes_if test "$c1" = 403 -a "$c2" = 403 -a "$($WP option get coinsnapbif_webhook --format=json 2>/dev/null)" = "$WH0")" "HTTP $c1 / $c2"
curl -s -b "$ADMIN" -o "$TMP/rr-ok.json" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_reregister_webhook --data-urlencode "apiNonce=$ANONCE"
RID=$(jget '$j["data"]["id"] ?? ""' < "$TMP/rr-ok.json")
SEC1=$($WP option get coinsnapbif_webhook --format=json | jget '$j["coinsnap"]["secret"] ?? ""')
t 'Re-register Webhook as administrator: success with the webhook id; one webhook at the provider; secret saved' "$(yes_if test -n "$RID" -a "$RID" = "$($WP option get coinsnapbif_webhook --format=json | jget '$j["coinsnap"]["id"] ?? ""')" -a "$($WP option get fake_webhooks --format=json | jget 'count($j)')" = 1 -a -n "$SEC1")" "$(head -c 200 "$TMP/rr-ok.json")"
curl -s -b "$ADMIN" -o /dev/null "$BASE/wp-admin/admin-ajax.php" -d action=coinsnapbif_reregister_webhook --data-urlencode "apiNonce=$ANONCE"
t 'Re-register Webhook again: forced, a new secret, still exactly one webhook (the old one deleted first)' "$(yes_if test "$($WP option get coinsnapbif_webhook --format=json | jget '$j["coinsnap"]["secret"] ?? ""')" != "$SEC1" -a "$($WP option get fake_webhooks --format=json | jget 'count($j)')" = 1)"

$WP db query "DELETE FROM wp_coinsnapbif_invoices WHERE payment_invoice_id IN ('scr-inv-1','scr-inv-2')"
$WP post delete "$F1" "$F2" --force >/dev/null
rm -rf "$TMP"
echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
