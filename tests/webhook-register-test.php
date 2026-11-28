<?php
/**
 * Webhook registration (PHP CLI, WordPress stubs, fake HTTP API): php tests/webhook-register-test.php
 *
 * Coinsnap answers GET /stores/{id}/webhooks with 400 {"message":"No webhooks found."} when the
 * store has no webhook yet (a new store). That is an empty list: register_webhook() must go on
 * and create the webhook, or the settings show "Webhook: not connected" forever. Real API errors
 * (401, 429, 5xx, network) must still never create one, and BTCPay's answers are not reinterpreted.
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) { exit; }
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['settings'] = array( 'coinsnap_store_id' => 'store1', 'coinsnap_api_key' => 'key', 'coinsnap_api_base' => '',
		'btcpay_host' => 'https://btcpay.test', 'btcpay_api_key' => 'key', 'btcpay_store_id' => 'store2' );
	$GLOBALS['options']  = array();
	$GLOBALS['requests'] = array();
	$GLOBALS['list']     = array( 400, array( 'message' => 'No webhooks found.' ) );
	function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
	function get_rest_url( $blog, $path ) { return 'https://shop.test/wp-json/' . ltrim( $path, '/' ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function is_wp_error( $v ) { return false === $v; }
	function wp_remote_request( $url, $args ) {
		$body                  = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		$GLOBALS['requests'][] = array( 'url' => $url, 'method' => $args['method'], 'body' => $body );
		if ( 'GET' === $args['method'] ) {
			if ( 0 === $GLOBALS['list'][0] ) { return false; } // network error
			return array( 'response' => array( 'code' => $GLOBALS['list'][0] ), 'body' => json_encode( $GLOBALS['list'][1] ) );
		}
		if ( 'POST' === $args['method'] ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'id' => '101', 'secret' => $body['secret'], 'url' => $body['url'] ) ) );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'id' => '55', 'enabled' => 1, 'url' => $body['url'] ) ) );
	}
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
	function wp_remote_retrieve_body( $r ) { return $r['body']; }
}
namespace CoinsnapBIF\Util { class CoinsnapBIF_Logger { public static function __callStatic( $n, $a ) {} } }
namespace CoinsnapBIF\Admin { class CoinsnapBIF_Admin_Settings { public static function get_settings(): array { return $GLOBALS['settings']; } } }
namespace {
	require dirname( __DIR__ ) . '/src/class-coinsnapbif-constants.php';
	require dirname( __DIR__ ) . '/src/Services/class-coinsnapbif-security.php';
	use CoinsnapBIF\Services\CoinsnapBIF_Security as Security;

	$fail   = 0;
	$check  = function ( $ok, $label ) use ( &$fail ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n"; if ( ! $ok ) { $fail++; } };
	$writes = function () { return array_values( array_filter( $GLOBALS['requests'], function ( $r ) { return 'GET' !== $r['method']; } ) ); };
	$reset  = function ( $list ) { $GLOBALS['options'] = array(); $GLOBALS['requests'] = array(); $GLOBALS['list'] = $list; };
	$url    = 'https://shop.test/wp-json/coinsnapbif/v1/webhook/coinsnap';

	// 1. New Coinsnap store: 400 "No webhooks found." -> create the webhook.
	$ok = Security::register_webhook( 'coinsnap' );
	$w  = $writes();
	$check( true === $ok, 'coinsnap, new store (400 No webhooks found.): webhook is registered' );
	$check( 1 === count( $w ) && 'POST' === $w[0]['method'] && 'https://app.coinsnap.io/api/v1/stores/store1/webhooks' === $w[0]['url'] && $url === ( $w[0]['body']['url'] ?? '' ),
		'coinsnap, new store: one POST /webhooks with this site URL' );
	$check( 1 === count( $w ) && in_array( 'Settled', (array) ( $w[0]['body']['events'] ?? array() ), true ), 'coinsnap, new store: the Settled event is asked for' );
	$check( 1 === count( $w ) && '' !== Security::get_secret( 'coinsnap' ) && Security::get_secret( 'coinsnap' ) === ( $w[0]['body']['secret'] ?? null ), 'coinsnap, new store: the secret sent is the secret stored' );
	$check( Security::is_connected( 'coinsnap' ), 'coinsnap, new store: status is "Webhook: connected"' );

	// 2. API errors are still not "no webhook".
	foreach ( array( array( 401, array( 'message' => 'Unauthorized' ) ), array( 429, array( 'message' => 'Too many' ) ), array( 500, array( 'error' => 'x' ) ), array( 0, null ), array( 200, 'not a list' ) ) as $case ) {
		$reset( $case );
		$ok = Security::register_webhook( 'coinsnap' );
		$check( false === $ok && array() === $writes() && ! Security::is_connected( 'coinsnap' ),
			'coinsnap, list answers ' . ( 0 === $case[0] ? 'with a network error' : $case[0] . ( 200 === $case[0] ? ' without a list' : '' ) ) . ': nothing created, not connected' );
	}

	// 3. The webhook is already there: update it, don't create a second one.
	$reset( array( 200, array( array( 'id' => '55', 'enabled' => 1, 'url' => $url, 'events' => array( 'Settled' ) ) ) ) );
	$ok = Security::register_webhook( 'coinsnap' );
	$w  = $writes();
	$check( true === $ok && 1 === count( $w ) && 'PUT' === $w[0]['method'] && 'https://app.coinsnap.io/api/v1/stores/store1/webhooks/55' === $w[0]['url'], 'coinsnap, existing webhook: updated with PUT /webhooks/55, no POST' );

	// 4. BTCPay returns 200 [] for an empty store; a 400 from BTCPay stays an error.
	$reset( array( 400, array( 'message' => 'No webhooks found.' ) ) );
	$ok = Security::register_webhook( 'btcpay' );
	$check( false === $ok && array() === $writes(), 'btcpay, list answers 400: nothing created' );
	$reset( array( 200, array() ) );
	$ok = Security::register_webhook( 'btcpay' );
	$w  = $writes();
	$check( true === $ok && 1 === count( $w ) && 'POST' === $w[0]['method'] && 'https://btcpay.test/api/v1/stores/store2/webhooks' === $w[0]['url'], 'btcpay, empty list: webhook created' );

	echo $fail ? "\n$fail failed\n" : "\nall passed\n";
	exit( $fail ? 1 : 0 );
}
