<?php
/**
 * Payment service for handling invoice payments.
 *
 * @package bitcoin-invoice-form
 */

declare(strict_types=1);

namespace CoinsnapBIF\Services;

use CoinsnapBIF\Database\Installer;
use CoinsnapBIF\Util\CoinsnapBIF_Util_Provider_Factory;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Rest\WebhookHelper;
use CoinsnapCore\Util\ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Payment service for handling invoice payments.
 */
class CoinsnapBIF_Services_Payment_Service {
	/**
	 * Create a new invoice payment.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $data    Form data.
	 * @return array Response data.
	 */
	public static function create_invoice( int $form_id, array $data ): array {
		global $wpdb;

		try {
			// Validate form exists
			$form = get_post( $form_id );
			$valid_post_types = array( 'coinsnapbif', 'coinsnap_invoice_form' );
                        
                        if ( ! $form || ! in_array( $form->post_type, $valid_post_types, true ) ) {
				return array(
					'success' => false,
					'message' => __( 'Invalid form ID.', 'coinsnap-bitcoin-invoice-form' ),
				);
			}

			// Get form configuration
			$fields = get_post_meta( $form_id, '_coinsnapbif_fields', true );
			$payment_config = get_post_meta( $form_id, '_coinsnapbif_payment', true );
			$email_config = get_post_meta( $form_id, '_coinsnapbif_email', true );

			// Set defaults
			$fields = wp_parse_args( $fields, array() );
			$payment_config = wp_parse_args( $payment_config, array(
				'amount'     => '',
				'currency'   => 'USD',
				'description' => '',
			) );

			// Calculate amount with locale-aware normalization (supports comma or dot decimals)
			$amount = 0.0;
			$raw_amount = '';
			if ( isset( $data['bif_amount'] ) && $data['bif_amount'] !== '' ) {
				$raw_amount = (string) $data['bif_amount'];
			} elseif ( ! empty( $payment_config['amount'] ) ) {
				$raw_amount = (string) $payment_config['amount'];
			}

			$raw_amount = trim( (string) $raw_amount );
			if ( $raw_amount !== '' ) {
				// Detect decimal separator and remove thousands separators safely
				$has_comma = strpos( $raw_amount, ',' ) !== false;
				$has_dot   = strpos( $raw_amount, '.' ) !== false;
				if ( $has_comma && $has_dot ) {
					// Determine which appears last; treat that as decimal
					$last_comma = strrpos( $raw_amount, ',' );
					$last_dot   = strrpos( $raw_amount, '.' );
					if ( $last_comma > $last_dot ) {
						// European style: 1.234,56 → remove dots, replace comma with dot
						$normalized = str_replace( '.', '', $raw_amount );
						$normalized = str_replace( ',', '.', $normalized );
					} else {
						// US style: 1,234.56 → remove commas
						$normalized = str_replace( ',', '', $raw_amount );
					}
				} elseif ( $has_comma && ! $has_dot ) {
					// Only comma present: treat as decimal separator
					$normalized = str_replace( ',', '.', $raw_amount );
				} else {
					// Only dot or neither: remove any stray spaces and commas
					$normalized = str_replace( ',', '', $raw_amount );
				}
				$amount = (float) $normalized;
			}

			if ( $amount <= 0 ) {
				return array(
					'success' => false,
					'message' => __( 'Invalid amount.', 'coinsnap-bitcoin-invoice-form' ),
				);
			}

			// Server-side required field validation for core and enabled+required fields
			$errors = array();
			// Determine recipient value with backward compatibility
			$recipient_val = isset( $data['bif_invoice_recipient'] ) ? trim( (string) $data['bif_invoice_recipient'] ) : '';
			if ( '' === $recipient_val && isset( $data['bif_name'] ) ) {
				$recipient_val = trim( (string) $data['bif_name'] );
			}
			if ( '' === $recipient_val ) {
				$errors[] = __( 'Invoice Recipient is required.', 'coinsnap-bitcoin-invoice-form' );
			}
			$inv_no_val = isset( $data['bif_invoice_number'] ) ? trim( (string) $data['bif_invoice_number'] ) : '';
			if ( '' === $inv_no_val ) {
				$errors[] = __( 'Invoice Number is required.', 'coinsnap-bitcoin-invoice-form' );
			}
			// Validate other fields if they are enabled and marked required in form config
			$maybe_required = array(
				'email' => __( 'Email', 'coinsnap-bitcoin-invoice-form' ),
				'company' => __( 'Company', 'coinsnap-bitcoin-invoice-form' ),
				'description' => __( 'Message', 'coinsnap-bitcoin-invoice-form' ),
			);
			foreach ( $maybe_required as $f => $label ) {
				$enabled_val = $fields[ $f . '_enabled' ] ?? '0';
				$required_val = $fields[ $f . '_required' ] ?? '0';
				$enabled = ( '1' === $enabled_val || 'on' === $enabled_val || true === $enabled_val );
				$required = ( '1' === $required_val || 'on' === $required_val || true === $required_val );
				if ( $enabled && $required ) {
                                    $key = 'bif_' . $f;
                                    $val = isset( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';
                                    if ( '' === $val ) {
					$errors[] = sprintf(
                                            /* translators: 1: Required value */
                                            __( '%s is required', 'coinsnap-bitcoin-invoice-form' ), $label );
                                    } elseif ( 'email' === $f && ! is_email( $val ) ) {
					$errors[] = __( 'Please enter a valid email address.', 'coinsnap-bitcoin-invoice-form' );
                                    }
				}
			}
			if ( ! empty( $errors ) ) {
				return array(
					'success' => false,
					'message' => implode( ' ', $errors ),
				);
			}

			$amount_before_discount = $amount;

			// Apply discount if configured on the form
			$discount_enabled = $fields['discount_enabled'] ?? '0';
			if ( '1' === $discount_enabled || 'on' === $discount_enabled ) {
				$discount_type  = $fields['discount_type'] ?? 'fixed';
				$discount_value = isset( $fields['discount_value'] ) ? floatval( $fields['discount_value'] ) : 0.0;
				if ( $discount_value > 0 ) {
					if ( 'percent' === $discount_type ) {
						$amount = $amount - ( $amount * ( $discount_value / 100 ) );
					} else { // fixed
						$amount = $amount - $discount_value;
					}
					// Ensure amount doesn't go below zero
					if ( $amount < 0 ) {
						$amount = 0;
					}
				}
			}

			// Get currency strictly from form configuration (end user cannot change it)
			if ( ! empty( $payment_config['currency'] ) ) {
				$currency = $payment_config['currency'];
			} else {
				$currency = 'USD'; // Fallback if not configured on form
			}

			// The amount in the unit coinsnap-core takes (cents, whole sats); BTC is invoiced in sats.
			list( $core_amount, $core_currency, $amount ) = self::invoice_amount( (float) $amount, (string) $currency );
			if ( $core_amount <= 0 ) {
				return array(
					'success' => false,
					'message' => __( 'Invalid amount.', 'coinsnap-bitcoin-invoice-form' ),
				);
			}

			// Generate transaction ID
			$transaction_id = 'coinsnapbif_' . time() . '_' . wp_generate_password( 8, false );

			// Prepare invoice data
			$invoice_data = array(
				'transaction_id'  => $transaction_id,
				'wp_version'      => get_bloginfo( 'version' ),
				'plugin_version'  => COINSNAPBIF_VERSION,
				'name'            => sanitize_text_field( ( $data['bif_invoice_recipient'] ?? '' ) !== '' ? $data['bif_invoice_recipient'] : ( $data['bif_name'] ?? '' ) ),
				'email'           => sanitize_email( $data['bif_email'] ?? '' ),
				'company'         => sanitize_text_field( $data['bif_company'] ?? '' ),
				'invoice_number'  => sanitize_text_field( $data['bif_invoice_number'] ?? '' ),
				'description'     => sanitize_textarea_field( $data['bif_description'] ?? '' ),
			);
			// Added to the invoice metadata next to the keys above (form_id and transaction_id stay what the webhook matches on).
			$invoice_data['metadata'] = CoinsnapBIF_Invoice_Metadata::for_payment(
				array(
					'transaction_id' => $transaction_id,
					'invoice_number' => $invoice_data['invoice_number'],
					'form_id'        => $form_id,
					'form_title'     => (string) $form->post_title,
					'item_desc'      => (string) $payment_config['description'],
					'name'           => $invoice_data['name'],
					'email'          => $invoice_data['email'],
					'company'        => $invoice_data['company'],
					'message'        => $invoice_data['description'],
					'discount_total' => max( 0, $amount_before_discount - $amount ),
					'page_url'       => (string) wp_get_referer(),
					'version'        => COINSNAPBIF_VERSION,
					'language'       => function_exists( 'determine_locale' ) ? determine_locale() : get_locale(),
				)
			);

			// The running coinsnap-core must be able to take payments (see coinsnapbif_core_ok()); otherwise no request.
			if ( ! coinsnapbif_core_ok() ) {
				return array(
					'success' => false,
					'message' => __( 'Failed to create payment invoice.', 'coinsnap-bitcoin-invoice-form' ),
				);
			}

			// Create payment provider (the form may override the provider chosen in the settings)
			$payment_provider = CoinsnapBIF_Util_Provider_Factory::for_form( $form_id );
			$provider_name    = ( $payment_provider instanceof \CoinsnapCore\Providers\BTCPayProvider ) ? 'btcpay' : 'coinsnap';

			// Create invoice with payment provider. The keys 1.1.3 sent in metadata are passed as they are
			// (core sends custom metadata over its own keys); core leaves out empty values.
			$refusal        = array();
			$capture        = function ( $response ) use ( &$refusal ) {
				$refusal = self::refusal_of( $response );
			};
			add_action( 'wpbn_coinsnap_response', $capture );
			add_action( 'wpbn_btcpay_response', $capture );
			try {
				$payment_result = $payment_provider->create_invoice(
					$form_id,
					$core_amount,
					$core_currency,
					array(
						'order_id' => $transaction_id,
						'metadata' => array_merge(
							array(
								'form_id'        => $form_id,
								'transaction_id' => $transaction_id,
								'email'          => (string) $invoice_data['email'],
								'name'           => (string) $invoice_data['name'],
								'company'        => (string) $invoice_data['company'],
								'invoice_number' => (string) $invoice_data['invoice_number'],
								'description'    => (string) $invoice_data['description'],
								'wp_version'     => (string) $invoice_data['wp_version'],
								'plugin_version' => (string) $invoice_data['plugin_version'],
							),
							$invoice_data['metadata']
						),
					)
				);
			} finally {
				remove_action( 'wpbn_coinsnap_response', $capture );
				remove_action( 'wpbn_btcpay_response', $capture );
			}

			if ( empty( $payment_result ) || empty( $payment_result['invoice_id'] ) ) {
				// The provider's own reason for the merchant (never shown to the visitor), as 1.1.3 logged it.
				coinsnapbif_logger()->error( 'Invoice creation failed: Invalid response', array(
					'provider'    => $provider_name,
					'form_id'     => $form_id,
					'status_code' => (int) ( $refusal['code'] ?? 0 ),
					'message'     => (string) ( $refusal['message'] ?? '' ),
				) );
				coinsnapbif_logger()->error( 'Failed to create payment invoice', array(
					'form_id' => $form_id,
					'amount'  => $amount,
					'currency' => $currency,
				) );
				return array(
					'success' => false,
					'message' => __( 'Failed to create payment invoice.', 'coinsnap-bitcoin-invoice-form' ),
				);
			}

			// Save transaction to database
			$table_name = Installer::table_name();

			// Get and sanitize user agent
			$user_agent = '';
			if ( isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
				$user_agent = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert via $wpdb is appropriate here to persist transaction data.
			$insert_result = $wpdb->insert(
				$table_name,
				array(
					'form_id'            => $form_id,
					'transaction_id'     => $transaction_id,
					'invoice_number'     => $invoice_data['invoice_number'],
					'customer_name'      => $invoice_data['name'],
					'customer_email'     => $invoice_data['email'],
					'customer_company'   => $invoice_data['company'],
					// As a string with 8 decimals: wpdb's %f keeps only 6, which cut BTC amounts (0.12345678 -> 0.123457).
					'amount'             => number_format( (float) $amount, 8, '.', '' ),
					'currency'           => $currency,
					'description'        => $invoice_data['description'],
					'payment_provider'   => $provider_name,
					'payment_invoice_id' => $payment_result['invoice_id'],
					'payment_url'        => $payment_result['payment_url'] ?? '',
					'payment_status'     => 'unpaid',
					'ip'                 => self::get_client_ip(),
					'user_agent'         => $user_agent,
					'created_at'         => current_time( 'mysql' ),
					'updated_at'         => current_time( 'mysql' ),
				),
				array(
					'%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'
				)
			);

			if ( false === $insert_result ) {
				coinsnapbif_logger()->error( 'Failed to save transaction to database', array(
					'form_id' => $form_id,
					'transaction_id' => $transaction_id,
					'wpdb_error' => $wpdb->last_error,
				) );
				return array(
					'success' => false,
					'message' => __( 'Failed to save transaction.', 'coinsnap-bitcoin-invoice-form' ),
				);
			}

			coinsnapbif_logger()->info( 'Invoice created successfully', array(
				'form_id' => $form_id,
				'transaction_id' => $transaction_id,
				'invoice_id' => $payment_result['invoice_id'],
				'amount' => $amount,
				'currency' => $currency,
			) );

			// Get redirect configuration
			$redirect_config = get_post_meta( $form_id, '_coinsnapbif_redirect', true );
			$redirect_config = wp_parse_args( $redirect_config, array(
				'success_page' => '',
				'error_page'   => '',
				'thank_you_message' => __( 'Thank you! Your payment has been processed successfully.', 'coinsnap-bitcoin-invoice-form' ),
			) );

			return array(
				'success' => true,
				'data'    => array(
					'transaction_id' => $transaction_id,
					'invoice_id'     => $payment_result['invoice_id'],
					'payment_url'    => $payment_result['payment_url'],
					'amount'         => $amount,
					'currency'       => $currency,
					'description'    => $invoice_data['description'],
					'success_page'   => $redirect_config['success_page'],
					'thank_you_message' => $redirect_config['thank_you_message'],
				),
			);

		} catch ( \Throwable $e ) {
			if ( function_exists( 'coinsnapbif_core_ok' ) && coinsnapbif_core_ok() ) {
				coinsnapbif_logger()->error( 'Exception in create_invoice', array(
					'form_id' => $form_id,
					'error'   => get_class( $e ),
				) );
			}
			return array(
				'success' => false,
				'message' => __( 'An error occurred while creating the invoice.', 'coinsnap-bitcoin-invoice-form' ),
			);
		}
	}

	/**
	 * Handle a webhook whose signature was already checked (WebhookHelper::check_request() in the route's
	 * permission callback). Takes only invoiceId from the body; whether it is paid comes from the provider's API
	 * through coinsnap-core (Settled, not marked by hand, created by this plugin, the amount and currency it was
	 * created for). The plugin adds its own check that the invoice carries this row's form and transaction.
	 *
	 * @param string $provider 'coinsnap' or 'btcpay'.
	 * @param string $raw_body Raw request body.
	 * @return int HTTP status to reply with.
	 */
	public static function handle_webhook( string $provider, string $raw_body ): int {
		$data       = json_decode( $raw_body, true );
		$invoice_id = ( is_array( $data ) && is_string( $data['invoiceId'] ?? null ) ) ? $data['invoiceId'] : '';
		if ( '' === $invoice_id ) {
			return 200;
		}
		$claims_paid = in_array( $data['type'] ?? '', array( 'Settled', 'InvoiceSettled' ), true );
		$core        = coinsnapbif_core();

		// The update to coinsnap-core is still writing amount records for open invoices (500 rows per request):
		// without its record core would refuse a real payment. A 503 makes the provider send the webhook again later.
		if ( ! Installer::upgrade_done() ) {
			WebhookHelper::log( $core, 'info', 'retry: update in progress', $invoice_id );
			return 503;
		}

		try {
			$status = self::ask_api( $provider, $invoice_id );
		} catch ( \Throwable $e ) {
			$status = null;
		}
		if ( null === $status || ! empty( $status['retry'] ) ) {
			// Not configured, network error or 5xx: a 503 makes the provider send the webhook again.
			WebhookHelper::log( $core, 'info', 'retry: API unavailable', $invoice_id );
			return 503;
		}
		if ( 'error' === ( $status['status'] ?? '' ) ) {
			WebhookHelper::log( $core, 'info', 'unknown invoice', $invoice_id ); // Coinsnap 400 / BTCPay 404, e.g. a dashboard test webhook.
			return 200;
		}
		$invoice = is_array( $status['metadata'] ?? null ) ? $status['metadata'] : array();

		$row = self::find_row( $provider, $invoice_id, $invoice );
		if ( null === $row ) {
			WebhookHelper::log( $core, 'info', 'not ours', $invoice_id );
			return 200;
		}

		$result = self::apply_invoice( $row, $invoice, ! empty( $status['paid'] ) );
		if ( 'not paid' === $result ) {
			$forged = $claims_paid && 'Marked' !== ( $invoice['additionalStatus'] ?? '' );
			WebhookHelper::log(
				$core,
				$forged ? 'security' : 'info',
				$forged ? 'forged status' : 'status ' . preg_replace( '/[^A-Za-z]/', '', (string) ( $invoice['status'] ?? '?' ) ),
				$invoice_id
			);
		} else {
			WebhookHelper::log( $core, 'info', $result, $invoice_id );
		}
		return 200;
	}

	/**
	 * Ask the provider's API about an invoice through coinsnap-core. Null when the provider is not configured
	 * (the caller treats that like an unreachable API).
	 *
	 * @param string $provider   'coinsnap' or 'btcpay'.
	 * @param string $invoice_id Invoice ID.
	 * @return array|null { paid: bool, status: string, metadata: array (the invoice as the API returned it), retry?: bool }
	 */
	private static function ask_api( string $provider, string $invoice_id ): ?array {
		$core = coinsnapbif_core();
		$s    = SettingsPage::get_settings_for( $core );
		$set  = 'btcpay' === $provider
			? ( '' !== (string) $s['btcpay_host'] && '' !== (string) $s['btcpay_api_key'] && '' !== (string) $s['btcpay_store_id'] )
			: ( '' !== (string) $s['coinsnap_api_key'] && '' !== (string) $s['coinsnap_store_id'] );
		if ( ! $set ) {
			return null;
		}
		return ProviderFactory::create( $core, 'btcpay' === $provider ? 'btcpay' : 'coinsnap' )->check_invoice_status( $invoice_id );
	}

	/**
	 * The transaction this plugin saved for the invoice, if the invoice belongs to it.
	 *
	 * @param string $provider   Provider.
	 * @param string $invoice_id Invoice ID.
	 * @param array  $invoice    Invoice from the API.
	 * @return object|null Row.
	 */
	private static function find_row( string $provider, string $invoice_id, array $invoice ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- payment state must not come from a cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, form_id, transaction_id, amount, currency, payment_provider, payment_invoice_id, payment_status FROM %i WHERE payment_invoice_id = %s AND payment_provider = %s',
				Installer::table_name(),
				$invoice_id,
				$provider
			)
		);
		if ( ! $row ) {
			return null;
		}
		// The invoice must carry the IDs this plugin put in its metadata.
		$meta = is_array( $invoice['metadata'] ?? null ) ? $invoice['metadata'] : array();
		if ( (string) ( $meta['form_id'] ?? '' ) !== (string) $row->form_id ) {
			return null;
		}
		// Invoices created before 1.1.1 have no transaction_id in their metadata.
		if ( isset( $meta['transaction_id'] ) && (string) $meta['transaction_id'] !== (string) $row->transaction_id ) {
			return null;
		}
		return $row;
	}

