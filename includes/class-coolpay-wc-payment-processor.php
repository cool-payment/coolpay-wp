<?php
/**
 * Processes CoolPay callbacks and session status reads for orders.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;

/**
 * The one path every payment status takes into an order: a verified callback, or session reads with
 * `GET /v1/checkout/sessions/{id}` (thank-you page check, pay page, and the polling fallback). Each event is decided
 * by CoolPay_WC_Payment_State under a per-order lock, so two concurrent callbacks cannot complete an order twice.
 * A browser event never reaches this class. The callback path never calls the CoolPay API: CoolPay drops a delivery
 * after 10 seconds, so a callback is decided from stored data only.
 */
final class CoolPay_WC_Payment_Processor {

	/**
	 * Order lookup, lock, and session reads.
	 *
	 * @var CoolPay_WC_Order_Store_Interface
	 */
	private $store;

	/**
	 * Logger.
	 *
	 * @var CoolPay_WC_Logger_Interface
	 */
	private $logger;

	/**
	 * `callback_secrets` (mode => callback secret, every saved non-empty secret; one that cannot verify is
	 * skipped and logged as a configuration fault), `mode` (the active mode, `sandbox`|`live`).
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Limits the log lines of refused callbacks (anyone can send them), or null for no limit.
	 *
	 * @var CoolPay_WC_Log_Throttle|null
	 */
	private $throttle;

	/**
	 * Unix time source, for tests.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param CoolPay_WC_Order_Store_Interface $store    Order store.
	 * @param CoolPay_WC_Logger_Interface      $logger   Logger.
	 * @param array                            $config   `callback_secrets`, `mode`.
	 * @param CoolPay_WC_Log_Throttle|null     $throttle Limit for the log lines of refused callbacks.
	 * @param callable|null                    $clock    Unix time source (tests); `time` by default.
	 */
	public function __construct( CoolPay_WC_Order_Store_Interface $store, CoolPay_WC_Logger_Interface $logger, array $config, $throttle = null, $clock = null ) {
		$this->store    = $store;
		$this->logger   = $logger;
		$this->throttle = $throttle instanceof CoolPay_WC_Log_Throttle ? $throttle : null;
		$this->clock    = is_callable( $clock ) ? $clock : 'time';
		$this->config   = $config + array(
			'callback_secrets' => array(),
			'mode'             => 'sandbox',
		);
	}

