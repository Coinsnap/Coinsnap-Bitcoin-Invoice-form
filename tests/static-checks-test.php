<?php
/**
 * Static checks from the Coinsnap Plugin Security Guide ("Test before release" and section 6), plain PHP:
 *   php tests/static-checks-test.php
 *
 * Looks at the plugin's own files only (vendor/, tests/ and dot-directories are left out: the bundled core has
 * its own tests). Each check names its row in the parity ledger in brackets.
 */

$GLOBALS['s_pass'] = 0;
$GLOBALS['s_fail'] = 0;
function s_ok( string $name, bool $ok, array $hits = array() ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || ! $hits ? '' : ' -- ' . implode( '; ', array_slice( $hits, 0, 8 ) ) ) . "\n";
	$GLOBALS[ $ok ? 's_pass' : 's_fail' ]++;
}

$root = dirname( __DIR__ );

/** The plugin's own files with one of these extensions, relative paths. */
function s_files( string $root, array $ext ): array {
	$out = array();
	$it  = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
			function ( $file ) use ( $root ) {
				$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
				if ( $file->isDir() ) {
					return ! in_array( $rel, array( 'vendor', 'tests', 'docker-evidence', 'node_modules' ), true ) && 0 !== strpos( $file->getFilename(), '.' );
				}
				return true;
			}
		)
	);
	foreach ( $it as $file ) {
		if ( in_array( strtolower( $file->getExtension() ), $ext, true ) ) {
			$out[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
		}
	}
	sort( $out );
	return $out;
}

/** Lines matching $re in these files, as "file:line: text". */
function s_grep( string $root, array $files, string $re ): array {
	$hits = array();
	foreach ( $files as $rel ) {
		foreach ( file( $root . '/' . $rel ) as $n => $line ) {
			if ( preg_match( $re, $line ) ) {
				$hits[] = $rel . ':' . ( $n + 1 ) . ': ' . trim( $line );
			}
		}
	}
	return $hits;
}

$php = s_files( $root, array( 'php' ) );
$js  = s_files( $root, array( 'js' ) );
s_ok( 'found the plugin\'s PHP files (' . count( $php ) . ') and JavaScript files (' . count( $js ) . ')', count( $php ) > 5 && count( $js ) >= 1 );

$h = s_grep( $root, $js, '/console\.log\s*\(/' );
s_ok( '[8.5d, 8.6e, 6.11] no console.log in shipped JavaScript', array() === $h, $h );
$h = s_grep( $root, $php, '/\b(print_r|var_dump|var_export|debug_zval_dump|debug_print_backtrace)\s*\(/' );
s_ok( '[6.11] no print_r, var_dump, var_export in shipped PHP', array() === $h, $h );
$h = s_grep( $root, $php, '/\b(maybe_)?unserialize\s*\(|\$_COOKIE/' );
s_ok( '[6.1] no unserialize() and no cookie read in shipped PHP', array() === $h, $h );
$h = s_grep( $root, $php, '/sslverify/i' );
s_ok( '[Fix 5] no sslverify switch', array() === $h, $h );
$h = s_grep( $root, $php, '/HTTP_HOST|SERVER_NAME/' );
s_ok( '[6.3, 8.6a] the webhook URL is never built from the request host', array() === $h, $h );
$h = s_grep( $root, $php, '/coinsnap_webhook_secret/' );
s_ok( '[Fix 1, 6.4] the shared coinsnap_webhook_secret option is not used', array() === $h, $h );
$h = s_grep( $root, $php, '/wp_ajax_nopriv_|auth_required/' );
s_ok( '[Fix 1, 6.5] no AJAX action for logged-out visitors', array() === $h, $h );
$h = s_grep( $root, $php, '/__return_true/' );
$routes_only = array() !== $h && array() === array_filter( $h, function ( $l ) {
	return 0 !== strpos( $l, 'src/Rest/class-coinsnapbif-rest-routes.php:' );
} );
s_ok( '[Fix 1] __return_true only on the two public routes (payment/create, status), in the routes file (' . count( $h ) . ')', $routes_only && 2 === count( $h ), $h );
$h = s_grep( $root, $js, '/\b(secret|apiKey|api_key|webhook_secret)\b/i' );
s_ok( '[Fix 1] no secret or API key name in shipped JavaScript', array() === $h, $h );

echo "\n" . $GLOBALS['s_pass'] . ' passed, ' . $GLOBALS['s_fail'] . " failed\n";
exit( $GLOBALS['s_fail'] ? 1 : 0 );
