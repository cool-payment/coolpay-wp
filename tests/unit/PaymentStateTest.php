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
		return array_replace(
			array(
				'status'         => 'pending',
				'paid'           => false,
				'paid_reference' => '',
				'amount'         => 60000,
				'mode'           => 'sandbox',
				'processed'      => array(),
			),
			$overrides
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
		$this->assertTrue( $decision['record'] );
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
				'processed'      => array( 'PAID:TEST-0007' ),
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
		$this->assertDecision( 'ignore', 'already_paid', CoolPay_WC_Payment_State::decide( $paid, $this->event( 'PAID' ), self::CONFIG ) );
	}

	public function test_replayed_event_is_ignored(): void {
		$order    = $this->order( array( 'processed' => array( 'FAILED:TEST-0007' ) ) );
		$decision = CoolPay_WC_Payment_State::decide( $order, $this->event( 'FAILED' ), self::CONFIG );
		$this->assertDecision( 'ignore', 'replay', $decision );
		$this->assertFalse( $decision['record'] );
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

	public function test_failed_fails_a_pending_order(): void {
		$this->assertDecision( 'fail', 'failed', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'FAILED' ), self::CONFIG ) );
	}

	public function test_expired_cancels_only_when_the_session_ended(): void {
		$this->assertDecision( 'cancel', 'expired', CoolPay_WC_Payment_State::decide( $this->order( array( 'session_ended' => true ) ), $this->event( 'EXPIRED' ), self::CONFIG ) );
		$this->assertDecision( 'note', 'session_open', CoolPay_WC_Payment_State::decide( $this->order( array( 'session_ended' => false ) ), $this->event( 'EXPIRED' ), self::CONFIG ) );
		// Unknown session state: the bill expired, the order is cancelled; a late payment still wins.
		$this->assertDecision( 'cancel', 'expired', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'EXPIRED' ), self::CONFIG ) );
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

	public function test_merchant_code_must_match_when_configured(): void {
		$this->assertDecision( 'ignore', 'merchant_mismatch', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'merchant_code' => 'MRC-1111111' ) ), self::CONFIG ) );
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'merchant_code' => 'mrc-7606899' ) ), self::CONFIG ) );
		$unset = array(
			'mode'          => 'sandbox',
			'merchant_code' => '',
		);
		$this->assertDecision( 'complete', 'paid', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'PAID', 'TEST-0007', array( 'merchant_code' => 'MRC-1111111' ) ), $unset ) );
	}

	public function test_unknown_status_is_ignored(): void {
		$this->assertDecision( 'ignore', 'unknown_status', CoolPay_WC_Payment_State::decide( $this->order(), $this->event( 'REFUNDED' ), self::CONFIG ) );
	}
}
