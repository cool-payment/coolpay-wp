<?php
/**
 * Callback handling and session sync, with WordPress and WooCommerce replaced by fakes.
 *
 * @package CoolPay_For_WooCommerce
 */

use CoolPay\Webhook;
use PHPUnit\Framework\TestCase;

/**
 * Tests CoolPay_WC_Payment_Processor.
 */
final class PaymentProcessorTest extends TestCase {

	const SECRET = 'cp_test_whsec_unit_test_secret_value';

	const LIVE_SECRET = 'cp_live_whsec_unit_test_live_secret';

	/**
	 * Store.
	 *
	 * @var FakeStore
	 */
	private $store;

	/**
	 * Logger.
	 *
	 * @var FakeLogger
	 */
	private $logger;

	/**
	 * Processor.
	 *
	 * @var CoolPay_WC_Payment_Processor
	 */
	private $processor;

	/**
	 * Order WC-21, Rp 60.000, pending.
	 *
	 * @var FakeOrder
	 */
	private $order;

	protected function setUp(): void {
		$this->store     = new FakeStore();
		$this->logger    = new FakeLogger();
		$this->order     = $this->store->add( new FakeOrder( 21, 60000 ), 'WC-21' );
		$this->processor = $this->processor( 'sandbox' );
	}

	/**
	 * A processor with both callback secrets saved.
	 *
	 * @param string $mode    Active mode.
	 * @param array  $secrets Callback secrets by mode.
	 * @return CoolPay_WC_Payment_Processor
	 */
	private function processor( $mode, array $secrets = array(
		'sandbox' => self::SECRET,
		'live'    => self::LIVE_SECRET,
	) ) {
		return new CoolPay_WC_Payment_Processor(
			$this->store,
			$this->logger,
			array(
				'callback_secrets' => $secrets,
				'mode'             => $mode,
				'merchant_code'    => 'MRC-7606899',
			)
		);
	}

	/**
	 * Asserts that a callback answer is 200 ignored with a reason and that the order was not even looked up.
	 *
	 * @param array  $result Handler answer.
	 * @param string $reason Reason.
	 */
	private function assertIgnoredWithoutTouchingTheOrder( array $result, $reason ) {
		$this->assertSame( 200, $result['status'] );
		$this->assertSame(
			array(
				'result' => 'ignored',
				'reason' => $reason,
			),
			$result['body']
		);
		$this->assertSame( array(), $this->store->calls, 'no lookup, lock, or load' );
		$last = end( $this->logger->lines );
		$this->assertContains( $last[0], array( 'warning', 'error' ), 'logged also when the debug log is off' );
		$this->assertStringContainsString( 'ignored', $last[1] );
		$this->assertSame( array(), $this->order->applied );
		$this->assertSame( array(), $this->order->notes );
		$this->assertFalse( $this->order->state['paid'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	/**
	 * A callback body as CoolPay sends it.
	 *
	 * @param string $status    PAID, FAILED, or EXPIRED.
	 * @param string $reference Reference.
	 * @param array  $overrides Overrides.
	 * @return string
	 */
	private function body( $status, $reference = 'TEST-0007', array $overrides = array() ) {
		$events = array(
			'PAID'    => 'payment.succeeded',
			'FAILED'  => 'payment.failed',
			'EXPIRED' => 'payment.expired',
		);
		return (string) json_encode(
			array_replace(
				array(
					'event'         => $events[ $status ],
					'reference'     => $reference,
					'merchant_code' => 'MRC-7606899',
					'merchant_ref'  => 'WC-21',
					'amount'        => 60000,
					'fee'           => 4000,
					'total_paid'    => 60000,
					'method'        => 'VA_BCA',
					'status'        => $status,
					'paid_at'       => 'PAID' === $status ? '2026-12-16T01:02:03.000Z' : null,
					'sandbox'       => true,
				),
				$overrides
			)
		);
	}

	/**
	 * Sends a correctly signed callback.
	 *
	 * @param string $body Raw body.
	 * @return array
	 */
	private function send( $body ) {
		return $this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::SECRET ) );
	}

	public function test_bad_signature_is_refused_with_401_and_changes_nothing(): void {
		$body   = $this->body( 'PAID' );
		$result = $this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, 'cp_test_whsec_wrong_secret' ) );

