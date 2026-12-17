<?php
/**
 * The session list of an order.
 *
 * @package CoolPay_For_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Tests CoolPay_WC_Sessions.
 */
final class SessionsTest extends TestCase {

	const NOW = 1800000000;

	/**
	 * A session.
	 *
	 * @param string $id         ID.
	 * @param string $mode       Mode.
	 * @param int    $expires_in Seconds from NOW until it ends.
	 * @param string $status     Last known status.
	 * @return array
	 */
	private function session( $id, $mode = 'sandbox', $expires_in = 3600, $status = 'open' ) {
		return array(
			'id'         => $id,
			'mode'       => $mode,
			'amount'     => 60000,
			'expires_at' => self::NOW + $expires_in,
			'attempt'    => 1,
			'status'     => $status,
		);
	}

	public function test_add_keeps_every_session_and_replaces_the_same_id(): void {
		$list = CoolPay_WC_Sessions::add( array(), $this->session( 's1' ) );
		$list = CoolPay_WC_Sessions::add( $list, $this->session( 's2' ) );
		$list = CoolPay_WC_Sessions::add( $list, array( 'expires_at' => self::NOW + 10 ) + $this->session( 's1' ) );

		$this->assertSame( array( 's2', 's1' ), CoolPay_WC_Sessions::ids( $list ) );
		for ( $i = 0; $i < 30; $i++ ) {
			$list = CoolPay_WC_Sessions::add( $list, $this->session( 'x' . $i ) );
		}
		$this->assertCount( CoolPay_WC_Sessions::MAX, $list );
		$this->assertSame( 'x29', end( $list )['id'] );
	}

	public function test_normalize_drops_junk(): void {
		$this->assertSame( array(), CoolPay_WC_Sessions::normalize( 'nope' ) );
		$list = CoolPay_WC_Sessions::normalize( array( array( 'id' => '' ), 'x', array( 'id' => 's1', 'status' => 'weird', 'mode' => 'other' ) ) );
		$this->assertSame( 'open', $list[0]['status'] );
		$this->assertSame( 'sandbox', $list[0]['mode'] );
	}

