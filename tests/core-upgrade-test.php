<?php
/**
 * Upgrade to coinsnap-core and uninstall, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-invoice-form/tests/core-upgrade-test.php
 *
 * 1. The core instance uses the names 1.1.3 used (option, webhook record, table, namespace, menu, callback).
 * 2. Installer::upgrade() on data written by 1.1.3: the index on payment_invoice_id, core's amount record for
 *    every open (unpaid or failed) invoice, none for paid ones, the version option; a second run changes nothing.
 * The rows and records it creates are deleted at the end and the version option is put back.
 * The amount records are read with core's own key format (coinsnap_core_inv_<md5(option_key|invoice id)>) only to
 * tell "no record" from "accepted by core's first-day window"; everything else goes through core's API.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapBIF\Database\Installer;
use CoinsnapCore\Webhook\InvoiceCheck;

$GLOBALS['u_fail'] = 0;
$GLOBALS['u_pass'] = 0;
function u_ok( $name, $cond, $detail = '' ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( ! $cond && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$GLOBALS[ $cond ? 'u_pass' : 'u_fail' ]++;
}
function u_record( $invoice_id ) {
	return get_option( 'coinsnap_core_inv_' . md5( 'bif_settings|' . $invoice_id ) );
}

global $wpdb;
$table = $wpdb->prefix . 'coinsnapbif_invoices';
$core  = coinsnapbif_core();

// ------------------------------------------------------------------------------------- the instance
u_ok( 'coinsnapbif_core_ok(): the bundled core 1.3.0 runs', coinsnapbif_core_ok() && version_compare( coinsnap_core_active()['version'], '1.3.0', '>=' ), wp_json_encode( coinsnap_core_active() ) );
u_ok( 'instance: option_key bif_settings, webhook_key coinsnapbif_webhook', 'bif_settings' === $core->option_key() && 'coinsnapbif_webhook' === $core->webhook_key() );
u_ok( 'instance: table_suffix coinsnapbif_invoices, source_column form_id', 'coinsnapbif_invoices' === $core->table_suffix() && 'form_id' === $core->get( 'source_column' ) );
u_ok( 'instance: rest_namespace coinsnapbif/v1, menu_slug coinsnapbif, BTCPay callback coinsnapBIF-settings-callback', 'coinsnapbif/v1' === $core->rest_namespace() && 'coinsnapbif' === $core->get( 'menu_slug' ) && 'coinsnapBIF-settings-callback' === $core->get( 'btcpay_callback_endpoint' ) );
u_ok( 'instance: referral code D2PVBL (what 1.1.3 sends)', 'D2PVBL' === $core->referral_code() );
u_ok( 'instance: webhook events Settled, Expired, Processing (what 1.1.3 registered at Coinsnap)', array( 'Settled', 'Expired', 'Processing' ) === $core->get( 'webhook_events' ) );
u_ok( 'instance: logs in bif-logs', 'bif-logs' === $core->get( 'log_dir_name' ) && 'bif.log' === $core->get( 'log_file_name' ) );
u_ok( 'webhook URL unchanged: core\'s Registrar::url() is the URL 1.1.3 registered', get_rest_url( null, 'coinsnapbif/v1/webhook/coinsnap' ) === \CoinsnapCore\Webhook\Registrar::url( $core, 'coinsnap' ) && get_rest_url( null, 'coinsnapbif/v1/webhook/btcpay' ) === \CoinsnapCore\Webhook\Registrar::url( $core, 'btcpay' ) );

// ---------------------------------------------------------------------------- upgrade from 1.1.3 data
$saved_version = get_option( Installer::VERSION_OPTION );
$wpdb->query( "ALTER TABLE {$table} DROP INDEX payment_invoice_id" ); // as 1.1.3 created the table
$rows = array(
	array( 'u-inv1', 'unpaid', 12.5, 'EUR' ),
	array( 'u-inv2', 'paid', 30, 'EUR' ),
	array( '', 'unpaid', 5, 'EUR' ),
	array( 'u-inv4', 'failed', 7, 'USD' ),
	array( 'u-inv5', 'unpaid', 21000, 'SATS' ),
	array( 'u-inv6', 'unpaid', 0.12, 'BTC' ),
);
$ids = array();
foreach ( $rows as $r ) {
	$wpdb->insert(
		$table,
		array(
			'form_id' => 4242, 'transaction_id' => 'coinsnapbif_1700000000_upgrade', 'invoice_number' => 'U-1', 'customer_name' => 'Ana', 'customer_email' => 'ana@example.test',
			'amount' => $r[2], 'currency' => $r[3], 'payment_provider' => 'coinsnap', 'payment_invoice_id' => $r[0], 'payment_status' => $r[1],
			'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
		)
	);
	$ids[] = (int) $wpdb->insert_id;
}
register_shutdown_function( function () use ( $ids, $saved_version ) {
	global $wpdb;
	foreach ( $ids as $id ) {
		$wpdb->delete( $wpdb->prefix . 'coinsnapbif_invoices', array( 'id' => $id ) );
	}
	foreach ( array( 'u-inv1', 'u-inv2', '', 'u-inv4', 'u-inv5', 'u-inv6' ) as $inv ) {
		delete_option( 'coinsnap_core_inv_' . md5( 'bif_settings|' . $inv ) );
	}
	update_option( Installer::VERSION_OPTION, false === $saved_version ? Installer::DB_VERSION : $saved_version, false );
} );
// The log of 1.1.3: bif-<token>.log plus one rotated copy.
$log_dir   = wp_upload_dir()['basedir'] . '/bif-logs';
$token     = str_repeat( 'ab', 16 );
$old_log   = $log_dir . '/bif-' . $token . '.log';
$core_log  = coinsnapbif_logger()->get_log_file_path();
wp_mkdir_p( $log_dir );
@unlink( $log_dir . '/web.config' );
file_put_contents( $old_log, "[2026-11-30 10:00:00] ERROR: line written by 1.1.3\n" );
file_put_contents( $old_log . '.1', "[2026-11-29 10:00:00] ERROR: rotated line of 1.1.3\n" );
$core_before = is_file( $core_log ) ? (string) file_get_contents( $core_log ) : '';
update_option( 'coinsnapbif_log_token', $token, false );

delete_option( Installer::VERSION_OPTION );
$wpdb->last_error = '';
Installer::upgrade();
clearstatcache();
$core_after = is_file( $core_log ) ? (string) file_get_contents( $core_log ) : '';
u_ok( 'upgrade: the 1.1.3 log becomes core\'s log file (its lines first, core\'s lines kept), no file left under the old name', ! file_exists( $old_log ) && ! file_exists( $old_log . '.1' ) && 0 === strpos( $core_after, '[2026-11-30 10:00:00] ERROR: line written by 1.1.3' ) && false !== strpos( $core_after, $core_before ) );
u_ok( 'upgrade: the rotated copy is kept as core\'s rotated copy; the token option is gone', ( file_exists( $core_log . '.1' ) && false !== strpos( (string) file_get_contents( $core_log . '.1' ), 'rotated line of 1.1.3' ) ) && false === get_option( 'coinsnapbif_log_token' ) );
u_ok( 'upgrade: the log folder has .htaccess, index.php and web.config', is_file( $log_dir . '/.htaccess' ) && is_file( $log_dir . '/index.php' ) && is_file( $log_dir . '/web.config' ) );
u_ok( 'upgrade: no database error', '' === (string) $wpdb->last_error, (string) $wpdb->last_error );
u_ok( 'upgrade: coinsnapbif_db_version is 2', '2' === get_option( Installer::VERSION_OPTION ) );
$settled = function ( $amount, $currency ) {
	return array( 'status' => 'Settled', 'invoiceAmount' => $amount, 'fiatAmount' => $amount, 'currency' => $currency );
};
u_ok( 'upgrade: an unpaid 12.50 EUR invoice of 1.1.3 is paid by a Settled 12.50 EUR invoice', true === InvoiceCheck::is_paid( $core, 'u-inv1', $settled( 12.5, 'EUR' ), false ) );
u_ok( 'upgrade: ... and not by 1.25 EUR', false === InvoiceCheck::is_paid( $core, 'u-inv1', $settled( 1.25, 'EUR' ), false ) );
u_ok( 'upgrade: ... and not by 12.50 USD', false === InvoiceCheck::is_paid( $core, 'u-inv1', $settled( 12.5, 'USD' ), false ) );
u_ok( 'upgrade: a failed (expired) invoice keeps its amount record, so a late payment still counts', true === InvoiceCheck::is_paid( $core, 'u-inv4', $settled( 7, 'USD' ), false ) );
u_ok( 'upgrade: SATS and BTC rows get records in their own currency', true === InvoiceCheck::is_paid( $core, 'u-inv5', $settled( 21000, 'SATS' ), false ) && true === InvoiceCheck::is_paid( $core, 'u-inv6', $settled( 0.12, 'BTC' ), false ) && false === InvoiceCheck::is_paid( $core, 'u-inv6', $settled( 0.12000002, 'BTC' ), false ) );
u_ok( 'upgrade: no amount record for the paid invoice', false === u_record( 'u-inv2' ) );
u_ok( 'upgrade: no amount record for a row without invoice ID', false === u_record( '' ) );
$before_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
$before_rec  = u_record( 'u-inv1' );
Installer::upgrade();
Installer::maybe_upgrade();
u_ok( 'upgrade again: rows and records unchanged', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) === $before_rows && u_record( 'u-inv1' ) === $before_rec && is_array( $before_rec ) );
$index = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'payment_invoice_id'" );
u_ok( 'upgrade: index payment_invoice_id exists and is not unique', 1 === count( $index ) && 1 === (int) $index[0]->Non_unique );
$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
u_ok( 'upgrade: column form_id kept, no column source_id', in_array( 'form_id', $cols, true ) && ! in_array( 'source_id', $cols, true ) && 18 === count( $cols ), implode( ',', $cols ) );

// Batches: more open rows than one batch are handled over several runs, and the version is set only at the end.
$many = array();
for ( $n = 0; $n < Installer::BATCH + 3; $n++ ) {
	$wpdb->insert( $table, array( 'form_id' => 4242, 'transaction_id' => 't', 'customer_name' => 'A', 'customer_email' => 'a@example.test', 'amount' => 1, 'currency' => 'EUR', 'payment_provider' => 'coinsnap', 'payment_invoice_id' => 'u-batch-' . $n, 'payment_status' => 'unpaid' ) );
	$many[] = (int) $wpdb->insert_id;
}
delete_option( Installer::VERSION_OPTION );
Installer::upgrade();
$first = get_option( Installer::VERSION_OPTION );
Installer::upgrade();
u_ok( 'upgrade in batches: not done after the first batch, done after the second, every row has its record', false === $first && '2' === get_option( Installer::VERSION_OPTION ) && false === get_option( Installer::CURSOR_OPTION ) && is_array( u_record( 'u-batch-0' ) ) && is_array( u_record( 'u-batch-' . ( Installer::BATCH + 2 ) ) ) );
foreach ( $many as $n => $id ) {
	$wpdb->delete( $table, array( 'id' => $id ) );
	delete_option( 'coinsnap_core_inv_' . md5( 'bif_settings|u-batch-' . $n ) );
}

echo "\n" . $GLOBALS['u_pass'] . ' passed, ' . $GLOBALS['u_fail'] . " failed\n";
if ( $GLOBALS['u_fail'] ) {
	exit( 1 );
}
