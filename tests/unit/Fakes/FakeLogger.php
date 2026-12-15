<?php
/**
 * Test double: collects log lines.
 *
 * @package CoolPay_For_WooCommerce
 */

/**
 * Logger that keeps the lines in memory.
 */
final class FakeLogger implements CoolPay_WC_Logger_Interface {

	/**
	 * Lines as [level, message].
	 *
	 * @var array
	 */
	public $lines = array();

	/**
	 * Logs a message.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 */
	public function log( $level, $message, array $context = array() ) {
		$this->lines[] = array( $level, $message );
	}
}
