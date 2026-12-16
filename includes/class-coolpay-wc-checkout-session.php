<?php
/**
 * Creates or reuses the CoolPay checkout session of an order.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use CoolPay\Exception\ConflictException;
use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\ValidationException;

/**
 * One open checkout session per order at a time: reused while it has at least 20 minutes left, replaced by a new
 * attempt (with a new Idempotency-Key) when it ended, is about to end, the order changed, or the mode changed. The
 * replaced session stays payable until its own expiry, so every session is kept in the order's session list.
 */
final class CoolPay_WC_Checkout_Session {

	/** At most this many Idempotency-Keys are tried in one request (a reused key moves to the next attempt). */
	const MAX_KEYS = 5;

	/**
	 * The open session of an order, created when needed. Null when the order turned out to be paid already (a
	 * paid older session found before creating a new one): send the customer to the order.
	 *
	 * @param WC_Order                    $order  Order.
	 * @param CoolPay_WC_Logger_Interface $logger Logger.
	 * @return array|null `id`, `token`, `expires_at` (Unix time), `mode`.
	 * @throws CoolPay_WC_Payment_Exception With a message for the customer.
	 */
	public static function ensure( WC_Order $order, CoolPay_WC_Logger_Interface $logger ) {
		if ( ! CoolPay_WC_Settings::is_configured() ) {
			throw new CoolPay_WC_Payment_Exception( esc_html__( 'Payment with CoolPay is not available right now. Please choose another payment method.', 'coolpay-for-woocommerce' ) );
		}
		if ( ! self::is_rupiah( $order ) ) {
			$logger->log( 'warning', sprintf( 'Order %d is in %s: CoolPay only takes rupiah, no session created.', $order->get_id(), (string) $order->get_currency() ) );
			throw new CoolPay_WC_Payment_Exception( esc_html__( 'CoolPay only accepts payments in rupiah (IDR). Please choose another payment method.', 'coolpay-for-woocommerce' ) );
		}
		if ( $order->is_paid() ) {
			return null;
		}

		$mode    = CoolPay_WC_Settings::mode();
		$stored  = self::stored( $order );
		$counter = (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ATTEMPT );
		$built   = self::build( $order, max( 1, $counter ), $logger );
		if ( CoolPay_WC_Session_Payload::can_reuse( $stored, $built, $mode, time() ) ) {
			return $stored;
		}

		// The stored session is about to be replaced, but its bills stay payable: if it was paid, apply that payment
		// instead of creating another session.
		if ( null !== $stored && $stored['mode'] === $mode && self::paid_meanwhile( $order, $stored['id'] ) ) {
			$order = CoolPay_WC_Order_Store::fresh_order( $order->get_id() );
			if ( $order instanceof WC_Order && $order->is_paid() ) {
				return null;
			}
			// Paid, but not for the current total (the order is on hold now): no new session for it.
			throw new CoolPay_WC_Payment_Exception( esc_html__( 'CoolPay cannot process this order. Please choose another payment method.', 'coolpay-for-woocommerce' ) );
		}

		$attempt = CoolPay_WC_Session_Payload::next_attempt( $stored, $counter );
		for ( $try = 1; ; $try++ ) {
			if ( $attempt !== $built['attempt'] ) {
				$built = self::build( $order, $attempt, $logger );
			}
			// Saved before the call, so a key CoolPay refused is never sent again by a later request.
			$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_ATTEMPT, $attempt );
			$order->save();

			$session = self::create( $built, $logger );
			$ends    = is_array( $session ) ? strtotime( (string) ( $session['expires_at'] ?? '' ) ) : false;
			$ended   = false !== $ends && $ends <= time();
			if ( is_array( $session ) && ! $ended ) {
				break;
			}
			$logger->log(
				'warning',
				sprintf(
					'Order %d: Idempotency-Key %s %s; trying attempt %d.',
					$order->get_id(),
					$built['idempotency_key'],
					$ended ? 'returned a session that has already ended (a replay)' : 'was already used with another request',
					$attempt + 1
				)
			);
			if ( $try >= self::MAX_KEYS ) {
				throw new CoolPay_WC_Payment_Exception( esc_html__( 'CoolPay could not start the payment. Please try again.', 'coolpay-for-woocommerce' ) );
			}
			++$attempt;
		}