	/**
	 * Handles one callback request.
	 *
	 * Test and live callbacks share one callback URL and one ordered delivery queue per merchant: a refused
	 * callback is sent again for about an hour and holds every later callback. So the answer is:
	 * - 401 only when no saved callback secret verifies the signature;
	 * - 200 with `result: ignored` for a verified callback this store does not act on (other mode, sandbox flag
	 *   that disagrees with the secret, a payment link or open payment code, unknown order, unreadable body); the
	 *   order status is not touched (a live payment that is not applied leaves a staff note on its order);
	 * - 200 with the decision for a callback that was applied (or found already applied);
	 * - 5xx only for faults that may pass (the order is locked by another request, a database error).
	 *
	 * @param string      $method    HTTP method.
	 * @param string      $raw_body  Raw request body, exactly as received.
	 * @param string|null $signature X-CoolPay-Signature header.
	 * @return array `status` (HTTP status) and `body` (array to send as JSON).
	 */
	public function handle_callback( $method, $raw_body, $signature ) {
		if ( 'POST' !== strtoupper( (string) $method ) ) {
			return self::response( 405, array( 'error' => 'method_not_allowed' ) );
		}

		$raw_body  = (string) $raw_body;
		$signature = null === $signature ? null : (string) $signature;
		$mode      = $this->verifying_mode( $raw_body, $signature );
		if ( null === $mode ) {
			$this->log_refused();
			return self::response( 401, array( 'error' => 'invalid_signature' ) );
		}

		try {
			$event = Webhook::constructEvent( $raw_body, $signature, (string) $this->config['callback_secrets'][ $mode ] );
		} catch ( SignatureVerificationException $e ) {
			$this->logger->log( 'warning', 'Callback refused (401): ' . $e->getMessage() );
			return self::response( 401, array( 'error' => 'invalid_signature' ) );
		} catch ( UnexpectedValueException $e ) {
			// Signed by CoolPay but unreadable: sending it again cannot fix it, so do not hold the queue.
			$this->logger->log( 'error', sprintf( 'Signed %s callback with an unreadable body ignored: %s', $mode, $e->getMessage() ) );
			return self::ignored( 'malformed_body' );
		}
		$event['mode'] = $mode;

		$reference    = (string) $event['reference'];
		$merchant_ref = isset( $event['merchant_ref'] ) && is_string( $event['merchant_ref'] ) ? $event['merchant_ref'] : '';

		$sandbox = $event['sandbox'] ?? null;
		if ( ! is_bool( $sandbox ) || ( 'sandbox' === $mode ) !== $sandbox ) {
			$this->logger->log( 'warning', sprintf( 'Callback %s (%s) ignored: signed with the %s callback secret but its sandbox flag is %s.', $reference, $merchant_ref, $mode, is_bool( $sandbox ) ? ( $sandbox ? 'true' : 'false' ) : 'missing' ) );
			return self::ignored( 'mode_mismatch' );
		}
		$this->learn_merchant_code( $mode, $event );

		// This plugin only creates checkout sessions: a payment link or an open payment code of the same account is
		// not for an order of this store.
		if ( self::is_not_checkout( $event ) ) {
			$this->logger->log( 'warning', sprintf( 'Callback %s (%s) ignored: it is for a payment link or an open payment code, not for a checkout session of this store.', $reference, $merchant_ref ) );
			return self::ignored( 'not_checkout' );
		}

		if ( $mode !== $this->config['mode'] ) {
			$this->logger->log( 'warning', sprintf( 'Callback %s (%s) ignored: it is a %s callback and the store is in %s mode.', $reference, $merchant_ref, $mode, $this->config['mode'] ) );
			if ( self::is_live_paid( $event ) && null === $this->note_live_payment( $merchant_ref, $event, 'inactive_mode' ) ) {
				// The order is busy: the note must not be lost, so let CoolPay deliver this callback again.
				return self::response( 503, array( 'error' => 'order_busy' ) );
			}
			return self::ignored( 'inactive_mode' );
		}

		try {
			$order_id = '' === $merchant_ref ? null : $this->store->find_order_id( $merchant_ref );
			if ( null === $order_id ) {
				$this->logger->log( 'warning', sprintf( 'Callback %s for unknown merchant_ref "%s" (reference %s) ignored.', $event['event'], $merchant_ref, $reference ) );
				return self::ignored( 'unknown_order' );
			}

			$decision = $this->process_event( $order_id, $event, 'callback' );
		} catch ( Throwable $e ) {
			$this->logger->log( 'error', sprintf( 'Callback %s (%s) failed, CoolPay will send it again: %s', $reference, $merchant_ref, $e->getMessage() ) );
			return self::response( 500, array( 'error' => 'internal_error' ) );
		}
		if ( null === $decision ) {
			// Another request holds the order: let CoolPay deliver this callback again.
			return self::response( 503, array( 'error' => 'order_busy' ) );
		}

		return self::response(
			200,
			array(
				'result' => $decision['action'],
				'reason' => $decision['reason'],
			)
		);
	}

	/**
	 * The mode of the saved callback secret that verifies the signature (each secret is tried), or null.
	 *
	 * @param string      $raw_body  Raw body.
	 * @param string|null $signature Signature header.
	 * @return string|null `sandbox`, `live`, or null.
	 */
	private function verifying_mode( $raw_body, $signature ) {
		foreach ( (array) $this->config['callback_secrets'] as $mode => $secret ) {
			if ( ! in_array( $mode, array( 'sandbox', 'live' ), true ) || ! is_string( $secret ) || '' === trim( $secret ) ) {
				continue;
			}
			$field = 'sandbox' === $mode ? 'test_callback_secret' : 'live_callback_secret';
			if ( Webhook::secretMode( $secret ) !== $mode ) {
				$this->log_config_fault( $mode, $field );
				continue;
			}
			try {
				if ( Webhook::verifySignature( $raw_body, $signature, $secret ) ) {
					return $mode;
				}
			} catch ( InvalidArgumentException $e ) {
				$this->log_config_fault( $mode, $field );
			}
		}
		return null;
	}

