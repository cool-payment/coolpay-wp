<?php
/**
 * Plugin Name:          CoolPay for WooCommerce
 * Plugin URI:           https://github.com/cool-payment/coolpay-wp
 * Description:          Accept QRIS and Virtual Account payments in WooCommerce through the CoolPay payment popup.
 * Version:              1.0.2
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               PT Hobicode Teknologi Indonesia
 * Author URI:           https://coolpay.id
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          coolpay-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.5
 * WC tested up to:      11.3
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'COOLPAY_WC_VERSION', '1.0.2' );
define( 'COOLPAY_WC_FILE', __FILE__ );
define( 'COOLPAY_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'COOLPAY_WC_URL', plugin_dir_url( __FILE__ ) );
define( 'COOLPAY_WC_MIN_WC_VERSION', '8.5' );

require_once COOLPAY_WC_DIR . 'includes/class-coolpay-wc-autoloader.php';
CoolPay_WC_Autoloader::register( COOLPAY_WC_DIR . 'includes/' );

if ( is_readable( COOLPAY_WC_DIR . 'vendor/autoload.php' ) ) {
	require_once COOLPAY_WC_DIR . 'vendor/autoload.php';
}

/**
 * Declares compatibility with WooCommerce features: HPOS (custom order tables) and the Cart and Checkout blocks.
 */
function coolpay_wc_declare_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', COOLPAY_WC_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', COOLPAY_WC_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'coolpay_wc_declare_compatibility' );

/**
 * Starts the plugin once all plugins are loaded.
 */
function coolpay_wc_bootstrap() {
	CoolPay_WC_Plugin::instance()->boot();
}
add_action( 'plugins_loaded', 'coolpay_wc_bootstrap', 11 );

/**
 * Activation: nothing to install; the polling action is scheduled on the next request.
 */
function coolpay_wc_activate() {
	delete_transient( 'coolpay_wc_poll_scheduled' );
}
register_activation_hook( __FILE__, 'coolpay_wc_activate' );

/**
 * Deactivation: stops the polling action.
 */
function coolpay_wc_deactivate() {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( CoolPay_WC_Poller::HOOK, array(), CoolPay_WC_Poller::GROUP );
	}
	delete_transient( 'coolpay_wc_poll_scheduled' );
}
register_deactivation_hook( __FILE__, 'coolpay_wc_deactivate' );
