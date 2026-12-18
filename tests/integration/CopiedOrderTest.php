<?php
/**
 * CoolPay data belongs to exactly one order: copies of it on another order are foreign.
 *
 * @package CoolPay_For_WooCommerce
 */

/**
 * An order's CoolPay meta copied to another order (an order duplication plugin, an import, a subscription renewal
 * copying meta) never pays, blocks, or resumes the copy, on any path: callback, polling, status page, pay page. The
 * original still finishes, and the copy can be paid with its own session.
 */
final class CopiedOrderTest extends CoolPay_IT_TestCase {

	/**
	 * Whether the fake CoolPay is unreachable.
	 *
	 * @var bool
	 */
	private $offline = false;

	public function fake_coolpay( $pre, $args, $url ) {
		return $this->offline ? $pre : parent::fake_coolpay( $pre, $args, $url );
	}

	/**
	 * Copies every `_coolpay_*` meta of an order to another, as an order duplication or import does.
	 *
	 * @param int $from Original.
	 * @param int $to   Copy.
	 */
	private function copy_coolpay_meta( $from, $to ) {
		$source = CoolPay_WC_Order_Store::fresh_order( $from );
		$copy   = CoolPay_WC_Order_Store::fresh_order( $to );
		$copied = 0;
		foreach ( $source->get_meta_data() as $meta ) {
			if ( 0 === strpos( $meta->key, '_coolpay_' ) ) {
				$copy->update_meta_data( $meta->key, $meta->value );
				++$copied;
			}
		}
		$copy->save();
		$this->assertGreaterThan( 5, $copied );
	}

	/**
	 * The copy holds none of the original's CoolPay data as its own, nothing reads or applies it, the original's
	 * payment never reaches it, and it is paid with its own session afterwards.
	 *
	 * @param int    $copy_id     Copy.
	 * @param int    $original_id Original.
	 * @param string $reference   The original's payment reference.
	 * @param array  $session     The original's session.
	 */
	private function assert_copy_is_foreign_and_payable( $copy_id, $original_id, $reference, array $session ) {
		$copy = CoolPay_WC_Order_Store::fresh_order( $copy_id );
		$this->assertSame( array(), CoolPay_WC_Order_Adapter::sessions( $copy ), 'no session of its own' );
		$this->assertSame( '', CoolPay_WC_Order_Adapter::unfinished_reference( $copy ), 'no claim of its own' );
		$this->assertNull( CoolPay_WC_Checkout_Session::stored( $copy ), 'the copied session is never reused' );
		$this->assertFalse( CoolPay_WC_Order_Adapter::has_live_payment_review( $copy ) );
		$this->assertTrue( CoolPay_WC_Payment_State::may_auto_cancel( ( new CoolPay_WC_Order_Adapter( $copy ) )->get_state(), 'sandbox', time() ), 'copied data never blocks WooCommerce' );

		// The polling action and the status page: nothing to read or apply.
		$reads = count( $this->reads );
		$this->assertFalse( $this->check( $copy_id, 'poll' ) );
		$this->assertFalse( $this->check( $copy_id, 'status_check' ) );
		$this->assertCount( $reads, $this->reads, 'no session read for the copy' );
		$this->assertTrue( CoolPay_WC_Order_Adapter::sessions( CoolPay_WC_Order_Store::fresh_order( $copy_id ) ) === array() );

		// A callback for the original's payment that names the copy finds no order.
		$named = $this->send_callback( CoolPay_WC_Session_Payload::merchant_ref( CoolPay_WC_Settings::prefix(), $copy_id ), $reference );
		$this->assertSame( array( 'result' => 'ignored', 'reason' => 'unknown_order' ), $named['body'] );

		$copy = CoolPay_WC_Order_Store::fresh_order( $copy_id );
		$this->assertTrue( $copy->has_status( 'pending' ) );
		$this->assertFalse( CoolPay_WC_Order_Adapter::is_paid_order( $copy ) );
		$this->assertSame( '', $copy->get_transaction_id() );
		$this->assertSame( 0, $this->marked_notes( $copy_id, 'paid:' . $reference ) );

		// The copy gets and pays its own session.
		$own = $this->open_session( $copy_id );
		$this->assertNotSame( $session['id'], $own['id'] );
		$this->assertNotSame( $session['merchant_ref'], $own['merchant_ref'] );
		$this->assertSame( array( $own['id'] ), CoolPay_WC_Sessions::ids( CoolPay_WC_Order_Adapter::sessions( CoolPay_WC_Order_Store::fresh_order( $copy_id ) ) ), 'only its own session' );
		$paid = self::reference();
		$this->pay( $own['id'], $paid );
		$this->assertSame( 'complete', $this->send_callback( $own['merchant_ref'], $paid )['body']['result'] );
		$copy = CoolPay_WC_Order_Store::fresh_order( $copy_id );
		$this->assertTrue( $copy->has_status( 'processing' ) );
		$this->assertSame( $paid, $copy->get_transaction_id() );
		$this->assertSame( 1, $this->marked_notes( $copy_id, 'paid:' . $paid ) );
		$this->assertSame( 0, $this->marked_notes( $copy_id, 'paid:' . $reference ) );
		$this->assertSame( 'replay', $this->check( $copy_id, 'poll' )['reason'] );
		$this->assertSame( 0, $this->marked_notes( $original_id, 'paid:' . $paid ), 'the copy\'s payment never reaches the original' );
	}

