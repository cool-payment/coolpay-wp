<?php
/**
 * Polling fallback for stores whose firewall blocks CoolPay callbacks.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every 10 minutes (Action Scheduler), reads the checkout session of recent unpaid CoolPay orders and applies it:
 * a completed session completes the order (also a failed or cancelled one: a late payment wins), an expired
 * session cancels a pending order.
 */
final class CoolPay_WC_Poller {

	const HOOK = 'coolpay_wc_poll_pending';

	const GROUP = 'coolpay-for-woocommerce';

	/** Seconds between two runs. */
	const INTERVAL = 600;

	/** Orders older than this (seconds) are not checked any more. */
	const MAX_AGE = 172800;

	/** Most orders checked per run. */
	const BATCH = 50;

	/**
	 * Schedules the recurring action once.
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || get_transient( 'coolpay_wc_poll_scheduled' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK, array(), self::GROUP );
		}
		set_transient( 'coolpay_wc_poll_scheduled', 1, HOUR_IN_SECONDS );
	}

	/**
	 * One run.
	 *
	 * @return array Order ID => decision action (or `skipped`/`unreadable`), for logging and tests.
	 */
	public static function run() {
		if ( ! CoolPay_WC_Settings::is_configured() ) {
			return array();
		}
		$plugin  = CoolPay_WC_Plugin::instance();
		$results = array();
		$ids     = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'payment_method' => 'coolpay',
				'status'         => array( 'wc-pending', 'wc-failed', 'wc-cancelled' ),
				'date_created'   => '>' . ( time() - self::MAX_AGE ),
				'limit'          => self::BATCH,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'return'         => 'ids',
			)
		);
		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ID )
				|| '' !== (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_PAID_REFERENCE ) ) {
				$results[ $order_id ] = 'skipped';
				continue;
			}
			$decision             = $plugin->sync_order( (int) $order_id, 'poll' );
			$results[ $order_id ] = is_array( $decision ) ? $decision['action'] : ( false === $decision ? 'unreadable' : 'open' );
		}
		if ( array() !== $results ) {
			$plugin->logger()->log( 'info', 'Polling checked ' . count( $results ) . ' order(s).', $results );
		}
		return $results;
	}
}
