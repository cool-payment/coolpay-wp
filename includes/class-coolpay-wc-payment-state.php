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
 *   active mode of the store and the mode the order's session was created in;
 * - each (reference, status) is processed once;
 * - a PAID payment completes the order, also after the order was failed or cancelled (a late payment wins);
 * - a second PAID payment with another reference on a paid order is a duplicate payment, flagged for a manual refund;
 * - FAILED or EXPIRED never change a paid order, and only change an order that is still pending;
 * - an EXPIRED bill cancels the order only when its checkout session has ended (the customer may still choose
 *   another method while the session is open);
 * - a PAID payment whose amount differs from the order total puts the order on hold for review.
 */
final class CoolPay_WC_Payment_State {

	const COMPLETE  = 'complete';
	const DUPLICATE = 'duplicate';
	const FAIL      = 'fail';
	const CANCEL    = 'cancel';
	const HOLD      = 'hold';
	const NOTE      = 'note';
	const IGNORE    = 'ignore';

	const STATUS_PAID    = 'PAID';
	const STATUS_FAILED  = 'FAILED';
	const STATUS_EXPIRED = 'EXPIRED';

	/**
	 * The idempotency key of an event.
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
	 * @param array $order  `status` (WooCommerce status without `wc-`), `paid` (bool), `paid_reference` (string|null),
	 *                      `amount` (int rupiah), `mode` (`sandbox`|`live`|null: the mode the session was created in),
	 *                      `processed` (list of event keys), `session_ended` (bool|null, only for EXPIRED).
	 * @param array $event  `status` (PAID|FAILED|EXPIRED), `reference`, `amount` (int), `sandbox` (bool),
	 *                      `merchant_code` (string|null), `mode` (only for a callback: the mode of the callback
	 *                      secret that verified it).
	 * @param array $config `mode` (`sandbox`|`live`: the active mode of the store), `merchant_code` (string, empty
	 *                      when not configured).
	 * @return array `action` (one of the constants), `reason` (a stable code), `record` (bool: remember the event key).
	 */
	public static function decide( array $order, array $event, array $config ) {
		// An event acts only in the active mode of the store: a test payment can never pay an order of a live store.
		$event_sandbox = isset( $event['sandbox'] ) && is_bool( $event['sandbox'] ) ? $event['sandbox'] : null;
		$config_mode   = (string) ( $config['mode'] ?? '' );
		if ( null === $event_sandbox || ! in_array( $config_mode, array( 'sandbox', 'live' ), true ) || ( 'sandbox' === $config_mode ) !== $event_sandbox ) {
			return self::result( self::IGNORE, 'mode_mismatch', false );
		}
		if ( isset( $event['mode'] ) && $event['mode'] !== $config_mode ) {
			return self::result( self::IGNORE, 'mode_mismatch', false );
		}
		$order_mode = isset( $order['mode'] ) ? (string) $order['mode'] : '';
		if ( '' !== $order_mode && ( 'sandbox' === $order_mode ) !== $event_sandbox ) {
			return self::result( self::IGNORE, 'mode_mismatch', false );
		}

		$merchant_code = trim( (string) ( $config['merchant_code'] ?? '' ) );
		if ( '' !== $merchant_code && isset( $event['merchant_code'] ) && null !== $event['merchant_code']
			&& 0 !== strcasecmp( $merchant_code, (string) $event['merchant_code'] ) ) {
			return self::result( self::IGNORE, 'merchant_mismatch', false );
		}

		if ( in_array( self::event_key( $event ), (array) ( $order['processed'] ?? array() ), true ) ) {
			return self::result( self::IGNORE, 'replay', false );
		}

		$status = strtoupper( (string) ( $event['status'] ?? '' ) );
		$paid   = ! empty( $order['paid'] );

		if ( self::STATUS_PAID === $status ) {
			if ( $paid ) {
				$paid_reference = (string) ( $order['paid_reference'] ?? '' );
				if ( '' !== $paid_reference && $paid_reference === (string) $event['reference'] ) {
					return self::result( self::IGNORE, 'already_paid', true );
				}
				return self::result( self::DUPLICATE, 'duplicate_payment', true );
			}
			if ( ! isset( $event['amount'] ) || (int) $event['amount'] !== (int) $order['amount'] ) {
				return self::result( self::HOLD, 'amount_mismatch', true );
			}
			return self::result( self::COMPLETE, 'paid', true );
		}

		if ( self::STATUS_FAILED === $status || self::STATUS_EXPIRED === $status ) {
			if ( $paid ) {
				return self::result( self::NOTE, 'late_after_paid', true );
			}
			if ( 'pending' !== ( $order['status'] ?? '' ) ) {
				return self::result( self::NOTE, 'not_pending', true );
			}
			if ( self::STATUS_FAILED === $status ) {
				return self::result( self::FAIL, 'failed', true );
			}
			if ( false === ( $order['session_ended'] ?? null ) ) {
				return self::result( self::NOTE, 'session_open', true );
			}
			return self::result( self::CANCEL, 'expired', true );
		}

		return self::result( self::IGNORE, 'unknown_status', false );
	}

	/**
	 * A decision.
	 *
	 * @param string $action Action.
	 * @param string $reason Reason code.
	 * @param bool   $record Whether to remember the event key.
	 * @return array
	 */
	private static function result( $action, $reason, $record ) {
		return array(
			'action' => $action,
			'reason' => $reason,
			'record' => $record,
		);
	}
}
