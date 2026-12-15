<?php
/**
 * WooCommerce implementation of the order store.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Utilities\OrderUtil;
use CoolPay\Exception\CoolPayException;

/**
 * Finds orders by merchant_ref (HPOS-safe), locks them with a database lock, and reads checkout sessions.
 */
final class CoolPay_WC_Order_Store implements CoolPay_WC_Order_Store_Interface {

	/** Seconds to wait for the order lock. */
	const LOCK_WAIT = 10;

	/** Seconds after which a fallback option lock is considered stale. */
	const LOCK_STALE = 60;

	/**
	 * Logger.
	 *
	 * @var CoolPay_WC_Logger_Interface
	 */
	private $logger;

	/**
	 * Lock names held by this request, by order ID: `db` (GET_LOCK) or `option`.
	 *
	 * @var array
	 */
	private $held = array();

	/**
	 * Constructor.
	 *
	 * @param CoolPay_WC_Logger_Interface $logger Logger.
	 */
	public function __construct( CoolPay_WC_Logger_Interface $logger ) {
		$this->logger = $logger;
	}

	/**
	 * The order ID of a merchant_ref, or null.
	 *
	 * @param string $merchant_ref merchant_ref.
	 * @return int|null
	 */
	public function find_order_id( $merchant_ref ) {
		$merchant_ref = (string) $merchant_ref;
		$order_id     = CoolPay_WC_Session_Payload::order_id_from_ref( $merchant_ref, CoolPay_WC_Settings::prefix() );
		if ( null !== $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order && $merchant_ref === (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_MERCHANT_REF ) ) {
				return $order_id;
			}
		}

		// The prefix may have changed since the session was created: look the reference up in the order meta.
		$ids = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'limit'      => 2,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only for a callback whose prefix changed.
					array(
						'key'   => CoolPay_WC_Order_Adapter::META_MERCHANT_REF,
						'value' => $merchant_ref,
					),
				),
			)
		);
		return 1 === count( $ids ) ? (int) $ids[0] : null;
	}

	/**
	 * Takes the per-order lock: MySQL GET_LOCK, or an option row when GET_LOCK is not available.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function lock( $order_id ) {
		global $wpdb;
		$name = self::lock_name( $order_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, never cached.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) );
		if ( '1' === (string) $got ) {
			$this->held[ $order_id ] = 'db';
			return true;
		}
		if ( '0' === (string) $got ) {
			return false;
		}

		// GET_LOCK is not available (another database engine): an option row, inserted atomically.
		$option   = 'coolpay_wc_lock_' . (int) $order_id;
		$deadline = microtime( true ) + self::LOCK_WAIT;
		do {
			if ( add_option( $option, time(), '', false ) ) {
				$this->held[ $order_id ] = 'option';
				return true;
			}
			$since = (int) get_option( $option, 0 );
			if ( $since > 0 && time() - $since > self::LOCK_STALE ) {
				delete_option( $option );
				continue;
			}
			usleep( 200000 );
		} while ( microtime( true ) < $deadline );
		return false;
	}

	/**
	 * Releases the per-order lock.
	 *
	 * @param int $order_id Order ID.
	 */
	public function unlock( $order_id ) {
		global $wpdb;
		if ( ! isset( $this->held[ $order_id ] ) ) {
			return;
		}
		if ( 'db' === $this->held[ $order_id ] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, never cached.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $order_id ) ) );
		} else {
			delete_option( 'coolpay_wc_lock_' . (int) $order_id );
		}
		unset( $this->held[ $order_id ] );
	}

	/**
	 * Loads the order fresh from the database, bypassing the in-request order cache.
	 *
	 * @param int $order_id Order ID.
	 * @return CoolPay_WC_Order_Interface|null
	 */
	public function load( $order_id ) {
		$order = self::fresh_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		return new CoolPay_WC_Order_Adapter( $order );
	}

	/**
	 * Reads a checkout session, or null when it cannot be read (logged).
	 *
	 * @param string $session_id Session ID.
	 * @return array|null
	 */
	public function fetch_session( $session_id ) {
		if ( '' === (string) $session_id ) {
			return null;
		}
		try {
			return CoolPay_WC_Api::client()->checkoutSessions->retrieve( (string) $session_id );
		} catch ( CoolPayException $e ) {
			$this->logger->log( 'warning', 'Reading checkout session ' . $session_id . ' failed: ' . $e->getMessage() );
		} catch ( InvalidArgumentException $e ) {
			$this->logger->log( 'error', 'Reading checkout session ' . $session_id . ' failed: ' . $e->getMessage() );
		}
		return null;
	}

	/**
	 * An order read from the database, not from the order cache of this request.
	 *
	 * @param int $order_id Order ID.
	 * @return WC_Order|false
	 */
	public static function fresh_order( $order_id ) {
		if ( class_exists( OrderUtil::class ) && function_exists( 'wc_get_container' ) && OrderUtil::orders_cache_usage_is_enabled() ) {
			wc_get_container()->get( OrderCache::class )->remove( $order_id );
		}
		clean_post_cache( $order_id );
		return wc_get_order( $order_id );
	}

	/**
	 * Name of the database lock of an order (unique per site).
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private static function lock_name( $order_id ) {
		global $wpdb;
		return substr( 'coolpay_wc_' . md5( DB_NAME . '|' . $wpdb->prefix ) . '_' . (int) $order_id, 0, 64 );
	}
}
