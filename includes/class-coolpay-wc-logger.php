<?php
/**
 * Logger on top of WC_Logger.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes to the WooCommerce log (source `coolpay`). Warnings and errors are always written; debug, info, and
 * notice lines only when "Debug log" is on. Secrets and popup tokens are masked.
 */
final class CoolPay_WC_Logger implements CoolPay_WC_Logger_Interface {

	const SOURCE = 'coolpay';

	/**
	 * Whether debug, info, and notice lines are written.
	 *
	 * @var bool
	 */
	private $verbose;

	/**
	 * Constructor.
	 *
	 * @param bool|null $verbose Write debug lines; the "Debug log" setting when null.
	 */
	public function __construct( $verbose = null ) {
		$this->verbose = null === $verbose ? CoolPay_WC_Settings::debug() : (bool) $verbose;
	}

	/**
	 * Logs a message.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Extra data.
	 */
	public function log( $level, $message, array $context = array() ) {
		if ( ! $this->verbose && in_array( $level, array( 'debug', 'info', 'notice' ), true ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		if ( array() !== $context ) {
			$message .= ' ' . wp_json_encode( $context );
		}
		wc_get_logger()->log( $level, self::mask( $message ), array( 'source' => self::SOURCE ) );
	}

	/**
	 * Masks CoolPay secrets and tokens in a text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask( $text ) {
		$text = (string) preg_replace( '/\b(cp_(?:test|live)_(?:sk|whsec|pk)_)[A-Za-z0-9_-]*([A-Za-z0-9_-]{4})\b/', '$1****$2', (string) $text );
		$text = (string) preg_replace( '/("token"\s*:\s*")[^"]+(")/', '$1****$2', $text );
		return (string) preg_replace( '/(Bearer\s+)\S+/i', '$1****', $text );
	}
}
