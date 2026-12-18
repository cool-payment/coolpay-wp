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
 * WooCommerce methods (payment_complete, status changes, order notes). Meta goes through the CRUD API, so it works
 * with HPOS and the posts table alike.
 *
 * CoolPay data belongs to exactly one order. The claim of a payment and every session carry the order they were
 * made on (order ID and merchant_ref); data copied to another order (order duplication, import, subscription
 * renewals that copy order meta) is foreign there: it is ignored, so it never pays, blocks, or resumes the copy.
 *
 * Recording a payment never trusts a marker: every step is checked in the database and is safe to run again, and
 * the record of the outcome is written last (for a payment: once the database shows the order marked paid by
 * WooCommerce with it, the claim is marked recorded). A fault in any single write leaves an order that the next
 * callback or status check finishes, with one note.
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
	const META_MODE               = '_coolpay_mode';
	const META_MERCHANT_REF       = '_coolpay_merchant_ref';
	const META_ORDER_ID           = '_coolpay_order_id';
	const META_CLAIM              = '_coolpay_claim';
	const META_PROCESSED          = '_coolpay_processed_events';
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
	 * The merchant_ref of the order's current session when that session belongs to this order, else ''. It belongs
	 * to the order when its merchant_ref was made for this order ID and it was stored on this order (`_coolpay_order_id`).
	 * Data stored before the order ID was stored with it has only the merchant_ref as proof.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function own_merchant_ref( WC_Order $order ) {
		$id    = (int) $order->get_id();
		$ref   = (string) $order->get_meta( self::META_MERCHANT_REF );
		$owner = (string) $order->get_meta( self::META_ORDER_ID );
		if ( ! CoolPay_WC_Session_Payload::names_order( $ref, $id ) || ( '' !== $owner && (int) $owner !== $id ) ) {
			return '';
		}
		return $ref;
	}

	/**
	 * Every CoolPay checkout session of the order (see CoolPay_WC_Sessions): the sessions created on this order only.
	 * The current session (the single session fields, also all an order from before the list existed has) is always
	 * part of it when it belongs to this order, also when another request wrote the list without it.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function sessions( WC_Order $order ) {
		$id      = (int) $order->get_id();
		$ref     = self::own_merchant_ref( $order );
		$unbound = '' === (string) $order->get_meta( self::META_ORDER_ID ) ? $ref : '';
		$list    = CoolPay_WC_Sessions::owned( CoolPay_WC_Sessions::normalize( $order->get_meta( self::META_SESSIONS ) ), $id, $unbound );
		if ( '' === $ref ) {
			return $list;
		}
		return CoolPay_WC_Sessions::with_current(
			$list,
			array(
				'id'           => (string) $order->get_meta( self::META_SESSION_ID ),
				'mode'         => (string) $order->get_meta( self::META_MODE ),
				'amount'       => (int) $order->get_meta( self::META_SESSION_AMOUNT ),
				'expires_at'   => (int) $order->get_meta( self::META_SESSION_EXPIRES_AT ),
				'attempt'      => (int) $order->get_meta( self::META_SESSION_ATTEMPT ),
				'order_id'     => $id,
				'merchant_ref' => $ref,
			)
		);
	}

	/**
	 * The merchant_refs of the order's own sessions: a payment counts for this order only with one of them.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function merchant_refs( WC_Order $order ) {
		return array_values( array_unique( array_column( self::sessions( $order ), 'merchant_ref' ) ) );
	}

	/**
	 * The claim of the order's payment (`reference`, `mode`, `order_id`, `merchant_ref`, `method`, `fee`, `paid_at`,
	 * `amount`, and `recorded` once WooCommerce has marked the order paid with it) when it was made on this order,
	 * else null.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	public static function claim( WC_Order $order ) {
		return self::own_claim( $order->get_meta( self::META_CLAIM ), (int) $order->get_id() );
	}

	/**
	 * A stored claim when it belongs to the order: a reference, made on this order ID with a merchant_ref made for it.
	 *
	 * @param mixed $claim    Stored claim.
	 * @param int   $order_id Order ID.
	 * @return array|null
	 */
	public static function own_claim( $claim, $order_id ) {
		if ( ! is_array( $claim ) || '' === (string) ( $claim['reference'] ?? '' ) || (int) ( $claim['order_id'] ?? 0 ) !== (int) $order_id
			|| ! CoolPay_WC_Session_Payload::names_order( (string) ( $claim['merchant_ref'] ?? '' ), $order_id ) ) {
			return null;
		}
		return $claim;
	}

	/**
	 * Whether the order counts as paid: in a paid or refunded status, or paid earlier and changed by staff since. For an
	 * order with a CoolPay claim that means the claim is recorded; a payment date alone is not enough there, as it can
	 * be the one part of WooCommerce's payment step that was saved. An order without a CoolPay claim keeps the rule
	 * that a payment date means it was paid (by other means).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_paid_order( WC_Order $order ) {
		if ( $order->is_paid() || $order->has_status( 'refunded' ) ) {
			return true;
		}
		$claim = self::claim( $order );
		return null === $claim ? null !== $order->get_date_paid( 'edit' ) : ! empty( $claim['recorded'] );
	}

	/**
	 * The payment reference this order has claimed but not recorded yet ('' when there is none): WooCommerce's
	 * "payment complete" step and the record after it can be separated from the claim by a fault (another plugin's
	 * hook throwing, a database fault). Such an order is finished by the next callback or status check, stays in the
	 * status-check set, and is never cancelled automatically. A claim copied from another order does not count.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function unfinished_reference( WC_Order $order ) {
		$claim = self::claim( $order );
		return null === $claim || ! empty( $claim['recorded'] ) ? '' : (string) $claim['reference'];
	}

	/**
	 * Whether a verified live payment for this order was not applied and waits for staff (see
	 * note_ignored_live_payment()). Such an order is never cancelled automatically.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_live_payment_review( WC_Order $order ) {
		$unbound = '' === (string) $order->get_meta( self::META_ORDER_ID ) && '' !== self::own_merchant_ref( $order );
		return self::live_review_in( $order->get_meta( self::META_PROCESSED ), (int) $order->get_id(), $unbound );
	}

	/**
	 * Whether a list of event keys holds a live payment waiting for staff on this order: `IGNORED_LIVE:<order ID>:...`
	 * (a key stored before keys carried their order counts only when `$unbound` says the data is the order's own).
	 *
	 * @param mixed $processed Stored keys.
	 * @param int   $order_id  Order ID.
	 * @param bool  $unbound   Whether keys without an order ID count.
	 * @return bool
	 */
	public static function live_review_in( $processed, $order_id, $unbound ) {
		foreach ( is_array( $processed ) ? $processed : array() as $key ) {
			if ( 1 !== preg_match( '/^IGNORED_LIVE:(?:([0-9]+):)?(?:PAID|FAILED|EXPIRED):/', (string) $key, $match ) ) {
				continue;
			}
			if ( isset( $match[1] ) && '' !== $match[1] ? (int) $match[1] === (int) $order_id : $unbound ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Order data without CoolPay meta, for a copy of the order (WooCommerce Subscriptions renewal and resubscribe
	 * orders). Takes `key => value` arrays and lists of meta rows with `meta_key`.
	 *
	 * @param mixed $data Meta to copy.
	 * @return mixed
	 */
	public static function without_coolpay_meta( $data ) {
		if ( ! is_array( $data ) || array() === $data ) {
			return $data;
		}
		$is_list = array_keys( $data ) === range( 0, count( $data ) - 1 );
		foreach ( $data as $key => $value ) {
			$meta_key = is_array( $value ) && isset( $value['meta_key'] ) ? (string) $value['meta_key'] : (string) $key;
			if ( is_object( $value ) && isset( $value->meta_key ) ) {
				$meta_key = (string) $value->meta_key;
			}
			if ( 0 === strpos( $meta_key, '_coolpay_' ) ) {
				unset( $data[ $key ] );
			}
		}
		return $is_list ? array_values( $data ) : $data;
	}

	/**
	 * Saves the statuses read from CoolPay for some of the order's sessions (only the order's own sessions are kept).
	 *
	 * @param array $statuses Session ID => `open`|`completed`|`expired`.
	 */
	public function update_session_statuses( array $statuses ) {
		$this->order->update_meta_data( self::META_SESSIONS, CoolPay_WC_Sessions::with_statuses( self::sessions( $this->order ), $statuses ) );
		$this->order->save_meta_data();
	}

	/**
	 * Stores a new checkout session as the order's current session and adds it to the session list, both bound to
	 * this order. Called under the order lock on a freshly loaded order, so a session another request stored meanwhile
	 * is kept; sessions copied from another order are left out of the list.
	 *
	 * @param array $session `id`, `mode`, `amount`, `expires_at`, `attempt`.
	 * @param array $details `token`, `hash`, `merchant_ref`.
	 */
	public function record_session( array $session, array $details ) {
		$order   = $this->order;
		$id      = $this->get_id();
		$ref     = (string) $details['merchant_ref'];
		$attempt = max( (int) $order->get_meta( self::META_SESSION_ATTEMPT ), (int) $session['attempt'] );
		$order->update_meta_data(
			self::META_SESSIONS,
			CoolPay_WC_Sessions::add(
				self::sessions( $order ),
				$session + array(
					'order_id'     => $id,
					'merchant_ref' => $ref,
				)
			)
		);
		$order->update_meta_data( self::META_ORDER_ID, $id );
		$order->update_meta_data( self::META_SESSION_ID, (string) $session['id'] );
		$order->update_meta_data( self::META_SESSION_TOKEN, (string) $details['token'] );
		$order->update_meta_data( self::META_SESSION_EXPIRES_AT, (int) $session['expires_at'] );
		$order->update_meta_data( self::META_SESSION_AMOUNT, (int) $session['amount'] );
		$order->update_meta_data( self::META_SESSION_HASH, (string) $details['hash'] );
		$order->update_meta_data( self::META_SESSION_ATTEMPT, $attempt );
		$order->update_meta_data( self::META_MODE, (string) $session['mode'] );
		$order->update_meta_data( self::META_MERCHANT_REF, $ref );
		// In the status-check set until all its sessions are settled.
		$order->update_meta_data( self::META_LAST_CHECKED, time() );
		$order->save();
		$this->verify(
			function ( WC_Order $fresh ) use ( $session ) {
				return in_array( (string) $session['id'], CoolPay_WC_Sessions::ids( self::sessions( $fresh ) ), true );
			},
			'checkout session ' . (string) $session['id']
		);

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
	 * reference. The order status is not changed, and the order is never cancelled automatically afterwards. The key
	 * that keeps the order from being cancelled is saved first; the note is added when it is not there yet, so a retry
	 * after a fault adds the missing part only.
	 *
	 * @param array  $event  Callback body.
	 * @param string $reason Why it was not applied: `inactive_mode`, `no_session`, `mode_mismatch`, `stale_session`.
	 * @return bool Whether a note was added.
	 */
	public function note_ignored_live_payment( array $event, $reason ) {
		$key       = 'IGNORED_LIVE:' . $this->get_id() . ':' . CoolPay_WC_Payment_State::event_key( $event );
		$processed = $this->order->get_meta( self::META_PROCESSED );
		$processed = is_array( $processed ) ? $processed : array();
		if ( ! in_array( $key, $processed, true ) ) {
			$processed[] = $key;
			$this->order->update_meta_data( self::META_PROCESSED, array_slice( array_values( array_unique( $processed ) ), -self::MAX_PROCESSED ) );
			$this->order->save_meta_data();
			$this->verify(
				function ( WC_Order $fresh ) use ( $key ) {
					return in_array( $key, (array) $fresh->get_meta( self::META_PROCESSED ), true );
				},
				'live payment key'
			);
		}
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
		return $this->note_once(
			'live:' . CoolPay_WC_Payment_State::event_key( $event ),
			sprintf(
				/* translators: 1: CoolPay payment reference, 2: amount paid, 3: why it was not applied. */
				__( 'CoolPay sent a LIVE payment for this order (reference %1$s, %2$s), but it was not applied: %3$s. The order status was not changed, and the order will not be cancelled automatically. This may be real money: check the payment in the CoolPay dashboard and process the order by hand.', 'coolpay-for-woocommerce' ),
				(string) ( $event['reference'] ?? '' ),
				self::money( $event['amount'] ?? null ),
				$why
			)
		);
	}

	/**
	 * The state for the payment state machine. Only data of this order counts (see the class comment).
	 *
	 * @return array
	 */
	public function get_state() {
		$order = $this->order;
		$claim = self::claim( $order );
		$paid  = self::is_paid_order( $order );
		try {
			$amount = Money::toRupiah( (string) $order->get_total( 'edit' ) );
		} catch ( InvalidArgumentException $e ) {
			$amount = -1;
		}
		$duplicates = $order->get_meta( self::META_DUPLICATES );
		$sessions   = self::sessions( $order );

		return array(
			'status'               => $order->get_status(),
			// Really paid: WooCommerce has marked the order paid. A claim alone is not a recorded payment.
			'paid'                 => $paid,
			'paid_reference'       => null === $claim ? '' : (string) $claim['reference'],
			'transaction_id'       => (string) $order->get_transaction_id( 'edit' ),
			'unfinished_reference' => self::unfinished_reference( $order ),
			'amount'               => $amount,
			'currency'             => (string) $order->get_currency(),
			'sessions'             => $sessions,
			'merchant_refs'        => array_values( array_unique( array_column( $sessions, 'merchant_ref' ) ) ),
			'duplicates'           => is_array( $duplicates ) ? array_values( $duplicates ) : array(),
			'mismatch_reference'   => (string) $order->get_meta( self::META_MISMATCH_REFERENCE ),
			'live_payment_review'  => self::has_live_payment_review( $order ),
		);
	}

	/**
	 * Whether the order in the database holds the outcome of a payment (see CoolPay_WC_Payment_State::holds_outcome()).
	 *
	 * @param string $reference CoolPay payment reference.
	 * @return bool
	 */
	public function holds_outcome( $reference ) {
		$fresh = CoolPay_WC_Order_Store::fresh_order( $this->get_id() );
		return $fresh instanceof WC_Order && CoolPay_WC_Payment_State::holds_outcome( ( new self( $fresh ) )->get_state(), $reference );
	}

	/**
	 * The claimed payment as an event, to finish it (see unfinished_reference()), or null when there is none. Built
	 * from the claim stored when the verified payment was claimed; no CoolPay call is needed.
	 *
	 * @return array|null
	 */
	public function unfinished_payment() {
		$claim = self::claim( $this->order );
		if ( null === $claim || ! empty( $claim['recorded'] ) ) {
			return null;
		}
		return array(
			'event'        => 'payment.succeeded',
			'reference'    => (string) $claim['reference'],
			'merchant_ref' => (string) $claim['merchant_ref'],
			'status'       => CoolPay_WC_Payment_State::STATUS_PAID,
			'amount'       => isset( $claim['amount'] ) ? (int) $claim['amount'] : $this->get_state()['amount'],
			'fee'          => isset( $claim['fee'] ) && '' !== $claim['fee'] ? (int) $claim['fee'] : null,
			'method'       => (string) ( $claim['method'] ?? '' ),
			'paid_at'      => (string) ( $claim['paid_at'] ?? '' ),
			'sandbox'      => 'live' !== ( $claim['mode'] ?? '' ),
		);
	}

	/**
	 * Applies a decision. Every step checks the database and can run again: a fault in any single write throws, the
	 * callback answers 5xx or the check reads again, and the retry does only what is missing. The order's own record
	 * of the outcome comes last, so nothing answers "already applied" before the outcome is saved:
	 * - complete: the claim (reference, mode, order) is saved and read back first, then the note, then WooCommerce
	 *   marks the order paid (checked in the database), then the claim is marked recorded;
	 * - duplicate: the note, then the reference in the list of duplicate payments;
	 * - hold: the note, the on-hold status, then the held reference;
	 * - cancel: the note, then the cancelled status.
	 * Notes carry a marker in the database (one note per payment and kind), so a retry never adds a second one.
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

		switch ( $decision['action'] ) {
			case CoolPay_WC_Payment_State::COMPLETE:
				$this->save_claim( $event );
				$this->note_once(
					'paid:' . $reference,
					sprintf(
						/* translators: 1: payment method, 2: CoolPay payment reference, 3: CoolPay fee. */
						__( 'CoolPay payment received. Method: %1$s. Reference: %2$s. Fee: %3$s.', 'coolpay-for-woocommerce' ),
						$method,
						$reference,
						self::money( $event['fee'] ?? null )
					) . $suffix
				);
				$this->complete_payment( $reference );
				break;

			case CoolPay_WC_Payment_State::DUPLICATE:
				$this->note_once(
					'duplicate:' . $reference,
					sprintf(
						/* translators: 1: payment method, 2: CoolPay payment reference, 3: amount paid. */
						__( 'Duplicate payment: CoolPay received another payment for this order, which was already paid. Method: %1$s. Reference: %2$s. Amount: %3$s. Return this money to the customer manually.', 'coolpay-for-woocommerce' ),
						$method,
						$reference,
						self::money( $event['total_paid'] ?? ( $event['amount'] ?? null ) )
					) . $suffix
				);
				$duplicates = $order->get_meta( self::META_DUPLICATES );
				$duplicates = is_array( $duplicates ) ? $duplicates : array();
				if ( in_array( $reference, $duplicates, true ) ) {
					break;
				}
				$duplicates[] = $reference;
				$order->update_meta_data( self::META_DUPLICATES, array_values( array_unique( $duplicates ) ) );
				$order->save_meta_data();
				$this->verify(
					function ( WC_Order $fresh ) use ( $reference ) {
						return in_array( $reference, (array) $fresh->get_meta( self::META_DUPLICATES ), true );
					},
					'duplicate payment ' . $reference
				);
				/**
				 * Fires when an already paid order receives another CoolPay payment (a duplicate payment to refund
				 * manually), once per payment: when it is recorded on the order.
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
				$this->note_once( 'hold:' . $reference, $note . $suffix );
				$this->set_status_checked( 'on-hold' );
				$order->update_meta_data( self::META_MISMATCH_REFERENCE, $reference );
				$order->save_meta_data();
				$this->verify(
					function ( WC_Order $fresh ) use ( $reference ) {
						return (string) $fresh->get_meta( self::META_MISMATCH_REFERENCE ) === $reference;
					},
					'held payment ' . $reference
				);
				break;

			case CoolPay_WC_Payment_State::CANCEL:
				$this->note_once(
					'cancel:' . $reference,
					/* translators: %s: CoolPay payment reference. */
					sprintf( __( 'The CoolPay payment time ran out (%s).', 'coolpay-for-woocommerce' ), $reference ) . $suffix
				);
				$this->set_status_checked( 'cancelled' );
				break;

			case CoolPay_WC_Payment_State::NOTE:
				$this->note_once( 'note:' . $decision['reason'] . ':' . CoolPay_WC_Payment_State::event_key( $event ), $this->note_for( $decision['reason'], $event ) . $suffix );
				break;
		}
	}

	/**
	 * Saves the claim of a payment (reference, mode, the order it is for) and keeps the order in the status-check set,
	 * then reads both back from the database. Nothing else of the payment is written before this succeeded.
	 *
	 * @param array $event The payment.
	 * @throws RuntimeException When the claim is not in the database.
	 */
	private function save_claim( array $event ) {
		$order     = $this->order;
		$reference = (string) ( $event['reference'] ?? '' );
		$existing  = self::claim( $order );
		if ( null === $existing || (string) $existing['reference'] !== $reference ) {
			$order->update_meta_data(
				self::META_CLAIM,
				array(
					'reference'    => $reference,
					'mode'         => false === ( $event['sandbox'] ?? null ) ? 'live' : 'sandbox',
					'order_id'     => $this->get_id(),
					'merchant_ref' => (string) ( $event['merchant_ref'] ?? '' ),
					'method'       => (string) ( $event['method'] ?? '' ),
					'fee'          => isset( $event['fee'] ) ? (int) $event['fee'] : '',
					'paid_at'      => (string) ( $event['paid_at'] ?? '' ),
					'amount'       => isset( $event['amount'] ) ? (int) $event['amount'] : '',
				)
			);
		}
		if ( '' === (string) $order->get_meta( self::META_LAST_CHECKED ) ) {
			// In the status-check set until WooCommerce has marked it paid (a fault in between is finished there).
			$order->update_meta_data( self::META_LAST_CHECKED, time() );
		}
		$order->save_meta_data();
		$this->verify(
			function ( WC_Order $fresh ) use ( $reference ) {
				$claim = self::claim( $fresh );
				return null !== $claim && (string) $claim['reference'] === $reference && '' !== (string) $fresh->get_meta( self::META_LAST_CHECKED );
			},
			'claim of payment ' . $reference
		);
	}

	/**
	 * Adds an order note once: the note carries a marker (its comment agent) in the same database row, so it is
	 * found again by a retry, and a note that was not saved is an error.
	 *
	 * @param string $marker Kind and reference of the note.
	 * @param string $text   Note.
	 * @return bool Whether the note was added now (false: it was there already).
	 * @throws RuntimeException When the note is not in the database.
	 */
	private function note_once( $marker, $text ) {
		$id    = $this->get_id();
		$agent = substr( 'CoolPay:' . $marker, 0, 250 );
		if ( self::has_note( $id, $agent ) ) {
			return false;
		}
		$used = false;
		$mark = static function ( $data, $args = array() ) use ( $id, $agent, &$used ) {
			if ( ! $used && is_array( $data ) && is_array( $args ) && (int) ( $args['order_id'] ?? 0 ) === $id ) {
				$used                  = true;
				$data['comment_agent'] = $agent;
			}
			return $data;
		};
		add_filter( 'woocommerce_new_order_note_data', $mark, PHP_INT_MAX, 2 );
		try {
			$this->order->add_order_note( $text );
		} finally {
			remove_filter( 'woocommerce_new_order_note_data', $mark, PHP_INT_MAX );
		}
		if ( ! self::has_note( $id, $agent ) ) {
			throw new RuntimeException( esc_html( sprintf( 'Order %d: the note %s was not saved (database error).', $id, $marker ) ) );
		}
		return true;
	}

	/**
	 * Whether the order has a note with a marker, read from the database.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $agent    Marker.
	 * @return bool
	 */
	private static function has_note( $order_id, $agent ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must read the database, never a cache.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = 'order_note' AND comment_agent = %s LIMIT 1", $order_id, $agent ) );
	}

	/**
	 * Sets a status (WooCommerce adds its own note about the change) and checks it in the database.
	 *
	 * @param string $status Status without `wc-`.
	 * @throws RuntimeException When the status is not saved.
	 */
	private function set_status_checked( $status ) {
		if ( ! $this->order->has_status( $status ) ) {
			$this->order->set_status( $status );
			$this->order->save();
		}
		$this->verify(
			function ( WC_Order $fresh ) use ( $status ) {
				return $fresh->has_status( $status );
			},
			'status ' . $status
		);
	}

	/**
	 * Has WooCommerce mark the order paid, checks in the database that it did, then records the outcome on the claim.
	 * WooCommerce catches an exception from a `woocommerce_pre_payment_complete` hook and only returns false, and it
	 * catches or ignores a failed database write while saving (the status, the transaction ID, and the payment date can
	 * be saved by separate writes): every such case is a failure here, never a recorded payment. A retry calls
	 * WooCommerce again only while the order is not in a paid status, so its payment step runs once per saved status;
	 * a transaction ID or payment date that WooCommerce did not save is set by the retry (an empty transaction ID only:
	 * one that is there is never changed).
	 *
	 * @param string $reference CoolPay payment reference.
	 * @throws RuntimeException When the order is not marked paid afterwards.
	 */
	private function complete_payment( $reference ) {
		$order = $this->order;
		$claim = self::claim( $order );
		if ( null !== $claim && ! empty( $claim['recorded'] ) ) {
			return;
		}
		if ( ! $order->is_paid() && ! $order->has_status( 'refunded' ) ) {
			if ( true !== $order->payment_complete( $reference ) ) {
				throw new RuntimeException( esc_html( sprintf( 'Order %d: WooCommerce did not complete payment %s (payment_complete failed); the next callback or status check finishes it.', (int) $this->get_id(), $reference ) ) );
			}
			$status = $order->get_status();
			$this->verify(
				function ( WC_Order $fresh ) use ( $status, $reference ) {
					return $fresh->has_status( $status ) && (string) $fresh->get_transaction_id( 'edit' ) === $reference;
				},
				'payment ' . $reference . ' marked paid'
			);
		}
		$fresh = CoolPay_WC_Order_Store::fresh_order( $this->get_id() );
		if ( $fresh instanceof WC_Order && ( '' === (string) $fresh->get_transaction_id( 'edit' ) || null === $fresh->get_date_paid( 'edit' ) ) ) {
			// WooCommerce saved the status but not the transaction ID or the payment date (separate writes): set them now.
			if ( '' === (string) $fresh->get_transaction_id( 'edit' ) ) {
				$fresh->set_transaction_id( $reference );
			}
			if ( null === $fresh->get_date_paid( 'edit' ) ) {
				$fresh->set_date_paid( time() );
			}
			$fresh->save();
			$this->verify(
				function ( WC_Order $again ) {
					return '' !== (string) $again->get_transaction_id( 'edit' ) && null !== $again->get_date_paid( 'edit' );
				},
				'transaction ID and payment date of ' . $reference
			);
		}
		$claim = $order->get_meta( self::META_CLAIM );
		if ( ! is_array( $claim ) || (string) ( $claim['reference'] ?? '' ) !== $reference ) {
			throw new RuntimeException( esc_html( sprintf( 'Order %d: the claim of payment %s is not on the order.', (int) $this->get_id(), $reference ) ) );
		}
		$claim['recorded'] = true;
		$order->update_meta_data( self::META_CLAIM, $claim );
		$order->save_meta_data();
		$this->verify(
			function ( WC_Order $fresh ) use ( $reference ) {
				$claim = self::claim( $fresh );
				return null !== $claim && (string) $claim['reference'] === $reference && ! empty( $claim['recorded'] );
			},
			'record of payment ' . $reference
		);
	}

	/**
	 * Checks a condition on the order as it is in the database now. WooCommerce does not report every failed write,
	 * and a payment must never be answered as recorded when it was not: a failed check throws, so the callback answers
	 * 5xx (CoolPay sends it again) and a status check reads the session again.
	 *
	 * @param callable $check Gets the fresh order, returns whether it holds what was written.
	 * @param string   $what  What was written, for the error.
	 * @throws RuntimeException When the database does not hold it.
	 */
	private function verify( callable $check, $what ) {
		$fresh = CoolPay_WC_Order_Store::fresh_order( $this->get_id() );
		if ( $fresh instanceof WC_Order && $check( $fresh ) ) {
			return;
		}
		throw new RuntimeException( esc_html( sprintf( 'Order %d: %s is not saved (database error); the next callback or status check finishes it.', (int) $this->get_id(), $what ) ) );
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