	/**
	 * Logs a saved callback secret that cannot verify anything (a configuration fault), naming the setting, never
	 * the value. At most a few lines a minute.
	 *
	 * @param string $mode  `sandbox` or `live`.
	 * @param string $field Setting name.
	 */
	private function log_config_fault( $mode, $field ) {
		$hit = null === $this->throttle ? array( 'log' => true ) : $this->throttle->hit( 'unusable_secret_' . $mode );
		if ( $hit['log'] ) {
			$this->logger->log(
				'error',
				sprintf(
					'The saved %s callback secret (setting %s) is not usable: it must start with %s and have no spaces or line breaks inside. It is skipped, so %s callbacks are refused until it is saved again.',
					$mode,
					$field,
					'sandbox' === $mode ? 'cp_test_whsec_' : 'cp_live_whsec_',
					$mode
				)
			);
		}
	}

	/**
	 * Applies checkout sessions of an order read with `GET /v1/checkout/sessions/{id}`, under the order lock:
	 * a completed session completes the order from its paid payment (also an older session the customer paid after
	 * a newer one was created); a pending order is cancelled only when every one of its sessions has expired. Reads
	 * of a session that is not one of the order's sessions are ignored. Open sessions change nothing.
	 *
	 * A session is stored as `completed` only when the order in the database holds the outcome of its payment: paid
	 * with it, a recorded hold, or a recorded duplicate payment. When recording fails (a database fault, another
	 * plugin's hook), the session stays unsettled: the next check finishes the claimed payment (or reads the session
	 * again and applies it), and the order is never cancelled meanwhile. A read whose merchant_ref is not the one the
	 * session was created with (another order) is ignored: it never completes this order.
	 *
	 * @param int    $order_id Order ID.
	 * @param array  $reads    Sessions from the API (each with `id` and `status`).
	 * @param string $source   `status_check` or `poll`.
	 * @return array|null|false The decision, null when nothing was applied, false when the order lock was busy.
	 */
	public function sync_sessions( $order_id, array $reads, $source = 'status_check' ) {
		if ( ! $this->store->lock( $order_id ) ) {
			$this->logger->log( 'warning', sprintf( 'Order %d is locked by another request; the session check runs again later.', $order_id ) );
			return false;
		}

		try {
			$order = $this->store->load( $order_id );
			if ( null === $order ) {
				return null;
			}
			$decision = null;
			$claimed  = $order->unfinished_payment();
			if ( null !== $claimed && ( 'sandbox' === $this->config['mode'] ) === $claimed['sandbox'] ) {
				// A payment claimed earlier but not marked paid: finish it first (this throws when it fails again).
				$decision = $this->decide_and_apply( $order, $order->get_state(), $claimed, $source );
			} elseif ( null !== $claimed ) {
				$this->logger->log( 'warning', sprintf( 'Order %d: payment %s was claimed in the other mode and is not marked paid yet; it is finished when the store is back in that mode. The order is not cancelled meanwhile.', $order_id, $claimed['reference'] ) );
			}

			$known    = array_column( CoolPay_WC_Sessions::normalize( $order->get_state()['sessions'] ?? array() ), null, 'id' );
			$statuses = array();
			$payments = array();
			foreach ( $reads as $session ) {
				$id = is_array( $session ) ? (string) ( $session['id'] ?? '' ) : '';
				if ( '' === $id || ! isset( $known[ $id ] ) ) {
					$this->logger->log( 'warning', sprintf( 'Order %d: session %s is not one of its sessions; ignored.', $order_id, $id ) );
					continue;
				}
				if ( ! self::read_is_for( $session, $known[ $id ]['merchant_ref'] ) ) {
					$this->logger->log( 'warning', sprintf( 'Order %d: session %s was read with another merchant_ref than %s (another order); ignored.', $order_id, $id, $known[ $id ]['merchant_ref'] ) );
					continue;
				}
				$status = (string) ( $session['status'] ?? '' );
				if ( CoolPay_WC_Sessions::EXPIRED === $status && ! CoolPay_WC_Sessions::may_store( $known[ $id ], $status, $this->now() ) ) {
					// A late payment can still complete it: unsure until its end time plus the grace has passed.
					$this->logger->log( 'info', sprintf( 'Order %d: session %s reads expired before its end time plus %d s; it is read again.', $order_id, $id, CoolPay_WC_Sessions::GRACE ) );
				} elseif ( CoolPay_WC_Sessions::OPEN === $status || CoolPay_WC_Sessions::EXPIRED === $status ) {
					$statuses[ $id ] = $status;
				}
				$paid = self::event_from_session( $session );
				if ( null !== $paid ) {
					$payments[ $id ] = $paid;
				} elseif ( CoolPay_WC_Sessions::COMPLETED === $status ) {
					$this->logger->log( 'warning', sprintf( 'Order %d: session %s is completed but has no paid payment; it is read again later.', $order_id, $id ) );
				}
			}

			foreach ( $payments as $id => $paid ) {
				$result = $this->decide_and_apply( $order, $order->get_state(), $paid, $source );
				if ( $order->holds_outcome( $paid['reference'] ) ) {
					// The order in the database holds this payment now (paid, held, or a recorded duplicate).
					$statuses[ $id ] = CoolPay_WC_Sessions::COMPLETED;
				}
				$decision = null === $decision || CoolPay_WC_Payment_State::COMPLETE === $result['action'] ? $result : $decision;
			}
			if ( array() !== $statuses ) {
				$order->update_session_statuses( $statuses );
			}
			if ( null !== $decision ) {
				return $decision;
			}

			$state = $order->get_state();
			if ( 'pending' === ( $state['status'] ?? '' ) && empty( $state['paid'] ) && '' === ( $state['unfinished_reference'] ?? '' )
				&& CoolPay_WC_Sessions::all_expired( $state['sessions'] ?? array(), (string) $this->config['mode'], $this->now() ) ) {
				$sessions               = CoolPay_WC_Sessions::normalize( $state['sessions'] );
				$newest                 = end( $sessions );
				$expired                = array(
					'event'        => 'session.expired',
					'reference'    => 'session-' . $newest['id'],
					'merchant_ref' => $newest['merchant_ref'],
					'status'       => CoolPay_WC_Payment_State::STATUS_EXPIRED,
					'amount'       => $newest['amount'],
					'sandbox'      => 'sandbox' === $this->config['mode'],
					'session_id'   => $newest['id'],
				);
				$state['session_ended'] = true;
				return $this->decide_and_apply( $order, $state, $expired, $source );
			}
			return null;
		} finally {
			$this->store->unlock( $order_id );
		}
	}

