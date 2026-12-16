<?php
/**
 * A WooCommerce order seen by the payment state machine.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use CoolPay\Util\Money;

/**
 * Wraps WC_Order: reads the payment state from the order and its meta, and applies payment decisions with
 * WooCommerce methods (payment_complete, update_status, order notes). Meta goes through the CRUD API, so it
 * works with HPOS and the posts table alike.
 */
final class CoolPay_WC_Order_Adapter implements CoolPay_WC_Order_Interface {

	const META_SESSION_ID         = '_coolpay_session_id';
	const META_SESSION_TOKEN      = '_coolpay_session_token';
	const META_SESSION_EXPIRES_AT = '_coolpay_session_expires_at';
	const META_SESSION_AMOUNT     = '_coolpay_session_amount';
	const META_SESSION_HASH       = '_coolpay_session_hash';
	const META_SESSION_ATTEMPT    = '_coolpay_session_attempt';
	const META_SESSIONS           = '_coolpay_sessions';
	const META_LAST_CHECKED       = '_coolpay_last_checked';
	const META_SETTLED            = '_coolpay_settled';
	const META_MODE               = '_coolpay_mode';
	const META_MERCHANT_REF       = '_coolpay_merchant_ref';
	const META_PROCESSED          = '_coolpay_processed_events';
	const META_PAID_REFERENCE     = '_coolpay_paid_reference';
	const META_PAID_METHOD        = '_coolpay_paid_method';
	const META_FEE                = '_coolpay_fee';
	const META_PAID_AT            = '_coolpay_paid_at';
	const META_DUPLICATES         = '_coolpay_duplicate_references';
	const META_MISMATCH_REFERENCE = '_coolpay_mismatch_reference';

	/** Most event keys remembered per order. */
	const MAX_PROCESSED = 100;

	/**
	 * The order.
	 *
	 * @var WC_Order
	 */
	private $order;

	/**
	 * Constructor.
	 *
	 * @param WC_Order $order Order.
	 */
	public function __construct( WC_Order $order ) {
		$this->order = $order;
	}

	/**
	 * The wrapped order.
	 *
	 * @return WC_Order
	 */
	public function get_order() {
		return $this->order;
	}

	/**
	 * Order ID.
	 *
	 * @return int
	 */
	public function get_id() {
		return (int) $this->order->get_id();
	}

	/**
	 * Every CoolPay checkout session of the order (see CoolPay_WC_Sessions). An order from before the list existed
	 * has only the single session fields: that session is the list.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function sessions( WC_Order $order ) {
		$list = CoolPay_WC_Sessions::normalize( $order->get_meta( self::META_SESSIONS ) );
		if ( array() === $list ) {
			$id = (string) $order->get_meta( self::META_SESSION_ID );
			if ( '' !== $id ) {
				$list = CoolPay_WC_Sessions::normalize(
					array(
						array(
							'id'         => $id,
							'mode'       => (string) $order->get_meta( self::META_MODE ),
							'amount'     => (int) $order->get_meta( self::META_SESSION_AMOUNT ),
							'expires_at' => (int) $order->get_meta( self::META_SESSION_EXPIRES_AT ),
							'attempt'    => (int) $order->get_meta( self::META_SESSION_ATTEMPT ),
						),
					)
				);
			}
		}
		return $list;
	}

	/**
	 * Saves the statuses read from CoolPay for some of the order's sessions.
	 *
	 * @param array $statuses Session ID => `open`|`completed`|`expired`.
	 */
	public function update_session_statuses( array $statuses ) {
		$this->order->update_meta_data( self::META_SESSIONS, CoolPay_WC_Sessions::with_statuses( self::sessions( $this->order ), $statuses ) );
		$this->order->save();
	}

	/**
	 * Adds a staff-only note for a live payment that was ignored because the store is in test mode, once per
	 * payment reference.
	 *
	 * @param array $event Callback body.
	 * @return bool Whether a note was added.
	 */
	public function note_ignored_live_payment( array $event ) {
		$key       = 'IGNORED_LIVE:' . CoolPay_WC_Payment_State::event_key( $event );
		$processed = $this->order->get_meta( self::META_PROCESSED );
		$processed = is_array( $processed ) ? $processed : array();
		if ( in_array( $key, $processed, true ) ) {
			return false;
		}
		$processed[] = $key;
		$this->order->update_meta_data( self::META_PROCESSED, array_slice( array_values( array_unique( $processed ) ), -self::MAX_PROCESSED ) );
		$this->order->save();
		$this->order->add_order_note(
			sprintf(
				/* translators: 1: CoolPay payment reference, 2: amount paid. */
				__( 'CoolPay sent a LIVE payment for this order (reference %1$s, %2$s), but the store is in test mode, so the order was not changed. This may be real money: check the payment in the CoolPay dashboard, then switch the store to Live or process the order by hand.', 'coolpay-for-woocommerce' ),
				(string) ( $event['reference'] ?? '' ),
				self::money( $event['amount'] ?? null )
			)
		);
		return true;
	}

