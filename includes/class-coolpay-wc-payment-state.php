<?php
/**
 * The payment state machine of a CoolPay order.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decides what one payment event (a verified callback, or a payment read with
 * `GET /v1/checkout/sessions/{id}`) does to an order. Pure: plain arrays in, a decision out.
 *
 * Rules (docs/popup-checkout.md section 7 of the CoolPay API):
 * - an event acts only when its mode (sandbox flag, and for a callback the mode of the verifying secret) is the
 *   active mode of the store, and only on an order with a CoolPay session of that mode created by this site;
 * - an event acts only on the order its merchant_ref belongs to (the merchant_ref of one of the order's own
 *   sessions): CoolPay data copied to another order never pays that copy;
 * - a result read from a checkout session counts only when that session is one of the order's sessions;
 * - a payment is answered as already applied only from what the order itself holds for that reference: paid in
 *   WooCommerce with it, a recorded hold, or a recorded duplicate payment. Nothing else (no event key) counts: a
 *   payment whose recording was cut short by a fault is processed again, and a payment that was claimed but not
 *   marked paid yet is finished (`resume`), never answered as a replay or a duplicate;
 * - CoolPay takes rupiah only: a PAID payment for an order in another currency puts it on hold, never completes it;
 * - a PAID payment completes the order, also after the order was failed or cancelled (a late payment wins);
 * - a second PAID payment with another reference on a paid order is a duplicate payment, flagged for a manual refund;
 * - FAILED and EXPIRED are about one bill, not the order: a FAILED bill only adds a note (the order stays pending,
 *   the customer can choose another method in the same session); an EXPIRED bill cancels a pending order only when
 *   all its checkout sessions have ended, and never an order with a live payment waiting for staff review;
 * - a PAID payment whose amount differs from the order total puts the order on hold for review.
 */
final class CoolPay_WC_Payment_State {

	const COMPLETE  = 'complete';
	const DUPLICATE = 'duplicate';
	const CANCEL    = 'cancel';
	const HOLD      = 'hold';
	const NOTE      = 'note';
	const IGNORE    = 'ignore';

	const STATUS_PAID    = 'PAID';
	const STATUS_FAILED  = 'FAILED';
	const STATUS_EXPIRED = 'EXPIRED';

	/**
	 * The key of an event (status and reference), for the staff note of a live payment that was not applied.
	 *
	 * @param array $event Event with `reference` and `status`.
	 * @return string
	 */
	public static function event_key( array $event ) {
		return strtoupper( (string) ( $event['status'] ?? '' ) ) . ':' . (string) ( $event['reference'] ?? '' );
	}

