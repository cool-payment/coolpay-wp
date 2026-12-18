<?php
/**
 * Fault matrix: every single database write that recording a payment makes fails once, and the retry converges.
 *
 * @package CoolPay_For_WooCommerce
 */

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * For each write made under the order lock while a payment is recorded (found by a clean run), a fresh order gets a
 * paid session, the first attempt (callback or poll) has exactly that write fail once, and a retry follows: by
 * callback, by the polling action, or by the pay page (ensure()) followed by CoolPay sending the callback again.
 * Afterwards the order must be paid exactly once, with one "payment received" note and one e-mail of each kind, its
 * session settled, out of the status-check set, and ensure() must offer no new session. The same for a duplicate
 * payment and for a payment that puts the order on hold.
 */
final class FaultMatrixTest extends CoolPay_IT_TestCase {

	/**
	 * Most runs of one case until the write to fail happens (WooCommerce skips some repeated writes by timing).
	 */
	const RUNS = 5;

	/**
	 * Clean runs per first path; the shortest write list is used.
	 */
	const CLEAN_RUNS = 3;

	/**
	 * Lines of the report.
	 *
	 * @var string[]
	 */
	private static $report = array();

	/**
	 * Number of `coolpay_duplicate_payment` actions.
	 *
	 * @var int
	 */
	private $duplicate_actions = 0;

