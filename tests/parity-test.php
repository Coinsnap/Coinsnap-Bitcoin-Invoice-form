<?php
/**
 * Invoice-body parity test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-invoice-form/tests/parity-test.php
 *
 * tests/fixtures/invoice-body-before.json records what version 1.1.3 sends to Coinsnap and BTCPay Server
 * when an invoice is created (one case per provider and kind of form). For every case this test creates
 * the same form, posts the same form fields to the public route POST coinsnapbif/v1/payment/create, catches
 * the create-invoice request and compares its body with the recording:
 *   - every key recorded before is present, with the same value and the same type, at the top level, in
 *     metadata and below. Types are string, number, boolean, null, list, object: a numeric string versus a
 *     number fails ("21000" is not 21000). An integer and a float count as the same type and are compared
 *     by value (18 equals 18.0), because JSON encoders do not keep that difference reliably;
 *   - a key that was not recorded before fails, unless it is in $allowed_new_keys with a reason;
 *   - a recorded key that is missing fails, unless its recorded value is "" and it is in $accepted_dropped_empty
 *     with a reason (printed as INFO);
 *   - HTTP method and URL path are the same (host and store ID replaced by placeholders);
 *   - every header NAME recorded for the case is sent (case-insensitive); a missing one fails, an additional
 *     one is printed as INFO. Header values are never recorded, compared or printed;
 *   - fields the recording shows with the same placeholder for one value (<orderId>: top-level orderId,
 *     metadata.orderId, metadata.transaction_id; <formId> / <formId:number>: metadata.form_id, metadata.formId)
 *     carry the same actual value in the request, checked before the values are replaced by placeholders;
 *   - a case where the plugin makes no create-invoice request fails ("one create-invoice request").
 *
 * It drives the plugin only through its public surface (the REST route, the form post type and its post meta,
 * the bif_settings option), so it runs unchanged before and after the move to coinsnap-core. The payment
 * provider is faked by this file's own pre_http_request filter (last priority, so it answers even when
 * another fake is installed); nothing leaves the site. Settings are replaced through a pre_option filter
 * (never written), and the forms and transaction rows the test creates are deleted at the end.
 *
 * Another recording can be compared with PARITY_FIXTURE=/path/to/file.json.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Keys that may be new after the migration: 'path' => 'one-line reason'. Paths are dot-separated from the
 * top of the body, e.g. 'metadata.someKey'. Starts empty: today every key must match the recording.
 */
$allowed_new_keys = array();

/*
 * Keys that may be missing after the migration, ONLY when their recorded value is an empty string:
 * 'path' => 'one-line reason'. A recorded key with any other value must still be there.
 * Decided in the move to coinsnap-core (PR "Differences in what is sent"): core (1.1.1 and later) never sends
 * empty metadata values, also not inside $invoice_data['metadata']; 1.1.3 sent these as "".
 */
$accepted_dropped_empty = array(
	'metadata.company'        => 'coinsnap-core leaves out empty metadata values; "" told the provider nothing',
	'metadata.description'    => 'coinsnap-core leaves out empty metadata values; "" told the provider nothing',
	'metadata.email'          => 'coinsnap-core leaves out empty metadata values (email field off or empty)',
	'metadata.name'           => 'coinsnap-core leaves out empty metadata values',
	'metadata.invoice_number' => 'coinsnap-core leaves out empty metadata values',
	'buyerEmail'              => 'coinsnap-core sends the top-level buyerEmail only when there is one',
);

$GLOBALS['p_fail']     = 0;
$GLOBALS['p_pass']     = 0;
$GLOBALS['p_requests'] = array();
$GLOBALS['p_created']  = array( 'posts' => array(), 'invoices' => array() );

