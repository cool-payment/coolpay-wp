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
	), $throttle = null ) {
		return new CoolPay_WC_Payment_Processor(
			$this->store,
			$this->logger,
			array(
				'callback_secrets' => $secrets,
				'mode'             => $mode,
				'merchant_code'    => 'MRC-7606899',
			),
			$throttle
		);
	}

	/**
	 * A checkout session as GET /v1/checkout/sessions/{id} returns it.
	 *
	 * @param string      $id        Session ID.
	 * @param string      $status    open, completed, or expired.
	 * @param string|null $reference Reference of the paid payment (completed only).
	 * @return array
	 */
	private function session( $id, $status, $reference = null ) {
		return array(
			'id'           => $id,
			'status'       => $status,
			'mode'         => 'sandbox',
			'merchant_ref' => 'WC-21',
			'amount'       => 60000,
			'payment'      => null === $reference ? null : array(
				'reference'  => $reference,
				'method'     => 'QRIS',
				'status'     => 'PAID',
				'amount'     => 60000,
				'fee'        => 420,
				'total_paid' => 60000,
				'paid_at'    => '2026-12-16T01:00:00.000Z',
				'sandbox'    => true,
			),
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

	public function test_expired_bill_keeps_the_order_pending_while_any_session_is_open(): void {
		// The first session has ended; a newer one is still open.
		$this->order->state['sessions'][0]['expires_at'] = time() - 60;
		$this->order->add_session( 'sess-2' );
		$result = $this->send( $this->body( 'EXPIRED' ) );

		$this->assertSame( 'session_open', $result['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_expired_bill_keeps_the_order_pending_while_an_older_session_is_open(): void {
		// A newer session expired early, but the bills of the older one can still be paid.
		$this->order->add_session( 'sess-2', array( 'expires_at' => time() - 60 ) );
		$this->assertSame( 'session_open', $this->send( $this->body( 'EXPIRED' ) )['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_expired_bill_cancels_the_order_only_when_all_sessions_have_ended(): void {
		$this->order->state['sessions'][0]['expires_at'] = time() - 120;
		$this->order->add_session( 'sess-2', array( 'expires_at' => time() - 60 ) );
		$result = $this->send( $this->body( 'EXPIRED' ) );

		$this->assertSame( 'cancel', $result['body']['result'] );
		$this->assertSame( 'cancelled', $this->order->state['status'] );
	}

	public function test_expired_bill_with_an_unknown_session_expiry_never_cancels(): void {
		$this->order->state['sessions'][0]['expires_at'] = 0;
		$this->assertSame( 'session_open', $this->send( $this->body( 'EXPIRED' ) )['body']['reason'] );
	}

	public function test_callback_on_an_order_without_a_session_of_this_site_changes_nothing(): void {
		$this->order->state['sessions'] = array();
		foreach ( array( 'PAID', 'FAILED', 'EXPIRED' ) as $status ) {
			$result = $this->send( $this->body( $status ) );
			$this->assertSame( 'ignore', $result['body']['result'] );
			$this->assertSame( 'no_session', $result['body']['reason'] );
		}
		$this->assertFalse( $this->order->state['paid'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_paid_callback_for_a_non_rupiah_order_puts_it_on_hold(): void {
		$this->order->state['currency'] = 'USD';
		$result                         = $this->send( $this->body( 'PAID' ) );

		$this->assertSame( 'hold', $result['body']['result'] );
		$this->assertSame( 'currency_mismatch', $result['body']['reason'] );
		$this->assertSame( 'on-hold', $this->order->state['status'] );
		$this->assertFalse( $this->order->state['paid'] );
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
		// The order has only a test session: nothing to tell the staff, nothing changes.
		$body   = $this->body( 'PAID', 'LIVE-0001', array( 'sandbox' => false ) );
		$result = $this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'inactive_mode', $result['body']['reason'] );
		$this->assertSame( array(), $this->order->applied );
		$this->assertSame( array(), $this->order->notes );
		$this->assertNotContains( 'lock:21', $this->store->calls );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_live_payment_ignored_in_test_mode_leaves_a_staff_note_once(): void {
		$order  = $this->store->add( new FakeOrder( 22, 60000, 'pending', 'sess-live', 'live' ), 'WC-22' );
		$body   = $this->body( 'PAID', 'LIVE-0009', array( 'sandbox' => false, 'merchant_ref' => 'WC-22' ) );
		$header = Webhook::computeSignature( $body, self::LIVE_SECRET );

		$first  = $this->processor->handle_callback( 'POST', $body, $header );
		$second = $this->processor->handle_callback( 'POST', $body, $header );

		$this->assertSame( 'inactive_mode', $first['body']['reason'] );
		$this->assertSame( 'inactive_mode', $second['body']['reason'] );
		$this->assertSame( array( 'ignored live LIVE-0009 60000' ), $order->notes );
		$this->assertSame( array(), $order->applied, 'the order itself is not changed' );
		$this->assertFalse( $order->state['paid'] );
		$this->assertNotContains( 'lock:22', $this->store->calls );
	}

	public function test_sandbox_callbacks_ignored_in_live_mode_and_live_failures_are_log_only(): void {
		$order = $this->store->add( new FakeOrder( 22, 60000, 'pending', 'sess-live', 'live' ), 'WC-22' );
		$body  = $this->body( 'FAILED', 'LIVE-0010', array( 'sandbox' => false, 'merchant_ref' => 'WC-22' ) );
		$this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) );

		$this->order->state['sessions'][0]['mode'] = 'live';
		$test = $this->body( 'PAID' );
		$this->processor( 'live' )->handle_callback( 'POST', $test, Webhook::computeSignature( $test, self::SECRET ) );

		$this->assertSame( array(), $order->notes );
		$this->assertSame( array(), $this->order->notes );
	}

	public function test_live_callback_verified_by_the_live_secret_pays_an_order_of_a_live_store(): void {
		$this->order->state['sessions'][0]['mode'] = 'live';
		$body                                      = $this->body( 'PAID', 'LIVE-0001', array( 'sandbox' => false ) );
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

	public function test_merchant_code_is_learned_and_another_code_never_drops_the_payment(): void {
		$this->send( $this->body( 'FAILED', 'TEST-0001' ) );
		$this->assertSame( array( 'sandbox' => 'MRC-7606899' ), $this->store->merchant_codes );

		// A verified callback with another code: still applied, with a warning, and the change is remembered.
		$result = $this->send( $this->body( 'PAID', 'TEST-0007', array( 'merchant_code' => 'mrc-0000001' ) ) );
		$this->assertSame( 'complete', $result['body']['result'] );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( 'MRC-0000001', $this->store->merchant_codes['sandbox'] );
		$warnings = array_filter(
			$this->logger->lines,
			function ( $line ) {
				return 'warning' === $line[0] && false !== strpos( $line[1], 'carries merchant code MRC-0000001, earlier sandbox callbacks carried MRC-7606899' );
			}
		);
		$this->assertCount( 1, $warnings );
	}

	public function test_callback_for_an_order_that_can_no_longer_be_loaded_is_answered_200(): void {
		// Found by its reference, but deleted (or in the trash) before it could be loaded.
		$this->store->refs['WC-30'] = 30;
		$result                     = $this->send( $this->body( 'PAID', 'TEST-0030', array( 'merchant_ref' => 'WC-30' ) ) );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'unknown_order', $result['body']['reason'] );
		$this->assertStringContainsString( 'can no longer be loaded', end( $this->logger->lines )[1] );
	}

	public function test_database_error_answers_500_so_coolpay_retries(): void {
		$this->store->throw_on_find = new RuntimeException( 'MySQL server has gone away' );
		$result                     = $this->send( $this->body( 'PAID' ) );

		$this->assertSame( 500, $result['status'] );
		$this->assertFalse( $this->order->state['paid'] );
	}

	public function test_sync_completes_from_a_completed_session(): void {
		$decision = $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'completed', 'TEST-0007' ) ), 'poll' );

		$this->assertSame( 'complete', $decision['action'] );
		$this->assertSame( array( 'complete', 'paid', 'TEST-0007', 'poll' ), $this->order->applied[0] );
		$this->assertSame( 'completed', $this->order->state['sessions'][0]['status'] );

		// The callback of the same payment arriving later is a replay.
		$this->assertSame( 'replay', $this->send( $this->body( 'PAID' ) )['body']['reason'] );
	}

	public function test_sync_completes_from_a_paid_older_session_behind_a_newer_one(): void {
		$this->order->add_session( 'sess-2' );
		$decision = $this->processor->sync_sessions(
			21,
			array( $this->session( 'sess-1', 'completed', 'TEST-0008' ), $this->session( 'sess-2', 'open' ) ),
			'status_check'
		);

		$this->assertSame( 'complete', $decision['action'] );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( 'TEST-0008', $this->order->state['paid_reference'] );
	}

	public function test_sync_cancels_only_when_every_session_has_expired(): void {
		$this->order->add_session( 'sess-2' );

		// One open session left: nothing changes.
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ), $this->session( 'sess-2', 'open' ) ), 'poll' ) );
		$this->assertSame( 'pending', $this->order->state['status'] );

		// The newest one expired too, the older one is known to have expired already.
		$decision = $this->processor->sync_sessions( 21, array( $this->session( 'sess-2', 'expired' ) ), 'poll' );
		$this->assertSame( 'cancel', $decision['action'] );
		$this->assertSame( 'cancelled', $this->order->state['status'] );
	}

	public function test_sync_ignores_an_open_session(): void {
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'open' ) ), 'poll' ) );
		$this->assertSame( array(), $this->order->applied );
	}

	public function test_sync_ignores_a_session_that_is_not_one_of_the_orders(): void {
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-other', 'completed', 'TEST-0099' ) ), 'poll' ) );
		$this->assertFalse( $this->order->state['paid'] );
		$this->assertSame( array(), $this->order->applied );
		$this->assertStringContainsString( 'not one of its sessions', end( $this->logger->lines )[1] );

		// Also when it claims an expired session of another order: the order stays pending.
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-other', 'expired' ) ), 'poll' ) );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_sync_skips_when_the_order_is_locked(): void {
		$this->store->lock_available = false;
		$this->assertFalse( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'completed', 'TEST-0007' ) ), 'poll' ) );
		$this->assertFalse( $this->order->state['paid'] );
	}

	public function test_unusable_saved_secret_is_skipped_and_logged_without_its_value(): void {
		$broken    = 'cp_test_whsec_copied with a space';
		$processor = $this->processor(
			'live',
			array(
				'sandbox' => $broken,
				'live'    => self::LIVE_SECRET,
			)
		);
		$this->order->state['sessions'][0]['mode'] = 'live';
		$body   = $this->body( 'PAID', 'LIVE-0001', array( 'sandbox' => false ) );
		$result = $processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) );

		// The live callback is still verified and applied.
		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'complete', $result['body']['result'] );
		$errors = array_values(
			array_filter(
				$this->logger->lines,
				function ( $line ) {
					return 'error' === $line[0];
				}
			)
		);
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'test_callback_secret', $errors[0][1] );
		$this->assertStringNotContainsString( 'copied with a space', $errors[0][1] );

		// A live secret saved in the test field is skipped too.
		$wrong = $this->processor( 'sandbox', array( 'sandbox' => self::LIVE_SECRET ) );
		$this->assertSame( 401, $wrong->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) )['status'] );
	}

	public function test_refused_callbacks_are_logged_a_few_times_a_minute(): void {
		$now       = 1800000000;
		$stored    = array();
		$throttle  = new CoolPay_WC_Log_Throttle(
			function ( $key ) use ( &$stored ) {
				return $stored[ $key ] ?? false;
			},
			function ( $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
			},
			function () use ( &$now ) {
				return $now;
			}
		);
		$processor = $this->processor( 'sandbox', array( 'sandbox' => self::SECRET ), $throttle );
		$body      = $this->body( 'PAID' );
		for ( $i = 0; $i < 20; $i++ ) {
			$this->assertSame( 401, $processor->handle_callback( 'POST', $body, 'sha256=' . str_repeat( '0', 64 ) )['status'] );
		}
		$this->assertCount( CoolPay_WC_Log_Throttle::LIMIT, $this->logger->lines );
		$this->assertStringContainsString( 'not logged', end( $this->logger->lines )[1] );

		$now += 60;
		$processor->handle_callback( 'POST', $body, 'sha256=' . str_repeat( '0', 64 ) );
		$this->assertStringContainsString( '15 more refused callback(s)', end( $this->logger->lines )[1] );
	}

	public function test_callback_path_reads_nothing_from_coolpay(): void {
		// The store contract has no CoolPay read at all, and the classes that run under the order lock never build a
		// client (the adapter only reads the cached method names), so the lock is never held across an HTTP call.
		$this->assertFalse( method_exists( 'CoolPay_WC_Order_Store_Interface', 'fetch_session' ) );
		foreach ( array( 'payment-processor', 'payment-state', 'order-adapter', 'sessions' ) as $name ) {
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-coolpay-wc-' . $name . '.php' );
			$this->assertStringNotContainsString( 'CoolPay_WC_Api::client', $source, $name );
			$this->assertStringNotContainsString( 'payment_methods(', $source, $name );
			$this->assertStringNotContainsString( 'fetch_session', $source, $name );
			$this->assertStringNotContainsString( 'checkoutSessions', $source, $name );
			$this->assertStringNotContainsString( 'new Client', $source, $name );
		}
	}

	public function test_reads_in_web_requests_never_retry_and_answer_fast(): void {
		$profiles = CoolPay_WC_Api::profiles();
		$this->assertSame( 0, $profiles[ CoolPay_WC_Api::PROFILE_WEB_READ ]['max_retries'] );
		$this->assertLessThanOrEqual( 3, $profiles[ CoolPay_WC_Api::PROFILE_WEB_READ ]['timeout'] );
		$this->assertSame( 0, $profiles[ CoolPay_WC_Api::PROFILE_POLL ]['max_retries'] );
		// The one CoolPay read of the order store states its profile; the default is the short web read.
		$method = new ReflectionMethod( 'CoolPay_WC_Order_Store', 'fetch_session' );
		$this->assertSame( CoolPay_WC_Api::PROFILE_WEB_READ, $method->getParameters()[1]->getDefaultValue() );
	}

	public function test_order_lock_waits_at_most_three_seconds(): void {
		$this->assertLessThanOrEqual( 3, CoolPay_WC_Order_Store::LOCK_WAIT );
	}
}