	/**
	 * Apply the API's answer to a transaction. Paid: core's PaymentTable::mark_paid_once() moves the row from
	 * unpaid (or failed, for a late payment) to paid in one statement, so emails go out once; Expired/Invalid
	 * only ever turn an unpaid transaction into failed.
	 *
	 * @param object $row     Transaction row.
	 * @param array  $invoice Invoice from the API.
	 * @param bool   $paid    Core's answer: the invoice pays what this plugin created it for.
	 * @return string 'paid', 'already processed' or 'not paid'.
	 */
	private static function apply_invoice( $row, array $invoice, bool $paid ): string {
		global $wpdb;
		$table = Installer::table_name();

		if ( $paid ) {
			if ( PaymentTable::mark_paid_once( coinsnapbif_core(), (string) $row->payment_invoice_id ) ) {
				// As before: updated_at in the site's time zone.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- follows the state change.
				$wpdb->update( $table, array( 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
				self::send_payment_notification( (int) $row->id );
				return 'paid';
			}
			return 'already processed';
		}

		if ( in_array( $invoice['status'] ?? '', array( 'Expired', 'Invalid' ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic state change.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET payment_status = 'failed', updated_at = %s WHERE id = %d AND payment_status = 'unpaid'",
					$table,
					current_time( 'mysql' ),
					(int) $row->id
				)
			);
		}
		return 'not paid';
	}

	/**
	 * Public status poll. Returns only whether the invoice is paid; it may ask the
	 * API and record a payment the API confirms, with the same checks as the webhook.
	 *
	 * @param string $invoice_id Invoice ID.
	 * @return array Response data.
	 */
	public static function check_payment_status( string $invoice_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- payment state must not come from a cache.
		$transaction = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT payment_provider, payment_status FROM %i WHERE payment_invoice_id = %s',
				Installer::table_name(),
				$invoice_id
			)
		);
		if ( ! $transaction ) {
			return array(
				'success' => false,
				'message' => __( 'Transaction not found.', 'coinsnap-bitcoin-invoice-form' ),
			);
		}

		$status = (string) $transaction->payment_status;
		// At most one API call per invoice every 10 seconds, however often the page polls;
		// in between the answer is the stored status.
		$throttle = 'coinsnapbif_poll_' . md5( $invoice_id );
		if ( 'unpaid' === $status && false === get_transient( $throttle ) && coinsnapbif_core_ok() && Installer::upgrade_done() ) {
			set_transient( $throttle, 1, 10 );
			$provider = 'btcpay' === $transaction->payment_provider ? 'btcpay' : 'coinsnap';
			try {
				$api = self::ask_api( $provider, $invoice_id );
			} catch ( \Throwable $e ) {
				$api = null;
			}
			if ( null !== $api && empty( $api['retry'] ) && 'error' !== ( $api['status'] ?? '' ) ) {
				$invoice = is_array( $api['metadata'] ?? null ) ? $api['metadata'] : array();
				$row     = self::find_row( $provider, $invoice_id, $invoice );
				if ( $row ) {
					$result = self::apply_invoice( $row, $invoice, ! empty( $api['paid'] ) );
					if ( 'paid' === $result || 'already processed' === $result ) {
						$status = 'paid';
					}
				}
			}
		}

		return array(
			'success' => true,
			'data'    => array(
				'invoice_id' => $invoice_id,
				'paid'       => 'paid' === $status,
				'status'     => 'paid' === $status ? 'paid' : ( 'unpaid' === $status ? 'pending' : $status ),
			),
		);
	}

