<?php
/**
 * The payment state machine.
 *
 * @package CoolPay_For_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Tests CoolPay_WC_Payment_State::decide().
 */
final class PaymentStateTest extends TestCase {

	const CONFIG = array(
		'mode'          => 'sandbox',
		'merchant_code' => 'MRC-7606899',
	);

	/**
	 * An unpaid pending order of Rp 60.000.
	 *
	 * @param array $overrides Overrides.
	 * @return array
	 */
	private function order( array $overrides = array() ) {
		// `mode`: the mode of the order's one session (null: no session).
		$mode = array_key_exists( 'mode', $overrides ) ? $overrides['mode'] : 'sandbox';
		unset( $overrides['mode'] );
		return array_replace(
			array(
				'status'         => 'pending',
				'paid'           => false,
				'paid_reference' => '',
				'amount'         => 60000,
				'currency'       => 'IDR',
				'sessions'       => null === $mode ? array() : array( $this->session( 'sess-1', $mode ) ),
				'merchant_refs'  => null === $mode ? array() : array( 'WC-21' ),
			),
			$overrides
		);
	}

	/**
	 * A session of the order.
	 *
	 * @param string $id     Session ID.
	 * @param string $mode   Mode.
	 * @param int    $amount Amount.
	 * @return array
	 */
	private function session( $id, $mode = 'sandbox', $amount = 60000 ) {
		return array(
			'id'         => $id,
			'mode'       => $mode,
			'amount'     => $amount,
			'expires_at' => time() + 3600,
			'attempt'    => 1,
			'status'     => 'open',
			'order_id'   => 21,
			'merchant_ref' => 'WC-21',
		);
	}

	/**
	 * A callback event.
	 *
	 * @param string $status    PAID, FAILED, or EXPIRED.
	 * @param string $reference Reference.
	 * @param array  $overrides Overrides.
	 * @return array
	 */
	private function event( $status, $reference = 'TEST-0007', array $overrides = array() ) {
		return array_replace(
			array(
				'status'        => $status,
				'reference'     => $reference,
				'merchant_ref'  => 'WC-21',
				'amount'        => 60000,
				'sandbox'       => true,
				'merchant_code' => 'MRC-7606899',
			),
			$overrides
		);
	}

	/**
	 * Asserts the action and reason of a decision.
	 *
	 * @param string $action   Expected action.
	 * @param string $reason   Expected reason.
	 * @param array  $decision Decision.
	 */
	private function assertDecision( $action, $reason, array $decision ): void {
		$this->assertSame( $action . ':' . $reason, $decision['action'] . ':' . $decision['reason'] );
	}

	public function test_paid_completes_a_pending_order(): void {
		$decision = CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID' ), self::CONFIG );
		$this->assertDecision( 'complete', 'paid', $decision );
	}