	/**
	 * The state for the payment state machine.
	 *
	 * @return array
	 */
	public function get_state() {
		$paid_reference = (string) $this->order->get_meta( self::META_PAID_REFERENCE );
		$status         = $this->order->get_status();
		try {
			$amount = Money::toRupiah( (string) $this->order->get_total( 'edit' ) );
		} catch ( InvalidArgumentException $e ) {
			$amount = -1;
		}
		$processed = $this->order->get_meta( self::META_PROCESSED );

		return array(
			'status'         => $status,
			'paid'           => '' !== $paid_reference || $this->order->is_paid() || 'refunded' === $status,
			'paid_reference' => $paid_reference,
			'amount'         => $amount,
			'currency'       => (string) $this->order->get_currency(),
			'sessions'       => self::sessions( $this->order ),
			'processed'      => is_array( $processed ) ? $processed : array(),
		);
	}

	/**
	 * Applies a decision.
	 *
	 * @param array  $decision Decision from CoolPay_WC_Payment_State::decide().
	 * @param array  $event    Event.
	 * @param string $source   `callback`, `status_check`, or `poll`.
	 */
	public function apply( array $decision, array $event, $source ) {
		$order     = $this->order;
		$reference = (string) ( $event['reference'] ?? '' );
		$method    = CoolPay_WC_Api::method_name( (string) ( $event['method'] ?? '' ) );
		$suffix    = 'callback' === $source ? '' : ' ' . __( '(confirmed by a CoolPay status check)', 'coolpay-for-woocommerce' );

		if ( ! empty( $decision['record'] ) ) {
			$this->record( $event );
		}

		switch ( $decision['action'] ) {
			case CoolPay_WC_Payment_State::COMPLETE:
				$order->update_meta_data( self::META_PAID_REFERENCE, $reference );
				$order->update_meta_data( self::META_PAID_METHOD, (string) ( $event['method'] ?? '' ) );
				$order->update_meta_data( self::META_FEE, isset( $event['fee'] ) ? (int) $event['fee'] : '' );
				$order->update_meta_data( self::META_PAID_AT, (string) ( $event['paid_at'] ?? '' ) );
				$order->save();
				$order->add_order_note(
					sprintf(
						/* translators: 1: payment method, 2: CoolPay payment reference, 3: CoolPay fee. */
						__( 'CoolPay payment received. Method: %1$s. Reference: %2$s. Fee: %3$s.', 'coolpay-for-woocommerce' ),
						$method,
						$reference,
						self::money( $event['fee'] ?? null )
					) . $suffix
				);
				$order->payment_complete( $reference );
				break;

			case CoolPay_WC_Payment_State::DUPLICATE:
				$duplicates   = $order->get_meta( self::META_DUPLICATES );
				$duplicates   = is_array( $duplicates ) ? $duplicates : array();
				$duplicates[] = $reference;
				$order->update_meta_data( self::META_DUPLICATES, array_values( array_unique( $duplicates ) ) );
				$order->save();
				$order->add_order_note(
					sprintf(
						/* translators: 1: payment method, 2: CoolPay payment reference, 3: amount paid. */
						__( 'Duplicate payment: CoolPay received another payment for this order, which was already paid. Method: %1$s. Reference: %2$s. Amount: %3$s. Return this money to the customer manually.', 'coolpay-for-woocommerce' ),
						$method,
						$reference,
						self::money( $event['total_paid'] ?? ( $event['amount'] ?? null ) )
					) . $suffix
				);
				/**
				 * Fires when an already paid order receives another CoolPay payment (a duplicate payment to refund manually).
				 *
				 * @since 1.0.0
				 *
				 * @param WC_Order $order The order.
				 * @param array    $event The payment (callback body or the payment read from the checkout session).
				 */
				do_action( 'coolpay_duplicate_payment', $order, $event );
				break;

			case CoolPay_WC_Payment_State::HOLD:
				$order->update_meta_data( self::META_MISMATCH_REFERENCE, $reference );
				if ( 'currency_mismatch' === $decision['reason'] ) {
					$note = sprintf(
						/* translators: 1: CoolPay payment reference, 2: amount paid in rupiah, 3: currency code of the order. */
						__( 'CoolPay payment %1$s of %2$s was received, but this order is in %3$s and CoolPay only takes rupiah. The order is on hold: check the amount before processing it.', 'coolpay-for-woocommerce' ),
						$reference,
						self::money( $event['amount'] ?? null ),
						(string) $order->get_currency()
					);
				} else {
					$note = sprintf(
						/* translators: 1: CoolPay payment reference, 2: amount of the payment, 3: order total. */
						__( 'CoolPay payment %1$s is for %2$s, but the order total is %3$s. Check the order before processing it.', 'coolpay-for-woocommerce' ),
						$reference,
						self::money( $event['amount'] ?? null ),
						self::money( $this->get_state()['amount'] )
					);
				}
				$order->update_status( 'on-hold', $note . $suffix );
				break;

			case CoolPay_WC_Payment_State::FAIL:
				$order->update_status(
					'failed',
					/* translators: %s: CoolPay payment reference. */
					sprintf( __( 'CoolPay payment %s failed. The customer can try to pay again.', 'coolpay-for-woocommerce' ), $reference ) . $suffix
				);
				break;

			case CoolPay_WC_Payment_State::CANCEL:
				$order->update_status(
					'cancelled',
					/* translators: %s: CoolPay payment reference. */
					sprintf( __( 'The CoolPay payment time ran out (%s).', 'coolpay-for-woocommerce' ), $reference ) . $suffix
				);
				break;

			case CoolPay_WC_Payment_State::NOTE:
				$order->save();
				$order->add_order_note( $this->note_for( $decision['reason'], $event ) . $suffix );
				break;

			default:
				if ( in_array( $decision['reason'], array( 'mode_mismatch' ), true ) ) {
					$order->add_order_note( $this->note_for( $decision['reason'], $event ) );
				} elseif ( ! empty( $decision['record'] ) ) {
					$order->save();
				}
		}
	}

