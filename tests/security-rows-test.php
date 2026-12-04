<?php
/**
 * Security rows without a test before the move to coinsnap-core, run inside a throwaway WordPress with the
 * plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-invoice-form/tests/security-rows-test.php
 *
 * Each check names its row in the parity ledger (_shared/parity/Coinsnap-Bitcoin-Invoice-form.md) in
 * brackets. The test drives the plugin only through its public surface: the REST routes (payment/create,
 * status/<invoice>, webhook/coinsnap, webhook/btcpay), the form post type and its post meta, the bif_settings
 * and coinsnapbif_webhook options (replaced through pre_option filters, never written), the shortcode and the
 * front-end script data, and the log folder wp-content/uploads/bif-logs. So it runs unchanged on 1.1.3 and
 * after the move to coinsnap-core.
 *
 * Coinsnap (https://app.coinsnap.io, store RWSTORE1) and BTCPay Server (https://btcpay.rows.test, store RWBTC1)
 * are faked by this file's own pre_http_request filter at priority 5, so the result does not depend on other
 * fakes; nothing leaves the site. Mail is caught with pre_wp_mail. Everything the test creates is deleted at
 * the end.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['r_fail']  = 0;
$GLOBALS['r_pass']  = 0;
$GLOBALS['r_inv']   = array();   // Fake invoices by id, as the provider API reports them.
$GLOBALS['r_posts'] = array();   // Create-invoice requests: [ provider, body ].
$GLOBALS['r_mails'] = array();
$GLOBALS['r_mode']  = array();   // 'cs_get' / 'btc_get' => 'down'; 'cs_post' / 'btc_post' => [ code, body ]; 'throw' => true.
$GLOBALS['r_made']  = array( 'posts' => array(), 'invoices' => array() );

function r_ok( $name, $cond, $detail = '' ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( ! $cond && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$GLOBALS[ $cond ? 'r_pass' : 'r_fail' ]++;
}
function r_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => null === $body ? '' : wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) ), 'cookies' => array(), 'filename' => null );
}

$GLOBALS['r_settings'] = array(
	'payment_provider'  => 'coinsnap',
	'coinsnap_store_id' => 'RWSTORE1',
	'coinsnap_api_key'  => 'rows-key-coinsnap-0001',
	'coinsnap_api_base' => 'https://app.coinsnap.io',
	'btcpay_host'       => 'https://btcpay.rows.test',
	'btcpay_api_key'    => 'rows-key-btcpay-0002',
	'btcpay_store_id'   => 'RWBTC1',
	'log_level'         => 'info',
);
$GLOBALS['r_secrets'] = array( 'coinsnap' => 'rows-secret-coinsnap-0003', 'btcpay' => 'rows-secret-btcpay-0004' );
add_filter( 'pre_option_bif_settings', function () {
	return $GLOBALS['r_settings'];
}, 99 );
add_filter( 'pre_option_coinsnapbif_webhook', function () {
	return array(
		'coinsnap' => array( 'id' => 'whcs', 'secret' => $GLOBALS['r_secrets']['coinsnap'], 'url' => get_rest_url( null, 'coinsnapbif/v1/webhook/coinsnap' ), 'store_id' => 'RWSTORE1' ),
		'btcpay'   => array( 'id' => 'whbtc', 'secret' => $GLOBALS['r_secrets']['btcpay'], 'url' => get_rest_url( null, 'coinsnapbif/v1/webhook/btcpay' ), 'store_id' => 'RWBTC1' ),
	);
}, 99 );
add_filter( 'pre_wp_mail', function ( $pre, $atts ) {
	$GLOBALS['r_mails'][] = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'];
	return true;
}, 10, 2 );
// The log level is read from the settings above. Version 1.1.3 reads it once at boot, before this file
// runs; give it the level of the test settings (after the move to core this class no longer exists).
if ( class_exists( '\\CoinsnapBIF\\Util\\CoinsnapBIF_Logger' ) ) {
	\CoinsnapBIF\Util\CoinsnapBIF_Logger::init();
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( ! in_array( $host, array( 'app.coinsnap.io', 'btcpay.rows.test' ), true ) ) {
		return $pre;
	}
	if ( ! empty( $GLOBALS['r_mode']['throw'] ) ) {
		throw new RuntimeException( 'rows test: the provider call throws' );
	}
	$body = json_decode( (string) ( $args['body'] ?? '' ), true );
	if ( 'app.coinsnap.io' === $host ) {
		if ( 'POST' === $method && '/api/v1/stores/RWSTORE1/invoices' === $path ) {
			$GLOBALS['r_posts'][] = array( 'coinsnap', $body );
			if ( isset( $GLOBALS['r_mode']['cs_post'] ) ) {
				return r_resp( $GLOBALS['r_mode']['cs_post'][0], $GLOBALS['r_mode']['cs_post'][1] );
			}
			$id = 'rwcs' . wp_generate_password( 10, false, false );
			$GLOBALS['r_inv'][ $id ] = array(
				// As Coinsnap documents it: amount = SATS, invoiceAmount / fiatAmount = the amount in the invoice currency
				// (so both are the sats for a SATS invoice). Test rate: 1 unit of any fiat currency = 1000 sats.
				'id' => $id, 'status' => 'New', 'amount' => 'SATS' === $body['currency'] ? (int) $body['amount'] : (int) round( (float) $body['amount'] * 1000 ), 'invoiceAmount' => $body['amount'],
				'fiatAmount' => $body['amount'], 'currency' => $body['currency'], 'metadata' => $body['metadata'] ?? array(),
				'checkoutLink' => 'https://app.coinsnap.io/i/' . $id,
			);
			return r_resp( 200, $GLOBALS['r_inv'][ $id ] );
		}
		if ( 'GET' === $method && preg_match( '#^/api/v1/stores/RWSTORE1/invoices/([A-Za-z0-9]+)$#', $path, $m ) ) {
			if ( 'down' === ( $GLOBALS['r_mode']['cs_get'] ?? '' ) ) {
				return r_resp( 500, array( 'message' => 'Internal error' ) );
			}
			return isset( $GLOBALS['r_inv'][ $m[1] ] ) ? r_resp( 200, $GLOBALS['r_inv'][ $m[1] ] ) : r_resp( 400, array( 'message' => 'Invoice not found' ) );
		}
		if ( 0 === strpos( $path, '/api/stores/' ) ) {
			return r_resp( 404, null ); // The legacy path, like the real API.
		}
		return r_resp( 404, null );
	}
	if ( 'POST' === $method && '/api/v1/stores/RWBTC1/invoices' === $path ) {
		$GLOBALS['r_posts'][] = array( 'btcpay', $body );
		if ( isset( $GLOBALS['r_mode']['btc_post'] ) ) {
			return r_resp( $GLOBALS['r_mode']['btc_post'][0], $GLOBALS['r_mode']['btc_post'][1] );
		}
		$id = 'rwbtc' . wp_generate_password( 10, false, false );
		$GLOBALS['r_inv'][ $id ] = array(
			'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'amount' => (string) $body['amount'], 'currency' => $body['currency'],
			'metadata' => $body['metadata'] ?? array(), 'checkoutLink' => 'https://btcpay.rows.test/i/' . $id,
		);
		return r_resp( 200, $GLOBALS['r_inv'][ $id ] );
	}
	if ( 'GET' === $method && preg_match( '#^/api/v1/stores/RWBTC1/invoices/([A-Za-z0-9]+)$#', $path, $m ) ) {
		if ( 'down' === ( $GLOBALS['r_mode']['btc_get'] ?? '' ) ) {
			return r_resp( 502, null );
		}
		return isset( $GLOBALS['r_inv'][ $m[1] ] ) ? r_resp( 200, $GLOBALS['r_inv'][ $m[1] ] ) : r_resp( 404, array( 'code' => 'invoice-not-found' ) );
	}
	return r_resp( 404, null );
}, 5, 3 );

register_shutdown_function( function () {
	global $wpdb;
	$table = $wpdb->prefix . 'coinsnapbif_invoices';
	foreach ( $GLOBALS['r_made']['invoices'] as $inv ) {
		$wpdb->delete( $table, array( 'payment_invoice_id' => $inv ) );
		delete_transient( 'coinsnapbif_poll_' . md5( $inv ) );
		delete_option( 'coinsnap_core_inv_' . md5( 'bif_settings|' . $inv ) ); // core's amount record, if any
	}
	foreach ( $GLOBALS['r_made']['posts'] as $p ) {
		wp_delete_post( $p, true );
	}
} );

function r_form( $title, $provider, $currency, array $fields = array() ) {
	$id = wp_insert_post( array( 'post_type' => 'coinsnapbif', 'post_status' => 'publish', 'post_title' => $title ) );
	$GLOBALS['r_made']['posts'][] = $id;
	update_post_meta( $id, '_coinsnapbif_payment', array( 'currency' => $currency, 'provider_override' => $provider, 'description' => '' ) );
	update_post_meta( $id, '_coinsnapbif_fields', array_merge( array( 'email_enabled' => '1' ), $fields ) );
	update_post_meta( $id, '_coinsnapbif_email', array( 'admin_email' => 'merchant@example.test' ) );
	return $id;
}
/** POST coinsnapbif/v1/payment/create; returns [ HTTP status, data ]. */
function r_create( $form, $amount, $number = 'INV-R1' ) {
	$req = new WP_REST_Request( 'POST', '/coinsnapbif/v1/payment/create' );
	$req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	$req->set_body_params( array( 'form_id' => (string) $form, 'bif_amount' => $amount, 'bif_invoice_recipient' => 'Ana', 'bif_invoice_number' => $number, 'bif_email' => 'payer@example.test' ) );
	$res  = rest_do_request( $req );
	$data = $res->get_data();
	$inv  = (string) ( $data['data']['invoice_id'] ?? '' );
	if ( '' !== $inv ) {
		$GLOBALS['r_made']['invoices'][] = $inv;
	}
	return array( $res->get_status(), $data, $inv );
}
function r_webhook( $provider, $inv, $secret, $type = 'Settled', $t = null ) {
	$body = wp_json_encode( array( 'type' => $type, 'invoiceId' => $inv, 'metadata' => array( 'note' => 'body is never trusted' ) ) );
	$req  = new WP_REST_Request( 'POST', '/coinsnapbif/v1/webhook/' . $provider );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( $body );
	if ( null !== $secret ) {
		if ( 'btcpay' === $provider ) {
			$req->set_header( 'BTCPay-Sig', 'sha256=' . hash_hmac( 'sha256', $body, $secret ) );
		} else {
			$t = $t ?? time();
			$req->set_header( 'X-Coinsnap-Signature', 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, $secret ) );
		}
	}
	return rest_do_request( $req )->get_status();
}
function r_status( $inv ) {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT payment_status FROM %i WHERE payment_invoice_id = %s', $wpdb->prefix . 'coinsnapbif_invoices', $inv ) );
}
function r_set_status( $inv, $status ) {
	global $wpdb;
	$wpdb->update( $wpdb->prefix . 'coinsnapbif_invoices', array( 'payment_status' => $status ), array( 'payment_invoice_id' => $inv ) );
}
function r_settle( $inv, array $change = array() ) {
	$GLOBALS['r_inv'][ $inv ] = array_merge( $GLOBALS['r_inv'][ $inv ], array( 'status' => 'Settled' ), $change );
}
/** Log files of the plugin: path => size, and the text written since a snapshot. */
function r_log_dir() {
	return wp_upload_dir()['basedir'] . '/bif-logs';
}
function r_log_snapshot() {
	clearstatcache();
	$out = array();
	foreach ( (array) glob( r_log_dir() . '/*.log*' ) as $f ) {
		$out[ $f ] = filesize( $f );
	}
	return $out;
}
function r_log_since( array $snap ) {
	clearstatcache();
	$text = '';
	foreach ( (array) glob( r_log_dir() . '/*.log*' ) as $f ) {
		$text .= (string) substr( (string) file_get_contents( $f ), $snap[ $f ] ?? 0 );
	}
	return $text;
}
/** The per-minute counter of SECURITY log lines (1.1.3 and core name it differently): start a fresh minute. */
function r_reset_security_counter() {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%seclog%' OR option_name LIKE '\\_transient\\_timeout\\_%seclog%'" );
	wp_cache_flush();
}

