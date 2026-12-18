<?php
/**
 * The polling action's status-check set: bounded by the sessions, fair to every order.
 *
 * @package CoolPay_For_WooCommerce
 */

/**
 * The set is bounded by each order's sessions (a fixed window after the latest session end), not by the order's
 * creation time; a claimed but unfinished payment never ages out; on-hold orders move to the back instead of leaving
 * or blocking the batch; an order that comes back to pending is checked again first. Each run only sees the orders of
 * the test (the site's other orders are left alone).
 */
final class PollerWindowTest extends CoolPay_IT_TestCase {

	/**
	 * Most orders per run (the plugin's batch is larger; small here to show the order of the queue).
	 *
	 * @var int
	 */
	private $limit = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->hook( 'woocommerce_order_query_args', array( $this, 'only_test_orders' ), 10, 1 );
	}

	/**
	 * Limits the polling query to the orders of this test.
	 *
	 * @param array $args Query.
	 * @return array
	 */
	public function only_test_orders( $args ) {
		if ( ( $args['meta_key'] ?? '' ) === CoolPay_WC_Order_Adapter::META_LAST_CHECKED ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['post__in'] = array() === $this->orders ? array( 0 ) : $this->orders;
			if ( $this->limit > 0 ) {
				$args['limit'] = $this->limit;
			}
		}
		return $args;
	}

	/**
	 * Moves the end time of every session of an order.
	 *
	 * @param int $order_id   Order ID.
	 * @param int $expires_at Unix time.
	 */
	private function end_sessions_at( $order_id, $expires_at ) {
		$order = CoolPay_WC_Order_Store::fresh_order( $order_id );
		$list  = array();
		foreach ( CoolPay_WC_Sessions::normalize( $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSIONS ) ) as $session ) {
			$list[] = array( 'expires_at' => $expires_at ) + $session;
		}
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSIONS, $list );
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSION_EXPIRES_AT, $expires_at );
		$order->save_meta_data();
	}

	/**
	 * The "last checked" time of an order ('' when it is not in the set).
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private function last_checked( $order_id ) {
		return (string) CoolPay_WC_Order_Store::fresh_order( $order_id )->get_meta( CoolPay_WC_Order_Adapter::META_LAST_CHECKED );
	}

	public function test_an_old_order_with_a_new_session_is_checked(): void {
		$order = $this->new_order();
		$order->set_date_created( time() - 90 * DAY_IN_SECONDS );
		$order->save();
		$order_id = (int) $order->get_id();
		$session  = $this->open_session( $order_id );

		$this->assertSame( array( $order_id => 'open' ), CoolPay_WC_Poller::run() );
		$this->assertNotSame( '', $this->last_checked( $order_id ), 'still in the set' );

		$paid = self::reference();
		$this->pay( $session['id'], $paid );
		$this->assertSame( array( $order_id => 'complete' ), CoolPay_WC_Poller::run() );
		$this->assertSame( $paid, CoolPay_WC_Order_Store::fresh_order( $order_id )->get_transaction_id() );
		$this->assertSame( '', $this->last_checked( $order_id ), 'paid: out of the set' );
	}

	public function test_an_order_leaves_the_set_a_fixed_window_after_its_latest_session_end(): void {
		$order_id = (int) $this->new_order()->get_id();
		$this->open_session( $order_id );

		// Still within the window: read.
		$this->end_sessions_at( $order_id, time() - CoolPay_WC_Poller::MAX_AGE + 3600 );
		$reads = count( $this->reads );
		CoolPay_WC_Poller::run();
		$this->assertCount( $reads + 1, $this->reads );
		$this->assertNotSame( '', $this->last_checked( $order_id ) );

		// Past the window: out of the set without a read.
		$this->end_sessions_at( $order_id, time() - CoolPay_WC_Poller::MAX_AGE - 1 );
		$this->assertSame( array( $order_id => 'skipped' ), CoolPay_WC_Poller::run() );
		$this->assertCount( $reads + 1, $this->reads );
		$this->assertSame( '', $this->last_checked( $order_id ) );
		$this->assertSame( array(), CoolPay_WC_Poller::run() );
	}

	public function test_a_claimed_unfinished_payment_never_ages_out(): void {
		$order_id = (int) $this->new_order()->get_id();
		$session  = $this->open_session( $order_id );
		$paid     = self::reference();
		$this->pay( $session['id'], $paid );
		$fail = static function () {
			throw new RuntimeException( 'a hook failed' );
		};
		add_action( 'woocommerce_pre_payment_complete', $fail );
		$this->assertSame( 500, $this->send_callback( $session['merchant_ref'], $paid )['status'] );
		remove_action( 'woocommerce_pre_payment_complete', $fail );

		$this->end_sessions_at( $order_id, time() - CoolPay_WC_Poller::MAX_AGE - 86400 );
		$this->assertSame( array( $order_id => 'complete' ), CoolPay_WC_Poller::run() );
		$this->assertSame( $paid, CoolPay_WC_Order_Store::fresh_order( $order_id )->get_transaction_id() );
		$this->assertSame( 1, $this->marked_notes( $order_id, 'paid:' . $paid ) );
	}

	public function test_on_hold_orders_move_to_the_back_and_are_checked_again_when_they_return_to_pending(): void {
		$held    = (int) $this->new_order()->get_id();
		$session = $this->open_session( $held );
		$waiting = (int) $this->new_order()->get_id();
		$this->open_session( $waiting );
		foreach ( array( $held => 1, $waiting => 2 ) as $order_id => $checked ) {
			$order = CoolPay_WC_Order_Store::fresh_order( $order_id );
			$order->update_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED, $checked );
			$order->save_meta_data();
		}
		// Staff put the first order on hold.
		CoolPay_WC_Order_Store::fresh_order( $held )->update_status( 'on-hold', 'Diperiksa staf.' );

		// One order per run: the on-hold order is skipped once and moves to the back, so it never blocks the batch.
		$this->limit = 1;
		$reads       = count( $this->reads );
		$this->assertSame( array( $held => 'skipped' ), CoolPay_WC_Poller::run() );
		$this->assertCount( $reads, $this->reads, 'an on-hold order is not read' );
		$this->assertGreaterThan( 2, (int) $this->last_checked( $held ), 'at the back of the queue, still in the set' );
		$this->assertSame( array( $waiting => 'open' ), CoolPay_WC_Poller::run() );

		// The customer paid meanwhile; staff move the order back to pending: it is checked first and completed.
		$paid = self::reference();
		$this->pay( $session['id'], $paid );
		CoolPay_WC_Order_Store::fresh_order( $held )->update_status( 'pending', 'Kembali menunggu pembayaran.' );
		$this->assertSame( '0', $this->last_checked( $held ), 'at the front of the queue' );
		$this->assertSame( array( $held => 'complete' ), CoolPay_WC_Poller::run() );
		$this->assertSame( $paid, CoolPay_WC_Order_Store::fresh_order( $held )->get_transaction_id() );
	}

	public function test_orders_with_only_copied_coolpay_data_leave_the_set(): void {
		$original = (int) $this->new_order()->get_id();
		$this->open_session( $original );
		$copy  = (int) $this->new_order()->get_id();
		$order = CoolPay_WC_Order_Store::fresh_order( $copy );
		foreach ( CoolPay_WC_Order_Store::fresh_order( $original )->get_meta_data() as $meta ) {
			if ( 0 === strpos( $meta->key, '_coolpay_' ) ) {
				$order->update_meta_data( $meta->key, $meta->value );
			}
		}
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED, 1 );
		$order->save();

		$reads   = count( $this->reads );
		$results = CoolPay_WC_Poller::run();
		$this->assertSame( 'skipped', $results[ $copy ] );
		$this->assertSame( 'open', $results[ $original ] );
		$this->assertCount( $reads + 1, $this->reads, 'only the original\'s session is read' );
		$this->assertSame( '', $this->last_checked( $copy ) );
	}
}
