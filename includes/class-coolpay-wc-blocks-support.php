<?php
/**
 * Cart and Checkout blocks integration.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers CoolPay as a payment method of the Checkout block. The block posts the order through the Store API,
 * which calls CoolPay_WC_Gateway::process_payment() and follows its redirect to the order-pay page.
 */
final class CoolPay_WC_Blocks_Support extends AbstractPaymentMethodType {

	/**
	 * Payment method name (the gateway ID).
	 *
	 * @var string
	 */
	protected $name = 'coolpay';

	/**
	 * Loads the settings.
	 */
	public function initialize() {
		$settings       = get_option( CoolPay_WC_Settings::OPTION, array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether the method is offered by the block.
	 *
	 * @return bool
	 */
	public function is_active() {
		return 'yes' === $this->get_setting( 'enabled', 'no' );
	}

	/**
	 * The block script.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'coolpay-wc-blocks',
			COOLPAY_WC_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			COOLPAY_WC_VERSION,
			true
		);
		return array( 'coolpay-wc-blocks' );
	}

	/**
	 * Data for the block script (`wc.wcSettings.getSetting( 'coolpay_data' )`).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$gateway  = $gateways['coolpay'] ?? null;
		return array(
			'title'       => $this->get_setting( 'title', __( 'Pay with CoolPay', 'coolpay-for-woocommerce' ) ),
			'description' => $this->get_setting( 'description', __( 'QRIS and Virtual Account', 'coolpay-for-woocommerce' ) ),
			'supports'    => $gateway ? array_values( array_filter( $gateway->supports, array( $gateway, 'supports' ) ) ) : array( 'products' ),
			'configured'  => CoolPay_WC_Settings::is_configured(),
			'currency'    => get_woocommerce_currency(),
			'minAmount'   => CoolPay_WC_Session_Payload::MIN_AMOUNT,
			'maxAmount'   => CoolPay_WC_Session_Payload::MAX_AMOUNT,
		);
	}
}
