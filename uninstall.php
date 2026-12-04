<?php
/**
 * Uninstall: removes what Bitcoin Invoice Form and its coinsnap-core instance created, and nothing of any other
 * plugin: the settings (API keys), the webhook record (secrets), the data version, the payment table, core's
 * amount records of this plugin, the plugin's transients and the log folder wp-content/uploads/bif-logs.
 * The invoice forms themselves (posts of type coinsnapbif) are content and stay, as WordPress plugins usually do.
 *
 * WordPress runs this file after the other active plugins have loaded, possibly on another plugin's (older)
 * coinsnap-core copy, so core is used only when the needed method exists; the amount records are also removed
 * by their names (core's key format since 1.1.0) so none is left behind with an older copy.
 *
 * @package bitcoin-invoice-form
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';

if ( ! function_exists( 'coinsnapbif_uninstall_site' ) ) {
	/**
	 * Remove this plugin's data from the current site.
	 */
	function coinsnapbif_uninstall_site(): void {
		global $wpdb;
		$option_key = 'bif_settings';
		$table      = $wpdb->prefix . 'coinsnapbif_invoices';
		$has_table  = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		// Core's amount records first: delete_all() finds the ones written before its index through the table.
		if ( function_exists( 'coinsnap_core_usable' ) && coinsnap_core_usable()
			&& method_exists( '\\CoinsnapCore\\Webhook\\InvoiceCheck', 'delete_all' ) ) {
			// Same option_key and table_suffix as coinsnapbif_core(): they name the records and the payment table.
			$core = new \CoinsnapCore\PluginInstance( array( 'option_key' => $option_key, 'table_suffix' => 'coinsnapbif_invoices' ) );
			\CoinsnapCore\Webhook\InvoiceCheck::delete_all( $core );
		}
		// The same records by name, for an older running core copy (and anything delete_all() could not read).
		$ids   = $has_table ? (array) $wpdb->get_col( "SELECT payment_invoice_id FROM {$table}" ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed table name.
		$index = get_option( 'coinsnap_core_inv_index_' . md5( $option_key ) );
		if ( is_array( $index ) ) {
			$ids = array_merge( $ids, array_map( 'strval', array_keys( $index ) ) );
		}
		foreach ( array_unique( array_map( 'strval', $ids ) ) as $invoice_id ) {
			delete_option( 'coinsnap_core_inv_' . md5( $option_key . '|' . $invoice_id ) );
		}
		delete_option( 'coinsnap_core_inv_index_' . md5( $option_key ) );
		delete_option( 'coinsnap_core_inv_legacy_' . md5( $option_key ) );

		foreach ( array( $option_key, 'coinsnapbif_webhook', 'coinsnapbif_db_version', 'coinsnapbif_upgrade_cursor', 'coinsnapbif_webhook_checked', 'coinsnapbif_webhook_check_tries', 'coinsnapbif_log_token' ) as $option ) {
			delete_option( $option );
		}

		// Transients: the plugin's own (coinsnapbif_*, also core's per-plugin ones named after the menu slug
		// coinsnapbif) and core's SECURITY-line counter of this plugin. Core's shared ones stay.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_coinsnapbif_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_coinsnapbif_' ) . '%',
				$wpdb->esc_like( '_transient_coinsnap_core_seclog_' . md5( $option_key ) . '_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_coinsnap_core_seclog_' . md5( $option_key ) . '_' ) . '%'
			)
		);

		if ( $has_table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed table name, uninstall.
		}

		$uploads = wp_upload_dir( null, false );
		$dir     = rtrim( (string) ( $uploads['basedir'] ?? '' ), '/' ) . '/bif-logs';
		if ( '/bif-logs' !== $dir && is_dir( $dir ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $file ) {
				if ( $file->isDir() && ! $file->isLink() ) {
					rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				} else {
					wp_delete_file( $file->getPathname() );
				}
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $coinsnapbif_site ) {
		switch_to_blog( (int) $coinsnapbif_site );
		coinsnapbif_uninstall_site();
		restore_current_blog();
	}
} else {
	coinsnapbif_uninstall_site();
}
