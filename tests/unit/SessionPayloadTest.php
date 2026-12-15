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
				'site_url'      => 'http://localhost:8081',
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

	public function test_idempotency_key_is_stable_for_the_same_order_and_amount(): void {
		$first  = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );
		$second = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() );

		$this->assertSame( $first['idempotency_key'], $second['idempotency_key'] );
		$this->assertMatchesRegularExpression( '/^wc-[0-9a-f]{64}$/', $first['idempotency_key'] );
	}

	public function test_idempotency_key_changes_with_amount_items_attempt_order_and_site(): void {
		$base = CoolPay_WC_Session_Payload::build( $this->order(), $this->config() )['idempotency_key'];

		$keys = array(
			CoolPay_WC_Session_Payload::build( $this->order( array( 'total' => '55000' ) ), $this->config() )['idempotency_key'],
			CoolPay_WC_Session_Payload::build(
				$this->order(
					array(
						'total' => '70000',
						'lines' => array(
							array(
								'name'         => 'Kopi Susu Gula Aren',
								'qty'          => 1,
								'subtotal'     => '60000',
								'subtotal_tax' => '0',
							),
						),
					)
				),
				$this->config()
			)['idempotency_key'],
			CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'attempt' => 2 ) ) )['idempotency_key'],
			CoolPay_WC_Session_Payload::build( $this->order( array( 'id' => 22 ) ), $this->config() )['idempotency_key'],
			CoolPay_WC_Session_Payload::build( $this->order(), $this->config( array( 'site_url' => 'https://toko.example' ) ) )['idempotency_key'],
		);

		foreach ( $keys as $key ) {
			$this->assertNotSame( $base, $key );
		}
		$this->assertCount( count( $keys ), array_unique( $keys ) );
	}

	public function test_merchant_ref_round_trip(): void {
		$this->assertSame( 'WC-123', CoolPay_WC_Session_Payload::merchant_ref( 'WC-', 123 ) );
		$this->assertSame( 123, CoolPay_WC_Session_Payload::order_id_from_ref( 'WC-123', 'WC-' ) );
		$this->assertSame( 123, CoolPay_WC_Session_Payload::order_id_from_ref( '123', '' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'SHOP-123', 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'WC-12a', 'WC-' ) );
		$this->assertNull( CoolPay_WC_Session_Payload::order_id_from_ref( 'WC-0', 'WC-' ) );
		$this->assertSame( 'TOKO-1', CoolPay_WC_Session_Payload::clean_prefix( 'TOKO -1 ' ) );
	}
}
