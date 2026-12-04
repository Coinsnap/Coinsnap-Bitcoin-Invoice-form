<?php
/**
 * Webhook registration (PHP CLI, WordPress stubs, fake HTTP API): php tests/webhook-register-test.php
 *
 * Coinsnap answers GET /stores/{id}/webhooks with 400 {"message":"No webhooks found."} when the
 * store has no webhook yet (a new store). That is an empty list: the webhook must be created, or the
 * settings show "Webhook: not connected" forever. Real API errors (401, 429, 5xx, network, any other 400)
 * must still never create one, and BTCPay's answers are not reinterpreted. When the API refuses, its own
 * reason is kept for the admin (plain text, capped) and logged with the HTTP status; the API key and the
 * webhook secret are never logged.
 *
 * Since the move to coinsnap-core the registration is core's Registrar::ensure() (the bundled copy, loaded by
 * tests/core-stubs.php), reached through the plugin's own entry points: CoinsnapBIF_Plugin::connect_webhook()
 * (the "Connect webhook" admin action and the settings-save hook call it) and credentialsChanged(). The 24
 * checks of 1.1.3 are restated here; where core decides differently the check says so in its name:
 *   - an existing webhook of ours is no longer PUT with a new secret (guide 6.15: the secret is only in the
 *     create reply): a usable record keeps it untouched; without a usable record it is deleted and created once;
 *   - a refusal without a message (502) reads "API unavailable" instead of "HTTP 502"; a refused LIST call
 *     reads "API unavailable" for the admin (the provider's message and the status are in the log);
 *   - core keeps one reason per plugin (the last run), not one per provider.
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) { exit; }
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['requests'] = array();
	$GLOBALS['list']     = array( 400, array( 'message' => 'No webhooks found.' ) );
	$GLOBALS['post']     = null; // null: accept; array( code, body ): refuse
	$GLOBALS['stub_admin'] = true;
	function wp_remote_request( $url, $args ) {
		$body                  = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		$GLOBALS['requests'][] = array( 'url' => $url, 'method' => $args['method'], 'body' => $body );
		$list = ( false !== strpos( $url, 'btcpay.test' ) && isset( $GLOBALS['list_btc'] ) ) ? $GLOBALS['list_btc'] : $GLOBALS['list'];
		if ( 'GET' === $args['method'] ) {
			if ( 0 === $list[0] ) { return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ); } // network error
			return array( 'response' => array( 'code' => $list[0] ), 'body' => is_string( $list[1] ) ? $list[1] : json_encode( $list[1] ) );
		}
		if ( 'POST' === $args['method'] && null !== $GLOBALS['post'] ) {
			return array( 'response' => array( 'code' => $GLOBALS['post'][0] ), 'body' => is_string( $GLOBALS['post'][1] ) ? $GLOBALS['post'][1] : json_encode( $GLOBALS['post'][1] ) );
		}
		if ( 'POST' === $args['method'] ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'id' => '101', 'secret' => $body['secret'], 'url' => $body['url'] ) ) );
		}
		if ( 'DELETE' === $args['method'] ) {
			return array( 'response' => array( 'code' => 204 ), 'body' => '' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'id' => '55', 'enabled' => 1, 'url' => $body['url'] ?? '' ) ) );
	}
	class T_Wpdb {
		public $prefix = 'wp_';
		public $last_error = '';
		public function prepare( $q, ...$a ) { return $q; }
		public function get_var( $q ) { return null; }
		public function get_col( $q ) { return array(); }
		public function get_results( $q, $o = null ) { return array(); }
		public function query( $q ) { return 0; }
	}
	$GLOBALS['wpdb'] = new T_Wpdb();
	$GLOBALS['settings0'] = array( 'payment_provider' => 'coinsnap', 'coinsnap_store_id' => 'store1', 'coinsnap_api_key' => 'cs-key-0001', 'coinsnap_api_base' => '',
		'btcpay_host' => 'https://btcpay.test', 'btcpay_api_key' => 'btc-key-0002', 'btcpay_store_id' => 'store2', 'log_level' => 'error' );
	$GLOBALS['options']['bif_settings'] = $GLOBALS['settings0'];
	require __DIR__ . '/core-stubs.php';
	require dirname( __DIR__ ) . '/src/class-coinsnapbif-constants.php';
	require dirname( __DIR__ ) . '/src/class-coinsnapbif-plugin.php';
}
namespace {
	use CoinsnapBIF\CoinsnapBIF_Plugin as Plugin;
	use CoinsnapCore\Webhook\Registrar;

	$fail   = 0;
	$check  = function ( $ok, $label ) use ( &$fail ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n"; if ( ! $ok ) { $fail++; } };
	$writes = function () { return array_values( array_filter( $GLOBALS['requests'], function ( $r ) { return 'GET' !== $r['method']; } ) ); };
	$reset  = function ( $list, $post = null, $keep_record = false ) {
		if ( ! $keep_record ) {
			unset( $GLOBALS['options']['coinsnapbif_webhook'] );
		}
		$GLOBALS['options']['bif_settings'] = $GLOBALS['settings0'];
		$GLOBALS['transients'] = array(); // the back-off and the last reason
		$GLOBALS['requests'] = array(); $GLOBALS['list'] = $list; $GLOBALS['post'] = $post;
	};
	$secret = function ( $provider ) { return (string) ( $GLOBALS['options']['coinsnapbif_webhook'][ $provider ]['secret'] ?? '' ); };
	$reason = function () { return Registrar::last_error( coinsnapbif_core() ); };
	$log    = function () {
		$text = '';
		foreach ( (array) glob( $GLOBALS['stub_upload_dir'] . '/bif-logs/*.log' ) as $f ) {
			$text .= (string) file_get_contents( $f );
		}
		return $text;
	};
	$url    = 'https://shop.test/wp-json/coinsnapbif/v1/webhook/coinsnap';
	$reset( array( 400, array( 'message' => 'No webhooks found.' ) ) );

	// 1. New Coinsnap store: 400 "No webhooks found." -> create the webhook.
	$ok = Plugin::connect_webhook( 'coinsnap' )['ok'];
	$w  = $writes();
	$check( true === $ok, 'coinsnap, new store (400 No webhooks found.): webhook is registered' );
	$check( 1 === count( $w ) && 'POST' === $w[0]['method'] && 'https://app.coinsnap.io/api/v1/stores/store1/webhooks' === $w[0]['url'] && $url === ( $w[0]['body']['url'] ?? '' ),
		'coinsnap, new store: one POST /webhooks with this site URL' );
	$check( 1 === count( $w ) && in_array( 'Settled', (array) ( $w[0]['body']['events'] ?? array() ), true ), 'coinsnap, new store: the Settled event is asked for' );
	$check( 1 === count( $w ) && '' !== $secret( 'coinsnap' ) && $secret( 'coinsnap' ) === ( $w[0]['body']['secret'] ?? null ), 'coinsnap, new store: the secret sent is the secret stored' );
	$check( Plugin::webhook_connected( 'coinsnap' ), 'coinsnap, new store: status is "Webhook: connected"' );

	// 2. API errors are still not "no webhook".
	foreach ( array( array( 401, array( 'message' => 'Unauthorized' ) ), array( 400, array( 'message' => 'Store ID is required.' ) ), array( 429, array( 'message' => 'Too many' ) ), array( 500, array( 'error' => 'x' ) ), array( 0, null ), array( 200, '"not a list"' ) ) as $case ) {
		$reset( $case );
		$ok = Plugin::connect_webhook( 'coinsnap' )['ok'];
		$check( false === $ok && array() === $writes() && ! Plugin::webhook_connected( 'coinsnap' ),
			'coinsnap, list answers ' . ( 0 === $case[0] ? 'with a network error' : $case[0] . ( 200 === $case[0] ? ' without a list' : '' ) ) . ': nothing created, not connected' );
	}

	// 3. The webhook is already there: never a second one. (1.1.3: PUT with a new secret; core: see the header.)
	$GLOBALS['options']['coinsnapbif_webhook'] = array( 'coinsnap' => array( 'id' => '55', 'secret' => 'kept-secret', 'url' => $url, 'store_id' => 'store1' ) );
	$reset( array( 200, array( array( 'id' => '55', 'enabled' => 1, 'url' => $url, 'events' => array( 'Settled' ) ) ) ), null, true );
	$ok = Plugin::connect_webhook( 'coinsnap' )['ok'];
	$check( true === $ok && array() === $writes() && 'kept-secret' === $secret( 'coinsnap' ), 'coinsnap, existing webhook named by the saved record: kept as it is, no POST, PUT or DELETE (was: PUT /webhooks/55)' );
	$reset( array( 200, array( array( 'id' => '55', 'enabled' => 1, 'url' => $url, 'events' => array( 'Settled' ) ) ) ) );
	$ok = Plugin::connect_webhook( 'coinsnap' )['ok'];
	$w  = $writes();
	$check( true === $ok && 2 === count( $w ) && 'DELETE' === $w[0]['method'] && 'https://app.coinsnap.io/api/v1/stores/store1/webhooks/55' === $w[0]['url'] && 'POST' === $w[1]['method'],
		'coinsnap, our URL listed but no saved record: DELETE /webhooks/55 first, then one POST, no second webhook left (was: PUT /webhooks/55)' );

	// 4. BTCPay returns 200 [] for an empty store; a 400 from BTCPay stays an error.
	$reset( array( 400, array( 'message' => 'No webhooks found.' ) ) );
	$ok = Plugin::connect_webhook( 'btcpay' )['ok'];
	$check( false === $ok && array() === $writes(), 'btcpay, list answers 400: nothing created' );
	$reset( array( 200, array() ) );
	$ok = Plugin::connect_webhook( 'btcpay' )['ok'];
	$w  = $writes();
	$check( true === $ok && 1 === count( $w ) && 'POST' === $w[0]['method'] && 'https://btcpay.test/api/v1/stores/store2/webhooks' === $w[0]['url'], 'btcpay, empty list: webhook created' );

	// 5. The API refuses the webhook: its reason is kept for the admin and logged, secrets are not.
	$empty    = array( 400, array( 'message' => 'No webhooks found.' ) );
	$refusals = array(
		array( 400, array( 'message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url' ), 'Webhook URL must be a valid HTTPS URL.' ),
		array( 403, array( 'message' => 'This store has reached its webhook limit. Please contact support to raise it.' ), 'This store has reached its webhook limit. Please contact support to raise it.' ),
		array( 400, array( 'errors' => array( array( 'message' => "Webhook couldn't be created." ) ) ), "Webhook couldn't be created." ),
		array( 400, array( 'message' => '<script>alert(1)</script><b>Bad</b> ' . str_repeat( 'x', 400 ) ), null ),
		array( 502, '"gateway down"', 'API unavailable' ),
	);
	foreach ( $refusals as $i => $case ) {
		$reset( $empty, array( $case[0], $case[1] ) );
		$before = $log();
		$res    = Plugin::connect_webhook( 'coinsnap' );
		$why    = $reason();
		$w      = $writes();
		if ( null !== $case[2] ) {
			$check( false === $res['ok'] && ! Plugin::webhook_connected( 'coinsnap' ) && $case[2] === $why && $case[0] === $res['status'],
				"coinsnap, refused with {$case[0]}: not connected, the admin gets \"{$case[2]}\"" . ( 502 === $case[0] ? ' (was "HTTP 502")' : '' ) );
		} else {
			$check( false === $res['ok'] && '' !== $why && mb_strlen( $why ) <= 200 && false === strpos( $why, '<' ) && false === strpos( $why, 'alert' ),
				'coinsnap, refused with markup and a very long message: plain text, at most 200 characters' );
		}
		if ( 0 === $i ) {
			$new = substr( $log(), strlen( $before ) );
			$check( 1 === preg_match( '/ERROR: webhook registration: webhook create failed status=400 message=Webhook URL must be a valid HTTPS URL\./', $new ), 'refusal is logged at error level with the HTTP status and the reason' );
			$check( false === strpos( $log(), 'cs-key-0001' ) && isset( $w[0]['body']['secret'] ) && false === strpos( $log(), $w[0]['body']['secret'] ), 'the log has neither the API key nor the webhook secret' );
		}
	}
	$reset( array( 403, array( 'message' => 'Forbidden for this key' ) ) );
	$before = $log();
	$res    = Plugin::connect_webhook( 'coinsnap' );
	$check( false === $res['ok'] && array() === $writes() && 'API unavailable' === $reason() && 403 === $res['status'] && false !== strpos( substr( $log(), strlen( $before ) ), 'status=403 message=Forbidden for this key' ),
		'coinsnap, a refused list call: not connected, the admin gets "API unavailable" and status 403, the log has the provider\'s message (was: the message for the admin)' );
	$GLOBALS['transients'] = array_diff_key( $GLOBALS['transients'], array( 'coinsnapbif_webhook_backoff' => 1 ) );
	$GLOBALS['list'] = array( 200, array() );
	$check( true === Plugin::connect_webhook( 'btcpay' )['ok'] && '' === $reason(), 'core keeps one reason per plugin: a later success for the other provider clears it (was: kept per provider)' );
	$reset( $empty );
	$check( true === Plugin::connect_webhook( 'coinsnap' )['ok'] && '' === $reason(), 'coinsnap, a later success clears the reason' );

	// 6. The plugin's triggers: settings saved (options.php) by an administrator, and by anyone else.
	$reset( $empty );
	$new = array_merge( $GLOBALS['settings0'], array( 'coinsnap_api_key' => 'cs-key-0003' ) );
	$GLOBALS['options']['bif_settings'] = $new;
	Plugin::instance()->credentialsChanged( $GLOBALS['settings0'], $new );
	$w = $writes();
	$check( 1 === count( $w ) && 'POST' === $w[0]['method'] && '' !== $secret( 'coinsnap' ), 'trigger: an administrator saves a changed Coinsnap key -> the webhook is connected' );
	$reset( $empty );
	$GLOBALS['stub_admin'] = false;
	Plugin::instance()->credentialsChanged( $GLOBALS['settings0'], $new );
	$GLOBALS['stub_admin'] = true;
	$check( array() === $GLOBALS['requests'], 'trigger: the same save by a user without manage_options makes no request (6.5)' );
	$reset( $empty );
	Plugin::instance()->credentialsChanged( $GLOBALS['settings0'], array_merge( $GLOBALS['settings0'], array( 'log_level' => 'debug' ) ) );
	$check( array() === $GLOBALS['requests'], 'trigger: a save that changes no connection setting makes no request' );

	// 7. Fix round: a refused chosen provider does not stop the second configured one; both results are kept.
	$reset( array( 403, array( 'message' => 'Forbidden' ) ) );
	$GLOBALS['list_btc'] = array( 200, array() );
	$res = Plugin::connect_webhooks( array( 'coinsnap', 'btcpay' ) );
	$w   = $writes();
	$check( false === $res['coinsnap']['ok'] && true === $res['btcpay']['ok'] && 1 === count( $w ) && 'https://btcpay.test/api/v1/stores/store2/webhooks' === $w[0]['url'] && '' !== $secret( 'btcpay' ),
		'two providers: Coinsnap refuses (403), BTCPay is still connected, one result per provider' );
	$check( is_array( $GLOBALS['transients'][ Registrar::backoff_key( coinsnapbif_core() ) ] ?? null ) && 403 === ( $GLOBALS['transients'][ Registrar::backoff_key( coinsnapbif_core() ) ]['status'] ?? 0 ),
		'two providers: Coinsnap keeps its own 5-minute back-off afterwards' );
	unset( $GLOBALS['list_btc'] );

	// 8. Fix round: the one-time webhook check after the update (admin_init).
	$GLOBALS['pagenow'] = 'index.php';
	$reset( array( 400, array( 'message' => 'No webhooks found.' ) ) );
	unset( $GLOBALS['options']['coinsnapbif_webhook_checked'] );
	$GLOBALS['stub_admin'] = false;
	$check( null === Plugin::instance()->check_webhook_once() && array() === $GLOBALS['requests'], 'one-time check: not for a user without manage_options (no request)' );
	$GLOBALS['stub_admin'] = true;
	$GLOBALS['stub_ajax']  = true;
	$check( null === Plugin::instance()->check_webhook_once() && array() === $GLOBALS['requests'], 'one-time check: not on AJAX requests' );
	$GLOBALS['stub_ajax'] = false;
	$GLOBALS['pagenow']   = 'admin-post.php';
	$check( null === Plugin::instance()->check_webhook_once() && array() === $GLOBALS['requests'], 'one-time check: not on admin-post requests' );
	$GLOBALS['pagenow'] = 'index.php';
	$GLOBALS['list']    = array( 500, array() );
	$r = Plugin::instance()->check_webhook_once();
	$check( is_array( $r ) && false === $r['ok'] && array() === $writes() && ! isset( $GLOBALS['options']['coinsnapbif_webhook_checked'] ), 'one-time check: the API fails -> nothing written, not marked done (tried again after core\'s back-off)' );
	$GLOBALS['requests'] = array();
	$check( false === Plugin::instance()->check_webhook_once()['ok'] && array() === $GLOBALS['requests'], 'one-time check: during the back-off it asks nothing' );
	$GLOBALS['transients'] = array();
	$GLOBALS['list'] = array( 200, array( array( 'id' => '55', 'enabled' => 1, 'url' => $url ) ) );
	$GLOBALS['options']['coinsnapbif_webhook'] = array( 'coinsnap' => array( 'id' => '55', 'secret' => 'kept-secret', 'url' => $url, 'store_id' => 'store1' ) );
	$GLOBALS['requests'] = array();
	$r = Plugin::instance()->check_webhook_once();
	$check( true === $r['ok'] && array() === $writes() && 'kept-secret' === $secret( 'coinsnap' ) && '1' === ( $GLOBALS['options']['coinsnapbif_webhook_checked'] ?? '' ), 'one-time check: our webhook is listed and named by the record -> one GET, no write, marked done' );
	$GLOBALS['requests'] = array();
	$check( null === Plugin::instance()->check_webhook_once() && array() === $GLOBALS['requests'], 'one-time check: once done, never again' );

	// A provider that keeps failing: three real attempts, then the automatic check stops.
	unset( $GLOBALS['options']['coinsnapbif_webhook_checked'], $GLOBALS['options']['coinsnapbif_webhook_check_tries'], $GLOBALS['options']['coinsnapbif_webhook'] );
	$GLOBALS['list'] = array( 500, array() );
	$asked = 0;
	for ( $i = 0; $i < 3; $i++ ) {
		$GLOBALS['transients'] = array(); // core's back-off is over
		$GLOBALS['requests']   = array();
		Plugin::instance()->check_webhook_once();
		$asked += array() === $GLOBALS['requests'] ? 0 : 1;
		if ( 0 === $i ) {
			Plugin::instance()->check_webhook_once(); // during the back-off: not counted
		}
	}
	$check( 3 === $asked && '1' === ( $GLOBALS['options']['coinsnapbif_webhook_checked'] ?? '' ) && ! isset( $GLOBALS['options']['coinsnapbif_webhook_check_tries'] ), 'one-time check: after three failed attempts it is marked done (a try during the back-off is not counted)' );
	$GLOBALS['transients'] = array();
	$GLOBALS['requests']   = array();
	$check( null === Plugin::instance()->check_webhook_once() && array() === $GLOBALS['requests'], 'one-time check: after that it asks the provider nothing more' );

	echo $fail ? "\n$fail failed\n" : "\nall passed\n";
	exit( $fail ? 1 : 0 );
}
