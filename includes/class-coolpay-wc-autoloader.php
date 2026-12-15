<?php
/**
 * Autoloader for the plugin classes (WordPress file naming).
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads `CoolPay_WC_*` classes and interfaces from `includes/`:
 * `CoolPay_WC_Order_Store` lives in `class-coolpay-wc-order-store.php` or `interface-coolpay-wc-order-store.php`.
 */
final class CoolPay_WC_Autoloader {

	/**
	 * Directory of the class files, with a trailing slash.
	 *
	 * @var string
	 */
	private static $dir = '';

	/**
	 * Registers the autoloader.
	 *
	 * @param string $dir Directory of the class files, with a trailing slash.
	 */
	public static function register( $dir ) {
		self::$dir = $dir;
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Loads one class or interface when it is one of ours.
	 *
	 * @param string $class_name Class name.
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, 'CoolPay_WC_' ) ) {
			return;
		}
		$slug = strtolower( str_replace( '_', '-', $class_name ) );
		foreach ( array( 'class-', 'interface-' ) as $prefix ) {
			$file = self::$dir . $prefix . $slug . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
}