	public static function tearDownAfterClass(): void {
		parent::tearDownAfterClass();
		$file = getenv( 'COOLPAY_IT_REPORT' );
		if ( is_string( $file ) && '' !== $file ) {
			file_put_contents( $file, implode( "\n", self::$report ) . "\n\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	protected function setUp(): void {
		parent::setUp();
		$this->hook(
			'coolpay_duplicate_payment',
			function () {
				++$this->duplicate_actions;
			},
			10,
			0
		);
		// WooCommerce's cache versions are the current second, written only when the second changed: write them
		// every time, so the same payment makes the same writes in every case (and each of them can fail).
		$this->hook(
			'pre_update_option',
			static function ( $value, $option, $old ) {
				static $count = 0;
				if ( preg_match( '/^_transient_[a-z_\-]+-transient-version$/', (string) $option ) && $value === $old ) {
					$value = $value . '.' . ( ++$count );
				}
				return $value;
			},
			10,
			3
		);
	}

	/**
	 * The storage the orders are in.
	 *
	 * @return string
	 */
	private static function storage() {
		return OrderUtil::custom_orders_table_usage_is_enabled() ? 'WooCommerce order tables (HPOS)' : 'WordPress posts table';
	}

	/**
	 * Sets the order's last-modified time a minute back, as for a callback that arrives a while after the order was
	 * last changed. With the order tables (HPOS), WooCommerce rewrites the order row on a meta change only when the
	 * row was last modified before the current second: without this, whether that write happens depends on a second
	 * boundary in a fast test.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function last_changed_a_minute_ago( $order_id ) {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', time() - 60 );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'date_updated_gmt' => $gmt ), array( 'id' => $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $gmt, 'post_modified' => get_date_from_gmt( $gmt ) ), array( 'ID' => $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		CoolPay_WC_Order_Store::fresh_order( $order_id );
	}

	public function test_a_payment_converges_after_any_single_failed_write(): void {
		$this->matrix( 'payment', array( 'callback', 'poll', 'pay page' ) );
	}

	public function test_a_hold_converges_after_any_single_failed_write(): void {
		$this->matrix( 'hold', array( 'callback', 'poll' ) );
	}

	public function test_a_duplicate_payment_converges_after_any_single_failed_write(): void {
		$this->matrix( 'duplicate', array( 'callback', 'poll' ) );
	}

	/**
	 * Runs one kind for both first paths, every write, every retry path.
	 *
	 * @param string   $kind    `payment`, `hold`, or `duplicate`.
	 * @param string[] $retries Retry paths.
	 */
	private function matrix( $kind, array $retries ) {
		$problems       = array();
		self::$report[] = sprintf( '## %s (%s)', ucfirst( $kind ), self::storage() );
		foreach ( array( 'callback', 'poll' ) as $first ) {
			// The write list of the shortest of a few clean runs: when a second passes during an attempt, WooCommerce
			// saves the order row once more (the same write as an earlier one), so a longer list can name a write
			// that the next runs do not make.
			$clean  = null;
			$counts = array();
			for ( $run = 0; $run < self::CLEAN_RUNS; $run++ ) {
				$case = $this->run_case( $kind, $first, null, 'callback' );
				foreach ( $case['problems'] as $problem ) {
					$problems[] = sprintf( '%s, first by %s, no fault: %s', $kind, $first, $problem );
				}
				$counts[] = count( $case['writes'] );
				$clean    = null === $clean || count( $case['writes'] ) < count( $clean['writes'] ) ? $case : $clean;
			}
			$writes         = $clean['writes'];
			self::$report[] = '';
			self::$report[] = sprintf( '### First attempt by %s: %d writes under the order lock (no fault: %s; clean runs made %s writes)', $first, count( $writes ), $clean['attempt1'], implode( '/', $counts ) );
			self::$report[] = '';
			self::$report[] = '| # | write that failed once | attempt 1 | retry by ' . implode( ' | retry by ', $retries ) . ' |';
			self::$report[] = '|---|---|---|' . str_repeat( '---|', count( $retries ) );
			$this->assertNotEmpty( $writes, $kind . ' by ' . $first . ' writes nothing under the lock' );
			foreach ( $writes as $index => $what ) {
				$cells    = array();
				$attempt1 = array();
				foreach ( $retries as $retry ) {
					// WooCommerce skips some of its own repeated writes depending on timing (a second save of the
					// order row, cache version bumps): run the case again on a fresh order until the write happens.
					$runs = 0;
					do {
						$case = $this->run_case( $kind, $first, CoolPay_IT_Fault::target( $writes, $index + 1 ), $retry );
						++$runs;
					} while ( $case['not_reached'] && $runs < self::RUNS );
					if ( $runs > 1 && ! $case['not_reached'] ) {
						$case['info'] = 'write happened on run ' . $runs . ( '' !== $case['info'] ? ', ' . $case['info'] : '' );
					}
					$attempt1[] = $case['attempt1'];
					$cells[]    = ( array() === $case['problems'] ? 'converged' : '**FAILED**: ' . implode( '; ', $case['problems'] ) . ( $case['not_reached'] ? ' in ' . $runs . ' runs' : '' ) ) . ( '' !== $case['info'] ? ' (' . $case['info'] . ')' : '' );
					foreach ( $case['problems'] as $problem ) {
						$problems[] = sprintf( '%s, first by %s, write %d (%s) failed, retry by %s: %s', $kind, $first, $index + 1, $what, $retry, $problem );
					}
				}
				self::$report[] = sprintf( '| %d | %s | %s | %s |', $index + 1, str_replace( '|', '/', $what ), implode( ' / ', array_unique( $attempt1 ) ), implode( ' | ', $cells ) );
			}
		}
		$this->assertSame( array(), $problems );
	}

	/**
	 * One case: a fresh order, the first attempt with one write failing once (none: null), the retry, and the
	 * checks.
	 *
	 * @param string     $kind    `payment`, `hold`, or `duplicate`.
	 * @param string     $first   `callback` or `poll`.
	 * @param array|null $fail_at Write to fail: [description, occurrence].
	 * @param string     $retry   `callback`, `poll`, or `pay page`.
	 * @return array `writes`, `attempt1`, `problems`, `info`.
	 */
	private function run_case( $kind, $first, $fail_at, $retry ) {
		$order_id = (int) $this->new_order()->get_id();
		$session  = $this->open_session( $order_id );
		$creates  = count( $this->creates );
		$stock    = self::stock();
		$problems = array();
		$info     = array();
		$earlier  = '';
		$amount   = 'hold' === $kind ? 50000 : self::TOTAL;
		if ( 'duplicate' === $kind ) {
			// Paid first (no fault), then a second payment of the same session arrives.
			$earlier = self::reference();
			$this->pay( $session['id'], $earlier );
			$this->send_callback( $session['merchant_ref'], $earlier );
			$stock = self::stock();
		}
		$reference = self::reference();
		$this->pay( $session['id'], $reference, array( 'amount' => $amount ) );
		$this->mails             = array();
		$this->duplicate_actions = 0;
		self::last_changed_a_minute_ago( $order_id );

		$this->fault->arm( $fail_at );
		$attempt1 = $this->attempt( $first, $order_id, $session, $reference, $amount );
		$this->fault->disarm();
		$writes = $this->fault->writes;
		if ( null !== $fail_at && '' === $this->fault->failed ) {
			$problems[] = 'the write to fail did not happen';
		}

		// Between the attempts: a session is settled only when the order holds the outcome, a claim is never cancellable.
		$fresh = CoolPay_WC_Order_Store::fresh_order( $order_id );
		$state = ( new CoolPay_WC_Order_Adapter( $fresh ) )->get_state();
		$holds = CoolPay_WC_Payment_State::holds_outcome( $state, $reference );
		if ( CoolPay_WC_Sessions::COMPLETED === $this->session_status( $order_id, $session['id'] ) && ! $holds ) {
			$problems[] = 'after attempt 1 the session is settled but the order does not hold the payment';
		}
		if ( '' !== $state['unfinished_reference'] && CoolPay_WC_Payment_State::may_auto_cancel( $state, 'sandbox', time() + 10 * YEAR_IN_SECONDS ) ) {
			$problems[] = 'after attempt 1 the claimed payment could be cancelled';
		}
		if ( ! $holds ) {
			$info[] = 'attempt 1 left ' . ( '' !== $state['unfinished_reference'] ? 'a claim, not paid' : 'nothing recorded' );
		}

		if ( 'pay page' === $retry ) {
			try {
				$shown = $this->ensure( $order_id );
			} catch ( Throwable $e ) {
				$shown      = null;
				$problems[] = 'the pay page failed: ' . $e->getMessage();
			}
			if ( count( $this->creates ) !== $creates ) {
				$problems[] = 'the pay page created a new session for a paid order';
			}
			if ( is_array( $shown ) && $shown['id'] !== $session['id'] ) {
				$problems[] = 'the pay page offered another session';
			}
			$info[] = 'pay page: ' . ( is_array( $shown ) ? 'showed the same (paid) session' : 'no payment window' );
			// CoolPay sends the callback again (the first one was answered 5xx, or nothing was recorded).
			$this->attempt( 'callback', $order_id, $session, $reference, $amount );
		} else {
			$this->attempt( $retry, $order_id, $session, $reference, $amount );
		}
		// The status page reads the session (the polling action does the same in its turn): the session is settled.
		$this->check( $order_id, 'status_check' );
		CoolPay_WC_Plugin::mark_checked( $order_id, 'sandbox' );

		$fresh = CoolPay_WC_Order_Store::fresh_order( $order_id );
		$state = ( new CoolPay_WC_Order_Adapter( $fresh ) )->get_state();
		switch ( $kind ) {
			case 'payment':
				if ( ! $state['paid'] || ! $fresh->has_status( 'processing' ) || $reference !== $fresh->get_transaction_id() || null === $fresh->get_date_paid() || '' !== $state['unfinished_reference'] ) {
					$problems[] = 'order not paid with the payment: ' . $fresh->get_status() . ' ' . $fresh->get_transaction_id() . ' ' . ( $fresh->get_date_paid() ? 'date' : 'no date' ) . ' ' . $state['unfinished_reference'];
				}
				$this->expect_notes( $problems, $order_id, array( 'paid:' . $reference => 1 ) );
				$this->expect_mails( $problems, array( 'customer_processing_order' => 1, 'new_order' => 1 ) );
				$wc_notes = 0;
				foreach ( $this->notes( $order_id ) as $note ) {
					$wc_notes += 'WooCommerce' === $note['agent'] && false !== strpos( $note['content'], $reference ) ? 1 : 0;
				}
				if ( 1 !== $wc_notes ) {
					$info[] = $wc_notes . ' WooCommerce "payment via" notes';
				}
				if ( self::stock() !== $stock - 1 ) {
					$info[] = 'stock changed by ' . ( self::stock() - $stock );
				}
				break;
			case 'hold':
				if ( ! $fresh->has_status( 'on-hold' ) || $state['paid'] || $reference !== $state['mismatch_reference'] ) {
					$problems[] = 'not held for the payment: ' . $fresh->get_status() . ' ' . $state['mismatch_reference'];
				}
				$this->expect_notes( $problems, $order_id, array( 'hold:' . $reference => 1 ) );
				$this->expect_mails( $problems, array( 'customer_on_hold_order' => 1, 'new_order' => 1 ) );
				break;
			case 'duplicate':
				if ( ! $fresh->has_status( 'processing' ) || $earlier !== $fresh->get_transaction_id() || array( $reference ) !== $state['duplicates'] ) {
					$problems[] = 'duplicate not recorded once: ' . $fresh->get_status() . ' ' . wp_json_encode( $state['duplicates'] );
				}
				$this->expect_notes( $problems, $order_id, array( 'paid:' . $earlier => 1, 'duplicate:' . $reference => 1 ) );
				$this->expect_mails( $problems, array() );
				if ( 1 !== $this->duplicate_actions ) {
					$problems[] = $this->duplicate_actions . ' coolpay_duplicate_payment actions';
				}
				if ( self::stock() !== $stock ) {
					$problems[] = 'stock changed by ' . ( self::stock() - $stock );
				}
				break;
		}
		if ( CoolPay_WC_Sessions::COMPLETED !== $this->session_status( $order_id, $session['id'] ) ) {
			$problems[] = 'session not settled: ' . $this->session_status( $order_id, $session['id'] );
		}
		if ( '' !== (string) $fresh->get_meta( CoolPay_WC_Order_Adapter::META_LAST_CHECKED ) ) {
			$problems[] = 'still in the status-check set';
		}
		try {
			if ( null !== $this->ensure( $order_id ) ) {
				$problems[] = 'ensure() offers a payment session';
			}
		} catch ( Throwable $e ) {
			$problems[] = 'ensure() failed: ' . $e->getMessage();
		}
		if ( count( $this->creates ) !== $creates ) {
			$problems[] = 'a new session was created';
		}

		$this->delete_order( $order_id );
		$this->orders = array_values( array_diff( $this->orders, array( $order_id ) ) );
		$stock_fix    = wc_get_product( self::$product_id );
		wc_update_product_stock( $stock_fix, 100, 'set' );
		return array(
			'writes'      => $writes,
			'attempt1'    => $attempt1,
			'problems'    => $problems,
			'info'        => implode( ', ', $info ),
			'not_reached' => null !== $fail_at && '' === $this->fault->failed,
		);
	}

	/**
	 * One attempt.
	 *
	 * @param string $path      `callback` or `poll`.
	 * @param int    $order_id  Order ID.
	 * @param array  $session   Session.
	 * @param string $reference Payment reference.
	 * @param int    $amount    Amount paid.
	 * @return string The answer.
	 */
	private function attempt( $path, $order_id, array $session, $reference, $amount ) {
		try {
			if ( 'callback' === $path ) {
				$result = $this->send_callback(
					$session['merchant_ref'],
					$reference,
					array(
						'amount'     => $amount,
						'total_paid' => $amount,
					)
				);
				$body   = $result['body'];
				return 'HTTP ' . $result['status'] . ' ' . ( $body['result'] ?? ( $body['error'] ?? '' ) ) . ( isset( $body['reason'] ) ? ':' . $body['reason'] : '' );
			}
			$decision = $this->check( $order_id, 'poll' );
			return 'poll ' . ( is_array( $decision ) ? $decision['action'] . ':' . $decision['reason'] : ( false === $decision ? 'failed, read again later' : 'nothing changed' ) );
		} catch ( Throwable $e ) {
			return 'uncaught ' . get_class( $e ) . ': ' . $e->getMessage();
		}
	}

	/**
	 * Checks the CoolPay notes of an order.
	 *
	 * @param array $problems Problems found.
	 * @param int   $order_id Order ID.
	 * @param array $expected Marker => count.
	 */
	private function expect_notes( array &$problems, $order_id, array $expected ) {
		$found = array();
		foreach ( $this->notes( $order_id ) as $note ) {
			if ( 0 === strpos( (string) $note['agent'], 'CoolPay:' ) && 0 !== strpos( (string) $note['agent'], 'CoolPay:note:' ) ) {
				$marker           = substr( $note['agent'], strlen( 'CoolPay:' ) );
				$found[ $marker ] = ( $found[ $marker ] ?? 0 ) + 1;
			}
		}
		ksort( $found );
		ksort( $expected );
		if ( $found !== $expected ) {
			$problems[] = 'notes ' . wp_json_encode( $found );
		}
	}

	/**
	 * Checks the e-mails sent since the payment.
	 *
	 * @param array $problems Problems found.
	 * @param array $expected E-mail ID => count.
	 */
	private function expect_mails( array &$problems, array $expected ) {
		ksort( $expected );
		if ( $this->mail_counts() !== $expected ) {
			$problems[] = 'e-mails ' . wp_json_encode( $this->mail_counts() );
		}
	}
}
