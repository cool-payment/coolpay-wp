<?php
/**
 * PHPUnit bootstrap: the pure plugin classes with the CoolPay library, without WordPress or WooCommerce.
 *
 * @package CoolPay_For_WooCommerce
 */

define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-coolpay-wc-autoloader.php';
CoolPay_WC_Autoloader::register( dirname( __DIR__ ) . '/includes/' );

require_once __DIR__ . '/unit/Fakes/FakeLogger.php';
require_once __DIR__ . '/unit/Fakes/FakeOrder.php';
require_once __DIR__ . '/unit/Fakes/FakeStore.php';

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Stand-in for the WordPress wrapper (the same result on PHP 7.4 and later).
	 *
	 * @param string $url       URL.
	 * @param int    $component Component.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}