	/**
	 * Decides the effect of one event on an order.
	 *
	 * @param array $order  `status` (WooCommerce status without `wc-`), `paid` (bool: paid in WooCommerce, see
	 *                      CoolPay_WC_Order_Adapter::is_paid_order()), `paid_reference` (string: the reference of the
	 *                      order's own claimed payment, '' for none), `transaction_id` (WooCommerce's transaction ID),
	 *                      `unfinished_reference` (string: claimed, not recorded yet), `amount` (int rupiah), `currency` (the order's own currency),
	 *                      `sessions` (the order's own sessions, see CoolPay_WC_Sessions), `merchant_refs` (the
	 *                      merchant_refs of those sessions), `duplicates` (references recorded as duplicate payments),
	 *                      `mismatch_reference` (reference of the recorded hold), `live_payment_review` (bool: a
	 *                      verified live payment was not applied and waits for staff), `session_ended` (bool|null,
	 *                      only for EXPIRED: whether all sessions have ended).
	 * @param array $event  `status` (PAID|FAILED|EXPIRED), `reference`, `merchant_ref`, `amount` (int), `sandbox` (bool),
	 *                      `mode` (only for a callback: the mode of the callback secret that verified it), `session_id`
	 *                      (only for a result read from a checkout session).
	 * @param array $config `mode` (`sandbox`|`live`: the active mode of the store).
	 * @return array `action` (one of the constants) and `reason` (a stable code).
	 */
	public static function decide( array $order, array $event, array $config ) {
		// An event acts only in the active mode of the store: a test payment can never pay an order of a live store.
		$event_sandbox = isset( $event['sandbox'] ) && is_bool( $event['sandbox'] ) ? $event['sandbox'] : null;
		$config_mode   = (string) ( $config['mode'] ?? '' );
		if ( null === $event_sandbox || ! in_array( $config_mode, array( 'sandbox', 'live' ), true ) || ( 'sandbox' === $config_mode ) !== $event_sandbox ) {
			return self::result( self::IGNORE, 'mode_mismatch' );
		}
		if ( isset( $event['mode'] ) && $event['mode'] !== $config_mode ) {
			return self::result( self::IGNORE, 'mode_mismatch' );
		}
		// Only an order with a CoolPay session of this mode, created by this site, can be changed by CoolPay.
		$sessions = CoolPay_WC_Sessions::normalize( $order['sessions'] ?? array() );
		if ( array() === $sessions ) {
			return self::result( self::IGNORE, 'no_session' );
		}
		if ( ! CoolPay_WC_Sessions::has( $sessions, $config_mode ) ) {
			return self::result( self::IGNORE, 'mode_mismatch' );
		}
		if ( isset( $event['session_id'] ) && ! in_array( (string) $event['session_id'], CoolPay_WC_Sessions::ids( $sessions ), true ) ) {
			return self::result( self::IGNORE, 'stale_session' );
		}
		// Only the order the payment was made for: its merchant_ref is the one of a session of this very order.
		if ( ! in_array( (string) ( $event['merchant_ref'] ?? '' ), array_map( 'strval', (array) ( $order['merchant_refs'] ?? array() ) ), true ) ) {
			return self::result( self::IGNORE, 'other_order' );
		}

		$status     = strtoupper( (string) ( $event['status'] ?? '' ) );
		$reference  = (string) ( $event['reference'] ?? '' );
		$unfinished = (string) ( $order['unfinished_reference'] ?? '' );
		// A claimed payment counts as a payment here: another one is a duplicate, and nothing cancels the order.
		$paid = ! empty( $order['paid'] ) || '' !== $unfinished;

		if ( self::STATUS_PAID === $status ) {
			if ( self::holds_outcome( $order, $reference ) ) {
				// The order holds this payment already: paid with it, held for it, or flagged as a duplicate.
				return self::result( self::IGNORE, 'replay' );
			}
			if ( '' !== $unfinished && $unfinished === $reference ) {
				// Claimed earlier, but the order was not marked paid (a fault in between): finish it, once.
				return self::result( self::COMPLETE, 'resume' );
			}
			if ( 'IDR' !== strtoupper( (string) ( $order['currency'] ?? '' ) ) ) {
				return self::result( self::HOLD, 'currency_mismatch' );
			}
			if ( $paid ) {
				return self::result( self::DUPLICATE, 'duplicate_payment' );
			}
			if ( ! isset( $event['amount'] ) || (int) $event['amount'] !== (int) $order['amount']
				|| ! CoolPay_WC_Sessions::has( $sessions, $config_mode, (int) $event['amount'] ) ) {
				return self::result( self::HOLD, 'amount_mismatch' );
			}
			return self::result( self::COMPLETE, 'paid' );
		}

		if ( self::STATUS_FAILED === $status || self::STATUS_EXPIRED === $status ) {
			if ( $paid ) {
				return self::result( self::NOTE, 'late_after_paid' );
			}
			if ( 'pending' !== ( $order['status'] ?? '' ) ) {
				return self::result( self::NOTE, 'not_pending' );
			}
			if ( self::STATUS_FAILED === $status ) {
				// One bill failed; the customer can still pay with another method in the same session.
				return self::result( self::NOTE, 'bill_failed' );
			}
			if ( true !== ( $order['session_ended'] ?? null ) ) {
				return self::result( self::NOTE, 'session_open' );
			}
			if ( ! empty( $order['live_payment_review'] ) ) {
				// Staff decide about an order with a live payment that was not applied.
				return self::result( self::NOTE, 'staff_review' );
			}
			return self::result( self::CANCEL, 'expired' );
		}

		return self::result( self::IGNORE, 'unknown_status' );
	}

	/**
	 * Whether the order itself holds the outcome of a payment: paid in WooCommerce with that reference (its recorded
	 * claim, or WooCommerce's transaction ID), a hold recorded for it, or a duplicate payment recorded for it.
	 * Only then is a payment answered as applied, and only then is its session settled.
	 *
	 * @param array  $order     State (see decide()).
	 * @param string $reference CoolPay payment reference.
	 * @return bool
	 */
	public static function holds_outcome( array $order, $reference ) {
		$reference = (string) $reference;
		if ( '' === $reference ) {
			return false;
		}
		if ( ! empty( $order['paid'] ) && (string) ( $order['unfinished_reference'] ?? '' ) !== $reference
			&& ( (string) ( $order['paid_reference'] ?? '' ) === $reference || (string) ( $order['transaction_id'] ?? '' ) === $reference ) ) {
			return true;
		}
		return (string) ( $order['mismatch_reference'] ?? '' ) === $reference
			|| in_array( $reference, array_map( 'strval', (array) ( $order['duplicates'] ?? array() ) ), true );
	}

	/**
	 * Whether WooCommerce may cancel the unpaid order by its own cleanup (hold stock setting), by the same rule as the
	 * plugin's own check: never with a claimed payment reference (paid or not marked paid yet), never with a live
	 * payment waiting for staff review, and never while a session is not settled as expired (also one past its end
	 * time that was never read, and a live session the store cannot read in test mode). An order without any CoolPay
	 * session is left to WooCommerce.
	 *
	 * @param array  $order State (see decide()).
	 * @param string $mode  Active mode.
	 * @param int    $now   Unix time.
	 * @return bool
	 */
	public static function may_auto_cancel( array $order, $mode, $now ) {
		if ( '' !== (string) ( $order['paid_reference'] ?? '' ) || '' !== (string) ( $order['unfinished_reference'] ?? '' ) || ! empty( $order['paid'] ) ) {
			return false;
		}
		if ( ! empty( $order['live_payment_review'] ) ) {
			return false;
		}
		$sessions = CoolPay_WC_Sessions::normalize( $order['sessions'] ?? array() );
		return array() === $sessions || CoolPay_WC_Sessions::all_expired( $sessions, $mode, $now );
	}

	/**
	 * A decision.
	 *
	 * @param string $action Action.
	 * @param string $reason Reason code.
	 * @return array
	 */
	private static function result( $action, $reason ) {
		return array(
			'action' => $action,
			'reason' => $reason,
		);
	}
}