	/**
	 * The amount and currency to give coinsnap-core, and the amount to record for the form's currency.
	 * Core takes whole cents for currencies, whole sats for SATS, and has no fractional BTC.
	 * - SATS: rounded to whole sats (1.1.3 sent fractions such as 21000.5).
	 * - BTC:  invoiced in SATS, rounded to whole sats (1.1.3 rounded BTC to 2 decimals: 0.12345678 BTC became 0.12).
	 *         The row keeps the form's currency BTC with the invoiced amount (sats / 100 000 000).
	 * - Anything else: cents, as in 1.1.3.
	 *
	 * @param float  $amount   Amount in the form's currency, after the discount.
	 * @param string $currency Form currency.
	 * @return array{0:int,1:string,2:float} [ amount for core, currency for core, amount to record ]
	 */
	public static function invoice_amount( float $amount, string $currency ): array {
		if ( 'SATS' === $currency ) {
			$sats = (int) round( $amount );
			return array( $sats, 'SATS', (float) $sats );
		}
		if ( 'BTC' === $currency ) {
			$sats = (int) round( $amount * 100000000 );
			return array( $sats, 'SATS', $sats / 100000000 );
		}
		$cents = (int) round( $amount * 100 );
		return array( $cents, $currency, $cents / 100 );
	}

