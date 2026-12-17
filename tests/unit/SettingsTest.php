<?php
/**
 * Settings helpers that do not need WordPress options.
 *
 * @package CoolPay_For_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Tests CoolPay_WC_Settings.
 */
final class SettingsTest extends TestCase {

	public function test_base_urls_must_be_https_except_loopback_hosts(): void {
		$allowed = array(
			'https://api.coolpay.id',
			'https://api-local.coolpay.id/',
			'https://local.coolpay.id:8443',
			'http://localhost:3043',
			'http://127.0.0.1:3043',
			'http://[::1]:3043',
			'HTTP://LOCALHOST',
		);
		foreach ( $allowed as $url ) {
			$this->assertTrue( CoolPay_WC_Settings::is_allowed_base_url( $url ), $url );
		}

		$refused = array(
			'http://api.coolpay.id',
			'http://local.coolpay.id',
			'http://192.168.1.10:3043',
			'http://localhost.evil.example',
			'http://127.0.0.1.nip.io',
			'ftp://api.coolpay.id',
			'//api.coolpay.id',
			'api.coolpay.id',
			'https://api.coolpay.id/?x=1',
			'https://user:pass@api.coolpay.id',
			'',
		);
		foreach ( $refused as $url ) {
			$this->assertFalse( CoolPay_WC_Settings::is_allowed_base_url( $url ), $url );
		}
	}

	public function test_mode_of_keys_and_callback_secrets_comes_from_the_prefix(): void {
		$this->assertSame( 'sandbox', CoolPay_WC_Settings::key_mode( 'cp_test_sk_abcdefghijklmnop' ) );
		$this->assertSame( 'live', CoolPay_WC_Settings::key_mode( 'cp_live_sk_abcdefghijklmnop' ) );
		$this->assertSame( '', CoolPay_WC_Settings::key_mode( 'cp_test_whsec_abcdefghijklmnop' ) );
		$this->assertSame( '', CoolPay_WC_Settings::key_mode( 'sk_live_abcdefghijklmnop' ) );

		$this->assertSame( 'sandbox', CoolPay_WC_Settings::secret_mode( 'cp_test_whsec_abcdefgh' ) );
		$this->assertSame( 'live', CoolPay_WC_Settings::secret_mode( 'cp_live_whsec_abcdefgh' ) );
		$this->assertSame( '', CoolPay_WC_Settings::secret_mode( 'cp_live_sk_abcdefghijklmnop' ) );
		$this->assertSame( '', CoolPay_WC_Settings::secret_mode( '' ) );
	}

	public function test_setting_keys_per_mode(): void {
		$this->assertSame( 'test_secret_key', CoolPay_WC_Settings::field( 'secret_key', 'sandbox' ) );
		$this->assertSame( 'live_callback_secret', CoolPay_WC_Settings::field( 'callback_secret', 'live' ) );
	}

	public function test_mask_keeps_only_the_prefix_and_last_four(): void {
		$this->assertSame( 'cp_live_whsec_••••••••cret', CoolPay_WC_Settings::mask( 'cp_live_whsec_unit_test_live_secret' ) );
		$this->assertSame( '', CoolPay_WC_Settings::mask( '' ) );
	}

	public function test_same_store_address_ignores_the_scheme_and_a_trailing_slash_only(): void {
		$this->assertTrue( CoolPay_WC_Settings::same_site( 'https://toko.example/', 'http://TOKO.example' ) );
		$this->assertTrue( CoolPay_WC_Settings::same_site( 'https://toko.example/shop', 'https://toko.example/shop/' ) );
		$this->assertFalse( CoolPay_WC_Settings::same_site( 'https://toko.example', 'https://staging.toko.example' ) );
		$this->assertFalse( CoolPay_WC_Settings::same_site( 'https://toko.example', 'https://toko.example/staging' ) );
		$this->assertFalse( CoolPay_WC_Settings::same_site( 'http://localhost:8081', 'http://localhost:8082' ) );
	}
}