	public function test_all_ended_needs_every_session_past_its_end_and_the_grace(): void {
		$past = -CoolPay_WC_Sessions::GRACE - 1;
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array(), 'sandbox', self::NOW ), 'no session: unknown, never ended' );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', $past ), $this->session( 's2' ) ), 'sandbox', self::NOW ), 'newer still open' );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1' ), $this->session( 's2', 'sandbox', $past ) ), 'sandbox', self::NOW ), 'older still open' );
		$this->assertTrue( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', $past ), $this->session( 's2', 'sandbox', $past, 'expired' ) ), 'sandbox', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', 3600, 'completed' ) ), 'sandbox', self::NOW ), 'completed is settled' );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', -self::NOW ) ), 'sandbox', self::NOW ), 'unknown expiry (0) is not ended' );
		// Within the grace after its end time a late payment can still complete it; read "expired" early changes nothing.
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', -60 ) ), 'sandbox', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', -60, 'expired' ) ), 'sandbox', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', 600, 'expired' ) ), 'sandbox', self::NOW ) );
	}

	public function test_all_expired_needs_a_read_expiry_past_the_grace_in_the_active_mode(): void {
		$past = -CoolPay_WC_Sessions::GRACE - 1;
		// Past its time but never read: not confirmed.
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', $past ) ), 'sandbox', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', $past, 'expired' ) ), 'sandbox', self::NOW ) );
		// Read as expired, but its end time plus the grace has not passed: unsure, read again.
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', -60, 'expired' ) ), 'sandbox', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', 600, 'expired' ) ), 'sandbox', self::NOW ) );
		// A completed session is not an expired one.
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', $past, 'completed' ) ), 'sandbox', self::NOW ) );
	}

	public function test_a_sandbox_session_of_a_live_store_ends_by_its_clock_a_live_session_of_a_test_store_never(): void {
		$past = -CoolPay_WC_Sessions::GRACE - 1;
		$live_done = $this->session( 'l0', 'live', $past, 'expired' );

		// Store in live mode: an unreadable test session counts once its end time plus the grace has passed.
		$this->assertTrue( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', $past ), $live_done ), 'live', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', -60 ), $live_done ), 'live', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', $past ) ), 'live', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::any_unsettled( array( $this->session( 's1', 'sandbox', $past ), $live_done ), 'live', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( array( $this->session( 's1', 'sandbox', -60 ), $live_done ), 'live', self::NOW ) );

		// Store in test mode: a live session cannot be read and may hold real money. It never ends by its clock, keeps
		// the order unsettled, and needs no read now.
		$live_old  = $this->session( 'l1', 'live', -86400 );
		$test_done = $this->session( 's1', 'sandbox', $past, 'expired' );
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $live_old, $test_done ), 'sandbox', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $live_old, $test_done ), 'sandbox', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( array( $live_old, $test_done ), 'sandbox', self::NOW ) );
		$this->assertSame( array(), CoolPay_WC_Sessions::to_read( array( $live_old, $test_done ), 'sandbox' ) );
		// Back in live mode it is read, and settled by that read.
		$this->assertSame( array( 'l1' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( array( $live_old, $test_done ), 'live' ) ) );
		$this->assertTrue( CoolPay_WC_Sessions::all_expired( CoolPay_WC_Sessions::with_statuses( array( $live_old, $test_done ), array( 'l1' => 'expired' ) ), 'live', self::NOW ) );
		// A completed live session is settled in any mode.
		$this->assertFalse( CoolPay_WC_Sessions::any_unsettled( array( $this->session( 'l2', 'live', -86400, 'completed' ), $test_done ), 'sandbox', self::NOW ) );
	}

	public function test_to_read_and_unsettled(): void {
		$past = -CoolPay_WC_Sessions::GRACE - 1;
		$list = array(
			$this->session( 's1', 'sandbox', $past ),
			$this->session( 's2', 'sandbox', $past, 'expired' ),
			$this->session( 's3', 'sandbox', -60, 'expired' ),
			$this->session( 'l1', 'live', $past, 'completed' ),
		);
		// Open, also past its time: only a read tells how it ended.
		$this->assertSame( array( 's1' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $list, 'sandbox' ) ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( $list, 'sandbox', self::NOW ) );

		// A stored expired still within the grace needs no read but keeps the order in the check set.
		$settled = CoolPay_WC_Sessions::with_statuses( $list, array( 's1' => 'completed' ) );
		$this->assertSame( array(), CoolPay_WC_Sessions::to_read( $settled, 'sandbox' ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( $settled, 'sandbox', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::any_unsettled( $settled, 'sandbox', self::NOW + 120 ) );
	}

	public function test_an_expired_read_is_stored_only_after_the_end_time_and_the_grace(): void {
		$this->assertFalse( CoolPay_WC_Sessions::may_store( $this->session( 's1', 'sandbox', 600 ), 'expired', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::may_store( $this->session( 's1', 'sandbox', -60 ), 'expired', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::may_store( $this->session( 's1', 'sandbox', -self::NOW ), 'expired', self::NOW ), 'unknown end time' );
		$this->assertTrue( CoolPay_WC_Sessions::may_store( $this->session( 's1', 'sandbox', -CoolPay_WC_Sessions::GRACE ), 'expired', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::may_store( $this->session( 's1', 'sandbox', 600 ), 'open', self::NOW ) );
	}

	public function test_expired_never_overwrites_completed(): void {
		$list = array( $this->session( 's1' ), $this->session( 's2', 'sandbox', 3600, 'completed' ), $this->session( 's3', 'sandbox', 3600, 'expired' ) );
		$next = CoolPay_WC_Sessions::with_statuses( $list, array( 's1' => 'expired', 's2' => 'expired', 's3' => 'open' ) );
		$this->assertSame( array( 'expired', 'completed', 'expired' ), array_column( $next, 'status' ) );
		// A late payment turns an expired session into a completed one.
		$this->assertSame( array( 'completed', 'completed', 'completed' ), array_column( CoolPay_WC_Sessions::with_statuses( $next, array( 's1' => 'completed', 's3' => 'completed' ) ), 'status' ) );
	}

	public function test_has(): void {
		$list = array( $this->session( 's1', 'sandbox', 100 ), $this->session( 'l1', 'live', 900 ) );
		$this->assertTrue( CoolPay_WC_Sessions::has( $list, 'live' ) );
		$this->assertTrue( CoolPay_WC_Sessions::has( $list, 'sandbox', 60000 ) );
		$this->assertFalse( CoolPay_WC_Sessions::has( $list, 'sandbox', 55000 ) );
	}

	public function test_current_session_missing_from_the_list_counts_as_open(): void {
		$list    = array( $this->session( 'A', 'sandbox', -CoolPay_WC_Sessions::GRACE - 1, 'expired' ) );
		$current = array(
			'id'         => 'B',
			'mode'       => 'sandbox',
			'amount'     => 60000,
			'expires_at' => self::NOW + 86400,
			'attempt'    => 2,
		);
		$this->assertTrue( CoolPay_WC_Sessions::all_expired( $list, 'sandbox', self::NOW ) );

		$merged = CoolPay_WC_Sessions::with_current( $list, $current );
		$this->assertSame( array( 'A', 'B' ), CoolPay_WC_Sessions::ids( $merged ) );
		$this->assertSame( 'open', $merged[1]['status'] );
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( $merged, 'sandbox', self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( $merged, 'sandbox', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( $merged, 'sandbox', self::NOW ) );
		$this->assertSame( array( 'B' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $merged, 'sandbox' ) ) );

		// Already in the list (with its read status), or no current session: the list as it is.
		$this->assertSame( $merged, CoolPay_WC_Sessions::with_current( $merged, $current ) );
		$this->assertSame( $list, CoolPay_WC_Sessions::with_current( $list, array( 'id' => '' ) ) );
	}
}