	/**
	 * Status and message of a failed create-invoice answer (core passes the raw answer to the
	 * wpbn_coinsnap_response / wpbn_btcpay_response actions). Plain text, at most 200 characters; never the body.
	 *
	 * @param mixed $response wp_remote_request() result.
	 * @return array{code:int,message:string} Empty for a 2xx answer.
	 */
	private static function refusal_of( $response ): array {
		if ( is_wp_error( $response ) ) {
			return array( 'code' => 0, 'message' => mb_substr( sanitize_text_field( $response->get_error_message() ), 0, 200 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return array();
		}
		$b          = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$candidates = is_array( $b ) ? array( $b['message'] ?? null, $b['error'] ?? null, $b['errors'][0]['message'] ?? null, $b[0]['message'] ?? null ) : array();
		$message    = '';
		foreach ( $candidates as $c ) {
			if ( is_string( $c ) && '' !== trim( $c ) ) {
				$message = mb_substr( sanitize_text_field( $c ), 0, 200 );
				break;
			}
		}
		return array( 'code' => $code, 'message' => $message );
	}

	/**
	 * Send payment notification email.
	 *
	 * @param int $row_id Transaction row ID.
	 */
	private static function send_payment_notification( int $row_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read right after the state change.
		$transaction = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				Installer::table_name(),
				$row_id
			)
		);
		$invoice_id = $transaction ? (string) $transaction->payment_invoice_id : '';


		if ( ! $transaction ) {
			return;
		}

		// Get form email configuration (admin and customer in separate metaboxes; support legacy combined storage)
		$admin_defaults = array(
			'admin_email'     => get_option( 'admin_email' ),
			'email_subject'   => __( 'New Invoice Payment Received', 'coinsnap-bitcoin-invoice-form' ),
			'email_template'  => __( 'A new invoice payment has been received:

Invoice Number: {invoice_number}
Customer: {customer_name}
Email: {customer_email}
Amount: {amount} {currency}
Payment Status: {payment_status}

Payment Details:
Transaction ID: {transaction_id}
Payment Provider: {payment_provider}

Description: {description}', 'coinsnap-bitcoin-invoice-form' ),
		);
		$customer_defaults = array(
			'customer_email_enabled' => '1',
			'customer_email_subject' => __( 'Your payment receipt for invoice {invoice_number}', 'coinsnap-bitcoin-invoice-form' ),
			'customer_email_template' => __( "Hello {customer_name},\n\nThank you for your payment. Here are the details of your receipt:\n\nInvoice Number: {invoice_number}\nAmount Paid: {amount} {currency}\nPayment Status: {payment_status}\n\nDescription: {description}\n\nTransaction ID: {transaction_id}\nPayment Provider: {payment_provider}\n\nIf you have any questions, reply to this email.\n\nBest regards,\n{site_name}", 'coinsnap-bitcoin-invoice-form' ),
		);

		$admin_config    = get_post_meta( $transaction->form_id, '_coinsnapbif_email', true );
		$customer_config = get_post_meta( $transaction->form_id, '_coinsnapbif_email_customer', true );

		// Backward compatibility: if customer metabox not saved, fall back to any customer keys stored in admin metabox
		$legacy_customer_subset = array();
		if ( is_array( $admin_config ) ) {
			foreach ( array( 'customer_email_enabled', 'customer_email_subject', 'customer_email_template' ) as $k ) {
				if ( array_key_exists( $k, $admin_config ) ) {
					$legacy_customer_subset[ $k ] = $admin_config[ $k ];
				}
			}
		}

		$admin_config    = wp_parse_args( is_array( $admin_config ) ? $admin_config : array(), $admin_defaults );
		$customer_config = wp_parse_args( is_array( $customer_config ) ? $customer_config : array(), wp_parse_args( $legacy_customer_subset, $customer_defaults ) );

		// Replace placeholders in email template
		$placeholders = array(
			'{invoice_number}'  => $transaction->invoice_number,
			'{customer_name}'   => $transaction->customer_name,
			'{customer_email}'  => $transaction->customer_email,
			// BTC rows hold up to 8 decimals; MySQL may print small values as 4.0e-7.
			'{amount}'          => 'BTC' === (string) $transaction->currency ? number_format( (float) $transaction->amount, 8, '.', '' ) : $transaction->amount,
			'{currency}'        => $transaction->currency,
			'{payment_status}'  => ucfirst( $transaction->payment_status ),
			'{transaction_id}'  => $transaction->transaction_id,
			'{payment_provider}' => ucfirst( $transaction->payment_provider ),
			'{description}'     => $transaction->description,
			'{site_name}'       => get_bloginfo( 'name' ),
		);

		$email_subject = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $admin_config['email_subject'] );
		$email_message = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $admin_config['email_template'] );