	/**
	 * Stores a checkout session that was just created at CoolPay, under the order lock: the order is loaded fresh and
	 * the session is merged into the list as it is in the database now, so a status check or callback that ran
	 * meanwhile is never overwritten. The CoolPay request itself is made before, outside the lock.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $session  `id`, `mode`, `amount`, `expires_at`, `attempt`.
	 * @param array $details  `token`, `hash`, `merchant_ref`.
	 * @return array|null `payable` (bool: the order still awaits payment, so the popup may open) and `status`; null
	 *                    when the order lock was busy (nothing stored: the next request replays the same key).
	 */
	public function store_session( $order_id, array $session, array $details ) {
		if ( ! $this->store->lock( $order_id ) ) {
			$this->logger->log( 'warning', sprintf( 'Order %d is locked by another request; checkout session %s is stored on the next try.', $order_id, (string) ( $session['id'] ?? '' ) ) );
			return null;
		}
		try {
			$order = $this->store->load( $order_id );
			if ( null === $order ) {
				return array(
					'payable' => false,
					'status'  => '',
				);
			}
			$order->record_session( $session, $details );
			$state = $order->get_state();
			return array(
				'payable' => empty( $state['paid'] ) && '' === ( $state['unfinished_reference'] ?? '' ) && in_array( $state['status'] ?? '', array( 'pending', 'failed' ), true ),
				'status'  => (string) ( $state['status'] ?? '' ),
			);
		} finally {
			$this->store->unlock( $order_id );
		}
	}

