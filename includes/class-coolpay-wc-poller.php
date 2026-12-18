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
 * is cancelled when all its sessions have expired. Only orders in the status-check set are read: they carry the "last
 * checked" time, least recently checked first, so every such order gets its turn. The set is bounded by each order's
 * own sessions (see CoolPay_WC_Plugin::mark_checked()): an order leaves it once paid, once every session is settled,
 * or MAX_AGE after the latest end time of its sessions; an order with a payment claimed but not marked paid yet (a
 * fault between the two steps) never leaves it and is finished, also when it is on hold.
 */
final class CoolPay_WC_Poller {

	const HOOK = 'coolpay_wc_poll_pending';

	const GROUP = 'coolpay-for-woocommerce';

	/** Seconds between two runs. */
	const INTERVAL = 600;

	/** Seconds after the latest end time of an order's sessions after which it is not checked any more. */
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
	 * @return array Order ID => decision action (or `skipped`/`unreadable`/`open`), for logging and tests.
	 */
	public static function run() {
		if ( ! CoolPay_WC_Settings::is_configured() ) {
			return array();
		}
		$plugin  = CoolPay_WC_Plugin::instance();
		$mode    = CoolPay_WC_Settings::mode();
		$results = array();
		$ids     = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'payment_method' => 'coolpay',
				// On hold only for a payment claimed but not marked paid yet (see below).
				'status'         => array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-on-hold' ),
				// The status-check set: only orders that may still change carry this meta (bounded by their sessions).
				'meta_key'       => CoolPay_WC_Order_Adapter::META_LAST_CHECKED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small set: unsettled CoolPay orders only.
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
				'limit'          => self::BATCH,
				'return'         => 'ids',
			)
		);
		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				$results[ $order_id ] = 'skipped';
				continue;
			}
			$unfinished = '' !== CoolPay_WC_Order_Adapter::unfinished_reference( $order );
			if ( ! $unfinished && ! CoolPay_WC_Plugin::stays_in_check_set( $order, $mode, time() ) ) {
				// Paid, every session settled, past the window, or no CoolPay session of its own (data copied from
				// another order): nothing to read, out of the set.
				$results[ $order_id ] = 'skipped';
				CoolPay_WC_Plugin::mark_checked( (int) $order_id, $mode );
				continue;
			}
			if ( ! $unfinished && $order->has_status( 'on-hold' ) ) {
				// Staff review it: no read now. It stays in the set at the back of the queue (so it never holds the
				// batch), and is read again in its turn, also after staff move it back to pending.
				$results[ $order_id ] = 'skipped';
				CoolPay_WC_Plugin::mark_checked( (int) $order_id, $mode );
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
