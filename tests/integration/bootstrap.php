<?php
/**
 * PHPUnit bootstrap of the integration tests: a real WordPress site with WooCommerce and this plugin active (as
 * installed in that site), its real database, and a fake CoolPay in the same process (no request leaves it).
 *
 * COOLPAY_WP_PATH: the WordPress directory. COOLPAY_IT_STORAGE=posts runs the tests on the WordPress posts table
 * instead of the WooCommerce order tables, for this process only (the site's setting is not changed).
 * COOLPAY_IT_REPORT: a file to write the fault matrix to (optional).
 *
 * The tests create their own orders and delete them, with their notes and scheduled actions, and put the product
 * stock back. Run them while nothing else uses the site.
 *
 * @package CoolPay_For_WooCommerce
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- this file loads WordPress.

$coolpay_it_wp = getenv( 'COOLPAY_WP_PATH' );
if ( ! is_string( $coolpay_it_wp ) || '' === $coolpay_it_wp || ! is_file( $coolpay_it_wp . '/wp-load.php' ) ) {
	fwrite( STDERR, "Set COOLPAY_WP_PATH to a WordPress site with WooCommerce and CoolPay for WooCommerce active.\n" );
	exit( 1 );
}

// PHPUnit includes this file inside a function: the variables WordPress sets up in its files must be global.
global $table_prefix, $wp_filter, $wpdb, $wp_version, $wp_db_version;

// No request leaves the process: not WP-Cron, not CoolPay (the tests answer CoolPay themselves, before this filter).
$wp_filter = array(
	'pre_http_request' => array(
		PHP_INT_MAX => array(
			array(
				'function'      => static function ( $pre, $args = array(), $url = '' ) {
					return false === $pre ? new WP_Error( 'coolpay_it_offline', 'No HTTP in the integration tests: ' . $url ) : $pre;
				},
				'accepted_args' => 3,
			),
		),
	),
);
if ( 'posts' === getenv( 'COOLPAY_IT_STORAGE' ) ) {
	// The posts table for orders, in this process only.
	$wp_filter['pre_option_woocommerce_custom_orders_table_enabled'] = array(
		10 => array(
			array(
				'function'      => static function () {
					return 'no';
				},
				'accepted_args' => 1,
			),
		),
	);
}

$_SERVER['HTTP_HOST']       = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['SERVER_NAME']     = $_SERVER['SERVER_NAME'] ?? 'localhost';
$_SERVER['REQUEST_URI']     = $_SERVER['REQUEST_URI'] ?? '/';
$_SERVER['REQUEST_METHOD']  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$_SERVER['SERVER_PROTOCOL'] = $_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1';

require_once $coolpay_it_wp . '/wp-load.php';

if ( ! function_exists( 'WC' ) || ! class_exists( 'CoolPay_WC_Plugin' ) || ! CoolPay_WC_Settings::is_configured( 'sandbox' ) ) {
	fwrite( STDERR, "WooCommerce and CoolPay for WooCommerce must be active, with test mode keys saved.\n" );
	exit( 1 );
}
if ( 'sandbox' !== CoolPay_WC_Settings::mode() ) {
	fwrite( STDERR, "The store must be in test mode.\n" );
	exit( 1 );
}

require_once __DIR__ . '/IntegrationTestCase.php';
