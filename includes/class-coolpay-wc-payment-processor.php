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
 * The one path every payment status takes into an order: a verified callback, or a session read with
 * `GET /v1/checkout/sessions/{id}` (thank-you page check and the polling fallback). Each event is decided by
 * CoolPay_WC_Payment_State under a per-order lock, so two concurrent callbacks cannot complete an order twice.
 * A browser event never reaches this class.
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
	 * `callback_secrets` (mode => callback secret, every saved valid secret), `mode` (the active mode,
	 * `sandbox`|`live`), `merchant_code` (optional).
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Constructor.
	 *
	 * @param CoolPay_WC_Order_Store_Interface $store  Order store.
	 * @param CoolPay_WC_Logger_Interface      $logger Logger.
	 * @param array                            $config `callback_secrets`, `mode`, `merchant_code`.
	 */
	public function __construct( CoolPay_WC_Order_Store_Interface $store, CoolPay_WC_Logger_Interface $logger, array $config ) {
		$this->store  = $store;
		$this->logger = $logger;
		$this->config = $config + array(
			'callback_secrets' => array(),
			'mode'             => 'sandbox',
			'merchant_code'    => '',
		);
	}

	/**
	 * Handles one callback request.
	 *
	 * Test and live callbacks share one callback URL and one ordered delivery queue per merchant: a refused
	 * callback is sent again for about an hour and holds every later callback. So the answer is:
	 * - 401 only when no saved callback secret verifies the signature;
	 * - 200 with `result: ignored` for a verified callback this store does not act on (other mode, sandbox flag
	 *   that disagrees with the secret, other merchant, unknown order, unreadable body); the order is not touched;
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
			$this->logger->log( 'warning', 'Callback refused (401): no saved callback secret verifies the signature.' );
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
		if ( $mode !== $this->config['mode'] ) {
			$this->logger->log( 'warning', sprintf( 'Callback %s (%s) ignored: it is a %s callback and the store is in %s mode.', $reference, $merchant_ref, $mode, $this->config['mode'] ) );
			return self::ignored( 'inactive_mode' );
		}

		$merchant_code = trim( (string) $this->config['merchant_code'] );
		if ( '' !== $merchant_code && isset( $event['merchant_code'] ) && 0 !== strcasecmp( $merchant_code, (string) $event['merchant_code'] ) ) {
			$this->logger->log( 'warning', sprintf( 'Callback %s (%s) ignored: merchant code %s is not %s.', $reference, $merchant_ref, (string) $event['merchant_code'], $merchant_code ) );
			return self::ignored( 'merchant_mismatch' );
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
			if ( in_array( $mode, array( 'sandbox', 'live' ), true ) && is_string( $secret ) && '' !== $secret
				&& Webhook::verifySignature( $raw_body, $signature, $secret ) ) {
				return $mode;
			}
		}
		return null;
	}

	/**
	 * Applies the state of a checkout session read with `GET /v1/checkout/sessions/{id}`: a completed session
	 * completes the order from its paid payment, an expired one cancels a pending order. An open session
	 * changes nothing.
	 *
	 * @param int    $order_id Order ID.
	 * @param array  $session  Session from the API.
	 * @param string $source   `status_check` or `poll`.
	 * @return array|null The decision, or null when nothing was applied.
	 */
	public function sync_session( $order_id, array $session, $source = 'status_check' ) {
		$paid = self::event_from_session( $session );
		if ( null !== $paid ) {
			return $this->process_event( $order_id, $paid, $source, $session );
		}
		if ( 'expired' === ( $session['status'] ?? '' ) ) {
			$expired = array(
				'event'         => 'session.expired',
				'reference'     => 'session-' . (string) ( $session['id'] ?? '' ),
				'status'        => CoolPay_WC_Payment_State::STATUS_EXPIRED,
				'amount'        => isset( $session['amount'] ) ? (int) $session['amount'] : null,
				'sandbox'       => self::session_sandbox( $session ),
				'merchant_code' => null,
			);
			return $this->process_event( $order_id, $expired, $source, $session );
		}
		return null;
	}

	/**
	 * Decides and applies one event under the order lock.
	 *
	 * @param int        $order_id Order ID.
	 * @param array      $event    Event: callback body or a payment from a session.
	 * @param string     $source   `callback`, `status_check`, or `poll`.
	 * @param array|null $session  The checkout session when the caller already read it.
	 * @return array|null The decision, or null when the order lock could not be taken.
	 */
	public function process_event( $order_id, array $event, $source, $session = null ) {
		if ( ! $this->store->lock( $order_id ) ) {
			$this->logger->log( 'warning', sprintf( 'Order %d is locked by another request; %s %s not processed now.', $order_id, $event['status'] ?? '', $event['reference'] ?? '' ) );
			return null;
		}

		try {
			$order = $this->store->load( $order_id );
			if ( null === $order ) {
				return array(
					'action' => CoolPay_WC_Payment_State::IGNORE,
					'reason' => 'unknown_order',
					'record' => false,
				);
			}

			$state  = $order->get_state();
			$status = strtoupper( (string) ( $event['status'] ?? '' ) );
			if ( CoolPay_WC_Payment_State::STATUS_EXPIRED === $status && 'pending' === ( $state['status'] ?? '' ) && empty( $state['paid'] ) ) {
				if ( null === $session && '' !== $order->get_session_id() ) {
					$session = $this->store->fetch_session( $order->get_session_id() );
				}
				$paid = is_array( $session ) ? self::event_from_session( $session ) : null;
				if ( null !== $paid ) {
					// Another bill of the session is paid: complete the order from it first.
					$this->decide_and_apply( $order, $order->get_state(), $paid, 'status_check' );
					$state = $order->get_state();
				} else {
					$state['session_ended'] = self::session_ended( $session, $state );
				}
			}

			return $this->decide_and_apply( $order, $state, $event, $source );
		} finally {
			$this->store->unlock( $order_id );
		}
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
			'event'         => 'payment.succeeded',
			'reference'     => (string) $payment['reference'],
			'status'        => CoolPay_WC_Payment_State::STATUS_PAID,
			'merchant_ref'  => (string) ( $payment['merchant_ref'] ?? ( $session['merchant_ref'] ?? '' ) ),
			'amount'        => isset( $payment['amount'] ) ? (int) $payment['amount'] : null,
			'fee'           => isset( $payment['fee'] ) ? (int) $payment['fee'] : null,
			'total_paid'    => isset( $payment['total_paid'] ) ? (int) $payment['total_paid'] : null,
			'method'        => (string) ( $payment['method'] ?? '' ),
			'paid_at'       => isset( $payment['paid_at'] ) ? (string) $payment['paid_at'] : null,
			'sandbox'       => isset( $payment['sandbox'] ) ? (bool) $payment['sandbox'] : self::session_sandbox( $session ),
			'merchant_code' => null,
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
		$order->apply( $decision, $event, $source );
		$this->logger->log(
			CoolPay_WC_Payment_State::IGNORE === $decision['action'] && 'replay' !== $decision['reason'] && 'already_paid' !== $decision['reason'] ? 'warning' : 'info',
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
	 * Whether the checkout session of an order has ended: from the session read when available, otherwise from
	 * the stored expiry time; null when unknown.
	 *
	 * @param array|null $session Session from the API.
	 * @param array      $state   Order state.
	 * @return bool|null
	 */
	private static function session_ended( $session, array $state ) {
		if ( is_array( $session ) && isset( $session['status'] ) ) {
			if ( 'expired' === $session['status'] ) {
				return true;
			}
			if ( 'open' === $session['status'] ) {
				return false;
			}
		}
		if ( ! empty( $state['session_expires_at'] ) ) {
			return time() >= (int) $state['session_expires_at'];
		}
		return null;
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
