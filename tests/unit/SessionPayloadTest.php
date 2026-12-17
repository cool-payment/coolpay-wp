<?php
/**
 * Order snapshot to checkout session request.
 *
 * @package CoolPay_For_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Tests CoolPay_WC_Session_Payload.
 */
final class SessionPayloadTest extends TestCase {

	/**
	 * An order: one Kopi Susu Gula Aren (Rp 50.000) and Rp 10.000 shipping.
	 *
	 * @param array $overrides Overrides.
	 * @return array
	 */
	private function order( array $overrides = array() ) {
		return array_replace(
			array(
				'id'             => 21,
				'currency'       => 'IDR',
				'total'          => '60000',
				'shipping_total' => '10000',
				'shipping_tax'   => '0',
				'lines'          => array(
					array(
						'name'         => 'Kopi Susu Gula Aren',
						'qty'          => 1,
						'subtotal'     => '50000',
						'subtotal_tax' => '0',
					),
				),
				'billing'        => array(
					'first_name' => 'Budi',
					'last_name'  => 'Santoso',
					'email'      => 'budi.santoso@example.com',
					'phone'      => '+62 812-3456-7890',
				),
			),
			$overrides
		);
	}

	/**
	 * Settings.
	 *
	 * @param array $overrides Overrides.
	 * @return array
	 */
	private function config( array $overrides = array() ) {
		return array_replace(
			array(
				'prefix'        => 'WC-',
				'methods'       => array(),
				'lifetime'      => 86400,
				'fallback_name' => 'Pesanan #21',
				'attempt'       => 1,
			),
			$overrides
		);
	}

	public function test_order_with_items_that_add_up_sends_the_items(): void {
		$built = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );

		$this->assertSame( 60000, $built['amount'] );
		$this->assertSame( 'WC-21', $built['merchant_ref'] );
		$this->assertSame(
			array(
				'merchant_ref' => 'WC-21',
				'amount'       => 60000,
				'shipping_fee' => 10000,
				'items'        => array(
					array(
						'name'  => 'Kopi Susu Gula Aren',
						'qty'   => 1,
						'price' => 50000,
					),
				),
				'customer'     => array(
					'name'  => 'Budi Santoso',
					'email' => 'budi.santoso@example.com',
					'phone' => '081234567890',
				),
				'expires_in'   => 86400,
			),
			$built['payload']
		);
	}

	public function test_quantity_gives_the_unit_price(): void {
		$order          = $this->order(
			array(
				'total' => '260000',
				'lines' => array(
					array(
						'name'         => 'Paket Kue Basah',
						'qty'          => 2,
						'subtotal'     => '250000',
						'subtotal_tax' => '0',
					),
				),
			)
		);
		$items = CoolPay_WC_Session_Payload::build( $order, $this->config() )['payload']['items'];

		$this->assertSame(
			array(
				array(
					'name'  => 'Paket Kue Basah',
					'qty'   => 2,
					'price' => 125000,
				),
			),
			$items
		);
	}

	public function test_coupon_makes_one_summary_line(): void {
		// HEMAT10: Rp 50.000 - 10% + Rp 10.000 shipping = Rp 55.000; the item lines (before discount) do not add up.
		$payload = CoolPay_WC_Session_Payload::build( $this->order( array( 'total' => '55000' ) ), $this->config() )['payload'];

		$this->assertSame( 55000, $payload['amount'] );
		$this->assertSame( 10000, $payload['shipping_fee'] );
		$this->assertSame(
			array(
				array(
					'name'  => 'Pesanan #21',
					'qty'   => 1,
					'price' => 45000,
				),
			),
			$payload['items']
		);
	}

	public function test_uneven_unit_price_makes_one_summary_line(): void {
		$order = $this->order(
			array(
				'total'          => '100000',
				'shipping_total' => '0',
				'lines'          => array(
					array(
						'name'         => 'Kopi',
						'qty'          => 3,
						'subtotal'     => '100000',
						'subtotal_tax' => '0',
					),
				),
			)
		);
		$items = CoolPay_WC_Session_Payload::build( $order, $this->config() )['payload']['items'];

		$this->assertCount( 1, $items );
		$this->assertSame( 'Pesanan #21', $items[0]['name'] );
		$this->assertSame( 100000, $items[0]['price'] );
	}

	public function test_bad_phone_and_email_are_left_out(): void {
		$order   = $this->order(
			array(
				'billing' => array(
					'first_name' => 'Ani',
					'last_name'  => '',
					'email'      => 'not-an-email',
					'phone'      => '021 555 1234',
				),
			)
		);
		$payload = CoolPay_WC_Session_Payload::build( $order, $this->config() )['payload'];

		$this->assertSame( array( 'name' => 'Ani' ), $payload['customer'] );
	}

	public function test_no_customer_data_means_no_customer_field(): void {
		$order   = $this->order( array( 'billing' => array() ) );
		$payload = CoolPay_WC_Session_Payload::build( $order, $this->config() )['payload'];

		$this->assertArrayNotHasKey( 'customer', $payload );
	}

	public function test_methods_are_lower_case_and_unique(): void {
		$payload = CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'methods' => array( 'QRIS', 'va_bca', 'qris', '', 'bad code' ) ) ) )['payload'];

		$this->assertSame( array( 'qris', 'va_bca' ), $payload['methods'] );
	}

	public function test_lifetime_stays_within_the_api_limits(): void {
		$this->assertSame( 600, CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'lifetime' => 60 ) ) )['payload']['expires_in'] );
		$this->assertSame( 86400, CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'lifetime' => 999999 ) ) )['payload']['expires_in'] );
	}

	public function test_totals_outside_the_limits_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		CoolPay_WC_Session_Payload::build( $this->order( array( 'total' => '9999' ) ), $this->config() );
	}

	public function test_totals_above_the_maximum_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		CoolPay_WC_Session_Payload::build( $this->order( array( 'total' => '100000001' ) ), $this->config() );
	}

	public function test_amount_allowed(): void {
		$this->assertTrue( CoolPay_WC_Session_Payload::amount_allowed( 10000 ) );
		$this->assertTrue( CoolPay_WC_Session_Payload::amount_allowed( '100000000' ) );
		$this->assertFalse( CoolPay_WC_Session_Payload::amount_allowed( 9999.49 ) );
		$this->assertFalse( CoolPay_WC_Session_Payload::amount_allowed( 100000001 ) );
	}

	public function test_idempotency_key_is_merchant_ref_amount_and_attempt(): void {
		$first  = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );
		$second = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );

		$this->assertSame( 'WC-21-60000-1', $first['idempotency_key'] );
		$this->assertSame( $first['idempotency_key'], $second['idempotency_key'], 'a double click or retry of the same attempt gets the same session' );
		$this->assertSame( 1, $first['attempt'] );
		$this->assertSame( 'WC-21-60000-2', CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'attempt' => 2 ) ) )['idempotency_key'] );
		$this->assertSame( 'TOKO-45-125000-3', CoolPay_WC_Session_Payload::idempotency_key( 'TOKO-45', 125000, 3 ) );
		$this->assertSame( 'WC-45-60000-1', CoolPay_WC_Session_Payload::idempotency_key( 'WC-45', 60000, 0 ) );
	}

	public function test_idempotency_key_changes_with_amount_attempt_and_order(): void {
		$base = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() )['idempotency_key'];

		$keys = array(
			CoolPay_WC_Session_Payload::build( $this->order( array( 'total' => '55000' ) ), $this->config() )['idempotency_key'],
			CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'attempt' => 2 ) ) )['idempotency_key'],
			CoolPay_WC_Session_Payload::build( $this->order( array( 'id' => 22 ) ), $this->config() )['idempotency_key'],
			CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'prefix' => 'TOKO-' ) ) )['idempotency_key'],
		);

		foreach ( $keys as $key ) {
			$this->assertNotSame( $base, $key );
		}
		$this->assertCount( count( $keys ), array_unique( $keys ) );
	}

	/**
	 * A stored session as CoolPay_WC_Checkout_Session::stored() returns it.
	 *
	 * @param array $built      The request it was created from.
	 * @param int   $expires_at Unix time.
	 * @param array $overrides  Overrides.
	 * @return array
	 */
	private function stored( array $built, $expires_at, array $overrides = array() ) {
		return array_replace(
			array(
				'id'         => 'cs_1',
				'token'      => 'tok',
				'expires_at' => $expires_at,
				'amount'     => $built['amount'],
				'hash'       => $built['payload_hash'],
				'mode'       => 'sandbox',
			),
			$overrides
		);
	}

	public function test_open_session_with_twenty_minutes_left_is_reused(): void {
		$now    = 1800000000;
		$built  = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );
		$stored = $this->stored( $built, $now + 86000 );

		$this->assertTrue( CoolPay_WC_Session_Payload::can_reuse( $stored, $built, 'sandbox', $now ) );
		$this->assertTrue( CoolPay_WC_Session_Payload::can_reuse( $this->stored( $built, $now + 1200 ), $built, 'sandbox', $now ) );
	}

	public function test_expired_or_nearly_expired_session_gets_a_new_attempt_key(): void {
		$now     = 1800000000;
		$counter = 1;
		$built   = CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'attempt' => $counter ) ) );
		$this->assertSame( 'WC-21-60000-1', $built['idempotency_key'] );

		foreach ( array( $now - 60, $now, $now + 1199 ) as $expires_at ) {
			$stored = $this->stored( $built, $expires_at );
			$this->assertFalse( CoolPay_WC_Session_Payload::can_reuse( $stored, $built, 'sandbox', $now ), 'expires at ' . ( $expires_at - $now ) );

			$attempt = CoolPay_WC_Session_Payload::next_attempt( $stored, $counter );
			$next    = CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'attempt' => $attempt ) ) );
			$this->assertSame( 2, $attempt );
			$this->assertSame( 'WC-21-60000-2', $next['idempotency_key'], 'never the replayed key of the expired session' );
		}

		// The third session of the same order and amount gets attempt 3.
		$this->assertSame( 3, CoolPay_WC_Session_Payload::next_attempt( $this->stored( $built, $now - 1 ), 2 ) );
	}

	public function test_an_attempt_started_but_never_saved_is_sent_again(): void {
		$now   = 1800000000;
		$built = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );
		// The stored session is attempt 2; attempt 3 was saved before its create call, which never finished.
		$stored = $this->stored( $built, $now - 1, array( 'attempt' => 2 ) );
		$this->assertSame( 3, CoolPay_WC_Session_Payload::next_attempt( $stored, 3 ), 'same key: CoolPay replays it or refuses it' );
		// Once the stored session is attempt 3, the next one is 4.
		$this->assertSame( 4, CoolPay_WC_Session_Payload::next_attempt( $this->stored( $built, $now - 1, array( 'attempt' => 3 ) ), 3 ) );
	}

	public function test_non_rupiah_order_never_gets_a_session_request(): void {
		foreach ( array( 'USD', '', null ) as $currency ) {
			try {
				CoolPay_WC_Session_Payload::build( $this->order( array( 'currency' => $currency ) ), $this->config() );
				$this->fail( 'built a request for ' . var_export( $currency, true ) );
			} catch ( InvalidArgumentException $e ) {
				$this->assertStringContainsString( 'rupiah', $e->getMessage() );
			}
		}
	}

	public function test_prefix_must_end_with_a_non_digit(): void {
		foreach ( array( 'WC-', 'TOKO-A-', 'shop.', 'A', 'WC_', 'STAGING/' ) as $prefix ) {
			$this->assertTrue( CoolPay_WC_Session_Payload::prefix_is_valid( $prefix ), $prefix );
		}
		foreach ( array( '', 'WC-1', 'TOKO2', '1', 'WC -', 'WC#', str_repeat( 'A', 21 ) ) as $prefix ) {
			$this->assertFalse( CoolPay_WC_Session_Payload::prefix_is_valid( $prefix ), $prefix );
		}
	}

	public function test_first_session_uses_the_saved_counter(): void {
		$this->assertSame( 1, CoolPay_WC_Session_Payload::next_attempt( null, 0 ) );
		$this->assertSame( 1, CoolPay_WC_Session_Payload::next_attempt( null, 1 ) );
		$this->assertSame( 4, CoolPay_WC_Session_Payload::next_attempt( null, 4 ) );
	}

	public function test_changed_order_or_mode_is_not_reused(): void {
		$now    = 1800000000;
		$built  = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );
		$stored = $this->stored( $built, $now + 86000 );

		$other_amount = CoolPay_WC_Session_Payload::build( $this->order( array( 'total' => '55000' ) ), $this->config() );
		$this->assertFalse( CoolPay_WC_Session_Payload::can_reuse( $stored, $other_amount, 'sandbox', $now ) );

		$other_customer = CoolPay_WC_Session_Payload::build(
			$this->order(
				array(
					'billing' => array(
						'first_name' => 'Budi',
						'last_name'  => 'Lain',
						'email'      => 'budi@example.com',
						'phone'      => '',
					),
				)
			),
			$this->config()
		);
		$this->assertSame( $built['amount'], $other_customer['amount'] );
		$this->assertFalse( CoolPay_WC_Session_Payload::can_reuse( $stored, $other_customer, 'sandbox', $now ), 'same amount, other body: the old key would be refused' );

		$this->assertFalse( CoolPay_WC_Session_Payload::can_reuse( $stored, $built, 'live', $now ) );
		$this->assertFalse( CoolPay_WC_Session_Payload::can_reuse( null, $built, 'sandbox', $now ) );
	}

	public function test_merchant_ref_round_trip(): void {
		$this->assertSame( 'WC-123', CoolPay_WC_Session_Payload::merchant_ref( 'WC-', 123 ) );
		$this->assertSame( 123, CoolPay_WC_Session_Payload::order_id_from_ref( 'WC-123', 'WC-' ) );
		$this->assertSame( 123, CoolPay_WC_Session_Payload::order_id_from_ref( '123', '' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'SHOP-123', 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'WC-12a', 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'WC-0', 'WC-' ) );
		// Exact: the prefix with its case, then digits to the very end.
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'wc-123', 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( "WC-123\n", 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'WC-123 ', 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'WC- 123', 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'XWC-123', 'WC-' ) );
		$this->assertSame( 'TOKO-1', CoolPay_WC_Session_Payload::clean_prefix( 'TOKO -1 ' ) );
	}
}