$cs   = r_form( 'Rows Coinsnap form', 'coinsnap', 'EUR' );
$btc  = r_form( 'Rows BTCPay form', 'btcpay', 'EUR' );
$log0 = r_log_snapshot();

// ---------------------------------------------------------------------------------------------- paid path
list( $code, , $a ) = r_create( $cs, '25' );
r_ok( 'setup: a Coinsnap invoice is created and stored unpaid', 200 === $code && '' !== $a && 'unpaid' === r_status( $a ) );
r_settle( $a );
r_ok( '[Fix 3] signed Settled webhook with the right amount and currency marks the row paid', 200 === r_webhook( 'coinsnap', $a, $GLOBALS['r_secrets']['coinsnap'] ) && 'paid' === r_status( $a ) );

// ---------------------------------------------------------------------------------- 8.3a: what was paid
list( , , $u ) = r_create( $cs, '25' );
r_settle( $u, array( 'invoiceAmount' => 24.98, 'fiatAmount' => 24.98 ) );
r_ok( '[8.3a, Fix 3] Settled but underpaid by 2 cents: not paid', 200 === r_webhook( 'coinsnap', $u, $GLOBALS['r_secrets']['coinsnap'] ) && 'unpaid' === r_status( $u ) );
r_settle( $u, array( 'invoiceAmount' => 25, 'fiatAmount' => 25, 'currency' => 'USD' ) );
r_ok( '[8.3a, Fix 3] Settled with the right number in another currency: not paid', 200 === r_webhook( 'coinsnap', $u, $GLOBALS['r_secrets']['coinsnap'] ) && 'unpaid' === r_status( $u ) );