		$expires_at = strtotime( (string) ( $session['expires_at'] ?? '' ) );
		$expires_at = false === $expires_at ? time() + CoolPay_WC_Settings::lifetime() : $expires_at;
		$new_mode   = 'live' === ( $session['mode'] ?? '' ) ? 'live' : 'sandbox';
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_ID, (string) $session['id'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_TOKEN, (string) $session['token'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_EXPIRES_AT, $expires_at );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_AMOUNT, $built['amount'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_HASH, $built['payload_hash'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_ATTEMPT, $attempt );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_MODE, $new_mode );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_MERCHANT_REF, $built['merchant_ref'] );
		$order->update_meta_data(
			CoolPay_WC_Order_Adapter::META_SESSIONS,
			CoolPay_WC_Sessions::add(
				// From the database: another request (a second tab) may have added a session meanwhile.
				CoolPay_WC_Order_Adapter::sessions( self::fresh_or( $order ) ),
				array(
					'id'         => (string) $session['id'],
					'mode'       => $new_mode,
					'amount'     => $built['amount'],
					'expires_at' => $expires_at,
					'attempt'    => $attempt,
				)
			)
		);
		// In the polling set until all its sessions are settled.
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED, time() );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: CoolPay mode (test or live), 2: date and time the session ends. */
				__( 'CoolPay payment session created (%1$s mode). The customer can pay until %2$s.', 'coolpay-for-woocommerce' ),
				'live' === $new_mode ? __( 'live', 'coolpay-for-woocommerce' ) : __( 'test', 'coolpay-for-woocommerce' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires_at )
			)
		);

		$logger->log( 'info', sprintf( 'Order %d: checkout session %s created (attempt %d, Idempotency-Key %s).', $order->get_id(), (string) $session['id'], $attempt, $built['idempotency_key'] ) );

		return self::stored( $order );
	}

	/**
	 * The order as stored in the database, or the given object when it cannot be read.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order
	 */
	private static function fresh_or( WC_Order $order ) {
		$fresh = CoolPay_WC_Order_Store::fresh_order( $order->get_id() );
		return $fresh instanceof WC_Order ? $fresh : $order;
	}

	/**
	 * Whether the order is in rupiah. CoolPay only takes rupiah, so this is checked on the order's own currency (not
	 * the store's or the visitor's) before any session is created.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_rupiah( WC_Order $order ) {
		return 'IDR' === strtoupper( (string) $order->get_currency() );
	}

	/**
	 * Reads the stored session before it is replaced (one short try) and applies it when it was paid.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $session_id Stored session ID.
	 * @return bool Whether a payment was found: the order is paid now, or no longer needs payment (on hold).
	 */
	private static function paid_meanwhile( WC_Order $order, $session_id ) {
		$plugin = CoolPay_WC_Plugin::instance();
		// Read outside the order lock; the lock is taken only around the database work in sync_sessions().
		$read = $plugin->store()->fetch_session( $session_id, CoolPay_WC_Api::PROFILE_WEB_READ );
		if ( ! is_array( $read ) || 'completed' !== ( $read['status'] ?? '' ) ) {
			return false;
		}
		$plugin->processor()->sync_sessions( (int) $order->get_id(), array( $read ), 'status_check' );
		$fresh = CoolPay_WC_Order_Store::fresh_order( $order->get_id() );
		return $fresh instanceof WC_Order && ( $fresh->is_paid() || ! $fresh->needs_payment() );
	}

	/**
	 * The session stored with an order, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null `id`, `token`, `expires_at`, `amount`, `hash`, `mode`, `attempt`.
	 */
	public static function stored( WC_Order $order ) {
		$id    = (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ID );
		$token = (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_TOKEN );
		if ( '' === $id || '' === $token ) {
			return null;
		}
		$attempt = (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ATTEMPT );
		foreach ( CoolPay_WC_Order_Adapter::sessions( $order ) as $session ) {
			if ( $session['id'] === $id ) {
				$attempt = $session['attempt'];
			}
		}
		return array(
			'id'         => $id,
			'token'      => $token,
			'expires_at' => (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_EXPIRES_AT ),
			'amount'     => (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_AMOUNT ),
			'hash'       => (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_HASH ),
			'mode'       => (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_MODE ),
			'attempt'    => $attempt,
		);
	}

	/**
	 * The order as plain arrays for CoolPay_WC_Session_Payload.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function snapshot( WC_Order $order ) {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$line    = array(
				'name'         => wp_strip_all_tags( html_entity_decode( $item->get_name(), ENT_QUOTES, 'UTF-8' ) ),
				'qty'          => (int) $item->get_quantity(),
				'subtotal'     => (string) $item->get_subtotal( 'edit' ),
				'subtotal_tax' => (string) $item->get_subtotal_tax( 'edit' ),
			);
			$product = $item->get_product();
			if ( $product && $product->get_image_id() ) {
				$image = wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' );
				if ( is_string( $image ) && 0 === strpos( $image, 'https://' ) ) {
					$line['image_url'] = $image;
				}
			}
			$lines[] = $line;
		}

		return array(
			'id'             => (int) $order->get_id(),
			'currency'       => (string) $order->get_currency(),
			'total'          => (string) $order->get_total( 'edit' ),
			'shipping_total' => (string) $order->get_shipping_total( 'edit' ),
			'shipping_tax'   => (string) $order->get_shipping_tax( 'edit' ),
			'lines'          => $lines,
			'billing'        => array(
				'first_name' => $order->get_billing_first_name( 'edit' ),
				'last_name'  => $order->get_billing_last_name( 'edit' ),
				'email'      => $order->get_billing_email( 'edit' ),
				'phone'      => $order->get_billing_phone( 'edit' ),
			),
		);
	}

	/**
	 * Builds the request for an attempt.
	 *
	 * @param WC_Order                    $order   Order.
	 * @param int                         $attempt Attempt number.
	 * @param CoolPay_WC_Logger_Interface $logger  Logger.
	 * @return array
	 * @throws CoolPay_WC_Payment_Exception When the order cannot be paid with CoolPay.
	 */
	private static function build( WC_Order $order, $attempt, CoolPay_WC_Logger_Interface $logger ) {
		try {
			return CoolPay_WC_Session_Payload::build(
				self::snapshot( $order ),
				array(
					'prefix'        => CoolPay_WC_Settings::prefix(),
					'methods'       => CoolPay_WC_Settings::methods(),
					'lifetime'      => CoolPay_WC_Settings::lifetime(),
					/* translators: %s: order number. */
					'fallback_name' => sprintf( __( 'Order #%s', 'coolpay-for-woocommerce' ), $order->get_order_number() ),
					'attempt'       => $attempt,
				)
			);
		} catch ( InvalidArgumentException $e ) {
			$logger->log( 'warning', sprintf( 'Order %d cannot be paid with CoolPay: %s', $order->get_id(), $e->getMessage() ) );
			throw new CoolPay_WC_Payment_Exception( esc_html__( 'CoolPay accepts orders from Rp 10.000 to Rp 100.000.000. Please choose another payment method.', 'coolpay-for-woocommerce' ) );
		}
	}

	/**
	 * Creates the session, retrying a request with the same Idempotency-Key that is still being processed. Null when
	 * CoolPay refused the key because it was already used with another request (the caller moves to the next key).
	 *
	 * @param array                       $built  Built request.
	 * @param CoolPay_WC_Logger_Interface $logger Logger.
	 * @return array|null
	 * @throws CoolPay_WC_Payment_Exception With a message for the customer.
	 */
	private static function create( array $built, CoolPay_WC_Logger_Interface $logger ) {
		for ( $try = 0; ; $try++ ) {
			try {
				$session = CoolPay_WC_Api::client()->checkoutSessions->create( $built['payload'], array( 'idempotency_key' => $built['idempotency_key'] ) );
				if ( empty( $session['id'] ) || empty( $session['token'] ) ) {
					throw new CoolPay_WC_Payment_Exception( esc_html__( 'CoolPay could not start the payment. Please try again.', 'coolpay-for-woocommerce' ) );
				}
				return $session;
			} catch ( ConflictException $e ) {
				if ( $try >= 2 ) {
					$logger->log( 'warning', 'Creating the checkout session is still in progress: ' . $e->getMessage() );
					throw new CoolPay_WC_Payment_Exception( esc_html__( 'Your payment is being prepared. Please wait a moment and try again.', 'coolpay-for-woocommerce' ) );
				}
				sleep( 1 );
			} catch ( ValidationException $e ) {
				if ( $e->isIdempotencyKeyReused() ) {
					return null;
				}
				$logger->log( 'error', 'Creating the checkout session was refused: ' . $e->getMessage() . ' ' . wp_json_encode( $e->getDetails() ) );
				throw new CoolPay_WC_Payment_Exception( esc_html__( 'CoolPay cannot process this order. Please choose another payment method.', 'coolpay-for-woocommerce' ) );
			} catch ( CoolPayException $e ) {
				$logger->log( 'error', 'Creating the checkout session failed: ' . $e->getMessage() );
				throw new CoolPay_WC_Payment_Exception( esc_html__( 'We could not connect to CoolPay. Please try again in a moment, or choose another payment method.', 'coolpay-for-woocommerce' ) );
			} catch ( InvalidArgumentException $e ) {
				$logger->log( 'error', 'The CoolPay settings are not valid: ' . $e->getMessage() );
				throw new CoolPay_WC_Payment_Exception( esc_html__( 'Payment with CoolPay is not available right now. Please choose another payment method.', 'coolpay-for-woocommerce' ) );
			}
		}
	}
}
