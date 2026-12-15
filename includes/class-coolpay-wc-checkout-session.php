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
 * One open checkout session per order and amount: reused while it has enough time left, replaced by a new attempt
 * when it ended, is about to end, or the order changed.
 */
final class CoolPay_WC_Checkout_Session {

	/**
	 * A stored session is reused only with at least this many seconds left (QRIS needs 15 minutes), or half the
	 * configured lifetime when that is shorter.
	 */
	const REUSE_MARGIN = 960;

	/**
	 * The open session of an order, created when needed.
	 *
	 * @param WC_Order                    $order  Order.
	 * @param CoolPay_WC_Logger_Interface $logger Logger.
	 * @return array `id`, `token`, `expires_at` (Unix time), `mode`.
	 * @throws CoolPay_WC_Payment_Exception With a message for the customer.
	 */
	public static function ensure( WC_Order $order, CoolPay_WC_Logger_Interface $logger ) {
		if ( ! CoolPay_WC_Settings::is_configured() ) {
			throw new CoolPay_WC_Payment_Exception( esc_html__( 'Payment with CoolPay is not available right now. Please choose another payment method.', 'coolpay-for-woocommerce' ) );
		}

		$stored  = self::stored( $order );
		$attempt = max( 1, (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ATTEMPT ) );
		$built   = self::build( $order, $attempt, $logger );

		if ( null !== $stored ) {
			$margin = min( self::REUSE_MARGIN, intdiv( CoolPay_WC_Settings::lifetime(), 2 ) );
			$fresh  = $built['amount'] === $stored['amount']
				&& $built['payload_hash'] === $stored['hash']
				&& $stored['expires_at'] - time() >= $margin
				&& CoolPay_WC_Settings::mode() === $stored['mode'];
			if ( $fresh ) {
				return $stored;
			}
			$built = self::build( $order, $attempt + 1, $logger );
			++$attempt;
		}

		$session = self::create( $built, $logger );

		$expires_at = strtotime( (string) ( $session['expires_at'] ?? '' ) );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_ID, (string) $session['id'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_TOKEN, (string) $session['token'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_EXPIRES_AT, false === $expires_at ? time() + CoolPay_WC_Settings::lifetime() : $expires_at );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_AMOUNT, $built['amount'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_HASH, $built['payload_hash'] );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_ATTEMPT, $attempt );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_MODE, 'live' === ( $session['mode'] ?? '' ) ? 'live' : 'sandbox' );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_MERCHANT_REF, $built['merchant_ref'] );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: CoolPay mode (test or live), 2: date and time the session ends. */
				__( 'CoolPay payment session created (%1$s mode). The customer can pay until %2$s.', 'coolpay-for-woocommerce' ),
				'live' === ( $session['mode'] ?? '' ) ? __( 'live', 'coolpay-for-woocommerce' ) : __( 'test', 'coolpay-for-woocommerce' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), false === $expires_at ? time() : $expires_at )
			)
		);

		$logger->log( 'info', sprintf( 'Order %d: checkout session %s created (attempt %d).', $order->get_id(), (string) $session['id'], $attempt ) );

		return self::stored( $order );
	}

	/**
	 * The session stored with an order, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null `id`, `token`, `expires_at`, `amount`, `hash`, `mode`.
	 */
	public static function stored( WC_Order $order ) {
		$id    = (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ID );
		$token = (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_TOKEN );
		if ( '' === $id || '' === $token ) {
			return null;
		}
		return array(
			'id'         => $id,
			'token'      => $token,
			'expires_at' => (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_EXPIRES_AT ),
			'amount'     => (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_AMOUNT ),
			'hash'       => (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_HASH ),
			'mode'       => (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_MODE ),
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
					'site_url'      => home_url(),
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
	 * Creates the session, retrying a request with the same Idempotency-Key that is still being processed.
	 *
	 * @param array                       $built  Built request.
	 * @param CoolPay_WC_Logger_Interface $logger Logger.
	 * @return array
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
