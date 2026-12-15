<?php
/**
 * Logger contract.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes one log line. Implementations mask secrets.
 */
interface CoolPay_WC_Logger_Interface {

	/**
	 * Logs a message.
	 *
	 * @param string $level   PSR-3 level: debug, info, notice, warning, error.
	 * @param string $message Message.
	 * @param array  $context Extra data.
	 */
	public function log( $level, $message, array $context = array() );
}
