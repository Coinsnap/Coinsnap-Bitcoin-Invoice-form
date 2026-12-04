<?php
/**
 * Uninstall, run inside a THROWAWAY WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-invoice-form/tests/uninstall-test.php
 *
 * Runs uninstall.php (with WP_UNINSTALL_PLUGIN defined, as WordPress does) and checks that this plugin's data is
 * gone (settings, webhook record, data version, table, core's amount records and index, transients, log folder)
 * while another Coinsnap plugin's data on the same site stays (its settings, its amount record, core's shared
 * option). The forms (posts) stay. At the end the plugin's table, options and log folder are put back.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['n_fail'] = 0;
$GLOBALS['n_pass'] = 0;
function n_ok( $name, $cond, $detail = '' ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( ! $cond && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$GLOBALS[ $cond ? 'n_pass' : 'n_fail' ]++;
}

global $wpdb;
$table = $wpdb->prefix . 'coinsnapbif_invoices';
$keep  = array();
foreach ( array( 'bif_settings', 'coinsnapbif_webhook', 'coinsnapbif_db_version', 'coinsnapbif_webhook_checked' ) as $o ) {
	$keep[ $o ] = get_option( $o );
}

// This plugin's data: a row with core's amount record (indexed), one record written before the index existed.
$form = wp_insert_post( array( 'post_type' => 'coinsnapbif', 'post_status' => 'publish', 'post_title' => 'Uninstall test form' ) );
$wpdb->insert( $table, array( 'form_id' => $form, 'transaction_id' => 't', 'customer_name' => 'A', 'customer_email' => 'a@example.test', 'amount' => 5, 'currency' => 'EUR', 'payment_provider' => 'coinsnap', 'payment_invoice_id' => 'un-inv-1', 'payment_status' => 'unpaid' ) );
$wpdb->insert( $table, array( 'form_id' => $form, 'transaction_id' => 't', 'customer_name' => 'A', 'customer_email' => 'a@example.test', 'amount' => 6, 'currency' => 'EUR', 'payment_provider' => 'coinsnap', 'payment_invoice_id' => 'un-inv-2', 'payment_status' => 'paid' ) );
\CoinsnapCore\Webhook\InvoiceCheck::record( coinsnapbif_core(), 'un-inv-1', '5.00000000', 'EUR' );
update_option( 'coinsnap_core_inv_' . md5( 'bif_settings|un-inv-2' ), array( 'amount' => '6.00000000', 'currency' => 'EUR' ), false ); // as core 1.2.0 wrote it
set_transient( 'coinsnapbif_poll_' . md5( 'un-inv-1' ), 1, 60 );
set_transient( 'coinsnapbif_webhook_error', 'x', 60 );
set_transient( 'coinsnap_core_seclog_' . md5( 'bif_settings' ) . '_' . gmdate( 'YmdHi' ), 3, 60 );
update_option( 'coinsnapbif_webhook', array( 'coinsnap' => array( 'id' => '1', 'secret' => 's', 'url' => 'u', 'store_id' => 'S' ) ), false );
coinsnapbif_logger()->error( 'uninstall test line' );

// Another Coinsnap plugin on the same site.
update_option( 'coinsnap_bitcoin_donation_options', array( 'coinsnap_api_key' => 'other-plugin-key' ) );
$other_core = new \CoinsnapCore\PluginInstance( array( 'option_key' => 'coinsnap_bitcoin_donation_options', 'table_suffix' => 'coinsnap_donation_payments' ) );
\CoinsnapCore\Webhook\InvoiceCheck::record( $other_core, 'other-inv-1', '9.00000000', 'EUR' );
set_transient( 'coinsnap_core_seclog_' . md5( 'coinsnap_bitcoin_donation_options' ) . '_' . gmdate( 'YmdHi' ), 2, 60 );
$since = get_option( 'coinsnap_core_records_since' );

$log_dir = wp_upload_dir()['basedir'] . '/bif-logs';
n_ok( 'setup: the plugin has a table, options, records and a log folder', is_dir( $log_dir ) && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) && false !== get_option( 'bif_settings' ) );

define( 'WP_UNINSTALL_PLUGIN', 'coinsnap-bitcoin-invoice-form/coinsnap-bitcoin-invoice-form.php' );
include dirname( __DIR__ ) . '/uninstall.php';
wp_cache_flush();

n_ok( 'uninstall: settings (API keys) removed', false === get_option( 'bif_settings' ) );
n_ok( 'uninstall: webhook record (secrets) removed', false === get_option( 'coinsnapbif_webhook' ) );
n_ok( 'uninstall: data version and the one-time webhook check flag removed', false === get_option( 'coinsnapbif_db_version' ) && false === get_option( 'coinsnapbif_webhook_checked' ) );
n_ok( 'uninstall: payment table dropped', null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
n_ok( 'uninstall: core\'s amount records of this plugin removed (indexed and older ones) with their index', false === get_option( 'coinsnap_core_inv_' . md5( 'bif_settings|un-inv-1' ) ) && false === get_option( 'coinsnap_core_inv_' . md5( 'bif_settings|un-inv-2' ) ) && false === get_option( 'coinsnap_core_inv_index_' . md5( 'bif_settings' ) ) );
n_ok( 'uninstall: the plugin\'s transients removed', false === get_transient( 'coinsnapbif_poll_' . md5( 'un-inv-1' ) ) && false === get_transient( 'coinsnapbif_webhook_error' ) && false === get_transient( 'coinsnap_core_seclog_' . md5( 'bif_settings' ) . '_' . gmdate( 'YmdHi' ) ) );
n_ok( 'uninstall: log folder removed', ! is_dir( $log_dir ) );
n_ok( 'uninstall: the forms (content) stay', $form && get_post( $form ) instanceof WP_Post );
n_ok( 'uninstall: another Coinsnap plugin\'s settings stay', array( 'coinsnap_api_key' => 'other-plugin-key' ) === get_option( 'coinsnap_bitcoin_donation_options' ) );
n_ok( 'uninstall: another Coinsnap plugin\'s amount record and index stay', is_array( get_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_donation_options|other-inv-1' ) ) ) && is_array( get_option( 'coinsnap_core_inv_index_' . md5( 'coinsnap_bitcoin_donation_options' ) ) ) );
n_ok( 'uninstall: another plugin\'s SECURITY counter and core\'s shared option stay', 2 === (int) get_transient( 'coinsnap_core_seclog_' . md5( 'coinsnap_bitcoin_donation_options' ) . '_' . gmdate( 'YmdHi' ) ) && get_option( 'coinsnap_core_records_since' ) === $since );

// Put the test site back.
delete_option( 'coinsnap_bitcoin_donation_options' );
delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_donation_options|other-inv-1' ) );
delete_option( 'coinsnap_core_inv_index_' . md5( 'coinsnap_bitcoin_donation_options' ) );
wp_delete_post( $form, true );
\CoinsnapBIF\Database\Installer::activate();
foreach ( $keep as $o => $v ) {
	if ( false !== $v ) {
		update_option( $o, $v, 'bif_settings' === $o ? null : ( 'coinsnapbif_db_version' === $o ) ); // the version is autoloaded
	}
}
coinsnapbif_logger();

echo "\n" . $GLOBALS['n_pass'] . ' passed, ' . $GLOBALS['n_fail'] . " failed\n";
if ( $GLOBALS['n_fail'] ) {
	exit( 1 );
}
