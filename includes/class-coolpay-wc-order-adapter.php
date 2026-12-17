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
	const META_PAID_MODE          = '_coolpay_paid_mode';
	const META_PAID_NOTE          = '_coolpay_paid_note';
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
	 * Every CoolPay checkout session of the order (see CoolPay_WC_Sessions). The current session (the single session
	 * fields, also all an order from before the list existed has) is always part of it, also when another request
	 * wrote the list without it.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function sessions( WC_Order $order ) {
		return CoolPay_WC_Sessions::with_current(
			CoolPay_WC_Sessions::normalize( $order->get_meta( self::META_SESSIONS ) ),
			array(
				'id'         => (string) $order->get_meta( self::META_SESSION_ID ),
				'mode'       => (string) $order->get_meta( self::META_MODE ),
				'amount'     => (int) $order->get_meta( self::META_SESSION_AMOUNT ),
				'expires_at' => (int) $order->get_meta( self::META_SESSION_EXPIRES_AT ),
				'attempt'    => (int) $order->get_meta( self::META_SESSION_ATTEMPT ),
			)
		);
	}

	/**
	 * The payment reference this order has claimed but WooCommerce has not marked paid yet ('' when there is none).
	 * Claiming (paid reference and event key saved) and WooCommerce's "payment complete" step can be separated by a
	 * fault (another plugin's hook throwing, a database fault). Such an order is finished by the next callback or
	 * status check, stays in the status-check set, and is never cancelled automatically.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function unfinished_reference( WC_Order $order ) {
		$reference = (string) $order->get_meta( self::META_PAID_REFERENCE );
		if ( '' === $reference || $order->is_paid() || null !== $order->get_date_paid( 'edit' ) || $order->has_status( 'refunded' ) ) {
			return '';
		}
		return $reference;
	}

	/**
	 * Whether a verified live payment for this order was not applied and waits for staff (see
	 * note_ignored_live_payment()). Such an order is never cancelled automatically.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_live_payment_review( WC_Order $order ) {
		$processed = $order->get_meta( self::META_PROCESSED );
		foreach ( is_array( $processed ) ? $processed : array() as $key ) {
			if ( 0 === strpos( (string) $key, 'IGNORED_LIVE:' ) ) {
				return true;
			}
		}
		return false;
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
	 * Stores a new checkout session as the order's current session and adds it to the session list. Called under
	 * the order lock on a freshly loaded order, so a session another request stored meanwhile is kept.
	 *
	 * @param array $session `id`, `mode`, `amount`, `expires_at`, `attempt`.
	 * @param array $details `token`, `hash`, `merchant_ref`.
	 */
	public function record_session( array $session, array $details ) {
		$order   = $this->order;
		$attempt = max( (int) $order->get_meta( self::META_SESSION_ATTEMPT ), (int) $session['attempt'] );
		$order->update_meta_data( self::META_SESSIONS, CoolPay_WC_Sessions::add( self::sessions( $order ), $session ) );
		$order->update_meta_data( self::META_SESSION_ID, (string) $session['id'] );
		$order->update_meta_data( self::META_SESSION_TOKEN, (string) $details['token'] );
		$order->update_meta_data( self::META_SESSION_EXPIRES_AT, (int) $session['expires_at'] );
		$order->update_meta_data( self::META_SESSION_AMOUNT, (int) $session['amount'] );
		$order->update_meta_data( self::META_SESSION_HASH, (string) $details['hash'] );
		$order->update_meta_data( self::META_SESSION_ATTEMPT, $attempt );
		$order->update_meta_data( self::META_MODE, (string) $session['mode'] );
		$order->update_meta_data( self::META_MERCHANT_REF, (string) $details['merchant_ref'] );
		// In the polling set until all its sessions are settled.
		$order->update_meta_data( self::META_LAST_CHECKED, time() );
		$order->save();
		$this->verify_saved( self::META_SESSION_ID, (string) $session['id'] );

		$order->add_order_note(
			sprintf(
				/* translators: 1: CoolPay mode (test or live), 2: date and time the session ends. */
				__( 'CoolPay payment session created (%1$s mode). The customer can pay until %2$s.', 'coolpay-for-woocommerce' ),
				'live' === $session['mode'] ? __( 'live', 'coolpay-for-woocommerce' ) : __( 'test', 'coolpay-for-woocommerce' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $session['expires_at'] )
			)
		);
	}

	/**
	 * Adds a staff-only note for a verified live payment that was not applied to this order, once per payment
	 * reference. The order status is not changed, and the order is never cancelled automatically afterwards.
	 *
	 * @param array  $event  Callback body.
	 * @param string $reason Why it was not applied: `inactive_mode`, `no_session`, `mode_mismatch`, `stale_session`.
	 * @return bool Whether a note was added.
	 */
	public function note_ignored_live_payment( array $event, $reason ) {
		$key       = 'IGNORED_LIVE:' . CoolPay_WC_Payment_State::event_key( $event );
		$processed = $this->order->get_meta( self::META_PROCESSED );
		$processed = is_array( $processed ) ? $processed : array();
		if ( in_array( $key, $processed, true ) ) {
			return false;
		}
		$processed[] = $key;
		$this->order->update_meta_data( self::META_PROCESSED, array_slice( array_values( array_unique( $processed ) ), -self::MAX_PROCESSED ) );
		$this->order->save();
		$this->verify_saved( self::META_PROCESSED, $key );
		switch ( $reason ) {
			case 'inactive_mode':
				$why = __( 'the store is in test mode', 'coolpay-for-woocommerce' );
				break;
			case 'stale_session':
				$why = __( 'the payment belongs to a CoolPay payment session that this order does not know', 'coolpay-for-woocommerce' );
				break;
			default:
				$why = __( 'this order has no live CoolPay payment session from this store', 'coolpay-for-woocommerce' );
		}
		$this->order->add_order_note(
			sprintf(
				/* translators: 1: CoolPay payment reference, 2: amount paid, 3: why it was not applied. */
				__( 'CoolPay sent a LIVE payment for this order (reference %1$s, %2$s), but it was not applied: %3$s. The order status was not changed, and the order will not be cancelled automatically. This may be real money: check the payment in the CoolPay dashboard and process the order by hand.', 'coolpay-for-woocommerce' ),
				(string) ( $event['reference'] ?? '' ),
				self::money( $event['amount'] ?? null ),
				$why
			)
		);
		return true;
	}

	/**
	 * Checks in the database that a value was saved. WooCommerce does not report every failed meta write, and a
	 * payment must never be answered as recorded when it was not: a failed write throws, so the callback answers 5xx
	 * (CoolPay sends it again) and a status check reads the session again.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Value, or an entry of an array value.
	 * @throws RuntimeException When the value is not in the database.
	 */
	private function verify_saved( $key, $value ) {
		$fresh  = CoolPay_WC_Order_Store::fresh_order( $this->get_id() );
		$stored = $fresh instanceof WC_Order ? $fresh->get_meta( $key ) : null;
		if ( is_array( $stored ) ? in_array( $value, $stored, true ) : (string) $stored === $value ) {
			return;
		}
		throw new RuntimeException( esc_html( sprintf( 'Order %d: %s was not saved (database error).', (int) $this->get_id(), $key ) ) );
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
		$processed  = $this->order->get_meta( self::META_PROCESSED );
		$unfinished = self::unfinished_reference( $this->order );

		return array(
			'status'               => $status,
			// Really paid: a claimed reference counts only once WooCommerce has marked the order paid.
			'paid'                 => '' === $unfinished && ( '' !== $paid_reference || $this->order->is_paid() || 'refunded' === $status ),
			'paid_reference'       => $paid_reference,
			'unfinished_reference' => $unfinished,
			'amount'               => $amount,
			'currency'             => (string) $this->order->get_currency(),
			'sessions'             => self::sessions( $this->order ),
			'processed'            => is_array( $processed ) ? $processed : array(),
			'live_payment_review'  => self::has_live_payment_review( $this->order ),
		);
	}

	/**
	 * The claimed payment as an event, to finish it (see unfinished_reference()), or null when there is none. Built
	 * from what was stored when the verified payment was claimed; no CoolPay call is needed.
	 *
	 * @return array|null
	 */
	public function unfinished_payment() {
		$reference = self::unfinished_reference( $this->order );
		if ( '' === $reference ) {
			return null;
		}
		$mode = (string) $this->order->get_meta( self::META_PAID_MODE );
		$mode = '' !== $mode ? $mode : (string) $this->order->get_meta( self::META_MODE );
		$fee  = $this->order->get_meta( self::META_FEE );
		return array(
			'event'     => 'payment.succeeded',
			'reference' => $reference,
			'status'    => CoolPay_WC_Payment_State::STATUS_PAID,
			'amount'    => $this->get_state()['amount'],
			'fee'       => '' === $fee ? null : (int) $fee,
			'method'    => (string) $this->order->get_meta( self::META_PAID_METHOD ),
			'paid_at'   => (string) $this->order->get_meta( self::META_PAID_AT ),
			'sandbox'   => 'live' !== $mode,
		);
	}

	/**
	 * Applies a decision. The event key is saved (and checked in the database) before the order changes, so a
	 * payment is never answered as recorded when the database did not take it. A payment is recorded only when
	 * WooCommerce has really marked the order paid: when that step fails (another plugin's hook, a database fault),
	 * this throws, the callback answers 5xx or the check reads again, and the claimed payment is finished then
	 * (`resume`) without a second note.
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

		if ( CoolPay_WC_Payment_State::COMPLETE === $decision['action'] && 'resume' !== $decision['reason'] ) {
			$order->update_meta_data( self::META_PAID_REFERENCE, $reference );
			$order->update_meta_data( self::META_PAID_METHOD, (string) ( $event['method'] ?? '' ) );
			$order->update_meta_data( self::META_FEE, isset( $event['fee'] ) ? (int) $event['fee'] : '' );
			$order->update_meta_data( self::META_PAID_AT, (string) ( $event['paid_at'] ?? '' ) );
			$order->update_meta_data( self::META_PAID_MODE, false === ( $event['sandbox'] ?? null ) ? 'live' : 'sandbox' );
			// In the status-check set until WooCommerce has marked it paid (a fault in between is finished there).
			$order->update_meta_data( self::META_LAST_CHECKED, time() );
		}
		if ( CoolPay_WC_Payment_State::DUPLICATE === $decision['action'] ) {
			$duplicates   = $order->get_meta( self::META_DUPLICATES );
			$duplicates   = is_array( $duplicates ) ? $duplicates : array();
			$duplicates[] = $reference;
			$order->update_meta_data( self::META_DUPLICATES, array_values( array_unique( $duplicates ) ) );
		}
		if ( CoolPay_WC_Payment_State::HOLD === $decision['action'] ) {
			$order->update_meta_data( self::META_MISMATCH_REFERENCE, $reference );
		}
		if ( ! empty( $decision['record'] ) ) {
			$this->record( $event );
			$order->save();
			$this->verify_saved( self::META_PROCESSED, CoolPay_WC_Payment_State::event_key( $event ) );
		}

		switch ( $decision['action'] ) {
			case CoolPay_WC_Payment_State::COMPLETE:
				$this->verify_saved( self::META_PAID_REFERENCE, $reference );
				// One note per payment, also when this is the retry that finishes it. The marker is saved first, so a
				// note hook that throws after the note was written does not lead to a second note.
				if ( (string) $order->get_meta( self::META_PAID_NOTE ) !== $reference ) {
					$order->update_meta_data( self::META_PAID_NOTE, $reference );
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
				}
				$this->complete_payment( $reference );
				break;

			case CoolPay_WC_Payment_State::DUPLICATE:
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

			case CoolPay_WC_Payment_State::CANCEL:
				$order->update_status(
					'cancelled',
					/* translators: %s: CoolPay payment reference. */
					sprintf( __( 'The CoolPay payment time ran out (%s).', 'coolpay-for-woocommerce' ), $reference ) . $suffix
				);
				break;

			case CoolPay_WC_Payment_State::NOTE:
				$order->add_order_note( $this->note_for( $decision['reason'], $event ) . $suffix );
				break;
		}
	}

	/**
	 * Has WooCommerce mark the order paid, and checks that it did. WooCommerce catches an exception from a
	 * `woocommerce_pre_payment_complete` hook and only returns false: that is a failure here, never a recorded payment.
	 *
	 * @param string $reference CoolPay payment reference.
	 * @throws RuntimeException When the order is not paid afterwards.
	 */
	private function complete_payment( $reference ) {
		$order = $this->order;
		if ( $order->is_paid() || null !== $order->get_date_paid( 'edit' ) ) {
			return;
		}
		if ( true !== $order->payment_complete( $reference ) ) {
			throw new RuntimeException( esc_html( sprintf( 'Order %d: WooCommerce did not complete payment %s (payment_complete failed); the next callback or status check finishes it.', (int) $this->get_id(), $reference ) ) );
		}
		$fresh = CoolPay_WC_Order_Store::fresh_order( $this->get_id() );
		if ( ! $fresh instanceof WC_Order || '' !== self::unfinished_reference( $fresh ) ) {
			throw new RuntimeException( esc_html( sprintf( 'Order %d: payment %s is not saved as paid (status %s); the next callback or status check finishes it.', (int) $this->get_id(), $reference, $fresh instanceof WC_Order ? $fresh->get_status() : 'unknown' ) ) );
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
			case 'bill_failed':
				/* translators: %s: CoolPay payment reference. */
				return sprintf( __( 'CoolPay bill %s failed. The order stays pending: the customer can choose another method until the payment session ends.', 'coolpay-for-woocommerce' ), $reference );
			case 'staff_review':
				/* translators: %s: CoolPay payment reference. */
				return sprintf( __( 'The CoolPay payment time ran out (%s), but the order is not cancelled: a live payment for it waits for your review (see the earlier CoolPay note about it).', 'coolpay-for-woocommerce' ), $reference );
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
