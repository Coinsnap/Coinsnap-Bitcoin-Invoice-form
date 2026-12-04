<?php
/**
 * Amounts sent to the payment provider, through the bundled coinsnap-core (PHP CLI, WordPress stubs, fake HTTP):
 *   php tests/amounts-test.php
 *
 * Core's create_invoice() takes whole cents for currencies and whole sats for SATS, and has no fractional BTC.
 * The amount must reach the provider as 1.1.3 sent it (not 100 times bigger or smaller); the two cases 1.1.3
 * got wrong are decided and checked here: fractional sats are rounded to whole sats, BTC is invoiced in sats.
 * Also: a refused invoice gives the plugin's refusal answer and stores nothing; with a core copy that cannot take
 * payments (another plugin's core 1.0.0 loaded first; run in a separate PHP process) no request is made.
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) { exit; }
	$legacy = in_array( '--legacy', $argv, true );
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['meta']     = array();
	$GLOBALS['requests'] = array();
	$GLOBALS['reply']    = null; // null: accept; array( code, body ): refuse.
	class WP_Post { public $ID; public $post_type = 'coinsnapbif'; public $post_title = 'Amounts form'; public function __construct( $id ) { $this->ID = $id; } }
	class T_Wpdb { public $prefix = 'wp_'; public $last_error = ''; public $rows = array(); public function insert( $t, $row, $f = null ) { $this->rows[] = $row; return 1; } }
	$GLOBALS['wpdb'] = new T_Wpdb();
	function get_post( $id ) { return new WP_Post( $id ); }
	function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
	function wp_remote_request( $url, $args ) {
		$GLOBALS['requests'][] = array( 'url' => $url, 'method' => $args['method'], 'body' => json_decode( (string) ( $args['body'] ?? '' ), true ) );
		if ( null !== $GLOBALS['reply'] ) {
			return array( 'response' => array( 'code' => $GLOBALS['reply'][0] ), 'body' => json_encode( $GLOBALS['reply'][1] ) );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'id' => 'inv' . count( $GLOBALS['requests'] ), 'checkoutLink' => 'https://pay.test/i' . count( $GLOBALS['requests'] ) ) ) );
	}
	$GLOBALS['stub_legacy_core'] = $legacy;
	$GLOBALS['options']['bif_settings'] = array(
		'payment_provider' => 'coinsnap', 'coinsnap_store_id' => 'store1', 'coinsnap_api_key' => 'key', 'coinsnap_api_base' => 'https://app.coinsnap.io',
		'btcpay_host' => 'https://btcpay.test', 'btcpay_api_key' => 'key', 'btcpay_store_id' => 'store2', 'log_level' => 'error',
	);
	require __DIR__ . '/core-stubs.php';
	spl_autoload_register(
		function ( $c ) {
			$map = array(
				'CoinsnapBIF\\Services\\CoinsnapBIF_Services_Payment_Service' => 'Services/class-coinsnapbif-services-payment-service',
				'CoinsnapBIF\\Services\\CoinsnapBIF_Invoice_Metadata'         => 'Services/class-coinsnapbif-invoice-metadata',
				'CoinsnapBIF\\Util\\CoinsnapBIF_Util_Provider_Factory'        => 'Util/class-coinsnapbif-util-provider-factory',
			);
			if ( isset( $map[ $c ] ) ) {
				require COINSNAPBIF_PLUGIN_DIR . 'src/' . $map[ $c ] . '.php';
			}
		}
	);
}
namespace CoinsnapBIF\Database { class Installer { public static function table_name(): string { return 'wp_coinsnapbif_invoices'; } } }
namespace {
	use CoinsnapBIF\Services\CoinsnapBIF_Services_Payment_Service as Service;

	$pass = 0;
	$fail = 0;
	$ok   = function ( $c, $label, $detail = '' ) use ( &$pass, &$fail ) {
		echo ( $c ? 'PASS ' : 'FAIL ' ) . $label . ( ! $c && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
		$c ? $pass++ : $fail++;
	};
	/** Create an invoice for a form; returns [ answer, request body or null, inserted row or null ]. */
	$create = function ( $provider, $currency, $amount, array $fields = array() ) {
		$GLOBALS['requests'] = array();
		$GLOBALS['wpdb']->rows = array();
		$GLOBALS['meta'][7] = array(
			'_coinsnapbif_fields'  => $fields,
			'_coinsnapbif_payment' => array( 'currency' => $currency, 'provider_override' => $provider, 'description' => '' ),
		);
		$r = Service::create_invoice( 7, array( 'bif_amount' => $amount, 'bif_invoice_recipient' => 'Ana', 'bif_invoice_number' => 'A-1', 'bif_email' => 'ana@example.test' ) );
		$posts = array_values( array_filter( $GLOBALS['requests'], function ( $q ) { return 'POST' === $q['method']; } ) );
		return array( $r, $posts[0]['body'] ?? null, $GLOBALS['wpdb']->rows[0] ?? null );
	};
	$record = function ( $invoice_id ) {
		return $GLOBALS['options'][ 'coinsnap_core_inv_' . md5( 'bif_settings|' . $invoice_id ) ] ?? null;
	};

	if ( $legacy ) {
		list( $r, $body ) = $create( 'coinsnap', 'EUR', '12.50' );
		$ok( false === coinsnapbif_core_ok() && '1.0.0' === coinsnap_core_active()['version'], 'gate: with core 1.0.0 loaded first, coinsnapbif_core_ok() is false' );
		$ok( empty( $r['success'] ) && 'Failed to create payment invoice.' === ( $r['message'] ?? '' ), 'gate: the visitor gets the plugin\'s refusal answer' );
		$ok( array() === $GLOBALS['requests'] && array() === $GLOBALS['wpdb']->rows, 'gate: no HTTP request and no row' );
		echo "\n$pass passed, $fail failed\n";
		exit( $fail ? 1 : 0 );
	}

	// Coinsnap: amounts as 1.1.3 sent them.
	list( $r, $b, $row ) = $create( 'coinsnap', 'EUR', '12.50' );
	$ok( 12.5 === ( $b['amount'] ?? null ) && 'EUR' === ( $b['currency'] ?? null ), 'coinsnap: form 12.50 EUR -> body amount 12.5, currency EUR', json_encode( $b ) );
	$ok( 12.5 == ( $row['amount'] ?? null ) && 'EUR' === ( $row['currency'] ?? null ), 'coinsnap: the row records 12.5 EUR' );
	$rec = $record( $r['data']['invoice_id'] ?? '' );
	$ok( '12.50000000' === ( $rec['amount'] ?? null ) && 'EUR' === ( $rec['currency'] ?? null ), 'coinsnap: core\'s amount record is 12.50000000 EUR', json_encode( $rec ) );
	$ok( 'D2PVBL' === ( $b['referralCode'] ?? null ), 'coinsnap: referralCode D2PVBL' );
	list( , $b ) = $create( 'coinsnap', 'JPY', '1000' );
	$ok( 1000 == ( $b['amount'] ?? null ) && 'JPY' === ( $b['currency'] ?? null ), 'coinsnap: form 1000 JPY -> body amount 1000 (not 10 or 100000)', json_encode( $b['amount'] ?? null ) );
	list( , $b, $row ) = $create( 'coinsnap', 'SATS', '1000' );
	$ok( 1000 === ( $b['amount'] ?? null ) && 'SATS' === ( $b['currency'] ?? null ), 'coinsnap: form 1000 SATS -> body amount 1000 (Review Focus 4)', json_encode( $b['amount'] ?? null ) );
	list( , $b ) = $create( 'coinsnap', 'EUR', '20.00', array( 'discount_enabled' => '1', 'discount_type' => 'percent', 'discount_value' => '10' ) );
	$ok( 18 == ( $b['amount'] ?? null ) && '2.00' === ( $b['metadata']['discountTotal'] ?? null ), 'coinsnap: 10 % discount on 20.00 EUR -> body amount 18, discountTotal 2.00', json_encode( $b['amount'] ?? null ) );

	// Decided in the move: fractional sats are rounded to whole sats (1.1.3 sent 21000.5).
	list( , $b, $row ) = $create( 'coinsnap', 'SATS', '21000.5' );
	$ok( 21001 === ( $b['amount'] ?? null ) && 21001.0 == ( $row['amount'] ?? null ), 'coinsnap: 21000.5 SATS -> 21001 sats invoiced and recorded (was 21000.5)', json_encode( $b['amount'] ?? null ) );
	list( , $b ) = $create( 'coinsnap', 'SATS', '21000,4' );
	$ok( 21000 === ( $b['amount'] ?? null ), 'coinsnap: 21000,4 SATS -> 21000 sats (was 21000.4)' );
	list( $r, $b ) = $create( 'coinsnap', 'SATS', '0.4' );
	$ok( empty( $r['success'] ) && 'Invalid amount.' === ( $r['message'] ?? '' ) && null === $b, 'coinsnap: 0.4 SATS rounds to 0 -> "Invalid amount.", no request' );
	// Decided in the move: BTC is invoiced in whole sats (1.1.3 rounded BTC to 2 decimals: 0.12 BTC).
	list( $r, $b, $row ) = $create( 'coinsnap', 'BTC', '0.12345678' );
	$ok( 12345678 === ( $b['amount'] ?? null ) && 'SATS' === ( $b['currency'] ?? null ), 'coinsnap: 0.12345678 BTC -> 12345678 SATS (was 0.12 BTC)', json_encode( array( $b['amount'] ?? null, $b['currency'] ?? null ) ) );
	$ok( abs( 0.12345678 - (float) ( $row['amount'] ?? 0 ) ) < 1e-12 && 'BTC' === ( $row['currency'] ?? null ), 'coinsnap: the row keeps the form currency, 0.12345678 BTC' );
	$rec = $record( $r['data']['invoice_id'] ?? '' );
	$ok( '12345678.00000000' === ( $rec['amount'] ?? null ) && 'SATS' === ( $rec['currency'] ?? null ), 'coinsnap: core\'s amount record is the invoice: 12345678 SATS', json_encode( $rec ) );
	list( , $b ) = $create( 'coinsnap', 'BTC', '0.00012345' );
	$ok( 12345 === ( $b['amount'] ?? null ), 'coinsnap: 0.00012345 BTC -> 12345 SATS (was refused as "Invalid amount.")' );
	list( $r, $b ) = $create( 'coinsnap', 'BTC', '0.000000004' );
	$ok( empty( $r['success'] ) && null === $b, 'coinsnap: a BTC amount under half a sat -> "Invalid amount.", no request' );

	// BTCPay Server: the amount is a string, as in 1.1.3.
	list( , $b ) = $create( 'btcpay', 'EUR', '12.50' );
	$ok( '12.5' === ( $b['amount'] ?? null ) && 'EUR' === ( $b['currency'] ?? null ), 'btcpay: form 12.50 EUR -> body amount "12.5"', json_encode( $b['amount'] ?? null ) );
	list( , $b ) = $create( 'btcpay', 'SATS', '1000' );
	$ok( '1000' === ( $b['amount'] ?? null ) && 'SATS' === ( $b['currency'] ?? null ), 'btcpay: form 1000 SATS -> body amount "1000"' );
	list( , $b ) = $create( 'btcpay', 'BTC', '0.12345678' );
	$ok( '12345678' === ( $b['amount'] ?? null ) && 'SATS' === ( $b['currency'] ?? null ), 'btcpay: 0.12345678 BTC -> "12345678" SATS' );

	// A refused invoice: the plugin's refusal answer, no row.
	$GLOBALS['reply'] = array( 400, array( 'message' => 'Amount is below the on-chain dust threshold' ) );
	list( $r, $b, $row ) = $create( 'coinsnap', 'EUR', '0.05' );
	$GLOBALS['reply'] = null;
	$ok( empty( $r['success'] ) && 'Failed to create payment invoice.' === ( $r['message'] ?? '' ) && null === $row, 'coinsnap refuses (invoice_refused): the plugin\'s refusal answer, no row left unpaid' );
	$ok( 1 === count( $GLOBALS['requests'] ), 'coinsnap refuses: one request, the legacy path is not tried' );

	// Gate: core 1.0.0 loaded first by another plugin (separate PHP process, the choice of core is per request).
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --legacy 2>&1', $out, $code );
	foreach ( $out as $line ) {
		if ( 0 === strpos( $line, 'PASS ' ) || 0 === strpos( $line, 'FAIL ' ) ) {
			$ok( 0 === strpos( $line, 'PASS ' ), substr( $line, 5 ) );
		}
	}
	$ok( 0 === $code && count( $out ) >= 3, 'gate: the separate process ran (exit ' . $code . ')', implode( ' | ', array_slice( $out, -3 ) ) );

	echo "\n$pass passed, $fail failed\n";
	exit( $fail ? 1 : 0 );
}