	public function test_late_paid_wins_over_cancelled_and_failed_orders(): void {
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order( array( 'status' => 'cancelled' ) ), $this->event( 'PAID' ), self::CONFIG ) );
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order( array( 'status' => 'failed' ) ), $this->event( 'PAID' ), self::CONFIG ) );
	}

	public function test_second_paid_reference_is_a_duplicate_payment(): void {
		$paid = $this->order(
			array(
				'status'         => 'processing',
				'paid'           => true,
				'paid_reference' => 'TEST-0007',
			)
		);
		$this->assertDecision( 'duplicate', 'duplicate_payment', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'PAID', 'TEST-0008' ), self::CONFIG ) );
	}

	public function test_same_paid_reference_on_a_paid_order_is_ignored(): void {
		$paid = $this->order(
			array(
				'status'         => 'processing',
				'paid'           => true,
				'paid_reference' => 'TEST-0007',
			)
		);
		$this->assertDecision( 'ignore', 'replay', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'PAID' ), self::CONFIG ) );
		// Paid in WooCommerce with this reference as its transaction ID (no claim stored): the same.
		$legacy = $this->order(
			array(
				'status'         => 'processing',
				'paid'           => true,
				'transaction_id' => 'TEST-0007',
			)
		);
		$this->assertDecision( 'ignore', 'replay', CoolPay_WC_Payment_State::decide( $legacy, $this->event( 'PAID' ), self::CONFIG ) );
		$this->assertDecision( 'duplicate', 'duplicate_payment', CoolPay_WC_Payment_State::decide( $legacy, $this->event( 'PAID', 'TEST-0008' ), self::CONFIG ) );
	}

	public function test_event_key_alone_is_never_proof_that_a_payment_was_recorded(): void {
		// Event keys of an earlier attempt that was cut short, nothing else recorded: the payment is processed again.
		$cut = $this->order( array( 'processed' => array( 'PAID:TEST-0007', 'FAILED:TEST-0007', 'EXPIRED:session-sess-1' ) ) );
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $cut, $this->event( 'PAID' ), self::CONFIG ) );
		$this->assertDecision( 'cancel', 'expired', CoolPay_WC_Payment_State::decide( $cut + array( 'session_ended' => true ), $this->event( 'EXPIRED', 'session-sess-1' ), self::CONFIG ) );
		// A claim that WooCommerce did not mark paid: finished, never a replay.
		$claimed = $this->order( array( 'paid_reference' => 'TEST-0007', 'unfinished_reference' => 'TEST-0007' ) );
		$this->assertDecision( 'complete', 'resume', CoolPay_WC_Payment_State::decide( $claimed, $this->event( 'PAID' ), self::CONFIG ) );
	}

	public function test_replay_only_when_the_order_holds_the_outcome(): void {
		$order = $this->order();
		$this->assertFalse( CoolPay_WC_Payment_State::holds_outcome( $order, 'TEST-0007' ) );
		// A recorded hold for this reference (amount or currency mismatch).
		$held = array_replace( $order, array( 'status' => 'on-hold', 'mismatch_reference' => 'TEST-0007' ) );
		$this->assertTrue( CoolPay_WC_Payment_State::holds_outcome( $held, 'TEST-0007' ) );
		$this->assertDecision( 'ignore', 'replay', CoolPay_WC_Payment_State::decide( $held, $this->event( 'PAID', 'TEST-0007', array( 'amount' => 50000 ) ), self::CONFIG ) );
		// A recorded duplicate payment.
		$paid = array_replace( $order, array( 'status' => 'processing', 'paid' => true, 'paid_reference' => 'TEST-0001', 'duplicates' => array( 'TEST-0007' ) ) );
		$this->assertDecision( 'ignore', 'replay', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'PAID' ), self::CONFIG ) );
		$this->assertDecision( 'duplicate', 'duplicate_payment', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'PAID', 'TEST-0009' ), self::CONFIG ) );
		// Claimed but not marked paid: not an outcome (the session stays unsettled until WooCommerce marks it paid).
		$claimed = array_replace( $order, array( 'paid_reference' => 'TEST-0007', 'unfinished_reference' => 'TEST-0007' ) );
		$this->assertFalse( CoolPay_WC_Payment_State::holds_outcome( $claimed, 'TEST-0007' ) );
		$this->assertTrue( CoolPay_WC_Payment_State::holds_outcome( array_replace( $claimed, array( 'paid' => true, 'unfinished_reference' => '' ) ), 'TEST-0007' ) );
		// WooCommerce saved the paid status, the record of the claim was not saved: finished by the retry, not a replay.
		$unrecorded = array_replace(
			$claimed,
			array(
				'status'         => 'processing',
				'paid'           => true,
				'transaction_id' => 'TEST-0007',
			)
		);
		$this->assertFalse( CoolPay_WC_Payment_State::holds_outcome( $unrecorded, 'TEST-0007' ) );
		$this->assertDecision( 'complete', 'resume', CoolPay_WC_Payment_State::decide( $unrecorded, $this->event( 'PAID' ), self::CONFIG ) );
		$this->assertDecision( 'duplicate', 'duplicate_payment', CoolPay_WC_Payment_State::decide( $unrecorded, $this->event( 'PAID', 'TEST-0008' ), self::CONFIG ) );
		$this->assertDecision( 'note', 'late_after_paid', CoolPay_WC_Payment_State::decide( $unrecorded, $this->event( 'EXPIRED', 'TEST-0009' ), self::CONFIG ) );
	}

	public function test_payment_for_another_order_never_changes_this_one(): void {
		// The merchant_ref names another order (CoolPay data copied to this order, or a misrouted read).
		foreach ( array( 'WC-22', 'WC-211', '', null ) as $ref ) {
			$this->assertDecision( 'ignore', 'other_order', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'merchant_ref' => $ref ) ), self::CONFIG ) );
			$this->assertDecision( 'ignore', 'other_order', CoolPay_WC_Payment_State::decide( $this->order( array( 'session_ended' => true ) ), $this->event( 'EXPIRED', 'session-sess-1', array( 'merchant_ref' => $ref ) ), self::CONFIG ) );
		}
		// A claim copied from another order is not a claim of this order: the adapter leaves it out.
		$this->assertNull( CoolPay_WC_Order_Adapter::own_claim( array( 'reference' => 'TEST-0007', 'order_id' => 212, 'merchant_ref' => 'WC-212' ), 213 ) );
		$this->assertNull( CoolPay_WC_Order_Adapter::own_claim( array( 'reference' => 'TEST-0007', 'order_id' => 213, 'merchant_ref' => 'WC-212' ), 213 ) );
		$this->assertNull( CoolPay_WC_Order_Adapter::own_claim( array( 'reference' => 'TEST-0007' ), 213 ) );
		$this->assertNull( CoolPay_WC_Order_Adapter::own_claim( 'TEST-0007', 213 ) );
		$this->assertSame( 'TEST-0007', CoolPay_WC_Order_Adapter::own_claim( array( 'reference' => 'TEST-0007', 'order_id' => 213, 'merchant_ref' => 'SHOP-213' ), 213 )['reference'] );
	}

	public function test_late_expired_or_failed_after_paid_never_changes_the_order(): void {
		$paid = $this->order(
			array(
				'status'         => 'processing',
				'paid'           => true,
				'paid_reference' => 'TEST-0008',
			)
		);
		$this->assertDecision( 'note', 'late_after_paid', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'EXPIRED' ), self::CONFIG ) );
		$this->assertDecision( 'note', 'late_after_paid', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'FAILED' ), self::CONFIG ) );
	}

	public function test_amount_mismatch_holds_the_order(): void {
		$this->assertDecision( 'hold', 'amount_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'amount' => 50000 ) ), self::CONFIG ) );
		$this->assertDecision( 'hold', 'amount_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'amount' => null ) ), self::CONFIG ) );
	}

	public function test_failed_bill_is_only_a_note_on_a_pending_order(): void {
		$this->assertDecision( 'note', 'bill_failed', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'FAILED' ), self::CONFIG ) );
	}

	public function test_expired_cancels_only_when_the_session_ended(): void {
		$this->assertDecision( 'cancel', 'expired', CoolPay_WC_Payment_State::decide( $this->order( array( 'session_ended' => true ) ), $this->event( 'EXPIRED' ), self::CONFIG ) );
		$this->assertDecision( 'note', 'session_open', CoolPay_WC_Payment_State::decide( $this->order( array( 'session_ended' => false ) ), $this->event( 'EXPIRED' ), self::CONFIG ) );
		// Unknown session state: a bill expired, but another one may still be paid. Never cancel on a guess.
		$this->assertDecision( 'note', 'session_open', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'EXPIRED' ), self::CONFIG ) );
	}

	public function test_failed_bill_never_cancels_the_order(): void {
		// Bill-level: a note only, the order stays pending (no WooCommerce "failed" status, no failed-order e-mail),
		// whatever the sessions.
		foreach ( array( true, false, null ) as $ended ) {
			$this->assertDecision( 'note', 'bill_failed', CoolPay_WC_Payment_State::decide( $this->order( array( 'session_ended' => $ended ) ), $this->event( 'FAILED' ), self::CONFIG ) );
		}
		// A later payment still completes the order, also one that staff marked failed.
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order( array( 'status' => 'failed' ) ), $this->event( 'PAID', 'TEST-0008' ), self::CONFIG ) );
		// An expired bill on an order that is not pending is only a note.
		$this->assertDecision( 'note', 'not_pending', CoolPay_WC_Payment_State::decide( $this->order( array( 'status' => 'failed', 'session_ended' => true ) ), $this->event( 'EXPIRED' ), self::CONFIG ) );
	}

	public function test_order_with_a_live_payment_waiting_for_staff_is_never_cancelled(): void {
		$order = $this->order(
			array(
				'session_ended'       => true,
				'live_payment_review' => true,
			)
		);
		$this->assertDecision( 'note', 'staff_review', CoolPay_WC_Payment_State::decide( $order, $this->event( 'EXPIRED' ), self::CONFIG ) );
		// A payment still completes it.
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $order, $this->event( 'PAID', 'TEST-0009' ), self::CONFIG ) );
	}

	public function test_paid_event_for_a_non_rupiah_order_is_held_never_completed(): void {
		foreach ( array( 'USD', 'idr ', '', null ) as $currency ) {
			$this->assertDecision( 'hold', 'currency_mismatch', CoolPay_WC_Payment_State::decide( $this->order( array( 'currency' => $currency ) ), $this->event( 'PAID' ), self::CONFIG ) );
		}
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order( array( 'currency' => 'idr' ) ), $this->event( 'PAID' ), self::CONFIG ) );
	}

	public function test_order_without_a_session_of_this_site_is_never_changed(): void {
		foreach ( array( 'PAID', 'FAILED', 'EXPIRED' ) as $status ) {
			$this->assertDecision( 'ignore', 'no_session', CoolPay_WC_Payment_State::decide( $this->order( array( 'mode' => null, 'session_ended' => true ) ), $this->event( $status ), self::CONFIG ) );
		}
	}

	public function test_paid_needs_a_session_of_the_same_mode_and_amount(): void {
		// The order total is Rp 60.000 but its only session was created for Rp 55.000.
		$order = $this->order( array( 'sessions' => array( $this->session( 'sess-1', 'sandbox', 55000 ) ) ) );
		$this->assertDecision( 'hold', 'amount_mismatch', CoolPay_WC_Payment_State::decide( $order, $this->event( 'PAID' ), self::CONFIG ) );

		// A second session for the new total: paid.
		$order['sessions'][] = $this->session( 'sess-2' );
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $order, $this->event( 'PAID' ), self::CONFIG ) );
	}

	public function test_result_of_a_session_that_is_not_one_of_the_orders_is_ignored(): void {
		$this->assertDecision( 'ignore', 'stale_session', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'session_id' => 'sess-other' ) ), self::CONFIG ) );
		$this->assertDecision( 'ignore', 'stale_session', CoolPay_WC_Payment_State::decide( $this->order( array( 'session_ended' => true ) ), $this->event( 'EXPIRED', 'session-x', array( 'session_id' => 'sess-other' ) ), self::CONFIG ) );
	}

	public function test_payment_on_an_older_session_pays_the_order(): void {
		$order               = $this->order();
		$order['sessions'][] = $this->session( 'sess-2' );
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $order, $this->event( 'PAID', 'TEST-0007', array( 'session_id' => 'sess-1' ) ), self::CONFIG ) );
	}

	public function test_failed_or_expired_leave_non_pending_orders_alone(): void {
		$this->assertDecision( 'note', 'not_pending', CoolPay_WC_Payment_State::decide( $this->order( array( 'status' => 'cancelled' ) ), $this->event( 'FAILED' ), self::CONFIG ) );
		$this->assertDecision( 'note', 'not_pending', CoolPay_WC_Payment_State::decide( $this->order( array( 'status' => 'on-hold' ) ), $this->event( 'EXPIRED' ), self::CONFIG ) );
	}

	public function test_mode_mismatch_is_ignored(): void {
		$live = array(
			'mode'          => 'live',
			'merchant_code' => '',
		);
		$this->assertDecision( 'ignore', 'mode_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID' ), $live ) );
		$this->assertDecision( 'ignore', 'mode_mismatch', CoolPay_WC_Payment_State::decide( $this->order( array( 'mode' => 'live' ) ), $this->event( 'PAID' ), self::CONFIG ) );
		$this->assertDecision( 'ignore', 'mode_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'sandbox' => null ) ), self::CONFIG ) );
		$this->assertDecision( 'ignore', 'mode_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'sandbox' => 1 ) ), self::CONFIG ) );
	}

	public function test_paid_only_when_event_mode_equals_the_active_mode_and_the_order_mode(): void {
		$live = array(
			'mode'          => 'live',
			'merchant_code' => '',
		);
		// A test payment never pays an order while the store is live, whatever the order's mode.
		foreach ( array( 'sandbox', 'live', null ) as $order_mode ) {
			$decision = CoolPay_WC_Payment_State::decide( $this->order( array( 'mode' => $order_mode ) ), $this->event( 'PAID', 'TEST-0007', array( 'mode' => 'sandbox' ) ), $live );
			$this->assertDecision( 'ignore', 'mode_mismatch', $decision );
		}
		// The verifying secret's mode must agree with the sandbox flag.
		$this->assertDecision( 'ignore', 'mode_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'mode' => 'live' ) ), self::CONFIG ) );
		// No active mode configured: nothing is paid.
		$this->assertDecision( 'ignore', 'mode_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID' ), array( 'merchant_code' => '' ) ) );
		// Live event, live store, live order.
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order( array( 'mode' => 'live' ) ), $this->event( 'PAID', 'LIVE-0001', array( 'sandbox' => false, 'mode' => 'live' ) ), $live ) );
		// Test event, test store, test order.
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'mode' => 'sandbox' ) ), self::CONFIG ) );
	}

	public function test_merchant_code_never_drops_a_payment(): void {
		// The signature already proves the merchant: another code than expected is applied (the processor warns).
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'merchant_code' => 'MRC-1111111' ) ), self::CONFIG ) );
	}

	public function test_unknown_status_is_ignored(): void {
		$this->assertDecision( 'ignore', 'unknown_status', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'REFUNDED' ), self::CONFIG ) );
	}

	public function test_claimed_payment_not_marked_paid_is_resumed_never_a_replay(): void {
		// The claim was saved, then WooCommerce's payment step failed.
		$claimed = $this->order(
			array(
				'paid_reference'       => 'TEST-0007',
				'unfinished_reference' => 'TEST-0007',
			)
		);
		$decision = CoolPay_WC_Payment_State::decide( $claimed, $this->event( 'PAID' ), self::CONFIG );
		$this->assertDecision( 'complete', 'resume', $decision );

		// Another payment is a duplicate, and expired or failed bills never cancel it.
		$this->assertDecision( 'duplicate', 'duplicate_payment', CoolPay_WC_Payment_State::decide( $claimed, $this->event( 'PAID', 'TEST-0008' ), self::CONFIG ) );
		$this->assertDecision( 'note', 'late_after_paid', CoolPay_WC_Payment_State::decide( $claimed + array( 'session_ended' => true ), $this->event( 'EXPIRED', 'TEST-0009' ), self::CONFIG ) );
		// A test payment never finishes it in a live store.
		$this->assertDecision( 'ignore', 'mode_mismatch', CoolPay_WC_Payment_State::decide( $claimed, $this->event( 'PAID' ), array( 'mode' => 'live' ) + self::CONFIG ) );

		// Fully applied: a plain replay.
		$paid = array_replace( $claimed, array( 'paid' => true, 'unfinished_reference' => '', 'status' => 'processing' ) );
		$this->assertDecision( 'ignore', 'replay', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'PAID' ), self::CONFIG ) );
	}

	public function test_auto_cancel_follows_the_plugins_own_rule(): void {
		$now   = 1800000000;
		$ended = function ( $mode, $status, $ago = 600 ) use ( $now ) {
			return array(
				'id'         => 'sess-' . $mode . '-' . $status,
				'mode'       => $mode,
				'amount'     => 60000,
				'expires_at' => $now - $ago,
				'attempt'    => 1,
				'status'     => $status,
			);
		};
		$cancel = function ( array $overrides, $mode = 'sandbox' ) use ( $now ) {
			return CoolPay_WC_Payment_State::may_auto_cancel( $this->order( $overrides ), $mode, $now );
		};

		// Every session read as expired, past its end time plus the grace: WooCommerce may cancel.
		$this->assertTrue( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'expired' ) ) ) ) );
		$this->assertTrue( $cancel( array( 'sessions' => array() ) ), 'no CoolPay session: left to WooCommerce' );
		// Past its end time but never read.
		$this->assertFalse( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'open' ) ) ) ) );
		// Read as expired, but within the grace.
		$this->assertFalse( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'expired', 60 ) ) ) ) );
		// A claimed payment that WooCommerce did not mark paid, or one that is paid.
		$this->assertFalse( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'expired' ) ), 'paid_reference' => 'TEST-0007', 'unfinished_reference' => 'TEST-0007' ) ) );
		$this->assertFalse( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'expired' ) ), 'paid_reference' => 'TEST-0007', 'paid' => true ) ) );
		// A live payment waiting for staff.
		$this->assertFalse( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'expired' ) ), 'live_payment_review' => true ) ) );
		// A live session while the store is in test mode: never ended by its clock.
		$this->assertFalse( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'expired' ), $ended( 'live', 'open', 86400 ) ) ) ) );
		// A test session while the store is live: ended by its clock.
		$this->assertTrue( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'open' ), $ended( 'live', 'expired' ) ) ), 'live' ) );
		$this->assertFalse( $cancel( array( 'sessions' => array( $ended( 'sandbox', 'open', 60 ), $ended( 'live', 'expired' ) ) ), 'live' ) );
	}
}
