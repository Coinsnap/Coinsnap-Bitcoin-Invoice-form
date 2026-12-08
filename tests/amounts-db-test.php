<?php
/**
 * BTC and SATS forms end to end, with the row read back from the database, and the update window. Run inside a
 * throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-invoice-form/tests/amounts-db-test.php
 *
 * 1. A BTC form is invoiced in SATS (core has no fractional BTC); the row keeps BTC and the exact amount with
 *    8 decimals in the real table (wpdb's %f kept 6), also under 50 sats; the payment is confirmed by its webhook and
 *    the e-mail shows the BTC amount with 8 decimals.
 * 2. A SATS form is paid: Coinsnap is faked as its docs describe it (`amount` = SATS, `invoiceAmount` = the amount in
 *    the invoice currency, so the sats too). Whether the real API does this is checked on a real store (PR).
 * 3. While the update to coinsnap-core has not finished writing amount records (coinsnapbif_db_version below 2),
 *    a signed webhook is answered 503 (the provider retries) and the status poll asks nothing.
 * Coinsnap is faked by this file's own pre_http_request filter (priority 5); settings and the webhook secret come
 * from pre_option filters; mail is caught. Everything created is deleted at the end.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['d_fail']  = 0;
$GLOBALS['d_pass']  = 0;
$GLOBALS['d_inv']   = array();
$GLOBALS['d_posts'] = array();
$GLOBALS['d_gets']  = 0;
$GLOBALS['d_mails'] = array();
$GLOBALS['d_made']  = array( 'posts' => array(), 'invoices' => array() );
function d_ok( $name, $cond, $detail = '' ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( ! $cond && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$GLOBALS[ $cond ? 'd_pass' : 'd_fail' ]++;
}
function d_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) ), 'cookies' => array(), 'filename' => null );
}
add_filter( 'pre_option_bif_settings', function () {
	return array( 'payment_provider' => 'coinsnap', 'coinsnap_store_id' => 'DBSTORE1', 'coinsnap_api_key' => 'db-key-0001', 'coinsnap_api_base' => 'https://app.coinsnap.io', 'log_level' => 'error' );
}, 99 );
add_filter( 'pre_option_coinsnapbif_webhook', function () {
	return array( 'coinsnap' => array( 'id' => 'wh', 'secret' => 'db-secret', 'url' => get_rest_url( null, 'coinsnapbif/v1/webhook/coinsnap' ), 'store_id' => 'DBSTORE1' ) );
}, 99 );
add_filter( 'pre_wp_mail', function ( $pre, $atts ) {
	$GLOBALS['d_mails'][] = (string) $atts['message'];
	return true;
}, 10, 2 );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 'app.coinsnap.io' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
		return $pre;
	}
	if ( 'POST' === $method && '/api/v1/stores/DBSTORE1/invoices' === $path ) {
		$body = json_decode( $args['body'], true );
		$GLOBALS['d_posts'][] = $body;
		$id = 'dbinv' . wp_generate_password( 10, false, false );
		// Coinsnap's docs: amount = SATS; invoiceAmount / fiatAmount = the amount in the invoice currency.
		$GLOBALS['d_inv'][ $id ] = array(
			'id' => $id, 'status' => 'New', 'amount' => 'SATS' === $body['currency'] ? (int) $body['amount'] : (int) round( (float) $body['amount'] * 1000 ),
			'invoiceAmount' => $body['amount'], 'fiatAmount' => $body['amount'], 'currency' => $body['currency'], 'metadata' => $body['metadata'] ?? array(),
			'checkoutLink' => 'https://app.coinsnap.io/i/' . $id,
		);
		return d_resp( 200, $GLOBALS['d_inv'][ $id ] );
	}
	if ( 'GET' === $method && preg_match( '#^/api/v1/stores/DBSTORE1/invoices/([A-Za-z0-9]+)$#', $path, $m ) ) {
		$GLOBALS['d_gets']++;
		return isset( $GLOBALS['d_inv'][ $m[1] ] ) ? d_resp( 200, $GLOBALS['d_inv'][ $m[1] ] ) : d_resp( 400, array( 'message' => 'Invoice not found' ) );
	}
	return d_resp( 404, array() );
}, 5, 3 );
register_shutdown_function( function () {
	global $wpdb;
	foreach ( $GLOBALS['d_made']['invoices'] as $inv ) {
		$wpdb->delete( $wpdb->prefix . 'coinsnapbif_invoices', array( 'payment_invoice_id' => $inv ) );
		delete_transient( 'coinsnapbif_poll_' . md5( $inv ) );
		delete_option( 'coinsnap_core_inv_' . md5( 'bif_settings|' . $inv ) );
	}
	foreach ( $GLOBALS['d_made']['posts'] as $p ) {
		wp_delete_post( $p, true );
	}
} );

function d_form( $currency ) {
	$id = wp_insert_post( array( 'post_type' => 'coinsnapbif', 'post_status' => 'publish', 'post_title' => "DB $currency form" ) );
	$GLOBALS['d_made']['posts'][] = $id;
	update_post_meta( $id, '_coinsnapbif_payment', array( 'currency' => $currency, 'provider_override' => 'coinsnap', 'description' => '' ) );
	update_post_meta( $id, '_coinsnapbif_fields', array( 'email_enabled' => '1' ) );
	update_post_meta( $id, '_coinsnapbif_email', array( 'admin_email' => 'merchant@example.test' ) );
	return $id;
}
function d_create( $form, $amount ) {
	$req = new WP_REST_Request( 'POST', '/coinsnapbif/v1/payment/create' );
	$req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	$req->set_body_params( array( 'form_id' => (string) $form, 'bif_amount' => $amount, 'bif_invoice_recipient' => 'Ana', 'bif_invoice_number' => 'DB-1', 'bif_email' => 'payer@example.test' ) );
	$inv = (string) ( rest_do_request( $req )->get_data()['data']['invoice_id'] ?? '' );
	if ( '' !== $inv ) {
		$GLOBALS['d_made']['invoices'][] = $inv;
	}
	return $inv;
}
function d_row( $inv ) {
	global $wpdb;
	wp_cache_flush();
	return $wpdb->get_row( $wpdb->prepare( 'SELECT amount, currency, payment_status FROM %i WHERE payment_invoice_id = %s', $wpdb->prefix . 'coinsnapbif_invoices', $inv ) );
}
function d_webhook( $inv ) {
	$body = wp_json_encode( array( 'type' => 'Settled', 'invoiceId' => $inv ) );
	$req  = new WP_REST_Request( 'POST', '/coinsnapbif/v1/webhook/coinsnap' );
	$req->set_body( $body );
	$t = time();
	$req->set_header( 'X-Coinsnap-Signature', 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, 'db-secret' ) );
	return rest_do_request( $req )->get_status();
}

// 1. BTC form.
$btc = d_form( 'BTC' );
$a   = d_create( $btc, '0.12345678' );
$sent = end( $GLOBALS['d_posts'] );
d_ok( 'BTC 0.12345678: invoiced as 12345678 SATS', '' !== $a && 12345678 === ( $sent['amount'] ?? null ) && 'SATS' === ( $sent['currency'] ?? null ), wp_json_encode( $sent ) );
$row = d_row( $a );
d_ok( 'BTC 0.12345678: the row in the database says 0.12345678 BTC (was 0.123457)', $row && 'BTC' === $row->currency && '0.12345678' === number_format( (float) $row->amount, 8, '.', '' ), $row ? $row->amount : 'no row' );
$GLOBALS['d_inv'][ $a ]['status'] = 'Settled';
$GLOBALS['d_mails'] = array();
d_ok( 'BTC 0.12345678: the signed Settled webhook (12345678 SATS) marks the row paid', 200 === d_webhook( $a ) && 'paid' === d_row( $a )->payment_status );
d_ok( 'BTC 0.12345678: both e-mails show "0.12345678 BTC"', 2 === count( $GLOBALS['d_mails'] ) && false !== strpos( $GLOBALS['d_mails'][0], '0.12345678 BTC' ) && false !== strpos( $GLOBALS['d_mails'][1], '0.12345678 BTC' ), implode( ' | ', array_map( function ( $m ) { return substr( $m, 0, 160 ); }, $GLOBALS['d_mails'] ) ) );
$b   = d_create( $btc, '0.0000004' );
$sent = end( $GLOBALS['d_posts'] );
$row = d_row( $b );
d_ok( 'BTC 0.0000004 (40 sats, under 50): invoiced as 40 SATS, the row says 0.00000040 BTC (was 0)', 40 === ( $sent['amount'] ?? null ) && $row && '0.00000040' === number_format( (float) $row->amount, 8, '.', '' ), $row ? $row->amount : 'no row' );
$GLOBALS['d_inv'][ $b ]['status'] = 'Settled';
$GLOBALS['d_mails'] = array();
d_ok( 'BTC 40 sats: paid by its webhook; the e-mail shows "0.00000040 BTC", not 4.0E-7', 200 === d_webhook( $b ) && 'paid' === d_row( $b )->payment_status && false !== strpos( $GLOBALS['d_mails'][0] ?? '', '0.00000040 BTC' ) );

// 2. SATS form.
$sats = d_form( 'SATS' );
$c    = d_create( $sats, '1000' );
$row  = d_row( $c );
d_ok( 'SATS 1000: invoiced as 1000 SATS, the row says 1000 SATS', 1000 === ( end( $GLOBALS['d_posts'] )['amount'] ?? null ) && $row && 1000.0 === (float) $row->amount && 'SATS' === $row->currency );
$GLOBALS['d_inv'][ $c ]['status'] = 'Settled';
d_ok( 'SATS 1000: paid by its webhook (invoiceAmount = amount = 1000, as documented)', 200 === d_webhook( $c ) && 'paid' === d_row( $c )->payment_status );
$GLOBALS['d_inv'][ $c ]['status'] = 'New';

// 3. Update not finished: 503 and no API call.
$eur = d_form( 'EUR' );
$e   = d_create( $eur, '25' );
$GLOBALS['d_inv'][ $e ]['status'] = 'Settled';
$version = function () {
	return '1';
};
add_filter( 'pre_option_coinsnapbif_db_version', $version );
$gets = $GLOBALS['d_gets'];
$code = d_webhook( $e );
$poll = \CoinsnapBIF\Services\CoinsnapBIF_Services_Payment_Service::check_payment_status( $e );
remove_filter( 'pre_option_coinsnapbif_db_version', $version );
d_ok( 'update not finished: a signed Settled webhook is answered 503, the row stays unpaid, no API call', 503 === $code && 'unpaid' === d_row( $e )->payment_status && $gets === $GLOBALS['d_gets'] );
d_ok( 'update not finished: the status poll answers pending and asks nothing', 'pending' === ( $poll['data']['status'] ?? '' ) && $gets === $GLOBALS['d_gets'] );
delete_transient( 'coinsnapbif_poll_' . md5( $e ) );
d_ok( 'update finished: the provider\'s retry marks the row paid', 200 === d_webhook( $e ) && 'paid' === d_row( $e )->payment_status );
d_ok( 'the data version is autoloaded (no extra query per request)', in_array( (string) $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'coinsnapbif_db_version'" ), array( 'yes', 'on', 'auto-on' ), true ) );

echo "\n" . $GLOBALS['d_pass'] . ' passed, ' . $GLOBALS['d_fail'] . " failed\n";
if ( $GLOBALS['d_fail'] ) {
	exit( 1 );
}