	/**
	 * Decides and applies one callback event under the order lock, from stored data only (no CoolPay call).
	 *
	 * @param int    $order_id Order ID.
	 * @param array  $event    Callback body.
	 * @param string $source   `callback`.
	 * @return array|null The decision, or null when the order lock could not be taken.
	 */
	public function process_event( $order_id, array $event, $source ) {
		if ( ! $this->store->lock( $order_id ) ) {
			$this->logger->log( 'warning', sprintf( 'Order %d is locked by another request; %s %s not processed now.', $order_id, $event['status'] ?? '', $event['reference'] ?? '' ) );
			return null;
		}

		try {
			$order = $this->store->load( $order_id );
			if ( null === $order ) {
				// Deleted or in the trash: sending the callback again cannot change that.
				$this->logger->log( 'warning', sprintf( 'Callback %s %s (amount %s) for order %d ignored: the order can no longer be loaded (deleted or in the trash).', (string) ( $event['status'] ?? '' ), (string) ( $event['reference'] ?? '' ), (string) ( $event['amount'] ?? '' ), $order_id ) );
				return array(
					'action' => CoolPay_WC_Payment_State::IGNORE,
					'reason' => 'unknown_order',
				);
			}

			$state = $order->get_state();
			if ( CoolPay_WC_Payment_State::STATUS_EXPIRED === strtoupper( (string) ( $event['status'] ?? '' ) ) ) {
				// An expired bill cancels the order only when every session of the order has ended.
				$state['session_ended'] = CoolPay_WC_Sessions::all_ended( $state['sessions'] ?? array(), (string) $this->config['mode'], $this->now() );
			}
			return $this->decide_and_apply( $order, $state, $event, $source );
		} finally {
			$this->store->unlock( $order_id );
		}
	}

