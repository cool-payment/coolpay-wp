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
	 * The state for CoolPay_WC_Payment_State::decide(): status, paid, paid_reference, amount, currency (the order's
	 * own currency), sessions (every CoolPay checkout session of the order, see CoolPay_WC_Sessions), processed.
	 *
	 * @return array
	 */
	public function get_state();

	/**
	 * Saves the statuses read from CoolPay for some of the order's sessions.
	 *
	 * @param array $statuses Session ID => `open`|`completed`|`expired`.
	 */
	public function update_session_statuses( array $statuses );

	/**
	 * Adds a staff-only note for a verified live payment that was ignored because the store is in test mode,
	 * once per payment reference.
	 *
	 * @param array $event Callback body.
	 * @return bool Whether a note was added.
	 */
	public function note_ignored_live_payment( array $event );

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
