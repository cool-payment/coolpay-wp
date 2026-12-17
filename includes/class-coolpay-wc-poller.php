<?php
/**
 * Polling fallback for stores whose firewall blocks CoolPay callbacks.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every 10 minutes (Action Scheduler), reads the checkout sessions of unpaid CoolPay orders and applies them: a
 * completed session completes the order (also a failed or cancelled one: a late payment wins), and a pending order
 * is cancelled when all its sessions have expired. Only orders whose sessions are not settled yet are read (they
 * carry the "last checked" time), least recently checked first, so every such order gets its turn. An order with a
 * payment claimed but not marked paid yet (a fault between the two steps) is finished, also when it is on hold.
 */
final class CoolPay_WC_Poller {

	const HOOK = 'coolpay_wc_poll_pending';

	const GROUP = 'coolpay-for-woocommerce';

	/** Seconds between two runs. */
	const INTERVAL = 600;

	/** Orders older than this (seconds) are not checked any more. */
	const MAX_AGE = 2592000;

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
				// On hold only for a payment claimed but not marked paid yet (see below).
				'status'         => array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-on-hold' ),
				'date_created'   => '>' . ( time() - self::MAX_AGE ),
				// Only orders with an unsettled session have this meta; it is removed once nothing can change.
				'meta_key'       => CoolPay_WC_Order_Adapter::META_LAST_CHECKED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small set: unsettled CoolPay orders only.
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
				'limit'          => self::BATCH,
				'return'         => 'ids',
			)
		);
		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			// A paid order needs no more checks; one whose claimed payment is not marked paid yet does (it is finished).
			if ( ! $order instanceof WC_Order || ( '' !== (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_PAID_REFERENCE )
				&& '' === CoolPay_WC_Order_Adapter::unfinished_reference( $order ) ) ) {
				$results[ $order_id ] = 'skipped';
				if ( $order instanceof WC_Order ) {
					$order->delete_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED );
					$order->save_meta_data();
				}
				continue;
			}
			if ( $order->has_status( 'on-hold' ) && '' === CoolPay_WC_Order_Adapter::unfinished_reference( $order ) ) {
				// Staff review it (as before): no read, out of polling.
				$results[ $order_id ] = 'skipped';
				$order->delete_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED );
				$order->save_meta_data();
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
