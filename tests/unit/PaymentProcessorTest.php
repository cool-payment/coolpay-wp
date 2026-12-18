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

	public function test_failed_bill_is_only_a_note_and_the_order_stays_payable(): void {
		// One bill failed: the customer can choose another method in the same session.
		$result = $this->send( $this->body( 'FAILED' ) );
		$this->assertSame( 'note', $result['body']['result'] );
		$this->assertSame( 'bill_failed', $result['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertSame( array( 'bill_failed' ), $this->order->notes );

		// The payment that follows on the same session completes the order.
		$this->assertSame( 'complete', $this->send( $this->body( 'PAID', 'TEST-0008' ) )['body']['result'] );
	}

	public function test_expired_bill_keeps_the_order_pending_while_any_session_is_open(): void {
		// The first session has ended; a newer one is still open.
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->order->add_session( 'sess-2' );
		$result = $this->send( $this->body( 'EXPIRED' ) );

		$this->assertSame( 'session_open', $result['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_expired_bill_keeps_the_order_pending_while_an_older_session_is_open(): void {
		// A newer session expired early, but the bills of the older one can still be paid.
		$this->order->add_session( 'sess-2', array( 'expires_at' => time() - 300 ) );
		$this->assertSame( 'session_open', $this->send( $this->body( 'EXPIRED' ) )['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_expired_bill_cancels_the_order_only_when_all_sessions_have_ended(): void {
		$this->order->state['sessions'][0]['expires_at'] = time() - 120;
		$this->order->add_session( 'sess-2', array( 'expires_at' => time() - 300 ) );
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
		$this->order->current           = null;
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
		// The order has only a test session; the live payment is not applied, but staff must see it.
		$body   = $this->body( 'PAID', 'LIVE-0001', array( 'sandbox' => false ) );
		$result = $this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'inactive_mode', $result['body']['reason'] );
		$this->assertSame( array(), $this->order->applied );
		$this->assertSame( array( 'ignored live LIVE-0001 60000 inactive_mode' ), $this->order->notes );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertFalse( $this->order->state['paid'] );
	}

	public function test_live_payment_ignored_in_test_mode_leaves_a_staff_note_once(): void {
		$order  = $this->store->add( new FakeOrder( 22, 60000, 'pending', 'sess-live', 'live' ), 'WC-22' );
		$body   = $this->body( 'PAID', 'LIVE-0009', array( 'sandbox' => false, 'merchant_ref' => 'WC-22' ) );
		$header = Webhook::computeSignature( $body, self::LIVE_SECRET );

		$first  = $this->processor->handle_callback( 'POST', $body, $header );
		$second = $this->processor->handle_callback( 'POST', $body, $header );

		$this->assertSame( 'inactive_mode', $first['body']['reason'] );
		$this->assertSame( 'inactive_mode', $second['body']['reason'] );
		$this->assertSame( array( 'ignored live LIVE-0009 60000 inactive_mode' ), $order->notes );
		$this->assertSame( array(), $order->applied, 'the order itself is not changed' );
		$this->assertFalse( $order->state['paid'] );
		$this->assertContains( 'lock:22', $this->store->calls, 'the note is written under the order lock' );
		$this->assertSame( array(), $this->store->held );
	}

	public function test_live_payment_note_waits_for_a_busy_order_instead_of_being_lost(): void {
		$this->store->lock_available = false;
		$body                        = $this->body( 'PAID', 'LIVE-0011', array( 'sandbox' => false ) );
		$result                      = $this->processor->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) );

		$this->assertSame( 503, $result['status'] );
		$this->assertSame( array(), $this->order->notes );
	}

	public function test_live_payment_a_live_store_cannot_apply_leaves_a_staff_note_once(): void {
		$live = $this->processor( 'live' );

		// The order has only a test session of this store.
		$body = $this->body( 'PAID', 'LIVE-0012', array( 'sandbox' => false ) );
		$sig  = Webhook::computeSignature( $body, self::LIVE_SECRET );
		$this->assertSame( 'mode_mismatch', $live->handle_callback( 'POST', $body, $sig )['body']['reason'] );
		$this->assertSame( 'mode_mismatch', $live->handle_callback( 'POST', $body, $sig )['body']['reason'] );
		$this->assertSame( array( 'ignored live LIVE-0012 60000 mode_mismatch' ), $this->order->notes );

		// An order without any session of this store.
		$bare          = $this->store->add( new FakeOrder( 23, 60000, 'pending', null ), 'WC-23' );
		$body          = $this->body( 'PAID', 'LIVE-0013', array( 'sandbox' => false, 'merchant_ref' => 'WC-23' ) );
		$this->assertSame( 'no_session', $live->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) )['body']['reason'] );
		$this->assertSame( array( 'ignored live LIVE-0013 60000 no_session' ), $bare->notes );

		foreach ( array( $this->order, $bare ) as $order ) {
			$this->assertSame( 'pending', $order->state['status'] );
			$this->assertFalse( $order->state['paid'] );
			$this->assertSame( array(), $order->applied );
		}
	}

	public function test_order_with_a_live_payment_waiting_for_staff_is_never_cancelled(): void {
		$live = $this->processor( 'live' );
		$body = $this->body( 'PAID', 'LIVE-0014', array( 'sandbox' => false ) );
		$live->handle_callback( 'POST', $body, Webhook::computeSignature( $body, self::LIVE_SECRET ) );

		// Later every session ends, and the store is back in test mode.
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$expired = $this->send( $this->body( 'EXPIRED', 'TEST-0015' ) );
		$this->assertSame( 'staff_review', $expired['body']['reason'] );
		$this->assertSame( 'staff_review', $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) )['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	public function test_payment_link_and_open_payment_callbacks_are_never_applied(): void {
		$bodies = array(
			$this->body( 'PAID', 'TEST-0020', array( 'payment_link_id' => 'pl_123', 'payment_link_code' => 'ABC' ) ),
			$this->body( 'PAID', 'TEST-0021', array( 'payment_type' => 'open', 'parent_reference' => 'OPEN-1' ) ),
			$this->body( 'PAID', 'TEST-0022', array( 'payment_type' => 'OPEN' ) ),
		);
		foreach ( $bodies as $body ) {
			$this->assertIgnoredWithoutTouchingTheOrder( $this->send( $body ), 'not_checkout' );
		}
		// Also a live one: it is not for an order of this store, so no staff note either.
		$live = $this->body( 'PAID', 'LIVE-0023', array( 'sandbox' => false, 'payment_link_id' => 'pl_9' ) );
		$this->assertIgnoredWithoutTouchingTheOrder( $this->processor( 'live' )->handle_callback( 'POST', $live, Webhook::computeSignature( $live, self::LIVE_SECRET ) ), 'not_checkout' );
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
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->order->add_session( 'sess-2', array( 'expires_at' => time() - 300 ) );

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

	/**
	 * A new session as ensure() stores it after creating it at CoolPay.
	 *
	 * @param string $id Session ID.
	 * @return array
	 */
	private function new_session( $id ) {
		return array(
			'id'         => $id,
			'mode'       => 'sandbox',
			'amount'     => 60000,
			'expires_at' => time() + 86400,
			'attempt'    => 2,
		);
	}

	public function test_new_session_is_stored_under_the_order_lock_on_the_fresh_order(): void {
		$result = $this->processor->store_session( 21, $this->new_session( 'sess-B' ), array( 'token' => 'tok-B', 'hash' => 'h', 'merchant_ref' => 'WC-21' ) );

		$this->assertSame( array( 'payable' => true, 'status' => 'pending' ), $result );
		$this->assertSame( array( 'lock:21', 'load:21', 'unlock:21' ), $this->store->calls );
		$this->assertSame( array( 'sess-1', 'sess-B' ), CoolPay_WC_Sessions::ids( $this->order->get_state()['sessions'] ) );
		$this->assertSame( 'sess-B', $this->order->current['id'] );
	}

	public function test_session_check_before_a_new_session_is_stored_keeps_the_new_session(): void {
		// Session A has ended; a status check takes the lock first and cancels the order (it knows only A).
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->assertSame( 'cancel', $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) )['action'] );

		// Then the reload that created session B stores it: B is kept, and no payment window opens.
		$result = $this->processor->store_session( 21, $this->new_session( 'sess-B' ), array( 'token' => 'tok-B', 'hash' => 'h', 'merchant_ref' => 'WC-21' ) );
		$this->assertSame( array( 'payable' => false, 'status' => 'cancelled' ), $result );
		$sessions = $this->order->get_state()['sessions'];
		$this->assertSame( array( 'sess-1', 'sess-B' ), CoolPay_WC_Sessions::ids( $sessions ) );
		$this->assertSame( array( 'expired', 'open' ), array_column( $sessions, 'status' ) );
		// B is still read by the fallback check, so a payment on it would still pay the (cancelled) order.
		$this->assertSame( array( 'sess-B' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $sessions, 'sandbox' ) ) );
		$this->assertSame( 'complete', $this->processor->sync_sessions( 21, array( $this->session( 'sess-B', 'completed', 'TEST-0030' ) ) )['action'] );
	}

	public function test_new_session_stored_before_a_session_check_is_never_cancelled_by_it(): void {
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->assertTrue( $this->processor->store_session( 21, $this->new_session( 'sess-B' ), array( 'token' => 'tok-B', 'hash' => 'h', 'merchant_ref' => 'WC-21' ) )['payable'] );

		// The status check read only A (it started before B existed): A expired, but B is open.
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) ) );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertSame( array( 'expired', 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
	}

	public function test_new_session_is_not_stored_while_the_order_is_locked(): void {
		$this->store->lock_available = false;
		$this->assertNull( $this->processor->store_session( 21, $this->new_session( 'sess-B' ), array( 'token' => 'tok-B', 'hash' => 'h', 'merchant_ref' => 'WC-21' ) ) );
		$this->assertSame( array( 'sess-1' ), CoolPay_WC_Sessions::ids( $this->order->get_state()['sessions'] ) );
		$this->assertSame( array(), $this->order->tokens );
	}

	public function test_current_session_missing_from_the_list_is_never_treated_as_ended(): void {
		// The state the race used to leave: the list has only A (expired), the current session is B.
		$this->order->state['sessions'][0]['status']     = 'expired';
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->order->current                            = array( 'expires_at' => time() - 300 ) + $this->new_session( 'sess-B' );

		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) ) );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertSame( array( 'sess-B' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $this->order->get_state()['sessions'], 'sandbox' ) ) );

		// Only when CoolPay says B expired too is the order cancelled.
		$this->assertSame( 'cancel', $this->processor->sync_sessions( 21, array( $this->session( 'sess-B', 'expired' ) ) )['action'] );
	}

	public function test_payment_whose_recording_failed_is_applied_on_the_next_check_and_never_cancelled(): void {
		$paid                     = $this->session( 'sess-1', 'completed', 'TEST-0031' );
		$this->order->fail_apply  = 1;
		try {
			$this->processor->sync_sessions( 21, array( $paid ) );
			$this->fail( 'the database fault must reach the caller' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'database error', $e->getMessage() );
		}
		// Not settled: the session is still unread-open, the lock is released, nothing was applied.
		$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( array(), $this->store->held );
		$this->assertSame( array( 'sess-1' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $this->order->get_state()['sessions'], 'sandbox' ) ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( $this->order->get_state()['sessions'], 'sandbox', time() + 999999 ) );

		// The next check, even after the session time has passed, applies the payment.
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->assertSame( 'complete', $this->processor->sync_sessions( 21, array( $paid ) )['action'] );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertNotContains( 'cancel:expired', $this->order->actions() );
	}

	public function test_payment_not_applied_while_the_order_is_busy_is_read_again(): void {
		$this->store->lock_available = false;
		$this->assertFalse( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'completed', 'TEST-0032' ) ) ) );
		$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );

		$this->store->lock_available = true;
		$this->assertSame( 'complete', $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'completed', 'TEST-0032' ) ) )['action'] );
	}

	public function test_completed_session_without_a_paid_payment_stays_unsettled(): void {
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'completed' ) ) ) );
		$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( 'pending', $this->order->state['status'] );
	}

	/**
	 * Notes of the payment received for a reference.
	 *
	 * @param string $reference Reference.
	 * @return int
	 */
	private function paid_notes( $reference ) {
		return count( array_keys( $this->order->notes, 'paid ' . $reference, true ) );
	}

	public function test_failed_payment_complete_answers_500_and_the_retry_finishes_it_with_one_note(): void {
		// A woocommerce_pre_payment_complete hook throws: WooCommerce returns false after the payment was claimed.
		$this->order->fail_complete = 1;
		$body                       = $this->body( 'PAID', 'TEST-0040' );

		$first = $this->send( $body );
		$this->assertSame( 500, $first['status'] );
		$this->assertFalse( $this->order->state['paid'] );
		$this->assertSame( 'TEST-0040', $this->order->get_state()['unfinished_reference'] );
		$this->assertSame( array(), $this->store->held );

		$retry = $this->send( $body );
		$this->assertSame( 200, $retry['status'] );
		$this->assertSame( array( 'result' => 'complete', 'reason' => 'resume' ), array_intersect_key( $retry['body'], array_flip( array( 'result', 'reason' ) ) ) );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( 'processing', $this->order->state['status'] );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0040' ) );
		$this->assertSame( array(), $this->order->state['processed'], 'a payment writes no event key: the order holds its outcome' );

		// Now it is fully applied: a third delivery is a plain replay.
		$this->assertSame( 'replay', $this->send( $body )['body']['reason'] );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0040' ) );
	}

	public function test_note_hook_error_answers_500_and_the_retry_finishes_it_with_one_note(): void {
		// A woocommerce_order_note_added hook throws an Error after the "payment received" note was written.
		$this->order->fail_note = 1;
		$body                   = $this->body( 'PAID', 'TEST-0041' );

		$this->assertSame( 500, $this->send( $body )['status'] );
		$this->assertFalse( $this->order->state['paid'] );
		$this->assertSame( 'TEST-0041', $this->order->get_state()['unfinished_reference'] );

		$retry = $this->send( $body );
		$this->assertSame( 200, $retry['status'] );
		$this->assertSame( 'resume', $retry['body']['reason'] );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0041' ) );
	}

	public function test_status_check_never_settles_a_claimed_payment_until_the_order_is_paid(): void {
		$paid                       = $this->session( 'sess-1', 'completed', 'TEST-0042' );
		$this->order->fail_complete = 2;

		foreach ( array( 1, 2 ) as $attempt ) {
			try {
				$this->processor->sync_sessions( 21, array( $paid ) );
				$this->fail( 'a failed payment_complete must reach the caller (attempt ' . $attempt . ')' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'payment_complete failed', $e->getMessage() );
			}
			// Not settled: the session stays unread-open, the order stays in the check set and is never cancelled.
			$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
			$this->assertSame( 'TEST-0042', $this->order->get_state()['unfinished_reference'] );
			$this->assertFalse( CoolPay_WC_Payment_State::may_auto_cancel( $this->order->get_state(), 'sandbox', time() + 999999 ) );
			$this->assertSame( array(), $this->store->held );
		}

		// Its session has ended and expired bills arrive meanwhile: the claimed payment is never cancelled.
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->assertSame( 'late_after_paid', $this->send( $this->body( 'EXPIRED', 'TEST-0043' ) )['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );

		// The next check finishes it without any read (the claimed payment is stored), with one note.
		$decision = $this->processor->sync_sessions( 21, array() );
		$this->assertSame( array( 'complete', 'resume' ), array( $decision['action'], $decision['reason'] ) );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0042' ) );

		// Read again afterwards: a plain replay, and only now is the session settled.
		$this->assertSame( 'replay', $this->processor->sync_sessions( 21, array( $paid ) )['reason'] );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( array( 'complete:paid', 'complete:resume', 'note:late_after_paid', 'complete:resume', 'ignore:replay' ), $this->order->actions() );
	}

	public function test_status_check_with_the_read_finishes_a_claimed_payment_and_settles_the_session(): void {
		$paid                       = $this->session( 'sess-1', 'completed', 'TEST-0044' );
		$this->order->fail_complete = 1;
		try {
			$this->processor->sync_sessions( 21, array( $paid ) );
			$this->fail( 'a failed payment_complete must reach the caller' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'payment_complete failed', $e->getMessage() );
		}

		$decision = $this->processor->sync_sessions( 21, array( $paid ) );
		$this->assertSame( 'resume', $decision['reason'] );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0044' ) );
	}

	public function test_replay_of_a_fully_applied_payment_settles_its_session(): void {
		$paid = $this->session( 'sess-1', 'completed', 'TEST-0045' );
		$this->assertSame( 'complete', $this->send( $this->body( 'PAID', 'TEST-0045', array( 'method' => 'QRIS', 'fee' => 420, 'paid_at' => '2026-12-16T01:00:00.000Z' ) ) )['body']['result'] );

		$this->assertSame( 'replay', $this->processor->sync_sessions( 21, array( $paid ) )['reason'] );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0045' ) );
	}

	public function test_session_read_as_expired_is_acted_on_only_after_its_end_time_and_the_grace(): void {
		// CoolPay says expired while the session's end time has not passed (or the grace has not): not stored, read again.
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) ) );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( array( 'sess-1' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $this->order->get_state()['sessions'], 'sandbox' ) ) );

		$this->order->state['sessions'][0]['expires_at'] = time() - 60;
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) ) );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertFalse( CoolPay_WC_Payment_State::may_auto_cancel( $this->order->get_state(), 'sandbox', time() + 999999 ), 'never read after the grace' );

		// A late payment turns it into completed: the order is paid, and expired never overwrites completed.
		$this->assertSame( 'complete', $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'completed', 'TEST-0046' ) ) )['action'] );
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) ) );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( 'processing', $this->order->state['status'] );
	}

	public function test_expired_read_past_the_grace_cancels(): void {
		$this->order->state['sessions'][0]['expires_at'] = time() - CoolPay_WC_Sessions::GRACE - 1;
		$this->assertSame( 'cancel', $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) )['action'] );
		$this->assertSame( 'cancelled', $this->order->state['status'] );
	}

	public function test_live_session_of_a_store_now_in_test_mode_never_ends_by_its_clock(): void {
		// The order was paid for in live mode (session L), then the store went back to test mode.
		$this->order->add_session( 'sess-L', array( 'mode' => 'live', 'expires_at' => time() - 86400 ) );
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;

		// Its test session expired: still not cancelled, by the check nor by an expired bill.
		$this->assertNull( $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'expired' ) ) ) );
		$this->assertSame( 'session_open', $this->send( $this->body( 'EXPIRED', 'TEST-0047' ) )['body']['reason'] );
		$this->assertSame( 'pending', $this->order->state['status'] );
		$this->assertFalse( CoolPay_WC_Payment_State::may_auto_cancel( $this->order->get_state(), 'sandbox', time() ) );
		// Nothing to read in test mode, but the order stays unsettled (checked again once the store is live).
		$this->assertSame( array(), CoolPay_WC_Sessions::to_read( $this->order->get_state()['sessions'], 'sandbox' ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( $this->order->get_state()['sessions'], 'sandbox', time() ) );
	}

	public function test_sandbox_session_of_a_live_store_ends_by_its_clock(): void {
		$live = $this->processor( 'live' );
		$this->order->state['sessions'][0]['expires_at'] = time() - 300;
		$this->order->add_session( 'sess-L', array( 'mode' => 'live', 'expires_at' => time() - 300 ) );

		$read = array( 'mode' => 'live' ) + $this->session( 'sess-L', 'expired' );
		$this->assertSame( 'cancel', $live->sync_sessions( 21, array( $read ) )['action'] );
		$this->assertSame( 'cancelled', $this->order->state['status'] );
	}

	public function test_no_payment_window_for_an_order_with_a_claimed_payment(): void {
		$this->order->fail_complete = 1;
		$this->assertSame( 500, $this->send( $this->body( 'PAID', 'TEST-0048' ) )['status'] );
		$this->assertSame( 'pending', $this->order->state['status'] );

		// The customer already paid: a new session is recorded but never opened for payment.
		$result = $this->processor->store_session( 21, $this->new_session( 'sess-B' ), array( 'token' => 'tok-B', 'hash' => 'h', 'merchant_ref' => 'WC-21' ) );
		$this->assertFalse( $result['payable'] );
	}

	/**
	 * Every step of recording a payment that can fail on its own, as FakeOrder counters.
	 *
	 * @return array
	 */
	public function recording_faults(): array {
		return array(
			'claim not saved'                 => array( 'fail_claim' ),
			'note not saved'                  => array( 'fail_note_write' ),
			'note hook throws after the note' => array( 'fail_note' ),
			'payment_complete fails'          => array( 'fail_complete' ),
		);
	}

	/**
	 * @dataProvider recording_faults
	 */
	public function test_a_fault_at_any_step_of_recording_converges_by_callback( string $fault ): void {
		$this->order->$fault = 1;
		$body                = $this->body( 'PAID', 'TEST-0050' );

		$first = $this->send( $body );
		$this->assertSame( 500, $first['status'] );
		$this->assertFalse( $this->order->state['paid'] );
		$this->assertFalse( CoolPay_WC_Payment_State::may_auto_cancel( $this->order->get_state(), 'sandbox', time() + 999999 ) || 'fail_claim' !== $fault && '' === $this->order->get_state()['unfinished_reference'], 'never cancellable once claimed' );

		// The retry processes the payment again (nothing answers "replay" before the order holds it).
		$retry = $this->send( $body );
		$this->assertSame( 200, $retry['status'] );
		$this->assertSame( 'complete', $retry['body']['result'] );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( 'processing', $this->order->state['status'] );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0050' ) );

		// Only now is it a replay, and the session read afterwards settles the session.
		$this->assertSame( 'replay', $this->send( $body )['body']['reason'] );
		$this->assertSame( 'replay', $this->processor->sync_sessions( 21, array( $this->session( 'sess-1', 'completed', 'TEST-0050' ) ) )['reason'] );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0050' ) );
		// The order no longer needs payment: the checkout never offers a new session (see store_session's payable).
		$this->assertFalse( $this->processor->store_session( 21, $this->new_session( 'sess-B' ), array( 'token' => 'tok-B', 'hash' => 'h', 'merchant_ref' => 'WC-21' ) )['payable'] );
	}

	/**
	 * @dataProvider recording_faults
	 */
	public function test_a_fault_at_any_step_of_recording_converges_by_status_check( string $fault ): void {
		$paid                = $this->session( 'sess-1', 'completed', 'TEST-0051' );
		$this->order->$fault = 1;
		try {
			$this->processor->sync_sessions( 21, array( $paid ), 'poll' );
			$this->fail( 'the fault must reach the caller' );
		} catch ( Throwable $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		// Never settled while the order does not hold the payment.
		$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertFalse( $this->order->state['paid'] );

		$this->assertSame( 'complete', $this->processor->sync_sessions( 21, array( $paid ), 'poll' )['action'] );
		$this->assertTrue( $this->order->state['paid'] );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( 1, $this->paid_notes( 'TEST-0051' ) );
		$this->assertSame( 'replay', $this->send( $this->body( 'PAID', 'TEST-0051' ) )['body']['reason'] );
	}

	public function test_duplicate_payment_whose_record_failed_is_recorded_on_retry_with_one_note(): void {
		$this->send( $this->body( 'PAID', 'TEST-0052' ) );
		foreach ( array( 'fail_note_write', 'fail_note', 'fail_record' ) as $fault ) {
			$reference           = 'TEST-DUP-' . $fault;
			$this->order->$fault = 1;
			$body                = $this->body( 'PAID', $reference );
			$this->assertSame( 500, $this->send( $body )['status'], $fault );
			$this->assertSame( 'duplicate', $this->send( $body )['body']['result'], $fault . ': processed again, never a replay' );
			$this->assertSame( 'replay', $this->send( $body )['body']['reason'], $fault );
			$this->assertSame( 1, count( array_keys( $this->order->notes, 'Pembayaran ganda ' . $reference, true ) ), $fault . ': one note' );
			$this->assertContains( $reference, $this->order->state['duplicates'] );
		}
		$this->assertSame( 3, $this->order->duplicate_actions, 'one action per duplicate payment' );
		$this->assertSame( 'processing', $this->order->state['status'] );
	}

	public function test_hold_whose_record_failed_is_recorded_on_retry_and_only_then_settles_the_session(): void {
		$read                       = $this->session( 'sess-1', 'completed', 'TEST-0053' );
		$read['payment']['amount']  = 50000;
		$this->order->fail_record   = 1;
		try {
			$this->processor->sync_sessions( 21, array( $read ) );
			$this->fail( 'the fault must reach the caller' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'held payment', $e->getMessage() );
		}
		$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ) );

		$this->assertSame( 'hold', $this->processor->sync_sessions( 21, array( $read ) )['action'] );
		$this->assertSame( 'on-hold', $this->order->state['status'] );
		$this->assertSame( 'TEST-0053', $this->order->state['mismatch_reference'] );
		$this->assertSame( array( 'completed' ), array_column( $this->order->get_state()['sessions'], 'status' ) );
		$this->assertSame( 1, count( array_keys( $this->order->notes, 'hold TEST-0053', true ) ) );
		$this->assertSame( 'replay', $this->send( $this->body( 'PAID', 'TEST-0053', array( 'amount' => 50000 ) ) )['body']['reason'] );
	}

	public function test_a_session_read_naming_another_order_never_completes_this_one(): void {
		foreach ( array(
			'session' => function ( array $read ) {
				$read['merchant_ref'] = 'WC-22';
				return $read;
			},
			'payment' => function ( array $read ) {
				$read['payment']['merchant_ref'] = 'WC-211';
				return $read;
			},
			'missing' => function ( array $read ) {
				unset( $read['merchant_ref'] );
				return $read;
			},
		) as $case => $tamper ) {
			$this->assertNull( $this->processor->sync_sessions( 21, array( $tamper( $this->session( 'sess-1', 'completed', 'TEST-0054' ) ) ), 'poll' ), $case );
			$this->assertFalse( $this->order->state['paid'], $case );
			$this->assertSame( array( 'open' ), array_column( $this->order->get_state()['sessions'], 'status' ), $case );
		}
		$this->assertSame( array(), $this->order->applied );
		$this->assertStringContainsString( 'another merchant_ref', end( $this->logger->lines )[1] );

		// A callback whose merchant_ref is not one of the order's sessions (a copy found by its copied meta) neither.
		$this->store->refs['WC-210'] = 21;
		$this->assertSame( 'other_order', $this->send( $this->body( 'PAID', 'TEST-0054', array( 'merchant_ref' => 'WC-210' ) ) )['body']['reason'] );
		$this->assertFalse( $this->order->state['paid'] );
	}

	public function test_live_review_and_copied_meta_belong_to_one_order(): void {
		// A live payment waiting for staff on order 212 never blocks a copy of its meta on order 213.
		$this->assertTrue( CoolPay_WC_Order_Adapter::live_review_in( array( 'IGNORED_LIVE:212:PAID:LIVE-1' ), 212, false ) );
		$this->assertFalse( CoolPay_WC_Order_Adapter::live_review_in( array( 'IGNORED_LIVE:212:PAID:LIVE-1' ), 213, true ) );
		// A key stored before keys carried their order counts only for the order whose own data it is.
		$this->assertTrue( CoolPay_WC_Order_Adapter::live_review_in( array( 'IGNORED_LIVE:PAID:LIVE-1' ), 212, true ) );
		$this->assertFalse( CoolPay_WC_Order_Adapter::live_review_in( array( 'IGNORED_LIVE:PAID:LIVE-1' ), 213, false ) );
		$this->assertFalse( CoolPay_WC_Order_Adapter::live_review_in( array( 'PAID:TEST-1', 'IGNORED_LIVE:x' ), 212, true ) );

		// WooCommerce Subscriptions copies order meta to renewal orders: never the CoolPay meta (both data shapes).
		$this->assertSame(
			array( '_billing_phone' => '0812', 'note' => 'x' ),
			CoolPay_WC_Order_Adapter::without_coolpay_meta( array( '_billing_phone' => '0812', '_coolpay_claim' => array( 'reference' => 'T' ), '_coolpay_sessions' => array(), 'note' => 'x' ) )
		);
		$this->assertSame(
			array( array( 'meta_key' => '_billing_phone', 'meta_value' => '0812' ) ),
			CoolPay_WC_Order_Adapter::without_coolpay_meta(
				array(
					array( 'meta_key' => '_coolpay_session_id', 'meta_value' => 'cs_1' ),
					array( 'meta_key' => '_billing_phone', 'meta_value' => '0812' ),
				)
			)
		);
		$this->assertSame( 'kept', CoolPay_WC_Order_Adapter::without_coolpay_meta( 'kept' ) );
	}
}
