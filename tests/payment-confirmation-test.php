<?php
/**
 * Payment confirmation test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-invoice-form/tests/payment-confirmation-test.php
 *
 * 1. Status poll: at most one API call per invoice every 10 seconds, however often the page
 *    polls; what counts as paid does not change.
 * 2. The payer closes the page before the invoice settles: the signed Settled webhook alone
 *    marks the transaction paid and sends the admin and the customer email once, also when the
 *    webhook is delivered again or the page is polled afterwards. An unsigned webhook does nothing.
 * The API is faked with pre_http_request and mail is caught with pre_wp_mail; nothing leaves the
 * site. Settings and the webhook secret are replaced through pre_option filters only (never
 * written), and everything the test creates is deleted at the end.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapBIF\Services\CoinsnapBIF_Services_Payment_Service as Service;
use CoinsnapBIF\Database\Installer;

$GLOBALS['t_fail']     = 0;
$GLOBALS['t_invoices'] = array();
$GLOBALS['t_gets']     = 0;
$GLOBALS['t_mails']    = array();
$GLOBALS['t_created']  = array( 'posts' => array(), 'invoices' => array() );
$GLOBALS['t_api_down'] = false;
function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['t_fail'] += $cond ? 0 : 1;
}
function t_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}

add_filter( 'pre_option_bif_settings', function () {
	return array( 'payment_provider' => 'coinsnap', 'coinsnap_store_id' => 'STORE1', 'coinsnap_api_key' => 'test-key', 'coinsnap_api_base' => '', 'log_level' => 'error' );
} );
add_filter( 'pre_option_coinsnapbif_webhook', function () {
	return array( 'coinsnap' => array( 'id' => 'wh', 'secret' => 'test-secret', 'url' => get_rest_url( null, 'coinsnapbif/v1/webhook/coinsnap' ), 'store_id' => 'STORE1' ) );
} );
add_filter( 'pre_wp_mail', function ( $pre, $atts ) {
	$GLOBALS['t_mails'][] = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'];
	return true;
}, 10, 2 );

// Fake Coinsnap: create invoice, get invoice (amount in sats, invoiceAmount in the invoice currency).
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( $args['method'] ?? 'GET' );
	if ( 'POST' === $method && preg_match( '#^https://app\.coinsnap\.io/api/v1/stores/STORE1/invoices$#', $url ) ) {
		$body = json_decode( $args['body'], true );
		$id   = 'inv' . wp_generate_password( 12, false, false );
		$GLOBALS['t_invoices'][ $id ] = array(
			'id' => $id, 'status' => 'New', 'amount' => 41666, 'invoiceAmount' => $body['amount'], 'currency' => $body['currency'],
			'metadata' => $body['metadata'] ?? array(), 'createdAt' => time(), 'checkoutLink' => 'https://pay.test/i/' . $id,
		);
		return t_resp( 200, $GLOBALS['t_invoices'][ $id ] );
	}
	if ( 'GET' === $method && preg_match( '#^https://app\.coinsnap\.io/api/v1/stores/STORE1/invoices/([A-Za-z0-9]+)$#', $url, $m ) ) {
		$GLOBALS['t_gets']++;
		if ( $GLOBALS['t_api_down'] ) {
			return t_resp( 500, array( 'message' => 'Internal error' ) );
		}
		return isset( $GLOBALS['t_invoices'][ $m[1] ] ) ? t_resp( 200, $GLOBALS['t_invoices'][ $m[1] ] ) : t_resp( 400, array( 'message' => 'not found' ) );
	}
	return new WP_Error( 'http_request_failed', 'offline test' );
}, 10, 3 );

register_shutdown_function( function () {
	global $wpdb;
	foreach ( $GLOBALS['t_created']['invoices'] as $inv ) {
		$wpdb->delete( Installer::table_name(), array( 'payment_invoice_id' => $inv ) );
		delete_transient( 'coinsnapbif_poll_' . md5( $inv ) );
	}
	foreach ( $GLOBALS['t_created']['posts'] as $p ) {
		wp_delete_post( $p, true );
	}
} );

global $wpdb;
$form_id = wp_insert_post( array( 'post_type' => 'coinsnapbif', 'post_status' => 'publish', 'post_title' => 'Payment confirmation test' ) );
$GLOBALS['t_created']['posts'][] = $form_id;
update_post_meta( $form_id, '_coinsnapbif_payment', array( 'currency' => 'EUR', 'provider_override' => 'coinsnap', 'description' => '' ) );
update_post_meta( $form_id, '_coinsnapbif_fields', array( 'email_enabled' => '1' ) );
update_post_meta( $form_id, '_coinsnapbif_email', array( 'admin_email' => 'merchant@example.test' ) );

function t_invoice( $form_id ) {
	$r   = Service::create_invoice( $form_id, array( 'bif_amount' => '25', 'bif_invoice_recipient' => 'Ana', 'bif_invoice_number' => 'INV-1', 'bif_email' => 'payer@example.test' ) );
	$inv = (string) ( $r['data']['invoice_id'] ?? '' );
	if ( '' !== $inv ) {
		$GLOBALS['t_created']['invoices'][] = $inv;
	}
	return $inv;
}
function t_row_status( $inv ) {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT payment_status FROM %i WHERE payment_invoice_id = %s', Installer::table_name(), $inv ) );
}
function t_poll( $inv ) {
	$r = Service::check_payment_status( $inv );
	return (string) ( $r['data']['status'] ?? '' );
}
function t_webhook( $inv, $secret ) {
	$body = wp_json_encode( array( 'type' => 'Settled', 'invoiceId' => $inv ) );
	$req  = new WP_REST_Request( 'POST', '/coinsnapbif/v1/webhook/coinsnap' );
	$req->set_body( $body );
	if ( null !== $secret ) {
		$ts = time();
		$req->set_header( 'X-Coinsnap-Signature', 't=' . $ts . ',v1=' . hash_hmac( 'sha256', $ts . '.' . $body, $secret ) );
	}
	return rest_do_request( $req )->get_status();
}

// 1. Status poll throttle.
$a = t_invoice( $form_id );
t_ok( 'invoice created and stored unpaid', '' !== $a && 'unpaid' === t_row_status( $a ) );
$GLOBALS['t_gets'] = 0;
$s1 = t_poll( $a );
$s2 = t_poll( $a );
$s3 = t_poll( $a );
t_ok( 'poll: three polls in a row ask the API once and answer pending', 'pending' === $s1 && 'pending' === $s2 && 'pending' === $s3 && 1 === $GLOBALS['t_gets'] );
$GLOBALS['t_invoices'][ $a ]['status'] = 'Settled';
t_ok( 'poll: inside the 10 seconds the stored answer is used', 'pending' === t_poll( $a ) && 1 === $GLOBALS['t_gets'] && 'unpaid' === t_row_status( $a ) );
delete_transient( 'coinsnapbif_poll_' . md5( $a ) ); // 10 seconds later
t_ok( 'poll: after the 10 seconds the API is asked again and the payment is recorded', 'paid' === t_poll( $a ) && 2 === $GLOBALS['t_gets'] && 'paid' === t_row_status( $a ) );
t_ok( 'poll: admin and customer email sent once', array( 'merchant@example.test', 'payer@example.test' ) === $GLOBALS['t_mails'] );
t_ok( 'poll: a paid invoice is answered without an API call or another email', 'paid' === t_poll( $a ) && 2 === $GLOBALS['t_gets'] && 2 === count( $GLOBALS['t_mails'] ) );

// 2. The payer closed the page: never polled, only the webhook arrives.
$b = t_invoice( $form_id );
$GLOBALS['t_mails']                    = array();
$GLOBALS['t_invoices'][ $b ]['status'] = 'Settled';
$code = t_webhook( $b, null );
t_ok( 'webhook: unsigned Settled is refused and changes nothing', in_array( $code, array( 401, 403 ), true ) && 'unpaid' === t_row_status( $b ) && array() === $GLOBALS['t_mails'] );
$code = t_webhook( $b, 'wrong-secret' );
t_ok( 'webhook: wrong signature is refused and changes nothing', in_array( $code, array( 401, 403 ), true ) && 'unpaid' === t_row_status( $b ) && array() === $GLOBALS['t_mails'] );
$code = t_webhook( $b, 'test-secret' );
t_ok( 'webhook: signed Settled completes the transaction without any poll', 200 === $code && 'paid' === t_row_status( $b ) );
t_ok( 'webhook: admin and customer email sent once', array( 'merchant@example.test', 'payer@example.test' ) === $GLOBALS['t_mails'] );
$code = t_webhook( $b, 'test-secret' );
t_ok( 'webhook: the same webhook again answers 200 and sends no email', 200 === $code && 'paid' === t_row_status( $b ) && 2 === count( $GLOBALS['t_mails'] ) );
t_ok( 'webhook: a poll afterwards says paid and sends no email', 'paid' === t_poll( $b ) && 2 === count( $GLOBALS['t_mails'] ) );

// 3. The throttle does not hold back the webhook.
$c = t_invoice( $form_id );
$GLOBALS['t_mails'] = array();
t_poll( $c ); // pending, starts the 10 seconds
$GLOBALS['t_invoices'][ $c ]['status'] = 'Settled';
t_ok( 'webhook right after a poll still completes the transaction', 200 === t_webhook( $c, 'test-secret' ) && 'paid' === t_row_status( $c ) && 2 === count( $GLOBALS['t_mails'] ) );

// 4. A signed webhook for an invoice the API does not report as settled pays nothing.
$d = t_invoice( $form_id );
$GLOBALS['t_mails'] = array();
t_ok( 'webhook: signed Settled while the API says New changes nothing', 200 === t_webhook( $d, 'test-secret' ) && 'unpaid' === t_row_status( $d ) && array() === $GLOBALS['t_mails'] );

// 5. Added with the move to coinsnap-core (plan 4, A2): the row's own IDs, and API errors.
$e = t_invoice( $form_id );
$f = t_invoice( $form_id );
$GLOBALS['t_mails']                    = array();
$GLOBALS['t_invoices'][ $e ]['status'] = 'Settled';
$GLOBALS['t_invoices'][ $e ]['metadata']['transaction_id'] = $GLOBALS['t_invoices'][ $f ]['metadata']['transaction_id'] ?? 'other';
t_ok( 'webhook: signed Settled invoice whose metadata.transaction_id belongs to another row: row stays unpaid, no email', 200 === t_webhook( $e, 'test-secret' ) && 'unpaid' === t_row_status( $e ) && array() === $GLOBALS['t_mails'] );
$GLOBALS['t_invoices'][ $f ]['status'] = 'Settled';
$GLOBALS['t_api_down']                 = true;
t_ok( 'webhook: the API answers 500 during confirmation: 503, row unpaid, no email', 503 === t_webhook( $f, 'test-secret' ) && 'unpaid' === t_row_status( $f ) && array() === $GLOBALS['t_mails'] );
$GLOBALS['t_api_down'] = false;
t_ok( 'webhook: the retry after the API is back marks it paid and sends the emails once', 200 === t_webhook( $f, 'test-secret' ) && 'paid' === t_row_status( $f ) && 2 === count( $GLOBALS['t_mails'] ) );

echo $GLOBALS['t_fail'] ? $GLOBALS['t_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['t_fail'] ) {
	exit( 1 );
}
