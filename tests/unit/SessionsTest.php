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

	public function test_all_ended_needs_every_session_ended(): void {
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array(), self::NOW ), 'no session: unknown, never ended' );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', -60 ), $this->session( 's2' ) ), self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1' ), $this->session( 's2', 'sandbox', -60 ) ), self::NOW ), 'older still open' );
		$this->assertTrue( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', -60 ), $this->session( 's2', 'sandbox', 3600, 'expired' ) ), self::NOW ) );
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( array( $this->session( 's1', 'sandbox', -self::NOW ) ), self::NOW ), 'unknown expiry (0) is not ended' );
	}

	public function test_all_expired_needs_a_confirmed_expiry_in_the_active_mode(): void {
		// Past its time but never read: not confirmed.
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', -60 ) ), 'sandbox', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', -60, 'expired' ) ), 'sandbox', self::NOW ) );
		// A completed session is not an expired one.
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $this->session( 's1', 'sandbox', -60, 'completed' ) ), 'sandbox', self::NOW ) );
		// A session of the other mode cannot be read: it counts once its time has passed.
		$live_open  = $this->session( 'l1', 'live', 600 );
		$live_ended = $this->session( 'l1', 'live', -600 );
		$test_done  = $this->session( 's1', 'sandbox', -60, 'expired' );
		$this->assertFalse( CoolPay_WC_Sessions::all_expired( array( $live_open, $test_done ), 'sandbox', self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::all_expired( array( $live_ended, $test_done ), 'sandbox', self::NOW ) );
	}

	public function test_to_read_and_unsettled(): void {
		$list = array(
			$this->session( 's1', 'sandbox', -60 ),
			$this->session( 's2', 'sandbox', 3600, 'expired' ),
			$this->session( 'l1', 'live', -60 ),
		);
		$this->assertSame( array( 's1' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $list, 'sandbox' ) ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( $list, 'sandbox', self::NOW ) );

		$settled = CoolPay_WC_Sessions::with_statuses( $list, array( 's1' => 'completed' ) );
		$this->assertSame( array(), CoolPay_WC_Sessions::to_read( $settled, 'sandbox' ) );
		$this->assertFalse( CoolPay_WC_Sessions::any_unsettled( $settled, 'sandbox', self::NOW ) );

		// An open session of the other mode keeps the order in the polling set until its time passes.
		$settled[] = $this->session( 'l2', 'live', 600 );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( $settled, 'sandbox', self::NOW ) );
	}

	public function test_has_and_latest_expiry(): void {
		$list = array( $this->session( 's1', 'sandbox', 100 ), $this->session( 'l1', 'live', 900 ) );
		$this->assertTrue( CoolPay_WC_Sessions::has( $list, 'live' ) );
		$this->assertTrue( CoolPay_WC_Sessions::has( $list, 'sandbox', 60000 ) );
		$this->assertFalse( CoolPay_WC_Sessions::has( $list, 'sandbox', 55000 ) );
		$this->assertSame( self::NOW + 900, CoolPay_WC_Sessions::latest_expiry( $list ) );
		$this->assertSame( 0, CoolPay_WC_Sessions::latest_expiry( array() ) );
	}

	public function test_current_session_missing_from_the_list_counts_as_open(): void {
		$list    = array( $this->session( 'A', 'sandbox', -60, 'expired' ) );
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
		$this->assertFalse( CoolPay_WC_Sessions::all_ended( $merged, self::NOW ) );
		$this->assertTrue( CoolPay_WC_Sessions::any_unsettled( $merged, 'sandbox', self::NOW ) );
		$this->assertSame( array( 'B' ), CoolPay_WC_Sessions::ids( CoolPay_WC_Sessions::to_read( $merged, 'sandbox' ) ) );

		// Already in the list (with its read status), or no current session: the list as it is.
		$this->assertSame( $merged, CoolPay_WC_Sessions::with_current( $merged, $current ) );
		$this->assertSame( $list, CoolPay_WC_Sessions::with_current( $list, array( 'id' => '' ) ) );
	}
}
