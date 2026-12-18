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
 * Finds orders by merchant_ref (HPOS-safe), locks them with a database lock, and reads checkout sessions (never for a callback).
 */
final class CoolPay_WC_Order_Store implements CoolPay_WC_Order_Store_Interface {

	/**
	 * Seconds to wait for the order lock. CoolPay drops a callback delivery after 10 seconds (and holds the queue of
	 * the merchant until it is retried), so a callback must answer well within that: a busy order answers 503 and
	 * CoolPay sends the callback again.
	 */
	const LOCK_WAIT = 3;

	/** Seconds after which a fallback option lock is considered stale. */
	const LOCK_STALE = 60;

	/**
	 * Logger.
	 *
	 * @var CoolPay_WC_Logger_Interface
	 */
	private $logger;

	/**
	 * Locks held by this request, by order ID: `db` (GET_LOCK) or `option:<token>` (the row value).
	 *
	 * @var array
	 */
	private $held = array();

	/**
	 * Whether the shutdown handler that releases held locks is registered.
	 *
	 * @var bool
	 */
	private $on_shutdown = false;

	/**
	 * Constructor.
	 *
	 * @param CoolPay_WC_Logger_Interface $logger Logger.
	 */
	public function __construct( CoolPay_WC_Logger_Interface $logger ) {
		$this->logger = $logger;
	}

	/**
	 * The order ID of a merchant_ref, or null: the order whose own CoolPay session has that merchant_ref.
	 *
	 * @param string $merchant_ref merchant_ref.
	 * @return int|null
	 */
	public function find_order_id( $merchant_ref ) {
		$merchant_ref = (string) $merchant_ref;
		$order_id     = CoolPay_WC_Session_Payload::order_id_from_ref( $merchant_ref, CoolPay_WC_Settings::prefix() );
		if ( null !== $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order && in_array( $merchant_ref, CoolPay_WC_Order_Adapter::merchant_refs( $order ), true ) ) {
				return $order_id;
			}
		}