function p_ok( $name, $cond, $detail = '' ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( ! $cond && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	if ( $cond ) {
		$GLOBALS['p_pass']++;
	} else {
		$GLOBALS['p_fail']++;
	}
}

$fixture_file = getenv( 'PARITY_FIXTURE' ) ? (string) getenv( 'PARITY_FIXTURE' ) : __DIR__ . '/fixtures/invoice-body-before.json';
$fixture      = json_decode( (string) file_get_contents( $fixture_file ), true );
if ( ! is_array( $fixture ) || empty( $fixture['cases'] ) ) {
	echo "FAIL fixture not readable: $fixture_file\n1 failed\n";
	exit( 1 );
}
echo 'Fixture: ' . $fixture_file . "\n";

// Test credentials (not real). Coinsnap uses its default API address; BTCPay a host that does not exist.
$p_settings = array(
	'payment_provider'  => 'coinsnap',
	'coinsnap_store_id' => 'PARITYSTORECS',
	'coinsnap_api_key'  => 'parity-key-coinsnap',
	'coinsnap_api_base' => 'https://app.coinsnap.io',
	'btcpay_host'       => 'https://btcpay.parity.test',
	'btcpay_api_key'    => 'parity-key-btcpay',
	'btcpay_store_id'   => 'PARITYSTOREBTC',
	'log_level'         => 'error',
);
add_filter( 'pre_option_bif_settings', function () use ( $p_settings ) {
	return $p_settings;
} );

// Fake provider: records every request; answers a create-invoice POST like Coinsnap / BTCPay do.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$GLOBALS['p_requests'][] = array(
		'method'       => $method,
		'url'          => $url,
		'header_names' => array_keys( (array) ( $args['headers'] ?? array() ) ),
		'body'         => (string) ( $args['body'] ?? '' ),
	);
	$headers = class_exists( '\WpOrg\Requests\Utility\CaseInsensitiveDictionary' )
		? new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) )
		: array( 'content-type' => 'application/json' );
	if ( 'POST' === $method && preg_match( '#/stores/[^/]+/invoices/?$#', $path ) ) {
		$sent = json_decode( (string) ( $args['body'] ?? '' ), true );
		$id   = 'parity' . wp_generate_password( 12, false, false );
		$GLOBALS['p_created']['invoices'][] = $id;
		$reply = array(
			'id'            => $id,
			'status'        => 'New',
			'amount'        => 1000,
			'invoiceAmount' => $sent['amount'] ?? null,
			'currency'      => $sent['currency'] ?? null,
			'metadata'      => $sent['metadata'] ?? array(),
			'checkoutLink'  => 'https://pay.parity.test/i/' . $id,
			'createdTime'   => time(),
		);
		return array( 'headers' => $headers, 'body' => wp_json_encode( $reply ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	return new WP_Error( 'http_request_failed', 'parity test: offline' );
}, PHP_INT_MAX, 3 );

register_shutdown_function( function () {
	global $wpdb;
	if ( $GLOBALS['p_created']['invoices'] ) {
		$table = $wpdb->prefix . 'coinsnapbif_invoices';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- test cleanup.
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			foreach ( $GLOBALS['p_created']['invoices'] as $inv ) {
				$wpdb->delete( $table, array( 'payment_invoice_id' => $inv ) );
			}
		}
	}
	foreach ( $GLOBALS['p_created']['posts'] as $p ) {
		wp_delete_post( $p, true );
	}
} );

// Placeholders, the same rules that recorded the fixture.
function p_normalise( $v, array $ctx, string $key = '' ) {
	if ( is_array( $v ) ) {
		$out = array();
		foreach ( $v as $k => $x ) {
			$out[ $k ] = p_normalise( $x, $ctx, (string) $k );
		}
		return $out;
	}
	if ( in_array( $key, array( 'form_id', 'formId' ), true ) && is_int( $v ) && $v === $ctx['form_id'] ) {
		return '<formId:number>';
	}
	if ( in_array( $key, array( 'form_id', 'formId' ), true ) && is_string( $v ) && $v === (string) $ctx['form_id'] ) {
		return '<formId>';
	}
	if ( ! is_string( $v ) ) {
		return $v;
	}
	if ( preg_match( '/^coinsnapbif_\d{10}_[A-Za-z0-9]{8}$/', $v ) ) {
		return '<orderId>';
	}
	if ( in_array( $key, array( 'plugin_version', 'pluginVersion' ), true ) && $v === $ctx['plugin_version'] ) {
		return '<version>';
	}
	if ( 'wp_version' === $key && $v === $ctx['wp_version'] ) {
		return '<version>';
	}
	if ( 0 === strpos( $v, $ctx['home'] ) ) {
		$v = '<host>' . substr( $v, strlen( $ctx['home'] ) );
	}
	return strtr( $v, $ctx['secrets'] );
}

function p_type( $v ): string {
	if ( is_int( $v ) || is_float( $v ) ) {
		return 'number';
	}
	if ( is_array( $v ) ) {
		return ( array() === $v || array_keys( $v ) === range( 0, count( $v ) - 1 ) ) ? 'list' : 'object';
	}
	return gettype( $v ); // string, boolean, NULL
}

/**
 * Actual values (before normalising) of every field the recording shows with a single-value placeholder,
 * grouped by the value the placeholder stands for: [group => [path => value as string]].
 * <version> is left out: it stands for two values (plugin and WordPress version).
 */
