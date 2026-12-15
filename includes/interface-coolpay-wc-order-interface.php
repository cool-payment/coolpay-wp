<?php
/**
 * Order contract used by the callback handler.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * One order as the payment state machine sees it, and the place where a decision is applied.
 */
interface CoolPay_WC_Order_Interface {

	/**
	 * Order ID.
	 *
	 * @return int
	 */
	public function get_id();

	/**
	 * The state for CoolPay_WC_Payment_State::decide(): status, paid, paid_reference, amount, mode, processed,
	 * session_expires_at (Unix time or null).
	 *
	 * @return array
	 */
	public function get_state();

	/**
	 * The CoolPay checkout session ID stored with the order, or an empty string.
	 *
	 * @return string
	 */
	public function get_session_id();

	/**
	 * Applies a decision of CoolPay_WC_Payment_State::decide() for an event, and records the event key when the
	 * decision says so.
	 *
	 * @param array  $decision Decision.
	 * @param array  $event    Event (callback body or a payment read from the session).
	 * @param string $source   `callback` or `status_check`.
	 */
	public function apply( array $decision, array $event, $source );
}