	/**
	 * The order note of a NOTE or IGNORE decision.
	 *
	 * @param string $reason Reason code.
	 * @param array  $event  Event.
	 * @return string
	 */
	private function note_for( $reason, array $event ) {
		$reference = (string) ( $event['reference'] ?? '' );
		$status    = self::status_label( (string) ( $event['status'] ?? '' ) );
		switch ( $reason ) {
			case 'session_open':
				/* translators: %s: CoolPay payment reference. */
				return sprintf( __( 'CoolPay bill %s expired, but the customer can still choose another method until the payment session ends.', 'coolpay-for-woocommerce' ), $reference );
			case 'late_after_paid':
				/* translators: 1: status (failed or expired), 2: CoolPay payment reference. */
				return sprintf( __( 'CoolPay reported payment %2$s as %1$s after this order was paid. The order is not changed.', 'coolpay-for-woocommerce' ), $status, $reference );
			case 'not_pending':
				return sprintf(
					/* translators: 1: status (failed or expired), 2: CoolPay payment reference, 3: order status. */
					__( 'CoolPay reported payment %2$s as %1$s while the order is %3$s. The order is not changed.', 'coolpay-for-woocommerce' ),
					$status,
					$reference,
					wc_get_order_status_name( $this->order->get_status() )
				);
			case 'mode_mismatch':
				/* translators: %s: CoolPay payment reference. */
				return sprintf( __( 'A CoolPay callback for payment %s was ignored: its mode (test or live) does not match the secret key in the settings.', 'coolpay-for-woocommerce' ), $reference );
		}
		return '';
	}

	/**
	 * Remembers an event key on the order (saved with the next save).
	 *
	 * @param array $event Event.
	 */
	private function record( array $event ) {
		$processed   = $this->order->get_meta( self::META_PROCESSED );
		$processed   = is_array( $processed ) ? $processed : array();
		$processed[] = CoolPay_WC_Payment_State::event_key( $event );
		$this->order->update_meta_data( self::META_PROCESSED, array_slice( array_values( array_unique( $processed ) ), -self::MAX_PROCESSED ) );
	}

	/**
	 * A status of a callback in words.
	 *
	 * @param string $status PAID, FAILED, or EXPIRED.
	 * @return string
	 */
	private static function status_label( $status ) {
		switch ( strtoupper( $status ) ) {
			case 'FAILED':
				return __( 'failed', 'coolpay-for-woocommerce' );
			case 'EXPIRED':
				return __( 'expired', 'coolpay-for-woocommerce' );
			case 'PAID':
				return __( 'paid', 'coolpay-for-woocommerce' );
		}
		return strtolower( $status );
	}

	/**
	 * A rupiah amount as plain text, or a dash.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		if ( null === $amount || '' === $amount || ! is_numeric( $amount ) ) {
			return '-';
		}
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => 'IDR' ) ) ), ENT_QUOTES, 'UTF-8' );
	}
}
