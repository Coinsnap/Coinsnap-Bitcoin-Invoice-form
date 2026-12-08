<?php
/**
 * The plugin's coinsnap-core instance, the check that the running core can take payments, and the logger.
 *
 * Only one copy of coinsnap-core runs per site: the newest copy bundled by the active Coinsnap plugins,
 * chosen the first time core is used. Call these functions on plugins_loaded or later only, so that every
 * plugin has registered its copy before the choice is made.
 *
 * @package bitcoin-invoice-form
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'coinsnapbif_core' ) ) {
	/**
	 * The plugin's coinsnap-core configuration, created on the first call.
	 *
	 * The option, webhook record, table, REST namespace, menu slug and BTCPay callback are the names
	 * version 1.1.3 used, so saved settings, the webhook secret and payment rows are read as they are.
	 */
	function coinsnapbif_core(): \CoinsnapCore\PluginInstance {
		static $core = null;
		if ( null === $core ) {
			$core = new \CoinsnapCore\PluginInstance(
				array(
					'plugin_name'              => 'Bitcoin Invoice Form',
					'option_key'               => 'bif_settings',
					'webhook_key'              => 'coinsnapbif_webhook',
					'table_suffix'             => 'coinsnapbif_invoices',
					'source_column'            => 'form_id',
					'rest_namespace'           => 'coinsnapbif/v1',
					'menu_slug'                => 'coinsnapbif',
					'btcpay_callback_endpoint' => 'coinsnapBIF-settings-callback',
					'btcpay_app_name'          => 'CoinsnapBIF',
					'log_dir_name'             => 'bif-logs',
					'log_file_name'            => 'bif.log',
					// The Coinsnap events 1.1.3 registered. Coinsnap has no "Invalid" event (its API refuses
					// unknown events); BTCPay Server gets InvoiceSettled, InvoiceExpired, InvoiceProcessing.
					'webhook_events'           => array( 'Settled', 'Expired', 'Processing' ),
					// What 1.1.3 sends (COINSNAPBIF_REFERRAL_CODE says D85536 but was never used).
					'referral_code'            => 'D2PVBL',
					'text_domain'              => 'coinsnap-bitcoin-invoice-form',
					'plugin_url'               => COINSNAPBIF_PLUGIN_URL,
					'plugin_dir'               => COINSNAPBIF_PLUGIN_DIR,
					'plugin_icon_url'          => '',
					'help_links'               => array(
						array( 'url' => 'https://coinsnap.io/wp-plugins/bitcoin-invoice/', 'label' => 'Documentation' ),
						array( 'url' => 'https://coinsnap.io/en/support/', 'label' => 'Support' ),
						array( 'url' => 'https://app.coinsnap.io', 'label' => 'Coinsnap Dashboard' ),
					),
				)
			);
		}
		return $core;
	}
}

if ( ! function_exists( 'coinsnapbif_core_ok' ) ) {
	/**
	 * Whether the running copy of coinsnap-core can take payments for this plugin.
	 *
	 * The plugin needs core 1.3.0 (webhook registrar, amount records with clean-up). An older copy bundled by
	 * another plugin can still run when that plugin used core before this one was loaded; core then shows
	 * administrators a notice naming that plugin. With such a copy no invoice is created, every webhook is
	 * refused, no webhook is registered and core's admin screens are not shown (core 1.0.0 printed the keys).
	 */
	function coinsnapbif_core_ok(): bool {
		return function_exists( 'coinsnap_core_usable' )
			&& coinsnap_core_usable()
			&& class_exists( '\\CoinsnapCore\\Webhook\\Registrar' )
			&& method_exists( '\\CoinsnapCore\\Webhook\\InvoiceCheck', 'delete_all' );
	}
}

if ( ! function_exists( 'coinsnapbif_logger' ) ) {
	/**
	 * The plugin's log (wp-content/uploads/bif-logs), at the log level saved in the settings.
	 */
	function coinsnapbif_logger(): \CoinsnapCore\Util\Logger {
		$settings = \CoinsnapCore\Admin\SettingsPage::get_settings_for( coinsnapbif_core() );
		return new \CoinsnapCore\Util\Logger( 'bif-logs', 'bif.log', (string) ( $settings['log_level'] ?? 'error' ) );
	}
}
