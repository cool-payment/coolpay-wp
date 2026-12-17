<?php
/**
 * The list of library classes checked for another copy of the library.
 *
 * @package CoolPay_For_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Tests CoolPay_WC_Plugin::LIBRARY_CLASSES.
 */
final class LibraryClassesTest extends TestCase {

	public function test_every_library_class_the_plugin_names_is_checked(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array_merge( glob( $root . '/includes/*.php' ), glob( $root . '/*.php' ) );
		$named = array();
		foreach ( $files as $file ) {
			preg_match_all( '/(?<![A-Za-z_\\\\])\\\\?(CoolPay\\\\[A-Za-z\\\\]+)/', (string) file_get_contents( $file ), $matches );
			foreach ( $matches[1] as $name ) {
				$named[ $name ] = true;
			}
		}
		$named   = array_keys( $named );
		$checked = CoolPay_WC_Plugin::LIBRARY_CLASSES;
		sort( $named );
		sort( $checked );

		$this->assertNotEmpty( $named );
		$this->assertSame( $named, $checked );
		foreach ( $checked as $class ) {
			$this->assertTrue( class_exists( $class ) || interface_exists( $class ), $class . ' exists in the library' );
		}
	}
}