		$this->assertSame( 401, $result['status'] );
		$this->assertSame( array(), $this->store->calls );
		$this->assertSame( array(), $this->order->applied );
	}

	public function test_missing_signature_is_refused_with_401(): void {
		$this->assertSame( 401, $this->processor->handle_callback( 'POST', $this->body( 'PAID' ), null )['status'] );
		$this->assertSame( 401, $this->processor->handle_callback( 'POST', $this->body( 'PAID' ), 'sha256=nothex' )['status'] );
	}

	public function test_body_changed_after_signing_is_refused(): void {
		$body   = $this->body( 'PAID' );
		$forged = str_replace( '60000', '600', $body );
		$this->assertSame( 401, $this->processor->handle_callback( 'POST', $forged, Webhook::computeSignature( $body, self::SECRET ) )['status'] );
	}

	public function test_malformed_body_with_a_valid_signature_is_ignored_so_it_does_not_hold_the_queue(): void {
		$this->assertIgnoredWithoutTouchingTheOrder( $this->send( 'not json' ), 'malformed_body' );
		$this->assertIgnoredWithoutTouchingTheOrder( $this->send( '{"event":"payment.succeeded"}' ), 'malformed_body' );
	}

	public function test_get_is_405(): void {
		$this->assertSame( 405, $this->processor->handle_callback( 'GET', '', null )['status'] );
	}

	public function test_unknown_order_answers_200_and_changes_nothing(): void {
		$result = $this->send( $this->body( 'PAID', 'TEST-0009', array( 'merchant_ref' => 'WC-999' ) ) );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'unknown_order', $result['body']['reason'] );
		$this->assertSame( array( 'find:WC-999' ), $this->store->calls );
		$this->assertSame( array(), $this->order->applied );
		$this->assertSame( 'warning', end( $this->logger->lines )[0], 'logged also when the debug log is off' );
	}

	public function test_paid_callback_completes_the_order_under_the_lock(): void {
		$result = $this->send( $this->body( 'PAID' ) );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'complete', $result['body']['result'] );
		$this->assertSame( array( 'complete:paid' ), $this->order->actions() );
		$this->assertSame( 'processing', $this->order->state['status'] );
		$this->assertSame( array( 'find:WC-21', 'lock:21', 'load:21', 'unlock:21' ), $this->store->calls );
		$this->assertSame( array(), $this->store->held );
	}

	public function test_replayed_callback_is_ignored(): void {
		$body = $this->body( 'PAID' );
		$this->send( $body );
		$replay = $this->send( $body );

		$this->assertSame( 200, $replay['status'] );
		$this->assertSame( 'replay', $replay['body']['reason'] );
		$this->assertSame( array( 'complete:paid', 'ignore:replay' ), $this->order->actions() );
	}

	public function test_second_paid_reference_is_flagged_as_duplicate_without_status_change(): void {
		$this->send( $this->body( 'PAID', 'TEST-0007' ) );
		$result = $this->send( $this->body( 'PAID', 'TEST-0008', array( 'method' => 'QRIS' ) ) );

		$this->assertSame( 'duplicate', $result['body']['result'] );
		$this->assertSame( 'processing', $this->order->state['status'] );
		$this->assertSame( 'TEST-0007', $this->order->state['paid_reference'] );
		$this->assertContains( 'Pembayaran ganda TEST-0008', $this->order->notes );
	}

	public function test_late_expired_after_paid_does_not_change_the_order(): void {
		$this->send( $this->body( 'PAID', 'TEST-0008' ) );
		$result = $this->send( $this->body( 'EXPIRED', 'TEST-0007' ) );

		$this->assertSame( 'note', $result['body']['result'] );
		$this->assertSame( 'late_after_paid', $result['body']['reason'] );
		$this->assertSame( 'processing', $this->order->state['status'] );
		$this->assertNotContains( 'fetch:sess-1', $this->store->calls );
	}

	public function test_amount_mismatch_puts_the_order_on_hold(): void {
		$result = $this->send( $this->body( 'PAID', 'TEST-0007', array( 'amount' => 50000 ) ) );

		$this->assertSame( 'hold', $result['body']['result'] );
		$this->assertSame( 'on-hold', $this->order->state['status'] );
		$this->assertFalse( $this->order->state['paid'] );
	}

	public function test_failed_callback_fails_a_pending_order(): void {
		$result = $this->send( $this->body( 'FAILED' ) );
		$this->assertSame( 'fail', $result['body']['result'] );
		$this->assertSame( 'failed', $this->order->state['status'] );
	}

	public function test_expired_bill_with_the_session_still_open_keeps_the_order_pending(): void {
		$this->store->session = array(
			'id'      => 'sess-1',
			'status'  => 'open',
			'mode'    => 'sandbox',
			'payment' => null,
		);
		$result               = $this->send( $this->body( 'EXPIRED' ) );

		$this->assertSame( 'session_open', $result['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertContains( 'fetch:sess-1', $this->store->calls );
	}

	public function test_expired_bill_with_the_session_ended_cancels_the_order(): void {
		$this->store->session = array(
			'id'      => 'sess-1',
			'status'  => 'expired',
			'mode'    => 'sandbox',
			'payment' => null,
		);
		$result               = $this->send( $this->body( 'EXPIRED' ) );

		$this->assertSame( 'cancel', $result['body']['result'] );
		$this->assertSame( 'cancelled', $this->order->state['status'] );
	}

	public function test_expired_bill_falls_back_to_the_stored_expiry_when_the_session_cannot_be_read(): void {
		$this->order->state['session_expires_at'] = time() + 3600;
		$this->assertSame( 'session_open', $this->send( $this->body( 'EXPIRED', 'TEST-0001' ) )['body']['reason'] );

		$this->order->state['session_expires_at'] = time() - 1;
		$this->assertSame( 'cancel', $this->send( $this->body( 'EXPIRED', 'TEST-0002' ) )['body']['result'] );
	}

	public function test_expired_bill_of_a_completed_session_completes_from_the_paid_bill(): void {
		$this->store->session = array(
			'id'           => 'sess-1',
			'status'       => 'completed',
			'mode'         => 'sandbox',
			'merchant_ref' => 'WC-21',
			'payment'      => array(
				'reference'    => 'TEST-0008',
				'merchant_ref' => 'WC-21',
				'method'       => 'QRIS',
				'status'       => 'PAID',
				'amount'       => 60000,
				'fee'          => 420,
				'total_paid'   => 60000,
				'paid_at'      => '2026-12-16T01:00:00.000Z',
				'sandbox'      => true,
			),
		);
		$result               = $this->send( $this->body( 'EXPIRED', 'TEST-0007' ) );

		$this->assertSame( array( 'complete:paid', 'note:late_after_paid' ), $this->order->actions() );
		$this->assertSame( 'TEST-0008', $this->order->state['paid_reference'] );
		$this->assertSame( 'late_after_paid', $result['body']['reason'] );
	}

	public function test_busy_order_answers_503_so_coolpay_retries(): void {
		$this->store->lock_available = false;
		$result                      = $this->send( $this->body( 'PAID' ) );

		$this->assertSame( 503, $result['status'] );
		$this->assertSame( array(), $this->order->applied );
	}

	public function test_sandbox_flag_that_disagrees_with_the_verifying_secret_is_ignored(): void {
		// Signed with the test secret but claims to be live.
		$this->assertIgnoredWithoutTouchingTheOrder( $this->send( $this->body( 'PAID', 'TEST-0007', array( 'sandbox' => false ) ) ), 'mode_mismatch' );

		// Signed with the live secret but claims to be a test payment.
		$body = $this->body( 'PAID', 'LIVE-0001', array( 'sandbox' => true ) );
		$this->assertIgnoredWithoutTouchingTheOrder( $this->processor( 'live' )->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) ), 'mode_mismatch' );

		// No sandbox flag, or not a boolean.
		$this->assertIgnoredWithoutTouchingTheOrder( $this->send( $this->body( 'PAID', 'TEST-0007', array( 'sandbox' => null ) ) ), 'mode_mismatch' );
		$this->assertIgnoredWithoutTouchingTheOrder( $this->send( $this->body( 'PAID', 'TEST-0007', array( 'sandbox' => 'true' ) ) ), 'mode_mismatch' );
	}

	public function test_test_callback_never_pays_an_order_of_a_live_store(): void {
		$live = $this->processor( 'live' );
		$body = $this->body( 'PAID' );

		$this->assertIgnoredWithoutTouchingTheOrder( $live->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::SECRET ) ), 'inactive_mode' );
	}

	public function test_live_callback_is_ignored_while_the_store_is_in_test_mode(): void {
		$body = $this->body( 'PAID', 'LIVE-0001', array( 'sandbox' => false ) );

		$this->assertIgnoredWithoutTouchingTheOrder( $this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) ), 'inactive_mode' );
	}

	public function test_live_callback_verified_by_the_live_secret_pays_an_order_of_a_live_store(): void {
		$this->order->state['mode'] = 'live';
		$body                       = $this->body( 'PAID', 'LIVE-0001', array( 'sandbox' => false ) );
		$result                     = $this->processor( 'live' )->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'complete', $result['body']['result'] );
		$this->assertTrue( $this->order->state['paid'] );
	}

	public function test_each_saved_secret_is_tried_and_none_verifying_is_401(): void {
		$body = $this->body( 'PAID' );

		// Only the live secret saved: a test callback cannot be verified.
		$result = $this->processor( 'live', array( 'live' => self::LIVE_SECRET ) )->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::SECRET ) );
		$this->assertSame( 401, $result['status'] );

		// Signed with a secret that is not saved.
		$this->assertSame( 401, $this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, 'cp_test_whsec_some_other_secret' ) )['status'] );

		// No secret saved at all.
		$this->assertSame( 401, $this->processor( 'sandbox', array() )->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::SECRET ) )['status'] );

		// An empty secret is never used to verify.
		$this->assertSame( 401, $this->processor( 'sandbox', array( 'sandbox' => '' ) )->handle_callback( 'POST', $body, Webhook::computeSignature( $body, '' ) )['status'] );
		$this->assertSame( array(), $this->store->calls );
	}

	public function test_test_callback_is_verified_when_only_the_live_secret_comes_first(): void {
		$processor = $this->processor(
			'sandbox',
			array(
				'live'    => self::LIVE_SECRET,
				'sandbox' => self::SECRET,
			)
		);
		$body      = $this->body( 'PAID' );
		$result    = $processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::SECRET ) );

		$this->assertSame( 'complete', $result['body']['result'] );
	}

	public function test_callback_for_another_merchant_is_ignored_before_the_order_is_read(): void {
		$this->assertIgnoredWithoutTouchingTheOrder( $this->send( $this->body( 'PAID', 'TEST-0007', array( 'merchant_code' => 'MRC-0000001' ) ) ), 'merchant_mismatch' );
	}

	public function test_database_error_answers_500_so_coolpay_retries(): void {
		$this->store->throw_on_find = new RuntimeException( 'MySQL server has gone away' );
		$result                     = $this->send( $this->body( 'PAID' ) );

		$this->assertSame( 500, $result['status'] );
		$this->assertFalse( $this->order->state['paid'] );
	}

	public function test_sync_session_completes_from_a_completed_session(): void {
		$session  = array(
			'id'           => 'sess-1',
			'status'       => 'completed',
			'mode'         => 'sandbox',
			'merchant_ref' => 'WC-21',
			'amount'       => 60000,
			'payment'      => array(
				'reference' => 'TEST-0007',
				'method'    => 'VA_BCA',
				'status'    => 'PAID',
				'amount'    => 60000,
				'fee'       => 4000,
				'sandbox'   => true,
			),
		);
		$decision = $this->processor->sync_session( 21, $session, 'poll' );

		$this->assertSame( 'complete', $decision['action'] );
		$this->assertSame( array( 'complete', 'paid', 'TEST-0007', 'poll' ), $this->order->applied[0] );

		// The callback of the same payment arriving later is a replay.
		$this->assertSame( 'replay', $this->send( $this->body( 'PAID' ) )['body']['reason'] );
	}

	public function test_sync_session_cancels_on_an_expired_session_and_ignores_an_open_one(): void {
		$this->assertNull(
			$this->processor->sync_session(
				21,
				array(
					'id'      => 'sess-1',
					'status'  => 'open',
					'payment' => null,
				)
			)
		);
		$decision = $this->processor->sync_session(
			21,
			array(
				'id'      => 'sess-1',
				'status'  => 'expired',
				'mode'    => 'sandbox',
				'payment' => null,
			),
			'poll'
		);
		$this->assertSame( 'cancel', $decision['action'] );
		$this->assertSame( 'cancelled', $this->order->state['status'] );
	}
}