// ------------------------------------------------------------------------------- 8.2c / 11.16: right item
list( , , $f ) = r_create( $cs, '25' );
$orig = $GLOBALS['r_inv'][ $f ]['metadata'];
r_settle( $f, array( 'metadata' => array_merge( $orig, array( 'form_id' => $btc ) ) ) );
r_ok( '[8.2c, 11.16, Fix 3] Settled invoice whose metadata.form_id is another form: not paid', 200 === r_webhook( 'coinsnap', $f, $GLOBALS['r_secrets']['coinsnap'] ) && 'unpaid' === r_status( $f ) );
r_settle( $f, array( 'metadata' => array_merge( $orig, array( 'transaction_id' => 'coinsnapbif_1_otherrow' ) ) ) );
r_ok( '[8.2c, 11.16] Settled invoice whose metadata.transaction_id is another transaction: not paid', 200 === r_webhook( 'coinsnap', $f, $GLOBALS['r_secrets']['coinsnap'] ) && 'unpaid' === r_status( $f ) );

// ------------------------------------------------------------------------------------- BTCPay paid path
$GLOBALS['r_mails'] = array();
list( $code, , $b ) = r_create( $btc, '25' );
r_ok( 'setup: a BTCPay invoice is created and stored unpaid', 200 === $code && '' !== $b && 'unpaid' === r_status( $b ) );
r_settle( $b, array( 'additionalStatus' => 'Marked' ) );
r_reset_security_counter();
$snap = r_log_snapshot();
r_ok( '[8.3b] BTCPay invoice settled by hand (additionalStatus Marked): not paid', 200 === r_webhook( 'btcpay', $b, $GLOBALS['r_secrets']['btcpay'] ) && 'unpaid' === r_status( $b ) && array() === $GLOBALS['r_mails'] );
r_ok( '[8.3b, 8.5a] ... and it is not logged as a forged status', false === strpos( r_log_since( $snap ), 'forged status' ) );
r_ok( '[Fix 5, core 1.1.0 signatures] BTCPay webhook with a wrong BTCPay-Sig is refused', in_array( r_webhook( 'btcpay', $b, 'wrong-secret' ), array( 401, 403 ), true ) && 'unpaid' === r_status( $b ) );
r_settle( $b, array( 'additionalStatus' => 'None' ) );
r_ok( '[Fix 3, core 1.1.0 signatures] BTCPay: signed Settled with the right amount marks the row paid', 200 === r_webhook( 'btcpay', $b, $GLOBALS['r_secrets']['btcpay'] ) && 'paid' === r_status( $b ) );
r_ok( '[8.4a] BTCPay: admin and customer email sent once', array( 'merchant@example.test', 'payer@example.test' ) === $GLOBALS['r_mails'] );

