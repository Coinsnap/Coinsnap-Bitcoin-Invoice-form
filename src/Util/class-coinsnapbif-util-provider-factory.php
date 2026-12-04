<?php
/**
 * The payment provider for a form, from coinsnap-core.
 *
 * @package bitcoin-invoice-form
 */

declare(strict_types=1);

namespace CoinsnapBIF\Util;

use CoinsnapCore\Interfaces\PaymentProviderInterface;
use CoinsnapCore\Util\ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the payment provider of a form: the form's provider_override, else the one chosen in the settings.
 */
class CoinsnapBIF_Util_Provider_Factory {

	/**
	 * Provider for a form. Call on plugins_loaded or later, with coinsnapbif_core_ok() true.
	 *
	 * @param int $form_id Form ID (0: the provider chosen in the settings).
	 * @return PaymentProviderInterface Core's Coinsnap or BTCPay provider for this plugin.
	 */
	public static function for_form( int $form_id ): PaymentProviderInterface {
		$override = '';
		if ( $form_id > 0 ) {
			$payment  = get_post_meta( $form_id, '_coinsnapbif_payment', true );
			$override = ( is_array( $payment ) && is_string( $payment['provider_override'] ?? null ) ) ? $payment['provider_override'] : '';
		}
		if ( ! in_array( $override, array( 'coinsnap', 'btcpay' ), true ) ) {
			$override = '';
		}
		return ProviderFactory::create( coinsnapbif_core(), $override );
	}

	/**
	 * Name used by 1.1.x.
	 *
	 * @param int|string $form_id Form ID.
	 * @return PaymentProviderInterface Provider.
	 */
	public static function payment_for_form( $form_id = 0 ): PaymentProviderInterface {
		return self::for_form( (int) $form_id );
	}
}
