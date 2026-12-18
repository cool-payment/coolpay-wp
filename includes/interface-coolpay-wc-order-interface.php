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
	 * The state for CoolPay_WC_Payment_State::decide() (see there): only the order's own CoolPay data counts.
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
	 * Stores a new checkout session as the order's current session and adds it to the session list (called under the
	 * order lock, on a freshly loaded order).
	 *
	 * @param array $session `id`, `mode`, `amount`, `expires_at`, `attempt`.
	 * @param array $details `token`, `hash`, `merchant_ref`.
	 */
	public function record_session( array $session, array $details );

	/**
	 * Adds a staff-only note for a verified live payment that was not applied to this order, once per payment
	 * reference. The status is not changed, and the order is not cancelled automatically afterwards.
	 *
	 * @param array  $event  Callback body.
	 * @param string $reason `inactive_mode`, `no_session`, `mode_mismatch`, or `stale_session`.
	 * @return bool Whether a note was added.
	 */
	public function note_ignored_live_payment( array $event, $reason );

	/**
	 * The claimed payment that WooCommerce has not marked paid yet, as an event to finish it, or null.
	 *
	 * @return array|null
	 */
	public function unfinished_payment();

	/**
	 * Applies a decision of CoolPay_WC_Payment_State::decide() for an event. Every step is checked in the database and
	 * safe to run again; a failed write throws, and the order's own record of the outcome is written last.
	 *
	 * @param array  $decision Decision.
	 * @param array  $event    Event (callback body or a payment read from the session).
	 * @param string $source   `callback`, `status_check`, or `poll`.
	 */
	public function apply( array $decision, array $event, $source );

	/**
	 * Whether the order, read from the database now, holds the outcome of a payment: paid with that reference, a
	 * recorded hold, or a recorded duplicate payment. Only then is the payment's session settled.
	 *
	 * @param string $reference CoolPay payment reference.
	 * @return bool
	 */
	public function holds_outcome( $reference );
}