function p_placeholder_values( $recorded, $actual, string $path, array &$seen ): void {
	$groups = array( '<orderId>' => 'order ID', '<formId>' => 'form ID', '<formId:number>' => 'form ID' );
	if ( is_array( $recorded ) ) {
		if ( ! is_array( $actual ) ) {
			return;
		}
		foreach ( $recorded as $k => $v ) {
			if ( array_key_exists( $k, $actual ) ) {
				p_placeholder_values( $v, $actual[ $k ], ( '' === $path ? '' : "$path." ) . $k, $seen );
			}
		}
		return;
	}
	if ( is_string( $recorded ) && isset( $groups[ $recorded ] ) && ( is_scalar( $actual ) || null === $actual ) ) {
		// Compared as text: 18 and "18" are the same form ID here (the type is checked by the body comparison).
		$seen[ $groups[ $recorded ] ][ $path ] = is_string( $actual ) ? $actual : (string) wp_json_encode( $actual );
	}
}

/** JSON for messages: readable, not escaped. */
function p_json( $v ): string {
	return (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

/** Differences between the recorded and the new value, one line each. */
function p_diff( $before, $after, string $path, array $allowed, array &$out, array $dropped = array() ): void {
	$tb = p_type( $before );
	$ta = p_type( $after );
	if ( 'list' === $tb && array() === $before && 'object' === $ta ) {
		$tb = 'object'; // An empty JSON object decodes like an empty list.
	}
	if ( $tb !== $ta ) {
		$out[] = "$path: type changed from $tb to $ta (before " . p_json( $before ) . ', now ' . p_json( $after ) . ')';
		return;
	}
	if ( 'object' === $tb ) {
		foreach ( $before as $k => $v ) {
			$p = ( '' === $path ? '' : "$path." ) . $k;
			if ( ! array_key_exists( $k, $after ) ) {
				if ( '' === $v && isset( $dropped[ $p ] ) ) {
					echo "INFO empty key $p no longer sent (accepted): {$dropped[ $p ]}\n";
				} else {
					$out[] = "$p: missing (before " . p_json( $v ) . ')';
				}
			} else {
				p_diff( $v, $after[ $k ], $p, $allowed, $out, $dropped );
			}
		}
		foreach ( $after as $k => $v ) {
			$p = ( '' === $path ? '' : "$path." ) . $k;
			if ( ! array_key_exists( $k, $before ) ) {
				if ( isset( $allowed[ $p ] ) ) {
					echo "INFO new key $p allowed: {$allowed[ $p ]}\n";
				} else {
					$out[] = "$p: new key, not in the allow-list (now " . p_json( $v ) . ')';
				}
			}
		}
		return;
	}
	if ( 'list' === $tb ) {
		if ( count( $before ) !== count( $after ) ) {
			$out[] = "$path: " . count( $before ) . ' items before, ' . count( $after ) . ' now';
		}
		foreach ( $before as $i => $v ) {
			if ( array_key_exists( $i, $after ) ) {
				p_diff( $v, $after[ $i ], "$path.$i", $allowed, $out, $dropped );
			}
		}
		return;
	}
	$same = ( 'number' === $tb ) ? ( (float) $before === (float) $after ) : ( $before === $after );
	if ( ! $same ) {
		$out[] = "$path: value changed from " . p_json( $before ) . ' to ' . p_json( $after );
	}
}

$plugin_data = get_file_data( dirname( __DIR__ ) . '/coinsnap-bitcoin-invoice-form.php', array( 'Version' => 'Version' ) );
$ctx_base    = array(
	'home'           => home_url(),
	'plugin_version' => (string) $plugin_data['Version'],
	'wp_version'     => (string) get_bloginfo( 'version' ),
	'secrets'        => array(
		$p_settings['coinsnap_api_key'] => '<apiKey>',
		$p_settings['btcpay_api_key']   => '<apiKey>',
		$p_settings['coinsnap_store_id'] => '<storeId>',
		$p_settings['btcpay_store_id']  => '<storeId>',
	),
);
// The page the form is on (pageUrl); the recording posted from <site>/invoice-form/.
$_SERVER['HTTP_REFERER'] = home_url( '/invoice-form/' );

foreach ( $fixture['cases'] as $case ) {
	$id   = (string) $case['id'];
	$form = wp_insert_post( array( 'post_type' => 'coinsnapbif', 'post_status' => 'publish', 'post_title' => $case['form']['title'] ) );
	$GLOBALS['p_created']['posts'][] = $form;
	update_post_meta( $form, '_coinsnapbif_fields', $case['form']['fields'] );
	update_post_meta( $form, '_coinsnapbif_payment', $case['form']['payment'] );

	$GLOBALS['p_requests'] = array();
	$req = new WP_REST_Request( 'POST', '/coinsnapbif/v1/payment/create' );
	$req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	$req->set_body_params( array_merge( array( 'bif_form_nonce' => 'x', 'form_id' => (string) $form ), $case['input'] ) );
	$res  = rest_do_request( $req );
	$data = $res->get_data();
	p_ok( "$id: invoice created through POST coinsnapbif/v1/payment/create", 200 === $res->get_status() && ! empty( $data['success'] ), 'HTTP ' . $res->get_status() . ' ' . wp_json_encode( $data ) );

	$sent = array_values( array_filter( $GLOBALS['p_requests'], function ( $r ) {
		return 'POST' === $r['method'] && preg_match( '#/stores/[^/]+/invoices/?$#', (string) wp_parse_url( $r['url'], PHP_URL_PATH ) );
	} ) );
	foreach ( $GLOBALS['p_requests'] as $r ) {
		if ( ! in_array( $r, $sent, true ) ) {
			echo "INFO $id: other request " . $r['method'] . ' ' . strtr( (string) wp_parse_url( $r['url'], PHP_URL_PATH ), $ctx_base['secrets'] ) . "\n";
		}
	}
	p_ok( "$id: one create-invoice request", 1 === count( $sent ), count( $sent ) . ' sent' );
	if ( 1 !== count( $sent ) ) {
		continue;
	}
	$r   = $sent[0];
	$ctx = $ctx_base + array( 'form_id' => (int) $form );
	$u   = wp_parse_url( $r['url'] );
	$url = strtr( $u['scheme'] . '://<host>' . ( $u['path'] ?? '' ), $ctx['secrets'] );
	$rec = $case['request'];
	p_ok( "$id: same method and URL path", $rec['method'] === $r['method'] && $rec['url'] === $url, 'before ' . $rec['method'] . ' ' . $rec['url'] . ', now ' . $r['method'] . ' ' . $url );
	// Header NAMES only, case-insensitive. Values are never looked at.
	$now_names = array_map( 'strtolower', array_map( 'strval', $r['header_names'] ) );
	$missing   = array_values( array_filter( $rec['header_names'], function ( $n ) use ( $now_names ) {
		return ! in_array( strtolower( (string) $n ), $now_names, true );
	} ) );
	p_ok( "$id: every recorded header name is sent", array() === $missing, 'missing: ' . implode( ', ', $missing ) );
	$rec_names = array_map( 'strtolower', array_map( 'strval', $rec['header_names'] ) );
	$extra     = array_values( array_filter( $r['header_names'], function ( $n ) use ( $rec_names ) {
		return ! in_array( strtolower( (string) $n ), $rec_names, true );
	} ) );
	if ( $extra ) {
		echo "INFO $id: additional header names: " . implode( ', ', $extra ) . "\n";
	}

	$body = json_decode( $r['body'], true );
	if ( ! is_array( $body ) ) {
		p_ok( "$id: request body is a JSON object", false, substr( $r['body'], 0, 200 ) );
		continue;
	}
	// One value per placeholder: fields recorded with the same placeholder must carry the same actual value.
	$seen = array();
	p_placeholder_values( $rec['body'], $body, '', $seen );
	$split = array();
	foreach ( $seen as $group => $values ) {
		if ( count( array_unique( array_values( $values ) ) ) > 1 ) {
			$parts = array();
			foreach ( $values as $path => $v ) {
				$parts[] = "$path=$v";
			}
			$split[] = $group . ': ' . implode( ', ', $parts );
		}
	}
	p_ok( "$id: fields recorded as one order ID (and one form ID) carry one value", array() === $split, implode( '; ', $split ) );
	$diffs = array();
	p_diff( $rec['body'], p_normalise( $body, $ctx ), '', $allowed_new_keys, $diffs, $accepted_dropped_empty );
	p_ok( "$id: body has every recorded key with the same value and type, and no unlisted new key", array() === $diffs, count( $diffs ) . ' difference(s)' );
	foreach ( $diffs as $d ) {
		echo "     $d\n";
	}
}

echo "\n" . $GLOBALS['p_pass'] . ' passed, ' . $GLOBALS['p_fail'] . " failed\n";
if ( $GLOBALS['p_fail'] ) {
	exit( 1 );
}
