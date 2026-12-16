<?php
/**
 * A setup problem the shop admin must fix (its message is ready to show).
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thrown before any CoolPay request when the plugin setup is unsafe or incomplete.
 */
class CoolPay_WC_Config_Exception extends RuntimeException {
}
