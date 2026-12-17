<?php
/**
 * REST endpoint with the payment status of an order, for the thank-you and order-pay pages.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * `GET /wp-json/coolpay/v1/order-status?order_id=<id>&key=<order key>`: the payment status of one order. The
 * order key is the credential (the same key WooCommerce puts in the thank-you URL). While the order awaits payment,
 * the endpoint asks CoolPay for the session status at most once every 10 seconds per order, so the page also
 * turns paid when the callback cannot reach the store.
 */
final class CoolPay_WC_Status_Endpoint {

	const ROUTE_NAMESPACE = 'coolpay/v1';

	const ROUTE = '/order-status';

	/** Seconds between two CoolPay status checks of one order. */
	const CHECK_INTERVAL = 10;

	/**
	 * Registers the route.
	 */
	public static function register() {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				// Public on purpose: the order key in the request is checked in handle(), like the thank-you page does.
				'permission_callback' => '__return_true',
				'args'                => array(
					'order_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'key'      => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * The URL of the status of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function url( WC_Order $order ) {
		return add_query_arg(
			array(
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			rest_url( self::ROUTE_NAMESPACE . self::ROUTE )
		);
	}

	/**
	 * Answers the status of an order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$order_id = (int) $request->get_param( 'order_id' );
		$key      = (string) $request->get_param( 'key' );
		$order    = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return new WP_Error( 'coolpay_order_not_found', __( 'Order not found.', 'coolpay-for-woocommerce' ), array( 'status' => 404 ) );
		}

		$awaiting = $order->has_status( array( 'pending', 'failed' ) ) || '' !== CoolPay_WC_Order_Adapter::unfinished_reference( $order );
		if ( 'coolpay' === $order->get_payment_method() && $awaiting
			&& '' !== (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ID ) ) {
			$throttle = 'coolpay_wc_check_' . $order_id;
			if ( false === get_transient( $throttle ) ) {
				set_transient( $throttle, time(), self::CHECK_INTERVAL );
				CoolPay_WC_Plugin::instance()->sync_order( $order_id, 'status_check' );
				$fresh = CoolPay_WC_Order_Store::fresh_order( $order_id );
				if ( $fresh instanceof WC_Order ) {
					$order = $fresh;
				}
			}
		}

		$response = rest_ensure_response(
			array(
				'status'       => self::public_status( $order ),
				'order_status' => $order->get_status(),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * The status shown to the customer: paid, pending, failed, cancelled, or on-hold.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function public_status( WC_Order $order ) {
		if ( $order->is_paid() ) {
			return 'paid';
		}
		$status = $order->get_status();
		if ( in_array( $status, array( 'pending', 'failed', 'cancelled', 'on-hold' ), true ) ) {
			return $status;
		}
		return 'refunded' === $status ? 'paid' : 'pending';
	}
}
