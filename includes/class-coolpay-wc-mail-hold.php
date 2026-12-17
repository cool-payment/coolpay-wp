<?php
/**
 * Holds WooCommerce e-mails back while an order lock is held.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * No e-mail is sent under the order lock, in any path: a slow mail server would keep the lock (and a callback for
 * the same order would get 503 and hold the merchant's callback queue). While a lock is held, the WooCommerce
 * e-mail triggers that would send at once are captured; they are sent right after the lock is released, through
 * the same WooCommerce function that sends queued e-mails. Where WooCommerce already defers e-mails (the callback
 * request), nothing is captured: they go out after the response. The captured e-mails are also sent from a shutdown
 * handler, so a fatal error or an `exit` in another plugin after the order was saved does not lose them; the queue
 * is emptied before sending, so nothing is sent twice.
 */
final class CoolPay_WC_Mail_Hold {

	/** The WooCommerce callback that sends a transactional e-mail at once. */
	const SEND = 'WC_Emails::send_transactional_email';

	/**
	 * Locks held (nested holds release once).
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Hooks whose sender was swapped: hook => priority.
	 *
	 * @var array
	 */
	private static $swapped = array();

	/**
	 * Captured e-mail triggers: [hook, args].
	 *
	 * @var array
	 */
	private static $held = array();

	/**
	 * Whether the shutdown handler is registered.
	 *
	 * @var bool
	 */
	private static $on_shutdown = false;

	/**
	 * Starts holding e-mails (an order lock was taken).
	 */
	public static function start() {
		if ( self::$depth++ > 0 || ! class_exists( 'WC_Emails' ) ) {
			return;
		}
		if ( ! self::$on_shutdown ) {
			self::$on_shutdown = true;
			register_shutdown_function( array( __CLASS__, 'flush' ) );
		}
		global $wp_filter;
		foreach ( (array) $wp_filter as $hook => $callbacks ) {
			if ( ! $callbacks instanceof WP_Hook || 0 !== strpos( (string) $hook, 'woocommerce_' ) ) {
				continue;
			}
			foreach ( $callbacks->callbacks as $priority => $at_priority ) {
				if ( isset( $at_priority[ self::SEND ] ) ) {
					remove_action( $hook, array( 'WC_Emails', 'send_transactional_email' ), $priority );
					add_action( $hook, array( __CLASS__, 'capture' ), $priority, 10 );
					self::$swapped[ $hook ] = $priority;
				}
			}
		}
	}

	/**
	 * Captures one e-mail trigger.
	 *
	 * @param mixed ...$args Arguments of the trigger hook.
	 */
	public static function capture( ...$args ) {
		self::$held[] = array( current_filter(), $args );
	}

	/**
	 * Stops holding e-mails (the order lock was released) and sends the captured ones.
	 */
	public static function release() {
		if ( self::$depth <= 0 || --self::$depth > 0 ) {
			return;
		}
		foreach ( self::$swapped as $hook => $priority ) {
			remove_action( $hook, array( __CLASS__, 'capture' ), $priority );
			add_action( $hook, array( 'WC_Emails', 'send_transactional_email' ), $priority, 10 );
		}
		self::$swapped = array();
		$held          = self::$held;
		self::$held    = array();
		foreach ( $held as $mail ) {
			try {
				WC_Emails::send_queued_transactional_email( $mail[0], $mail[1] );
			} catch ( Throwable $e ) {
				CoolPay_WC_Plugin::instance()->logger()->log( 'error', 'Sending the e-mail of ' . $mail[0] . ' failed: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Shutdown: the request ended while e-mails were held (a fatal error or an `exit` under the lock). The order lock
	 * is released by the order store's own shutdown handler first; this sends what is still held.
	 */
	public static function flush() {
		if ( self::$depth <= 0 && array() === self::$held ) {
			return;
		}
		self::$depth = 1;
		self::release();
	}

	/**
	 * Number of e-mail triggers held now (for tests).
	 *
	 * @return int
	 */
	public static function held_count() {
		return count( self::$held );
	}
}