// ----------------------------------------------------------------------- 8.4b / 6.8: never move backwards
list( , , $e ) = r_create( $cs, '25' );
$GLOBALS['r_inv'][ $e ]['status'] = 'Expired';
r_ok( '[8.4b] Expired webhook turns an unpaid row into failed', 200 === r_webhook( 'coinsnap', $e, $GLOBALS['r_secrets']['coinsnap'], 'Expired' ) && 'failed' === r_status( $e ) );
$GLOBALS['r_inv'][ $a ]['status'] = 'Expired';
r_ok( '[8.4b, 6.8] Expired webhook for a paid row: stays paid', 200 === r_webhook( 'coinsnap', $a, $GLOBALS['r_secrets']['coinsnap'], 'Expired' ) && 'paid' === r_status( $a ) );
list( , , $i ) = r_create( $btc, '25' );
$GLOBALS['r_inv'][ $i ]['status'] = 'Invalid';
r_ok( '[8.4b] BTCPay Invalid turns an unpaid row into failed', 200 === r_webhook( 'btcpay', $i, $GLOBALS['r_secrets']['btcpay'], 'InvoiceInvalid' ) && 'failed' === r_status( $i ) );
list( , , $rf ) = r_create( $cs, '25' );
r_set_status( $rf, 'refunded' );
r_settle( $rf );
$GLOBALS['r_mails'] = array();
r_ok( '[8.4b, 6.8] a status set by hand (refunded) is kept when a Settled webhook arrives', 200 === r_webhook( 'coinsnap', $rf, $GLOBALS['r_secrets']['coinsnap'] ) && 'refunded' === r_status( $rf ) && array() === $GLOBALS['r_mails'] );

