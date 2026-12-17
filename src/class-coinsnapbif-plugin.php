<?php
/**
 * Plugin core bootstrap.
 *
 * @package bitcoin-invoice-form
 */

declare(strict_types=1);

namespace CoinsnapBIF;

use CoinsnapBIF\CPT\CoinsnapBIF_CPT_Invoice_Form_Post_Type as InvoiceFormPostType;
use CoinsnapBIF\Shortcode\CoinsnapBIF_Shortcode_Invoice_Form_Shortcode as InvoiceFormShortcode;
use CoinsnapBIF\Rest\CoinsnapBIF_Rest_Routes as RestRoutes;
use CoinsnapBIF\Util\CoinsnapBIF_Util_Provider_Factory;
use CoinsnapBIF\CoinsnapBIF_Constants;
use CoinsnapCore\Admin\AjaxHandlers;
use CoinsnapCore\Admin\LogsPage;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Admin\TransactionsPage;
use CoinsnapCore\Auth\BTCPayAuthorizer;
use CoinsnapCore\Webhook\Registrar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin bootstrap.
 *
 * Payment provider work (API calls, webhook signatures and registration, the BTCPay connect flow, the settings,
 * transactions and logs screens) comes from coinsnap-core; this class wires it to the plugin's names. The plugin
 * keeps its forms, the public routes, the row insert, the emails and the status poll.
 */
class CoinsnapBIF_Plugin {

	/** Settings option (core's option_key). */
	public const OPTION_KEY = 'bif_settings';

	/** Set once the webhook was checked with core's Registrar on an administrator's first admin page after the update. */
	public const WEBHOOK_CHECKED_OPTION = 'coinsnapbif_webhook_checked';
	public const WEBHOOK_CHECK_TRIES_OPTION = 'coinsnapbif_webhook_check_tries';
	public const WEBHOOK_CHECK_MAX_TRIES    = 3;

	/** Per-user transient with the last "Connect webhook" / settings-save result per provider. */
	public const RESULTS_TRANSIENT = 'coinsnapbif_webhook_results_';

	/** The plugin's admin pages, opened by core's screens. */
	public const PAGES = array( 'coinsnapbif-transactions', 'coinsnapbif-settings', 'coinsnapbif-logs' );

	/**
	 * Singleton instance.
	 *
	 * @var CoinsnapBIF_Plugin|null
	 */
	private static $instance;