	public function test_copy_of_a_paid_order_is_never_completed_with_its_payment(): void {
		$original = (int) $this->new_order()->get_id();
		$session  = $this->open_session( $original );
		$paid     = self::reference();
		$this->pay( $session['id'], $paid );
		$this->assertSame( 'complete', $this->send_callback( $session['merchant_ref'], $paid )['body']['result'] );

		$copy = (int) $this->new_order()->get_id();
		$this->copy_coolpay_meta( $original, $copy );

		// The reviewer's case: the pay page of the copy while CoolPay cannot be reached.
		$this->offline = true;
		try {
			$this->ensure( $copy );
			$this->fail( 'the copy needs its own session, which cannot be created offline' );
		} catch ( CoolPay_WC_Payment_Exception $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->offline = false;
		$this->assertTrue( CoolPay_WC_Order_Store::fresh_order( $copy )->has_status( 'pending' ) );

		$this->assert_copy_is_foreign_and_payable( $copy, $original, $paid, $session );

		// The original is unchanged: paid once, its payment's callback is a replay.
		$this->assertSame( 'replay', $this->send_callback( $session['merchant_ref'], $paid )['body']['reason'] );
		$this->assertSame( 1, $this->marked_notes( $original, 'paid:' . $paid ) );
		$this->assertSame( $paid, CoolPay_WC_Order_Store::fresh_order( $original )->get_transaction_id() );
	}

	public function test_copy_of_an_order_with_an_open_session_paid_afterwards_completes_only_the_original(): void {
		$original = (int) $this->new_order()->get_id();
		$session  = $this->open_session( $original );
		$copy     = (int) $this->new_order()->get_id();
		$this->copy_coolpay_meta( $original, $copy );

		// The customer pays the original's session after the copy was made.
		$paid = self::reference();
		$this->pay( $session['id'], $paid );
		$this->assert_copy_is_foreign_and_payable( $copy, $original, $paid, $session );

		// The original is completed by its own payment (here the polling action, then the callback is a replay).
		$this->assertSame( 'complete', $this->check( $original, 'poll' )['action'] );
		$this->assertSame( 'replay', $this->send_callback( $session['merchant_ref'], $paid )['body']['reason'] );
		$this->assertSame( $paid, CoolPay_WC_Order_Store::fresh_order( $original )->get_transaction_id() );
		$this->assertSame( 1, $this->marked_notes( $original, 'paid:' . $paid ) );
	}

	public function test_copy_of_an_order_with_a_claimed_unfinished_payment_never_finishes_it(): void {
		$original = (int) $this->new_order()->get_id();
		$session  = $this->open_session( $original );
		$paid     = self::reference();
		$this->pay( $session['id'], $paid );
		// Another plugin's hook fails once: the payment is claimed, WooCommerce did not mark the order paid.
		$fail = static function () {
			throw new RuntimeException( 'a hook failed' );
		};
		add_action( 'woocommerce_pre_payment_complete', $fail );
		$this->assertSame( 500, $this->send_callback( $session['merchant_ref'], $paid )['status'] );
		remove_action( 'woocommerce_pre_payment_complete', $fail );
		$this->assertSame( $paid, CoolPay_WC_Order_Adapter::unfinished_reference( CoolPay_WC_Order_Store::fresh_order( $original ) ) );

		$copy = (int) $this->new_order()->get_id();
		$this->copy_coolpay_meta( $original, $copy );

		// The pay page of the copy, offline: it never finishes the original's payment on the copy.
		$this->offline = true;
		try {
			$this->ensure( $copy );
			$this->fail( 'the copy needs its own session, which cannot be created offline' );
		} catch ( CoolPay_WC_Payment_Exception $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->offline = false;

		$this->assert_copy_is_foreign_and_payable( $copy, $original, $paid, $session );

		// The original finishes its own payment, with one note.
		$this->assertSame( array( 'complete', 'resume' ), array_values( array_intersect_key( $this->check( $original, 'poll' ), array_flip( array( 'action', 'reason' ) ) ) ) );
		$this->assertSame( $paid, CoolPay_WC_Order_Store::fresh_order( $original )->get_transaction_id() );
		$this->assertSame( 1, $this->marked_notes( $original, 'paid:' . $paid ) );
	}

	public function test_a_session_read_naming_another_order_never_completes(): void {
		$order_id = (int) $this->new_order()->get_id();
		$session  = $this->open_session( $order_id );
		$paid     = self::reference();
		$this->pay( $session['id'], $paid );
		foreach ( array( 'merchant_ref', 'payment' ) as $where ) {
			$read = $this->coolpay[ $session['id'] ];
			if ( 'payment' === $where ) {
				$this->coolpay[ $session['id'] ]['payment']['merchant_ref'] = 'WC-999999';
			} else {
				$this->coolpay[ $session['id'] ]['merchant_ref'] = 'WC-999999';
			}
			$this->assertNull( $this->check( $order_id, 'poll' ), $where );
			$this->assertNull( $this->check( $order_id, 'status_check' ), $where );
			$order = CoolPay_WC_Order_Store::fresh_order( $order_id );
			$this->assertTrue( $order->has_status( 'pending' ), $where );
			$this->assertSame( CoolPay_WC_Sessions::OPEN, $this->session_status( $order_id, $session['id'] ), $where );
			$this->coolpay[ $session['id'] ] = $read;
		}
		// Read as it is: the payment completes its own order.
		$this->assertSame( 'complete', $this->check( $order_id, 'poll' )['action'] );
	}

	public function test_a_callback_finds_its_order_after_the_prefix_changed_and_never_the_copy(): void {
		$order_id = (int) $this->new_order()->get_id();
		$session  = $this->open_session( $order_id );
		$copy     = (int) $this->new_order()->get_id();
		$this->copy_coolpay_meta( $order_id, $copy );
		$paid = self::reference();
		$this->pay( $session['id'], $paid );

		// The prefix is changed after the session was created: the order is looked up by its stored merchant_ref
		// (the copy carries the same merchant_ref, but it is not the copy's own).
		$this->hook(
			'option_' . CoolPay_WC_Settings::OPTION,
			static function ( $settings ) {
				return array( 'merchant_ref_prefix' => 'TOKO-' ) + (array) $settings;
			},
			10,
			1
		);
		$this->assertSame( 'TOKO-', CoolPay_WC_Settings::prefix() );
		$this->assertSame( $order_id, CoolPay_WC_Plugin::instance()->store()->find_order_id( $session['merchant_ref'] ) );
		$this->assertSame( 'complete', $this->send_callback( $session['merchant_ref'], $paid )['body']['result'] );
		$this->assertSame( $paid, CoolPay_WC_Order_Store::fresh_order( $order_id )->get_transaction_id() );
		$this->assertTrue( CoolPay_WC_Order_Store::fresh_order( $copy )->has_status( 'pending' ) );
		$this->assertSame( 0, $this->marked_notes( $copy, 'paid:' . $paid ) );
	}

	public function test_data_stored_before_orders_were_bound_counts_only_on_its_own_order(): void {
		// The format of orders from before this version: no order ID stored, sessions without their order, the
		// claim stored as `_coolpay_paid_reference` (not read any more).
		$legacy  = (int) $this->new_order()->get_id();
		$session = $this->open_session( $legacy );
		$order   = CoolPay_WC_Order_Store::fresh_order( $legacy );
		$list    = array();
		foreach ( (array) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSIONS ) as $entry ) {
			unset( $entry['order_id'], $entry['merchant_ref'] );
			$list[] = $entry;
		}
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_SESSIONS, $list );
		$order->delete_meta_data( CoolPay_WC_Order_Adapter::META_ORDER_ID );
		$order->update_meta_data( '_coolpay_paid_reference', 'ITEST-LEGACY-CLAIM' );
		$order->save();
		$order = CoolPay_WC_Order_Store::fresh_order( $legacy );
		$this->assertSame( array( $session['id'] ), CoolPay_WC_Sessions::ids( CoolPay_WC_Order_Adapter::sessions( $order ) ), 'its own sessions, by its merchant_ref' );
		$this->assertSame( '', CoolPay_WC_Order_Adapter::unfinished_reference( $order ), 'an old claim is not read' );

		// A copy of the old format on another order is foreign.
		$copy = (int) $this->new_order()->get_id();
		$this->copy_coolpay_meta( $legacy, $copy );
		$this->assertSame( array(), CoolPay_WC_Order_Adapter::sessions( CoolPay_WC_Order_Store::fresh_order( $copy ) ) );

		// The legacy order is paid by its own payment as before, with one note.
		$paid = self::reference();
		$this->pay( $session['id'], $paid );
		$this->assertSame( 'complete', $this->send_callback( $session['merchant_ref'], $paid )['body']['result'] );
		$this->assertSame( 'replay', $this->check( $legacy, 'poll' )['reason'] );
		$this->assertSame( 1, $this->marked_notes( $legacy, 'paid:' . $paid ) );
		$this->assertSame( array(), CoolPay_WC_Order_Adapter::sessions( CoolPay_WC_Order_Store::fresh_order( $copy ) ) );
		$this->assertTrue( CoolPay_WC_Order_Store::fresh_order( $copy )->has_status( 'pending' ) );
	}

	public function test_subscription_renewals_do_not_copy_coolpay_meta(): void {
		$data = array(
			'_billing_phone'      => '081234567890',
			'_coolpay_claim'      => array( 'reference' => 'ITEST-1' ),
			'_coolpay_session_id' => 'cs_1',
		);
		foreach ( array( 'wc_subscriptions_renewal_order_data', 'wc_subscriptions_resubscribe_order_data', 'wc_subscriptions_subscription_data' ) as $filter ) {
			$this->assertSame( array( '_billing_phone' => '081234567890' ), apply_filters( $filter, $data, null, null ), $filter );
		}
		$rows = array(
			array(
				'meta_key'   => '_coolpay_claim', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'x', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			),
			array(
				'meta_key'   => '_billing_phone', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => '081234567890', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			),
		);
		foreach ( array( 'wcs_renewal_order_meta', 'wcs_resubscribe_order_meta', 'wcs_subscription_meta' ) as $filter ) {
			$this->assertSame( array( $rows[1] ), apply_filters( $filter, $rows, null, null ), $filter );
		}
	}
}