		// The prefix may have changed since the session was created: look the reference up in the order meta.
		// meta_key/meta_value work on both order storages (the posts table does not take a meta_query).
		$ids = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'limit'      => 5,
				'return'     => 'ids',
				'meta_key'   => CoolPay_WC_Order_Adapter::META_MERCHANT_REF, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only for a callback whose prefix changed.
				'meta_value' => $merchant_ref, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- only for a callback whose prefix changed.
			)
		);
		// The database may compare without case: keep only an exact (case-sensitive) match, on an order whose own
		// session has that merchant_ref (a copy of the order carries it too, but it is not that copy's).
		$exact = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order && in_array( $merchant_ref, CoolPay_WC_Order_Adapter::merchant_refs( $order ), true ) ) {
				$exact[] = (int) $id;
			}
		}
		return 1 === count( $exact ) ? $exact[0] : null;
	}

	/**
	 * Takes the per-order lock: MySQL GET_LOCK, or a row in the options table when GET_LOCK is not available. With a
	 * replicated database (HyperDB, LudicrousDB) the lock and every read after it go to the primary. While the lock
	 * is held, WooCommerce e-mails are held back (see CoolPay_WC_Mail_Hold).
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function lock( $order_id ) {
		global $wpdb;
		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
		$name = self::lock_name( $order_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, never cached.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) );
		if ( '1' === (string) $got ) {
			$this->held[ $order_id ] = 'db';
			$this->release_on_shutdown();
			CoolPay_WC_Mail_Hold::start();
			return true;
		}
		if ( '0' === (string) $got ) {
			return false;
		}

		// GET_LOCK is not available (another database engine): a plain INSERT on the unique option_name key, so two
		// requests can never both get it; a duplicate key means another request holds the lock.
		$option   = self::option_lock_name( $order_id );
		$deadline = microtime( true ) + self::LOCK_WAIT;
		do {
			$token = time() . '.' . wp_rand();
			if ( $this->insert_option_lock( $option, $token ) ) {
				$this->held[ $order_id ] = 'option:' . $token;
				$this->release_on_shutdown();
				CoolPay_WC_Mail_Hold::start();
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, never cached.
			$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
			if ( '' !== $held && time() - (int) $held > self::LOCK_STALE ) {
				// A lock left by a request that died: remove exactly that row, then try again.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, never cached.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $option, $held ) );
				continue;
			}
			usleep( 200000 );
		} while ( microtime( true ) < $deadline );
		return false;
	}

	/**
	 * Registers, once, a shutdown handler that releases the locks this request still holds (a fatal error or an
	 * `exit` in another plugin skips the normal release), and with them sends the e-mails held under them.
	 */
	private function release_on_shutdown() {
		if ( $this->on_shutdown ) {
			return;
		}
		$this->on_shutdown = true;
		register_shutdown_function( array( $this, 'release_all' ) );
	}

	/**
	 * Releases every lock this request still holds (shutdown).
	 */
	public function release_all() {
		foreach ( array_keys( $this->held ) as $order_id ) {
			try {
				$this->unlock( $order_id );
			} catch ( Throwable $e ) {
				$this->logger->log( 'error', sprintf( 'Order %d: releasing the lock at shutdown failed: %s', (int) $order_id, $e->getMessage() ) );
			}
		}
	}

	/**
	 * Inserts the fallback lock row. False when the row exists (duplicate key) or the insert failed.
	 *
	 * @param string $option Option name.
	 * @param string $token  Value: start time and a random number.
	 * @return bool
	 */
	private function insert_option_lock( $option, $token ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, never cached.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option, $token ) );
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		if ( 1 === $inserted ) {
			return true;
		}
		if ( '' !== $error && false === stripos( $error, 'duplicate' ) ) {
			$this->logger->log( 'error', 'The order lock row could not be written: ' . $error );
		}
		return false;
	}

	/**
	 * Option name of the fallback lock of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private static function option_lock_name( $order_id ) {
		return 'coolpay_wc_lock_' . (int) $order_id;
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
			// Only the row this request inserted.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, never cached.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::option_lock_name( $order_id ), substr( $this->held[ $order_id ], 7 ) ) );
		}
		unset( $this->held[ $order_id ] );
		// E-mails of what happened under the lock go out now, never while the lock is held.
		CoolPay_WC_Mail_Hold::release();
	}

	/**
	 * Loads the order fresh from the database, bypassing the in-request order cache.
	 *
	 * @param int $order_id Order ID.
	 * @return CoolPay_WC_Order_Interface|null
	 */
	public function load( $order_id ) {
		$order = self::fresh_order( $order_id );
		if ( ! $order instanceof WC_Order || 'trash' === $order->get_status() ) {
			return null;
		}
		return new CoolPay_WC_Order_Adapter( $order );
	}

	/**
	 * Remembers the merchant code carried by a verified callback of a mode, and when it differs from the code seen
	 * before, records the change for the admin notice.
	 *
	 * @param string $mode `sandbox` or `live`.
	 * @param string $code Merchant code (upper case).
	 * @return string The code known before ('' when none).
	 */
	public function remember_merchant_code( $mode, $code ) {
		$codes = CoolPay_WC_Settings::merchant_codes();
		$known = isset( $codes[ $mode ] ) ? (string) $codes[ $mode ] : '';
		if ( $known === $code ) {
			return $known;
		}
		$codes[ $mode ] = $code;
		if ( '' !== $known ) {
			$codes['changed'] = array(
				'mode' => $mode,
				'from' => $known,
				'to'   => $code,
				'at'   => time(),
			);
		}
		update_option( CoolPay_WC_Settings::MERCHANT_CODES_OPTION, $codes, false );
		return $known;
	}

	/**
	 * Reads a checkout session with one short try (no retries), or null when it cannot be read (logged). Not used
	 * by the callback path, which decides from stored data only.
	 *
	 * @param string $session_id Session ID.
	 * @param string $profile    CoolPay_WC_Api::PROFILE_WEB_READ (customer's request) or PROFILE_POLL.
	 * @return array|null
	 */
	public function fetch_session( $session_id, $profile = CoolPay_WC_Api::PROFILE_WEB_READ ) {
		if ( '' === (string) $session_id ) {
			return null;
		}
		try {
			return CoolPay_WC_Api::client( null, $profile )->checkoutSessions->retrieve( (string) $session_id );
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