// ---------------------------------------------------------------- 8.2b / core retry fixes: 503 or 200
list( , , $d ) = r_create( $cs, '25' );
r_settle( $d );
$GLOBALS['r_mode']['cs_get'] = 'down';
r_ok( '[8.2b, core 1.1.1 Fix, core 1.1.0 Fix] Coinsnap API answers 500: webhook answered 503, nothing changed', 503 === r_webhook( 'coinsnap', $d, $GLOBALS['r_secrets']['coinsnap'] ) && 'unpaid' === r_status( $d ) );
unset( $GLOBALS['r_mode']['cs_get'] );
list( , , $bd ) = r_create( $btc, '25' );
r_settle( $bd );
$GLOBALS['r_mode']['btc_get'] = 'down';
r_ok( '[8.2b, core 1.1.0 Fix] BTCPay answers 502: webhook answered 503, nothing changed', 503 === r_webhook( 'btcpay', $bd, $GLOBALS['r_secrets']['btcpay'] ) && 'unpaid' === r_status( $bd ) );
unset( $GLOBALS['r_mode']['btc_get'] );
r_ok( '[8.2b] Coinsnap: unknown invoice (API 400) answers 200', 200 === r_webhook( 'coinsnap', 'rwunknown123', $GLOBALS['r_secrets']['coinsnap'] ) );
r_ok( '[8.2b] BTCPay: unknown invoice (API 404) answers 200', 200 === r_webhook( 'btcpay', 'rwunknown456', $GLOBALS['r_secrets']['btcpay'] ) );
$keep = $GLOBALS['r_settings'];
$GLOBALS['r_settings']['coinsnap_api_key'] = '';
r_ok( '[8.2b] signed webhook while the provider is not configured (no API key): 503, nothing changed', 503 === r_webhook( 'coinsnap', $d, $GLOBALS['r_secrets']['coinsnap'] ) && 'unpaid' === r_status( $d ) );
$GLOBALS['r_settings'] = $keep;
r_ok( '[8.2b] after the API is back the same webhook marks the row paid', 200 === r_webhook( 'coinsnap', $d, $GLOBALS['r_secrets']['coinsnap'] ) && 'paid' === r_status( $d ) );