	/**
	 * Get singleton instance.
	 *
	 * @return CoinsnapBIF_Plugin
	 */
	public static function instance(): CoinsnapBIF_Plugin {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Form being edited (admin screens), for the provider override. */
	public $post_id = 0;

	/**
	 * Register hooks on load (plugins_loaded).
	 */
	public function boot(): void {
		add_action( 'init', array( InvoiceFormPostType::class, 'register' ) );
		add_action( 'init', array( InvoiceFormShortcode::class, 'register' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend' ) );
		add_filter( 'coinsnap_core_transaction_sources', array( $this, 'transaction_sources' ), 10, 2 );
		add_filter( 'coinsnap_core_transaction_source_label', array( $this, 'transaction_source_label' ), 10, 3 );

		if ( coinsnapbif_core_ok() ) {
			// BTCPay "Generate API key": callback at ?coinsnapBIF-settings-callback, one-time state, key checked
			// with BTCPay, webhook connected by core at the end.
			BTCPayAuthorizer::register_callback( coinsnapbif_core() );
			// Saving credentials (options.php checks capability and nonce) connects the webhook.
			add_action( 'add_option_' . self::OPTION_KEY, array( $this, 'credentialsAdded' ), 10, 2 );
			add_action( 'update_option_' . self::OPTION_KEY, array( $this, 'credentialsChanged' ), 10, 2 );
		}

		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
			add_action( 'admin_init', array( $this, 'admin_init' ) );
			add_action( 'admin_notices', array( $this, 'coinsnapbif_notice' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
			add_action( 'wp_ajax_coinsnapbif_btcpay_apiurl_handler', array( $this, 'btcpayApiUrlHandler' ) );
			add_action( 'wp_ajax_coinsnapbif_connection_handler', array( $this, 'coinsnapConnectionHandler' ) );
			add_action( 'wp_ajax_coinsnapbif_reregister_webhook', array( $this, 'reregisterWebhookAjax' ) );
			add_action( 'admin_post_coinsnapbif_register_webhook', array( $this, 'registerWebhookAction' ) );
		}
	}

	/**
	 * Settings registration (core's sanitize: empty key keeps the stored key, a BTCPay key is checked with
	 * BTCPay, a new BTCPay server drops the key) and the one-time webhook check after the update.
	 */
	public function admin_init(): void {
		if ( ! coinsnapbif_core_ok() ) {
			return;
		}
		SettingsPage::register_for( coinsnapbif_core() );
		$this->check_webhook_once();
	}

	/**
	 * Once after the update to coinsnap-core, on an administrator's admin page (not AJAX, not admin-post):
	 * core's Registrar lists the provider's webhooks and keeps ours when the saved record names it (no write;
	 * a record from before 1.1.1 is tied to its store), or connects it when the provider has none of ours.
	 * Never on a visitor's request; only for a user with manage_options; never forced, so it writes at the provider
	 * only what Registrar::ensure() itself decides. Done for good once ensure() succeeded or after three failed attempts; after a failure core's
	 * back-off allows the next try at most every 5 minutes (guide 6.15: no registration on every page view).
	 *
	 * @return array|null Registrar::ensure() result, or null when nothing was checked.
	 */
	public function check_webhook_once(): ?array {
		global $pagenow;
		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow || ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		if ( get_option( self::WEBHOOK_CHECKED_OPTION ) || ! SettingsPage::is_configured( coinsnapbif_core() ) ) {
			return null;
		}
		// During core's back-off ensure() asks the provider nothing; only real attempts are counted.
		$waiting = false !== get_transient( Registrar::backoff_key( coinsnapbif_core() ) );
		$result  = Registrar::ensure( coinsnapbif_core() );
		if ( ! empty( $result['ok'] ) ) {
			update_option( self::WEBHOOK_CHECKED_OPTION, '1', false );
			delete_option( self::WEBHOOK_CHECK_TRIES_OPTION );
		} elseif ( ! $waiting ) {
			// A provider that keeps refusing must not slow the admin down for ever: after three real attempts
			// the automatic check stops. The "Connect webhook" notice with the reason stays.
			$tries = (int) get_option( self::WEBHOOK_CHECK_TRIES_OPTION, 0 ) + 1;
			if ( $tries >= self::WEBHOOK_CHECK_MAX_TRIES ) {
				update_option( self::WEBHOOK_CHECKED_OPTION, '1', false );
				delete_option( self::WEBHOOK_CHECK_TRIES_OPTION );
			} else {
				update_option( self::WEBHOOK_CHECK_TRIES_OPTION, $tries, false );
			}
		}
		return $result;
	}

	/**
	 * Admin notices on the plugin's pages and form screens; the "core too old" notice on every admin page.
	 */
	public function coinsnapbif_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! coinsnapbif_core_ok() ) {
			$running = function_exists( 'coinsnap_core_active' ) ? (string) coinsnap_core_active()['version'] : '';
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: version of the Coinsnap payment library that runs on the site */
					__( 'Bitcoin Invoice Form takes no payments: the Coinsnap payment library running on this site (version %s) is too old. Another Coinsnap plugin loaded it first; update that plugin (see the notice naming it) or deactivate it.', 'coinsnap-bitcoin-invoice-form' ),
					'' !== $running ? $running : '?'
				)
			);
			echo '</p></div>';
			return;
		}

		$this->post_id = ( filter_input( INPUT_GET, 'post', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ? (int) filter_input( INPUT_GET, 'post', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : 0;
		$post_type     = ( filter_input( INPUT_GET, 'post_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ? filter_input( INPUT_GET, 'post_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) :
			( ( $this->post_id > 0 ) ? get_post_type( $this->post_id ) : '' );
		$page          = ( filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ? filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';

		if ( stripos( (string) $page, 'coinsnapbif' ) === false && stripos( (string) $post_type, 'coinsnapbif' ) === false ) {
			return;
		}

		$coinsnap_url      = $this->getApiUrl();
		$coinsnap_api_key  = $this->getApiKey();
		$coinsnap_store_id = $this->getStoreId();

		if ( empty( $coinsnap_url ) ) {
			echo '<div class="notice notice-error"><p>';
			esc_html_e( 'Bitcoin Invoice Form: Server URL is not set', 'coinsnap-bitcoin-invoice-form' );
			echo '</p></div>';
		}
		if ( empty( $coinsnap_store_id ) ) {
			echo '<div class="notice notice-error"><p>';
			esc_html_e( 'Bitcoin Invoice Form: Store ID is not set', 'coinsnap-bitcoin-invoice-form' );
			echo '</p></div>';
		}
		if ( empty( $coinsnap_api_key ) ) {
			echo '<div class="notice notice-error"><p>';
			esc_html_e( 'Bitcoin Invoice Form: API Key is not set', 'coinsnap-bitcoin-invoice-form' );
			echo '</p></div>';
		}

		// No API call and no webhook change here: the connection check runs through the AJAX handler,
		// the webhook is connected by an admin action.
		$provider = $this->getPaymentProvider();
		if ( ! empty( $coinsnap_url ) && ! empty( $coinsnap_api_key ) && ! empty( $coinsnap_store_id ) && ! self::webhook_connected( $provider ) ) {
			$url    = wp_nonce_url( admin_url( 'admin-post.php?action=coinsnapbif_register_webhook' ), 'coinsnapbif_register_webhook' );
			$reason = Registrar::last_error( coinsnapbif_core() );
			printf(
				'<div class="notice notice-warning"><p>%s <a class="button" href="%s">%s</a></p>%s</div>',
				esc_html__( 'Bitcoin Invoice Form: payments are not confirmed by webhook until the webhook is connected.', 'coinsnap-bitcoin-invoice-form' ),
				esc_url( $url ),
				esc_html__( 'Connect webhook', 'coinsnap-bitcoin-invoice-form' ),
				'' === $reason ? '' : '<p>' . esc_html(
					sprintf(
						/* translators: %s: reason given by the payment provider */
						__( 'The payment provider refused the webhook: %s', 'coinsnap-bitcoin-invoice-form' ),
						$reason
					)
				) . '</p>'
			);
		}
		$webhook_result = filter_input( INPUT_GET, 'coinsnapbif_webhook', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( 'ok' === $webhook_result || 'failed' === $webhook_result ) {
			echo '<div class="notice notice-' . ( 'ok' === $webhook_result ? 'success' : 'error' ) . '"><p>';
			echo ( 'ok' === $webhook_result )
				? esc_html__( 'Bitcoin Invoice Form: webhook connected.', 'coinsnap-bitcoin-invoice-form' )
				: esc_html__( 'Bitcoin Invoice Form: unable to connect the webhook. Check the connection settings.', 'coinsnap-bitcoin-invoice-form' );
			echo '</p>';
			// One line per provider (forms may override the provider, so both can be connected).
			$results = get_transient( self::RESULTS_TRANSIENT . get_current_user_id() );
			delete_transient( self::RESULTS_TRANSIENT . get_current_user_id() );
			foreach ( is_array( $results ) ? $results : array() as $provider => $result ) {
				echo '<p>' . esc_html(
					( 'btcpay' === $provider ? 'BTCPay Server' : 'Coinsnap' ) . ': '
					. ( ! empty( $result['ok'] ) ? __( 'webhook connected', 'coinsnap-bitcoin-invoice-form' ) : __( 'not connected', 'coinsnap-bitcoin-invoice-form' ) . ( '' !== (string) ( $result['reason'] ?? '' ) ? ' (' . (string) $result['reason'] . ')' : '' ) )
				) . '</p>';
			}
			echo '</div>';
		}
	}

	/** Admin action "Connect webhook": capability and nonce before any API call (6.5). */
	public function registerWebhookAction() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'coinsnap-bitcoin-invoice-form' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'coinsnapbif_register_webhook' );
		$ok = coinsnapbif_core_ok();
		if ( $ok ) {
			// The chosen provider, then the other one if it is configured too (forms may override the provider).
			$results = self::connect_webhooks( self::configured_providers() );
			foreach ( $results as $result ) {
				$ok = ! empty( $result['ok'] ) && $ok;
			}
			set_transient( self::RESULTS_TRANSIENT . get_current_user_id(), $results, 5 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( add_query_arg( 'coinsnapbif_webhook', $ok ? 'ok' : 'failed', admin_url( 'admin.php?page=coinsnapbif-settings' ) ) );
		exit;
	}

	/**
	 * Core's "Re-register Webhook" button (settings page, debug log level): forced, a new webhook and secret.
	 */
	public function reregisterWebhookAjax() {
		$nonce = filter_input( INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( (string) $nonce, 'coinsnap-ajax-nonce' ) ) {
			wp_die( 'Unauthorized!', '', array( 'response' => 403 ) );
		}
		if ( ! coinsnapbif_core_ok() ) {
			wp_send_json_error( __( 'The Coinsnap payment library on this site is too old.', 'coinsnap-bitcoin-invoice-form' ) );
		}
		$core   = coinsnapbif_core();
		$result = Registrar::ensure( $core, true );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( (string) $result['reason'] );
		}
		$record   = get_option( $core->webhook_key(), array() );
		$provider = self::chosen_provider();
		wp_send_json_success(
			array(
				'message' => __( 'Webhook registered', 'coinsnap-bitcoin-invoice-form' ),
				'id'      => (string) ( $record[ $provider ]['id'] ?? '' ),
			)
		);
	}

	/**
	 * First save of the settings.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Saved value.
	 */
	public function credentialsAdded( $option, $value ) {
		$this->credentialsChanged( array(), $value );
	}

	/**
	 * Settings saved through options.php: connect the webhook of every provider whose connection settings changed.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public function credentialsChanged( $old, $new ) {
		if ( ! current_user_can( 'manage_options' ) || ! coinsnapbif_core_ok() ) {
			return;
		}
		$keys = array(
			'coinsnap' => array( 'coinsnap_store_id', 'coinsnap_api_key', 'coinsnap_api_base' ),
			'btcpay'   => array( 'btcpay_host', 'btcpay_store_id', 'btcpay_api_key' ),
		);
		$old      = (array) $old;
		$new      = (array) $new;
		$switched = (string) ( $old['payment_provider'] ?? '' ) !== (string) ( $new['payment_provider'] ?? '' );
		$connect  = array();
		foreach ( $keys as $provider => $fields ) {
			$changed = $switched && $provider === self::chosen_provider();
			foreach ( $fields as $k ) {
				if ( (string) ( $old[ $k ] ?? '' ) !== (string) ( $new[ $k ] ?? '' ) ) {
					$changed = true;
					break;
				}
			}
			if ( $changed ) {
				$connect[] = $provider;
			}
		}
		$connect = array_values( array_intersect( self::configured_providers(), $connect ) ); // the chosen provider first
		if ( $connect ) {
			set_transient( self::RESULTS_TRANSIENT . get_current_user_id(), self::connect_webhooks( $connect ), 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Connect several providers' webhooks, each with core's Registrar (not forced). Core keeps one 5-minute back-off
	 * per plugin; a refusal of the first provider must not stop the second, so the back-off is lifted for the second
	 * call and the first provider's back-off is put back afterwards.
	 *
	 * @param string[] $providers Providers, the chosen one first.
	 * @return array provider => Registrar::ensure() result.
	 */
	public static function connect_webhooks( array $providers ): array {
		$key     = Registrar::backoff_key( coinsnapbif_core() );
		$results = array();
		$kept    = false;
		foreach ( array_values( $providers ) as $i => $provider ) {
			if ( $i > 0 && false === $kept ) {
				$kept = get_transient( $key );
				delete_transient( $key );
			}
			$results[ $provider ] = self::connect_webhook( $provider );
		}
		if ( false !== $kept ) {
			set_transient( $key, $kept, Registrar::BACKOFF_SECONDS );
		}
		return $results;
	}

	/** 'coinsnap' or 'btcpay', as chosen in the settings. */
	public static function chosen_provider(): string {
		return 'btcpay' === ( SettingsPage::get_settings_for( coinsnapbif_core() )['payment_provider'] ?? '' ) ? 'btcpay' : 'coinsnap';
	}

	/** Providers with URL, store and key set: the chosen one first. */
	public static function configured_providers(): array {
		$s   = SettingsPage::get_settings_for( coinsnapbif_core() );
		$out = array();
		foreach ( array( self::chosen_provider(), 'coinsnap' === self::chosen_provider() ? 'btcpay' : 'coinsnap' ) as $provider ) {
			$set = 'btcpay' === $provider
				? ( '' !== (string) $s['btcpay_host'] && '' !== (string) $s['btcpay_api_key'] && '' !== (string) $s['btcpay_store_id'] )
				: ( '' !== (string) $s['coinsnap_api_key'] && '' !== (string) $s['coinsnap_store_id'] );
			if ( $set ) {
				$out[] = $provider;
			}
		}
		return $out;
	}

	/**
	 * Run $callback with core reading $provider as the chosen provider. Core's Registrar connects the provider
	 * chosen in the settings; forms may override it, so the other configured provider is connected this way.
	 *
	 * @param string   $provider 'coinsnap' or 'btcpay'.
	 * @param callable $callback Work.
	 * @return mixed What $callback returns.
	 */
	private static function as_provider( string $provider, callable $callback ) {
		if ( $provider === self::chosen_provider() ) {
			return $callback();
		}
		$flip = function ( $value ) use ( $provider ) {
			if ( is_array( $value ) ) {
				$value['payment_provider'] = $provider;
			}
			return $value;
		};
		add_filter( 'option_' . self::OPTION_KEY, $flip, PHP_INT_MAX );
		try {
			return $callback();
		} finally {
			remove_filter( 'option_' . self::OPTION_KEY, $flip, PHP_INT_MAX );
		}
	}

	/**
	 * Connect a provider's webhook with core's Registrar (not forced). Callers check capability and nonce.
	 *
	 * @param string $provider 'coinsnap' or 'btcpay'.
	 * @return array Registrar::ensure() result.
	 */
	public static function connect_webhook( string $provider ): array {
		return self::as_provider(
			$provider,
			function () {
				return Registrar::ensure( coinsnapbif_core() );
			}
		);
	}

	/**
	 * Whether a provider has a webhook secret saved for the store in the settings.
	 *
	 * @param string $provider 'coinsnap' or 'btcpay'.
	 */
	public static function webhook_connected( string $provider ): bool {
		return (bool) self::as_provider(
			$provider,
			function () {
				return Registrar::is_connected( coinsnapbif_core() );
			}
		);
	}

	/** AJAX: BTCPay "Generate API key". Capability, then core checks the nonce and hands out a one-time state. */
	public function btcpayApiUrlHandler() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized!', '', array( 'response' => 403 ) );
		}
		if ( ! coinsnapbif_core_ok() ) {
			wp_send_json_error( 'The Coinsnap payment library on this site is too old.' );
		}
		AjaxHandlers::handle_btcpay_url( coinsnapbif_core() );
	}

	/**
	 * AJAX: connection status (settings page badge, form edit screen). Capability and nonce first.
	 * The form edit screen passes the form, whose provider override is used.
	 */
	public function coinsnapConnectionHandler() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized!', '', array( 'response' => 403 ) );
		}
		$_nonce = filter_input( INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! wp_verify_nonce( (string) $_nonce, 'coinsnap-ajax-nonce' ) ) {
			wp_die( 'Unauthorized!', '', array( 'response' => 401 ) );
		}
		if ( ! coinsnapbif_core_ok() ) {
			$this->sendJsonResponse(
				array(
					'result'  => false,
					'message' => __( 'Bitcoin Invoice Form: the Coinsnap payment library on this site is too old; no payments are taken.', 'coinsnap-bitcoin-invoice-form' ),
				)
			);
		}

		$this->post_id     = (int) filter_input( INPUT_POST, 'apiPost', FILTER_VALIDATE_INT );
		$coinsnap_url      = $this->getApiUrl();
		$coinsnap_api_key  = $this->getApiKey();
		$coinsnap_store_id = $this->getStoreId();
		$coinsnap_provider = ( $this->getPaymentProvider() === 'btcpay' ) ? 'BTCPay server' : 'Coinsnap';

		if ( empty( $coinsnap_url ) ) {
			$this->sendJsonResponse( array( 'result' => false, 'message' => __( 'Bitcoin Invoice Form: Server URL is not set', 'coinsnap-bitcoin-invoice-form' ) ) );
		}
		if ( empty( $coinsnap_store_id ) ) {
			$this->sendJsonResponse( array( 'result' => false, 'message' => __( 'Bitcoin Invoice Form: Store ID is not set', 'coinsnap-bitcoin-invoice-form' ) ) );
		}
		if ( empty( $coinsnap_api_key ) ) {
			$this->sendJsonResponse( array( 'result' => false, 'message' => __( 'Bitcoin Invoice Form: API Key is not set', 'coinsnap-bitcoin-invoice-form' ) ) );
		}

		try {
			$store = CoinsnapBIF_Util_Provider_Factory::for_form( $this->post_id )->get_store();
			if ( isset( $store['code'] ) && 200 === $store['code'] ) {
				// Report only; the webhook is connected by an admin action, not on page views.
				$connected     = self::webhook_connected( $this->getPaymentProvider() );
				$webhook_error = $connected ? '' : Registrar::last_error( coinsnapbif_core() );
				$this->sendJsonResponse(
					array(
						'result'  => $connected,
						'message' => __( 'Bitcoin Invoice Form: Connection to server is established.', 'coinsnap-bitcoin-invoice-form' ) . ' ' . esc_html( $coinsnap_provider ) . '<br/>'
							. ( $connected ? esc_html__( 'Webhook: connected', 'coinsnap-bitcoin-invoice-form' ) : esc_html__( 'Webhook: not connected', 'coinsnap-bitcoin-invoice-form' ) )
							. ( '' !== $webhook_error ? ' (' . esc_html( $webhook_error ) . ')' : '' ),
					)
				);
			}
			$this->sendJsonResponse(
				array(
					'result'  => false,
					'message' => __( 'Coinsnap Bitcoin Invoice Form: Store is not available - error ', 'coinsnap-bitcoin-invoice-form' ) . (int) ( $store['code'] ?? 0 ),
				)
			);
		} catch ( \Throwable $e ) {
			$this->sendJsonResponse(
				array(
					'result'  => false,
					'message' => __( 'Bitcoin Invoice Form: API connection is not established', 'coinsnap-bitcoin-invoice-form' ),
				)
			);
		}
	}

	/**
	 * Print a JSON answer and end the AJAX request.
	 *
	 * @param array $response Answer.
	 */
	public function sendJsonResponse( array $response ): void {
		echo wp_json_encode( $response );
		exit();
	}

	/** The provider of the form being edited, else the one chosen in the settings. */
	private function getPaymentProvider() {
		if ( $this->post_id > 0 ) {
			$payment  = get_post_meta( $this->post_id, '_coinsnapbif_payment', true );
			$override = ( is_array( $payment ) && ! empty( $payment['provider_override'] ) ) ? $payment['provider_override'] : '';
			if ( in_array( $override, array( 'coinsnap', 'btcpay' ), true ) ) {
				return $override;
			}
		}
		return self::chosen_provider();
	}

	private function getApiKey() {
		$s = SettingsPage::get_settings_for( coinsnapbif_core() );
		return ( $this->getPaymentProvider() === 'btcpay' ) ? $s['btcpay_api_key'] : $s['coinsnap_api_key'];
	}

	private function getStoreId() {
		$s = SettingsPage::get_settings_for( coinsnapbif_core() );
		return ( $this->getPaymentProvider() === 'btcpay' ) ? $s['btcpay_store_id'] : $s['coinsnap_store_id'];
	}

	public function getApiUrl() {
		$s = SettingsPage::get_settings_for( coinsnapbif_core() );
		return ( $this->getPaymentProvider() === 'btcpay' ) ? $s['btcpay_host'] : COINSNAP_SERVER_URL;
	}

	/**
	 * Register admin menus and submenus: the slugs of 1.1.3, opened by core's screens.
	 */
	public function register_admin_menu(): void {
		// Menu icon, source in assets/images/menu-icon.svg. WordPress recolours a menu icon by rewriting
		// double-quoted fill attributes only, so the outline sits in a mask and the painted rect takes the colour.
		$menu_icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCIgdmlld0JveD0iMCAwIDI0IDI0Ij48bWFzayBpZD0ibSI+PGcgZmlsbD0nbm9uZScgc3Ryb2tlPScjZmZmJyBzdHJva2Utd2lkdGg9JzEuOScgc3Ryb2tlLWxpbmVjYXA9J3JvdW5kJyBzdHJva2UtbGluZWpvaW49J3JvdW5kJz48cGF0aCBkPSJNNiAzaDEydjE4bC0zLTItMyAyLTMtMi0zIDJ6TTkgN2g2TTkgMTFoNk05IDE1aDQiLz48L2c+PC9tYXNrPjxyZWN0IHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCIgZmlsbD0iI2E3YWFhZCIgbWFzaz0idXJsKCNtKSIvPjwvc3ZnPg==';
		add_menu_page(
			__( 'Coinsnap Invoice', 'coinsnap-bitcoin-invoice-form' ),
			__( 'Coinsnap Invoice', 'coinsnap-bitcoin-invoice-form' ),
			'manage_options',
			'coinsnapbif-transactions',
			array( $this, 'render_transactions_page' ),
			$menu_icon,
			100.03 // One block for all Coinsnap plugins: Paywall .01, Donation .02, Invoice Form .03, Crowdfunding .04, Booking Form .05, Pay-per-comment .06, Voting .07.
		);
		add_submenu_page(
			'coinsnapbif-transactions',
			__( 'Transactions', 'coinsnap-bitcoin-invoice-form' ),
			__( 'Transactions', 'coinsnap-bitcoin-invoice-form' ),
			'manage_options',
			'coinsnapbif-transactions',
			array( $this, 'render_transactions_page' )
		);
		add_submenu_page(
			'coinsnapbif-transactions',
			__( 'Settings', 'coinsnap-bitcoin-invoice-form' ),
			__( 'Settings', 'coinsnap-bitcoin-invoice-form' ),
			'manage_options',
			'coinsnapbif-settings',
			array( $this, 'render_settings_page' )
		);
		add_submenu_page(
			'coinsnapbif-transactions',
			__( 'Logs', 'coinsnap-bitcoin-invoice-form' ),
			__( 'Logs', 'coinsnap-bitcoin-invoice-form' ),
			'manage_options',
			'coinsnapbif-logs',
			array( $this, 'render_logs_page' )
		);
	}

	/** Core's transactions page (rows of {prefix}coinsnapbif_invoices, sources = forms). */
	public function render_transactions_page(): void {
		if ( $this->render_core_unavailable() ) {
			return;
		}
		TransactionsPage::render_page_for( coinsnapbif_core() );
	}

	/** Core's settings page (option bif_settings). */
	public function render_settings_page(): void {
		if ( $this->render_core_unavailable() ) {
			return;
		}
		// The theme select of core's page has no use in this plugin (each form has its own look).
		echo '<style>.csc-settings-page .csc-field-row:has(select[name="bif_settings[theme]"]){display:none}</style>';
		SettingsPage::render_page_for( coinsnapbif_core() );
	}

	/** Core's logs page (wp-content/uploads/bif-logs). */
	public function render_logs_page(): void {
		if ( $this->render_core_unavailable() ) {
			return;
		}
		LogsPage::render_page_for( coinsnapbif_core(), coinsnapbif_logger() );
	}

	/**
	 * With a core copy that cannot take payments, its screens are not shown (core 1.0.0 printed the keys).
	 *
	 * @return bool True when the page was answered with the notice instead.
	 */
	private function render_core_unavailable(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'coinsnap-bitcoin-invoice-form' ), 403 );
		}
		if ( coinsnapbif_core_ok() ) {
			return false;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Bitcoin Invoice Forms', 'coinsnap-bitcoin-invoice-form' ) . '</h1><p>'
			. esc_html__( 'This page needs a newer Coinsnap payment library than the one running on this site. See the notice above.', 'coinsnap-bitcoin-invoice-form' )
			. '</p></div>';
		return true;
	}

	/**
	 * Forms as sources on core's transactions page (only for this plugin's instance).
	 *
	 * @param array $sources  Sources so far.
	 * @param mixed $instance Core's plugin instance the page is for.
	 * @return array
	 */
	public function transaction_sources( $sources, $instance = null ) {
		if ( ! $instance instanceof \CoinsnapCore\PluginInstance || self::OPTION_KEY !== $instance->option_key() ) {
			return $sources;
		}
		$sources = is_array( $sources ) ? $sources : array();
		$forms   = get_posts(
			array(
				'post_type'      => array( CoinsnapBIF_Constants::CPT_INVOICE_FORM, 'coinsnap_invoice_form' ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		foreach ( $forms as $form ) {
			$sources[] = array(
				'id'    => (int) $form->ID,
				'title' => '' !== $form->post_title ? $form->post_title : '#' . $form->ID,
			);
		}
		return $sources;
	}

	/**
	 * A form's title as the source label on core's transactions page (only for this plugin's instance).
	 *
	 * @param string $label     Label so far.
	 * @param mixed  $source_id Form ID.
	 * @param mixed  $instance  Core's plugin instance the page is for.
	 * @return string
	 */
	public function transaction_source_label( $label, $source_id, $instance = null ) {
		if ( ! $instance instanceof \CoinsnapCore\PluginInstance || self::OPTION_KEY !== $instance->option_key() ) {
			return $label;
		}
		$form = get_post( (int) $source_id );
		return ( $form && '' !== $form->post_title ) ? $form->post_title : $label;
	}

	/**
	 * Register REST API routes.
	 */
	public function register_rest_routes(): void {
		RestRoutes::register();
	}

	/**
	 * Enqueue frontend assets.
	 */
	public function enqueue_frontend(): void {
		global $post;

		if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'coinsnap_invoice_form' ) ) {
			wp_register_style( 'coinsnapbif-frontend', COINSNAPBIF_PLUGIN_URL . 'assets/css/frontend.css', array(), COINSNAPBIF_VERSION );
			wp_register_script( 'coinsnapbif-frontend', COINSNAPBIF_PLUGIN_URL . 'assets/js/frontend.js', array( 'jquery' ), COINSNAPBIF_VERSION, true );

			wp_localize_script(
				'coinsnapbif-frontend',
				'CoinsnapBIF',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'restUrl' => esc_url_raw( get_rest_url( null, CoinsnapBIF_Constants::REST_NAMESPACE . '/' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
				)
			);

			wp_enqueue_style( 'coinsnapbif-frontend' );
			wp_enqueue_script( 'coinsnapbif-frontend' );
		}
	}

	/**
	 * Enqueue admin assets: core's style and script (from the running core copy) on the three plugin pages,
	 * the plugin's own on the form screens.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue_admin( string $hook ): void {
		$this->post_id = ( filter_input( INPUT_GET, 'post', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ? (int) filter_input( INPUT_GET, 'post', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : 0;
		$post_type     = ( filter_input( INPUT_GET, 'post_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ? filter_input( INPUT_GET, 'post_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) :
			( ( $this->post_id > 0 ) ? get_post_type( $this->post_id ) : '' );
		$page          = ( filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) ? filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';

		if ( in_array( $page, self::PAGES, true ) ) {
			if ( ! coinsnapbif_core_ok() ) {
				return;
			}
			$active = coinsnap_core_active();
			wp_enqueue_style( 'coinsnap-core-admin', $active['url'] . 'assets/css/admin.css', array(), $active['version'] );
			wp_enqueue_script( 'coinsnap-core-admin', $active['url'] . 'assets/js/admin.js', array( 'jquery' ), $active['version'], true );
			wp_localize_script(
				'coinsnap-core-admin',
				'CoinsnapCoreAdmin',
				array(
					'ajax_url'          => admin_url( 'admin-ajax.php' ),
					'nonce'             => wp_create_nonce( 'coinsnap-ajax-nonce' ),
					'option_key'        => self::OPTION_KEY,
					'connection_action' => 'coinsnapbif_connection_handler',
					'btcpay_action'     => 'coinsnapbif_btcpay_apiurl_handler',
					'webhook_action'    => 'coinsnapbif_reregister_webhook',
					'post'              => 0,
				)
			);
			return;
		}

		if ( stripos( (string) $post_type, 'coinsnapbif' ) !== false ) {
			wp_register_style( 'coinsnapbif-admin', COINSNAPBIF_PLUGIN_URL . 'assets/css/admin.css', array(), COINSNAPBIF_VERSION );
			wp_register_script( 'coinsnapbif-admin', COINSNAPBIF_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), COINSNAPBIF_VERSION, true );
			wp_localize_script(
				'coinsnapbif-admin',
				'coinsnapbif_ajax',
				array(
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'coinsnap-ajax-nonce' ),
					'post'     => $this->post_id,
				)
			);
			wp_enqueue_style( 'coinsnapbif-admin' );
			wp_enqueue_script( 'coinsnapbif-admin' );
		}
	}
}
