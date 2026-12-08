<?php
// Test-only, for tests/admin-e2e-test.sh (copy into wp-content/mu-plugins of a throwaway site).
// 1) Records every outgoing HTTP request as [method, host, path, sha1 of the key header] in option
//    e2e_http_log (priority 0, returns $pre unchanged). Key values themselves are never stored.
// 2) Coinsnap's legacy path /api/stores/... answers 404 like the real API (the shared fake only covers /api/v1/).
// 3) Anything still unanswered after the fakes (priority 1000) is refused: nothing leaves the container.
// Does nothing unless the throwaway test site opts in (wp-config.php: define( 'COINSNAPBIF_TEST_FAKES', true );).
if ( ! defined( 'ABSPATH' ) || ! defined( 'COINSNAPBIF_TEST_FAKES' ) || true !== COINSNAPBIF_TEST_FAKES ) {
	return;
}
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$key = '';
	foreach ( (array) ( $args['headers'] ?? array() ) as $k => $v ) {
		$k = strtolower( (string) $k );
		if ( 'x-api-key' === $k || 'authorization' === $k ) {
			$key = sha1( preg_replace( '/^token /', '', (string) $v ) );
		}
	}
	$log   = (array) get_option( 'e2e_http_log', array() );
	$log[] = array( strtoupper( (string) ( $args['method'] ?? 'GET' ) ), (string) wp_parse_url( $url, PHP_URL_HOST ), (string) wp_parse_url( $url, PHP_URL_PATH ), $key );
	update_option( 'e2e_http_log', $log, false );
	return $pre;
}, 0, 3 );

// 4) Option e2e_http_throw = 1: every request to the payment providers throws (for the \Throwable checks).
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( get_option( 'e2e_http_throw' ) && preg_match( '#^https://(app\.coinsnap\.io|btcpay\.fake\.test)/#', $url ) ) {
		throw new RuntimeException( 'e2e: provider call throws' );
	}
	return $pre;
}, 1, 3 );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre || 0 !== strpos( $url, 'https://app.coinsnap.io/api/stores/' ) ) {
		return $pre;
	}
	$h = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'text/html' ) );
	return array( 'headers' => $h, 'body' => 'Not Found', 'response' => array( 'code' => 404, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}, 900, 3 );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre ) {
		return $pre;
	}
	return new WP_Error( 'http_request_failed', 'e2e: outgoing request blocked' );
}, 1000, 3 );