// -------------------------------------------- core 1.1.0 amount records per plugin: not this plugin's invoice
$GLOBALS['r_inv']['rwforeign789'] = array( 'id' => 'rwforeign789', 'status' => 'Settled', 'amount' => 25000, 'invoiceAmount' => 25, 'fiatAmount' => 25, 'currency' => 'EUR', 'metadata' => array( 'form_id' => $cs ) );
$GLOBALS['r_mails'] = array();
r_ok( '[core 1.1.0 amount records per plugin] Settled invoice the plugin never created (no row): 200, no row, no email', 200 === r_webhook( 'coinsnap', 'rwforeign789', $GLOBALS['r_secrets']['coinsnap'] ) && '' === r_status( 'rwforeign789' ) && array() === $GLOBALS['r_mails'] );

// --------------------------------------------------------------------- disable switch, signatures, replay
$GLOBALS['r_settings']['disable_webhook_verification'] = true;
list( , , $s ) = r_create( $cs, '25' );
r_settle( $s );
r_ok( '[core 1.1.0 disable switch] a saved "disable verification" value does not let an unsigned webhook through', in_array( r_webhook( 'coinsnap', $s, null ), array( 401, 403 ), true ) && 'unpaid' === r_status( $s ) );
$GLOBALS['r_settings'] = $keep;
r_ok( '[Fix 5] Coinsnap webhook with a timestamp 10 minutes old is refused', in_array( r_webhook( 'coinsnap', $s, $GLOBALS['r_secrets']['coinsnap'], 'Settled', time() - 600 ), array( 401, 403 ), true ) && 'unpaid' === r_status( $s ) );

// --------------------------------------------------------------------------- 6.9: records survive caches
list( , , $c9 ) = r_create( $cs, '25' );
r_settle( $c9 );
wp_cache_flush();
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
wp_cache_flush();
r_ok( '[6.9] object cache and every transient cleared between checkout and payment: the payment is still accepted', 200 === r_webhook( 'coinsnap', $c9, $GLOBALS['r_secrets']['coinsnap'] ) && 'paid' === r_status( $c9 ) );

// --------------------------------------------------------------------- 6.7: every invoice of an order counts
list( , , $o1 ) = r_create( $cs, '40', 'INV-SAME-7' );
list( , , $o2 ) = r_create( $cs, '40', 'INV-SAME-7' );
r_settle( $o1 );
r_ok( '[6.7] two invoices for the same invoice number, the first one paid: the first is paid, the second stays unpaid', '' !== $o1 && $o1 !== $o2 && 200 === r_webhook( 'coinsnap', $o1, $GLOBALS['r_secrets']['coinsnap'] ) && 'paid' === r_status( $o1 ) && 'unpaid' === r_status( $o2 ) );