	/**
	 * Leaves a staff-only note on an order when a verified live payment is not applied to it, under the order lock,
	 * so real money is never only a log line.
	 *
	 * @param string $merchant_ref merchant_ref of the callback.
	 * @param array  $event        Callback body.
	 * @param string $reason       Why it is not applied.
	 * @return bool|null Whether a note was added; null when the order lock was busy.
	 */
	private function note_live_payment( $merchant_ref, array $event, $reason ) {
		try {
			$order_id = '' === $merchant_ref ? null : $this->store->find_order_id( $merchant_ref );
			if ( null === $order_id ) {
				return false;
			}
			if ( ! $this->store->lock( $order_id ) ) {
				return null;
			}
			try {
				$order = $this->store->load( $order_id );
				return null !== $order && $this->note_on_order( $order, $event, $reason );
			} finally {
				$this->store->unlock( $order_id );
			}
		} catch ( Throwable $e ) {
			$this->logger->log( 'error', 'Could not note the live payment ' . (string) $event['reference'] . ': ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Adds the staff note of a live payment that is not applied (once per reference) and logs it.
	 *
	 * @param CoolPay_WC_Order_Interface $order  Order.
	 * @param array                      $event  Callback body.
	 * @param string                     $reason Why it is not applied.
	 * @return bool Whether a note was added.
	 */
	private function note_on_order( CoolPay_WC_Order_Interface $order, array $event, $reason ) {
		if ( ! $order->note_ignored_live_payment( $event, $reason ) ) {
			return false;
		}
		$this->logger->log( 'warning', sprintf( 'Order %d: staff note added for the live payment %s that was not applied (%s).', $order->get_id(), (string) $event['reference'], $reason ) );
		return true;
	}

	/**
	 * Whether a callback is a successful live payment.
	 *
	 * @param array $event Callback body.
	 * @return bool
	 */
	private static function is_live_paid( array $event ) {
		return false === ( $event['sandbox'] ?? null ) && CoolPay_WC_Payment_State::STATUS_PAID === strtoupper( (string) ( $event['status'] ?? '' ) );
	}

	/**
	 * Whether a callback comes from a payment link or an open payment code (it carries `payment_link_id`, or
	 * `payment_type` `open`), not from a checkout session.
	 *
	 * @param array $event Callback body.
	 * @return bool
	 */
	private static function is_not_checkout( array $event ) {
		$link = $event['payment_link_id'] ?? null;
		$type = $event['payment_type'] ?? null;
		return ( null !== $link && '' !== $link && false !== $link ) || ( is_string( $type ) && 'open' === strtolower( trim( $type ) ) );
	}

	/**
	 * Remembers the merchant code of a verified callback. The signature already proves the callback belongs to
	 * this store's CoolPay account, so another code than before never drops the payment: it is a configuration
	 * warning (log here, admin notice from the stored change) and the event is still applied.
	 *
	 * @param string $mode  Mode of the verifying secret.
	 * @param array  $event Callback body.
	 */
	private function learn_merchant_code( $mode, array $event ) {
		$code = isset( $event['merchant_code'] ) && is_string( $event['merchant_code'] ) ? strtoupper( trim( $event['merchant_code'] ) ) : '';
		if ( 1 !== preg_match( '/^[A-Z0-9_-]{1,40}$/', $code ) ) {
			return;
		}
		try {
			$previous = $this->store->remember_merchant_code( $mode, $code );
		} catch ( Throwable $e ) {
			$this->logger->log( 'error', 'Could not save the merchant code of a callback: ' . $e->getMessage() );
			return;
		}
		if ( '' !== $previous && $previous !== $code ) {
			$this->logger->log(
				'warning',
				sprintf(
					'Callback %s carries merchant code %s, earlier %s callbacks carried %s. It is signed with the saved %s callback secret, so it is applied. Check that this store uses one CoolPay account.',
					(string) $event['reference'],
					$code,
					$mode,
					$previous,
					$mode
				)
			);
		}
	}

	/**
	 * Logs a refused callback, at most a few lines a minute (anyone can send unsigned requests).
	 */
	private function log_refused() {
		$hit = null === $this->throttle ? array(
			'log'        => true,
			'suppressed' => 0,
			'last'       => false,
		) : $this->throttle->hit( 'refused_callback' );
		if ( ! $hit['log'] ) {
			return;
		}
		$message = 'Callback refused (401): no saved callback secret verifies the signature.';
		if ( $hit['suppressed'] > 0 ) {
			$message .= sprintf( ' %d more refused callback(s) in the previous minute were not logged.', $hit['suppressed'] );
		}
		if ( $hit['last'] ) {
			$message .= ' Further refused callbacks this minute are not logged.';
		}
		$this->logger->log( 'warning', $message );
	}

	/**
	 * Now.
	 *
	 * @return int
	 */
	private function now() {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * Whether a session read is for the order the session was created on: every merchant_ref it carries (the
	 * session's and its payment's) is that session's merchant_ref, and it carries at least one.
	 *
	 * @param array  $session      Session from the API.
	 * @param string $merchant_ref merchant_ref the session was created with.
	 * @return bool
	 */
	public static function read_is_for( array $session, $merchant_ref ) {
		$refs = array();
		if ( isset( $session['merchant_ref'] ) ) {
			$refs[] = $session['merchant_ref'];
		}
		if ( isset( $session['payment'] ) && is_array( $session['payment'] ) && isset( $session['payment']['merchant_ref'] ) ) {
			$refs[] = $session['payment']['merchant_ref'];
		}
		foreach ( $refs as $ref ) {
			if ( ! is_string( $ref ) || $ref !== (string) $merchant_ref ) {
				return false;
			}
		}
		return array() !== $refs && '' !== (string) $merchant_ref;
	}

	/**
	 * The paid payment of a completed session as an event, or null.
	 *
	 * @param array $session Session from the API.
	 * @return array|null
	 */
	public static function event_from_session( array $session ) {
		$payment = isset( $session['payment'] ) && is_array( $session['payment'] ) ? $session['payment'] : null;
		if ( 'completed' !== ( $session['status'] ?? '' ) || null === $payment
			|| CoolPay_WC_Payment_State::STATUS_PAID !== strtoupper( (string) ( $payment['status'] ?? '' ) )
			|| ! isset( $payment['reference'] ) || '' === (string) $payment['reference'] ) {
			return null;
		}
		return array(
			'event'        => 'payment.succeeded',
			'reference'    => (string) $payment['reference'],
			'status'       => CoolPay_WC_Payment_State::STATUS_PAID,
			'merchant_ref' => (string) ( $payment['merchant_ref'] ?? ( $session['merchant_ref'] ?? '' ) ),
			'amount'       => isset( $payment['amount'] ) ? (int) $payment['amount'] : null,
			'fee'          => isset( $payment['fee'] ) ? (int) $payment['fee'] : null,
			'total_paid'   => isset( $payment['total_paid'] ) ? (int) $payment['total_paid'] : null,
			'method'       => (string) ( $payment['method'] ?? '' ),
			'paid_at'      => isset( $payment['paid_at'] ) ? (string) $payment['paid_at'] : null,
			'sandbox'      => isset( $payment['sandbox'] ) ? (bool) $payment['sandbox'] : self::session_sandbox( $session ),
			'session_id'   => (string) ( $session['id'] ?? '' ),
		);
	}

	/**
	 * Decides one event against a state and applies it to the order.
	 *
	 * @param CoolPay_WC_Order_Interface $order  Order.
	 * @param array                      $state  Order state.
	 * @param array                      $event  Event.
	 * @param string                     $source Source.
	 * @return array Decision.
	 */
	private function decide_and_apply( CoolPay_WC_Order_Interface $order, array $state, array $event, $source ) {
		$decision = CoolPay_WC_Payment_State::decide( $state, $event, $this->config );
		if ( CoolPay_WC_Payment_State::IGNORE === $decision['action'] && self::is_live_paid( $event )
			&& in_array( $decision['reason'], array( 'no_session', 'mode_mismatch', 'stale_session' ), true ) ) {
			// A verified live payment that this order does not take: staff must see it, the status stays.
			$this->note_on_order( $order, $event, $decision['reason'] );
		} else {
			$order->apply( $decision, $event, $source );
		}
		$this->logger->log(
			CoolPay_WC_Payment_State::IGNORE === $decision['action'] && 'replay' !== $decision['reason'] ? 'warning' : 'info',
			sprintf(
				'Order %d: %s %s from %s -> %s (%s).',
				$order->get_id(),
				(string) ( $event['status'] ?? '' ),
				(string) ( $event['reference'] ?? '' ),
				$source,
				$decision['action'],
				$decision['reason']
			)
		);
		return $decision;
	}

	/**
	 * Whether a session is a sandbox session.
	 *
	 * @param array $session Session.
	 * @return bool
	 */
	private static function session_sandbox( array $session ) {
		return 'live' !== ( $session['mode'] ?? 'sandbox' );
	}

	/**
	 * A 200 answer for a verified callback this store does not act on.
	 *
	 * @param string $reason Reason code.
	 * @return array
	 */
	private static function ignored( $reason ) {
		return self::response(
			200,
			array(
				'result' => 'ignored',
				'reason' => $reason,
			)
		);
	}

	/**
	 * A handler response.
	 *
	 * @param int   $status HTTP status.
	 * @param array $body   JSON body.
	 * @return array
	 */
	private static function response( $status, array $body ) {
		return array(
			'status' => $status,
			'body'   => $body,
		);
	}
}
