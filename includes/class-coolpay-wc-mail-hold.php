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
 * e-mail triggers are captured; when the lock is released they go out the way WooCommerce would have sent them: at
 * once through the function that sends queued e-mails, or, where WooCommerce defers e-mails (the callback request),
 * back into WooCommerce's own queue so they are sent after the response.
 *
 * An e-mail about an order status change is sent only when the order in the database really changed: WooCommerce
 * fires the status e-mails also when saving the order failed (it catches the database error), and the retry that
 * finishes the payment fires them again. Such an e-mail of a failed attempt is dropped (and logged), so the customer
 * and the shop get each e-mail once. The captured e-mails are also handled from a shutdown handler, so a fatal error
 * or an `exit` in another plugin after the order was saved does not lose them; the list is emptied before sending, so
 * nothing is sent twice.
 */
final class CoolPay_WC_Mail_Hold {

	/** WooCommerce's callbacks on its e-mail triggers: route => callback. */
	const SENDERS = array(
		'send'  => 'WC_Emails::send_transactional_email',
		'queue' => 'WC_Emails::queue_transactional_email',
	);

	/** Prefix of WooCommerce's order status hooks. */
	const STATUS_HOOK = 'woocommerce_order_status_';

	/**
	 * Locks held (nested holds release once).
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Hooks whose sender was swapped: hook => [priority, route].
	 *
	 * @var array
	 */
	private static $swapped = array();

	/**
	 * Captured e-mail triggers: [hook, args, route].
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
				foreach ( self::SENDERS as $route => $sender ) {
					if ( isset( $at_priority[ $sender ] ) ) {
						remove_action( $hook, explode( '::', $sender ), $priority );
						add_action( $hook, array( __CLASS__, 'capture_' . $route ), $priority, 10 );
						self::$swapped[ $hook ] = array( $priority, $route );
					}
				}
			}
		}
	}

	/**
	 * Captures one e-mail trigger that WooCommerce would send at once.
	 *
	 * @param mixed ...$args Arguments of the trigger hook.
	 */
	public static function capture_send( ...$args ) {
		self::$held[] = array( current_filter(), $args, 'send' );
	}

	/**
	 * Captures one e-mail trigger that WooCommerce would queue (deferred e-mails).
	 *
	 * @param mixed ...$args Arguments of the trigger hook.
	 */
	public static function capture_queue( ...$args ) {
		self::$held[] = array( current_filter(), $args, 'queue' );
	}

	/**
	 * Stops holding e-mails (the order lock was released) and sends the captured ones, except a status e-mail whose
	 * status change was not saved.
	 */
	public static function release() {
		if ( self::$depth <= 0 || --self::$depth > 0 ) {
			return;
		}
		foreach ( self::$swapped as $hook => $swap ) {
			remove_action( $hook, array( __CLASS__, 'capture_' . $swap[1] ), $swap[0] );
			add_action( $hook, explode( '::', self::SENDERS[ $swap[1] ] ), $swap[0], 10 );
		}
		self::$swapped = array();
		$held          = self::$held;
		self::$held    = array();
		foreach ( $held as $mail ) {
			try {
				if ( self::not_saved( $mail[0], $mail[1] ) ) {
					CoolPay_WC_Plugin::instance()->logger()->log( 'warning', 'The e-mail of ' . $mail[0] . ' was not sent: the order status change was not saved (a database error). It is sent when the change is saved.' );
					continue;
				}
				if ( 'queue' === $mail[2] ) {
					self::queue( $mail[0], $mail[1] );
				} else {
					WC_Emails::send_queued_transactional_email( $mail[0], $mail[1] );
				}
			} catch ( Throwable $e ) {
				CoolPay_WC_Plugin::instance()->logger()->log( 'error', 'Sending the e-mail of ' . $mail[0] . ' failed: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Whether a captured trigger is an order status change that the database does not hold: the order is still in the
	 * status it was changed from (`..._<from>_to_<to>`), or not in the status of a `..._<to>` trigger.
	 *
	 * @param string $hook Trigger hook.
	 * @param array  $args Its arguments (order ID first).
	 * @return bool
	 */
	private static function not_saved( $hook, array $args ) {
		if ( 0 !== strpos( $hook, self::STATUS_HOOK ) ) {
			return false;
		}
		$order_id = isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		$fresh    = $order_id > 0 ? CoolPay_WC_Order_Store::fresh_order( $order_id ) : false;
		if ( ! $fresh instanceof WC_Order ) {
			return false;
		}
		$change = substr( $hook, strlen( self::STATUS_HOOK ) );
		$status = $fresh->get_status();
		return false !== strpos( $change, '_to_' ) ? 0 === strpos( $change, $status . '_to_' ) : $change !== $status;
	}

	/**
	 * Puts a captured trigger back into WooCommerce's queue of deferred e-mails. WooCommerce names the queued e-mail
	 * by the hook that is running, so the trigger hook is named as running for that call.
	 *
	 * @param string $hook Trigger hook.
	 * @param array  $args Its arguments.
	 */
	private static function queue( $hook, array $args ) {
		global $wp_current_filter;
		$wp_current_filter[] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- current_filter() names the e-mail WooCommerce queues; removed right after.
		try {
			WC_Emails::queue_transactional_email( ...$args );
		} finally {
			array_pop( $wp_current_filter );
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