// ------------------------------------------------------------------------------- 8.5a: what is logged
r_reset_security_counter();
$snap = r_log_snapshot();
list( , , $lg ) = r_create( $cs, '25' );
r_webhook( 'coinsnap', $lg, 'wrong-secret' );
r_webhook( 'coinsnap', $lg, $GLOBALS['r_secrets']['coinsnap'], 'Settled', time() - 600 );
r_webhook( 'coinsnap', $lg, $GLOBALS['r_secrets']['coinsnap'] ); // Settled claimed, the API says New
r_webhook( 'coinsnap', 'rwunknown999', $GLOBALS['r_secrets']['coinsnap'] );
r_settle( $lg );
r_webhook( 'coinsnap', $lg, $GLOBALS['r_secrets']['coinsnap'] );
$text = r_log_since( $snap );
r_ok( '[8.5a] wrong signature: one SECURITY line "bad signature"', 1 === preg_match_all( '/SECURITY webhook reason=bad signature/', $text ), $text );
r_ok( '[8.5a] old timestamp: one SECURITY line "stale timestamp"', 1 === preg_match_all( '/SECURITY webhook reason=stale timestamp/', $text ) );
r_ok( '[8.5a] signed Settled while the API says New: one SECURITY line "forged status" with the invoice ID', 1 === preg_match_all( '/SECURITY webhook reason=forged status invoice=' . preg_quote( $lg, '/' ) . '/', $text ) );
r_ok( '[8.5a] unknown invoice: an INFO line "unknown invoice"', false !== strpos( $text, 'INFO webhook reason=unknown invoice invoice=rwunknown999' ) );
r_ok( '[8.5a] a payment: an INFO line "paid" with the invoice ID', false !== strpos( $text, 'INFO webhook reason=paid invoice=' . $lg ) );
r_ok( '[8.5b, 8.6f, 6.13] these lines carry no store ID, key, secret, e-mail or request body', ! preg_match( '/RWSTORE1|RWBTC1|rows-key|rows-secret|payer@example|body is never trusted/', $text ) );
r_reset_security_counter();
$snap = r_log_snapshot();
for ( $n = 0; $n < 15; $n++ ) {
	r_webhook( 'coinsnap', $lg, 'wrong-secret' );
}
$text = r_log_since( $snap );
r_ok( '[8.5a] 15 rejections in a minute: 10 SECURITY lines and one "more rejections this minute" line, no more', 11 === preg_match_all( '/SECURITY webhook/', $text ) && 1 === preg_match_all( '/more rejections this minute/', $text ), preg_match_all( '/SECURITY webhook/', $text ) . ' lines' );

// ------------------------------------------------------------------ 13.3, 8.3c, 13.5: refusals and errors
$snap = r_log_snapshot();
$GLOBALS['r_mode']['cs_post'] = array( 400, array( 'message' => 'Amount is below the on-chain dust threshold' ) );
list( $code, $data ) = r_create( $cs, '0.05' );
unset( $GLOBALS['r_mode']['cs_post'] );
$text = r_log_since( $snap );
r_ok( '[13.3] Coinsnap refuses the invoice: the visitor gets the plugin\'s refusal, nothing is stored', 400 === $code && empty( $data['success'] ) && 'Failed to create payment invoice.' === ( $data['message'] ?? '' ) );
r_ok( '[13.3] ... and the API\'s message is logged with the HTTP status', false !== strpos( $text, 'Amount is below the on-chain dust threshold' ) && false !== strpos( $text, '400' ) );
$snap = r_log_snapshot();
$GLOBALS['r_mode']['btc_post'] = array( 422, array( array( 'path' => 'amount', 'message' => 'Amount is too small for this store' ) ) );
list( $code, $data ) = r_create( $btc, '0.05' );
unset( $GLOBALS['r_mode']['btc_post'] );
$text = r_log_since( $snap );
r_ok( '[13.3] BTCPay refuses the invoice: refusal answer, and the API\'s message and status are logged', 400 === $code && empty( $data['success'] ) && false !== strpos( $text, 'Amount is too small for this store' ) && false !== strpos( $text, '422' ) );
r_ok( '[6.13, 8.6f] the refusal log lines carry no store ID and no key', ! preg_match( '/RWSTORE1|RWBTC1|rows-key/', $text ) );
$before = count( $GLOBALS['r_posts'] );
list( $code, $data ) = r_create( $cs, '0.004' );
r_ok( '[8.3c] an amount that rounds to 0 is refused before any request', 400 === $code && 'Invalid amount.' === ( $data['message'] ?? '' ) && count( $GLOBALS['r_posts'] ) === $before );
$GLOBALS['r_mode']['throw'] = true;
list( $code, $data ) = r_create( $cs, '25' );
unset( $GLOBALS['r_mode']['throw'] );
r_ok( '[13.5] the provider call throws: the visitor gets the plugin\'s error answer, no fatal', 400 === $code && 'An error occurred while creating the invoice.' === ( $data['message'] ?? '' ) );

