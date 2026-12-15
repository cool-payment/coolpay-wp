<?php
/**
 * Order lookup and locking contract used by the callback handler.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds, locks, and loads orders, and reads their checkout session from CoolPay.
 */
interface CoolPay_WC_Order_Store_Interface {

	/**
	 * The order ID of a merchant_ref, or null for an unknown reference.
	 *
	 * @param string $merchant_ref merchant_ref of the callback.
	 * @return int|null
	 */
	public function find_order_id( $merchant_ref );

	/**
	 * Takes the per-order lock, waiting a few seconds at most.
	 *
	 * @param int $order_id Order ID.
	 * @return bool Whether the lock was taken.
	 */
	public function lock( $order_id );

	/**
	 * Releases the per-order lock.
	 *
	 * @param int $order_id Order ID.
	 */
	public function unlock( $order_id );

	/**
	 * Loads the order fresh from the database (call after lock()).
	 *
	 * @param int $order_id Order ID.
	 * @return CoolPay_WC_Order_Interface|null
	 */
	public function load( $order_id );

	/**
	 * Reads a checkout session with GET /v1/checkout/sessions/{id}, or null when it cannot be read.
	 *
	 * @param string $session_id Session ID.
	 * @return array|null
	 */
	public function fetch_session( $session_id );
}