		// Send email to admin
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		wp_mail( $admin_config['admin_email'], $email_subject, $email_message, $headers );

		coinsnapbif_logger()->info( 'Payment notification email sent (admin)', array(
			'invoice_id' => $invoice_id,
		) );

		// Optionally send email to customer
		$enabled_raw = isset( $customer_config['customer_email_enabled'] ) ? (string) $customer_config['customer_email_enabled'] : '';
		$send_customer = in_array( strtolower( $enabled_raw ), array( '1', 'on', 'yes', 'true' ), true ) || $enabled_raw === '';
		$customer_email = sanitize_email( (string) $transaction->customer_email );
		if ( $send_customer && ! empty( $customer_email ) && is_email( $customer_email ) ) {
			$customer_subject = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $customer_config['customer_email_subject'] );
			$customer_message = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $customer_config['customer_email_template'] );
			wp_mail( $customer_email, $customer_subject, $customer_message, $headers );
			coinsnapbif_logger()->info( 'Payment notification email sent (customer)', array(
				'invoice_id' => $invoice_id,
			) );
		} else {
			coinsnapbif_logger()->info( 'Customer email not sent', array(
				'invoice_id'      => $invoice_id,
				'enabled_flag'    => $enabled_raw,
				'has_customer_email' => ! empty( $customer_email ),
				'is_valid_email'  => is_email( $customer_email ),
			) );
		}
	}

	/**
	 * Get client IP address.
	 *
	 * @return string Client IP address.
	 */
	private static function get_client_ip(): string {
		$ip_keys = array( 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' );

		foreach ( $ip_keys as $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				// Unslash and sanitize the server variable
				$ip_string = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );

				foreach ( explode( ',', $ip_string ) as $ip ) {
					$ip = trim( $ip );
					if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) !== false ) {
						return $ip;
					}
				}
			}
		}

		// Return sanitized REMOTE_ADDR or fallback
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}

		return '0.0.0.0';
	}
}