// ------------------------------------------------------------- Fix 1: nothing secret reaches the browser
$secret_re = '/rows-key|rows-secret|RWSTORE1|RWBTC1/';
list( $code, $data, $fx ) = r_create( $cs, '25' );
$status = rest_do_request( new WP_REST_Request( 'GET', '/coinsnapbif/v1/status/' . $fx ) );
r_ok( '[Fix 1] the payment/create answer holds no key, secret or store ID', 200 === $code && ! preg_match( $secret_re, (string) wp_json_encode( $data ) ) );
r_ok( '[Fix 1] the status answer holds only paid yes/no, no key, secret or store ID', 200 === $status->get_status() && ! preg_match( $secret_re, (string) wp_json_encode( $status->get_data() ) ) && array( 'invoice_id', 'paid', 'status' ) === array_keys( (array) ( $status->get_data()['data'] ?? array() ) ) );
$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rows page', 'post_content' => '[coinsnap_invoice_form id="' . $cs . '"]' ) );
$GLOBALS['r_made']['posts'][] = $page;
$GLOBALS['post'] = get_post( $page );
do_action( 'wp_enqueue_scripts' );
$js   = (string) wp_scripts()->get_data( 'coinsnapbif-frontend', 'data' );
$html = do_shortcode( '[coinsnap_invoice_form id="' . $cs . '"]' );
r_ok( '[Fix 1] the front-end script data holds the REST URL and a nonce, no key, secret or store ID', '' !== $js && false !== strpos( $js, 'restUrl' ) && ! preg_match( $secret_re, $js ), $js );
r_ok( '[Fix 1] the rendered form holds no key, secret or store ID', '' !== $html && ! preg_match( $secret_re, $html ) );

// ----------------------------------------------------------------------------------- 8.5c: log folder
$dir = r_log_dir();
$names = array_map( 'basename', (array) glob( $dir . '/*.log' ) );
r_ok( '[8.5c, core 1.1.0 log files] the log folder has .htaccess and index.php', is_file( $dir . '/.htaccess' ) && is_file( $dir . '/index.php' ) );
r_ok( '[8.5c, core 1.1.0 log files] the log file has a random part in its name; no bif.log', ! in_array( 'bif.log', $names, true ) && count( preg_grep( '/^bif-[a-z0-9]{16,}\.log$/', $names ) ) >= 1, implode( ', ', $names ) );
$all = r_log_since( $log0 );
r_ok( '[8.5b, 13.6, core 1.1.0 redaction] everything this test logged has no API key and no webhook secret', ! preg_match( '/rows-key|rows-secret/', $all ) );

echo "\n" . $GLOBALS['r_pass'] . ' passed, ' . $GLOBALS['r_fail'] . " failed\n";
if ( $GLOBALS['r_fail'] ) {
	exit( 1 );
}
