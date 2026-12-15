<?php
/**
 * Exception with a message for the customer.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * A payment could not start; the message is safe to show to the customer.
 */
class CoolPay_WC_Payment_Exception extends Exception {
}
