<?php
/**
 * Base of the integration tests: orders in the real WooCommerce database, a fake CoolPay answering the plugin's
 * HTTP requests in-process, e-mails counted instead of sent, and a database fault injector.
 *
 * @package CoolPay_For_WooCommerce
 */

use Automattic\WooCommerce\Internal\Email\DeferredEmailQueue;
use CoolPay\Webhook;
use PHPUnit\Framework\TestCase;

/**
 * Fails exactly one chosen database write made under a CoolPay order lock (the "apply" step of a callback, a status
 * check, or storing a session), and lists those writes.
 */
final class CoolPay_IT_Fault {

	/**
	 * The write to fail: [description, occurrence (1-based)], or null.
	 *
	 * @var array|null
	 */
	private $target = null;

	/**
	 * Writes seen under the lock since arm(): descriptions.
	 *
	 * @var string[]
	 */
	public $writes = array();

	/**
	 * The write that was failed, or ''.
	 *
	 * @var string
	 */
	public $failed = '';

	/**
	 * Whether a CoolPay order lock is held.
	 *
	 * @var bool
	 */
	private $in_lock = false;

	/**
	 * Starts listing the writes, failing the given one once (null: none).
	 *
	 * @param array|null $target [description, occurrence].
	 */
	public function arm( $target = null ) {
		$this->target = $target;
		$this->writes = array();
		$this->failed = '';
	}

	/**
	 * Stops failing writes.
	 */
	public function disarm() {
		$this->target = null;
	}

	/**
	 * The target of write number `$index` (1-based) of a list: its description and occurrence.
	 *
	 * @param string[] $writes Descriptions.
	 * @param int      $index  Number.
	 * @return array
	 */
	public static function target( array $writes, $index ) {
		$what = $writes[ $index - 1 ];
		return array( $what, count( array_keys( array_slice( $writes, 0, $index ), $what, true ) ) );
	}

	/**
	 * The `query` filter.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function filter( $query ) {
		if ( preg_match( "/^\\s*SELECT\\s+GET_LOCK\\('coolpay_wc_/i", $query ) ) {
			$this->in_lock = true;
			return $query;
		}
		if ( preg_match( "/^\\s*SELECT\\s+RELEASE_LOCK\\('coolpay_wc_/i", $query ) ) {
			$this->in_lock = false;
			return $query;
		}
		if ( ! $this->in_lock || ! preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) ) {
			return $query;
		}
		$what           = self::describe( $query );
		$this->writes[] = $what;
		if ( null !== $this->target && '' === $this->failed && $what === $this->target[0]
			&& count( array_keys( $this->writes, $what, true ) ) === $this->target[1] ) {
			$this->failed = $what;
			// A table that does not exist: the database refuses the write, as on a lost connection or a full disk.
			return 'INSERT INTO coolpay_it_fault_injected (x) VALUES (1)';
		}
		return $query;
	}

	/**
	 * A short description of a write (the same for the same write of another order): verb, table, and the meta key,
	 * columns, note, or option it writes.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public static function describe( $query ) {
		global $wpdb;
		$verb  = strtoupper( (string) strtok( ltrim( $query ), " \t\r\n" ) );
		$table = preg_match( '/^\s*(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM)\s+`?([A-Za-z0-9_]+)`?/i', $query, $m ) ? $m[1] : '?';
		$table = 0 === strpos( $table, $wpdb->prefix ) ? substr( $table, strlen( $wpdb->prefix ) ) : $table;
		preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'/s", $query, $quoted );
		$quoted = $quoted[1];
		$detail = '';
		if ( 'comments' === $table ) {
			$agent = '';
			foreach ( $quoted as $value ) {
				if ( 0 === strpos( $value, 'CoolPay:' ) ) {
					$agent = preg_replace( '/^(CoolPay:[a-z_]+).*$/', '$1', $value );
				}
			}
			usort(
				$quoted,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			$text   = preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( stripslashes( (string) ( $quoted[0] ?? '' ) ) ) ) );
			$text   = preg_replace( array( '/ITEST-[A-Z0-9]+/', '/[0-9][0-9.,:]*/' ), array( 'REF', 'N' ), $text );
			$detail = ( '' !== $agent ? 'note ' . $agent : 'WooCommerce note' ) . ' "' . mb_substr( $text, 0, 44 ) . '"';
		} elseif ( preg_match( '/`?meta_key`?\s*=\s*\'([^\']+)\'/', $query, $m ) ) {
			$detail = $m[1];
		} elseif ( preg_match( '/meta|lookup/', $table ) || 'options' === $table || 'actionscheduler_actions' === $table ) {
			foreach ( $quoted as $value ) {
				if ( preg_match( '/^[A-Za-z_][A-Za-z0-9_\-]*$/', $value ) ) {
					$detail = $value;
					break;
				}
			}
		}
		if ( '' === $detail && 'UPDATE' === $verb && preg_match( '/\bSET\s+(.*?)\s+WHERE\b/is', $query, $m ) && preg_match_all( '/`?([A-Za-z0-9_]+)`?\s*=/', $m[1], $columns ) ) {
			$detail = implode( ',', array_unique( $columns[1] ) );
		}
		return trim( $verb . ' ' . $table . ( '' !== $detail ? ' ' . $detail : '' ) );
	}
}

/**
 * The base test case.
 */
abstract class CoolPay_IT_TestCase extends TestCase {

	/** Order total: one product of Rp 50.000 plus Rp 10.000 shipping. */
	const TOTAL = 60000;

	/**
	 * The test product (created per test class, deleted afterwards).
	 *
	 * @var int
	 */
	protected static $product_id = 0;

	/**
	 * Last Action Scheduler action ID before the class ran (actions created later are the tests' own).
	 *
	 * @var int
	 */
	private static $class_first_action = 0;

	/**
	 * Orders created by the test.
	 *
	 * @var int[]
	 */
	protected $orders = array();

	/**
	 * The fake CoolPay: checkout session ID => what GET /v1/checkout/sessions/{id} answers.
	 *
	 * @var array
	 */
	protected $coolpay = array();

	/**
	 * Bodies of POST /v1/checkout/sessions (each one a new checkout session).
	 *
	 * @var array
	 */
	protected $creates = array();

	/**
	 * Session IDs read with GET.
	 *
	 * @var string[]
	 */
	protected $reads = array();

	/**
	 * IDs of the e-mails WooCommerce sent (counted, never sent).
	 *
	 * @var string[]
	 */
	protected $mails = array();

	/**
	 * The fault injector.
	 *
	 * @var CoolPay_IT_Fault
	 */
	protected $fault;

	/**
	 * Hooks added by the test: [hook, callback, priority].
	 *
	 * @var array
	 */
	private $hooks = array();

	/**
	 * WooCommerce e-mail trigger hooks (for the switch to deferred e-mails).
	 *
	 * @var string[]
	 */
	private $email_hooks = array();

	/**
	 * Whether database errors were suppressed before.
	 *
	 * @var bool
	 */
	private $suppressed = false;

	public static function setUpBeforeClass(): void {
		self::$class_first_action = self::last_action_id();
		$product                  = new WC_Product_Simple();
		$product->set_name( 'Produk uji integrasi CoolPay' );
		$product->set_status( 'private' );
		$product->set_regular_price( '50000' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100 );
		$product->save();
		self::$product_id = (int) $product->get_id();
	}

	public static function tearDownAfterClass(): void {
		$product = wc_get_product( self::$product_id );
		if ( $product ) {
			$product->delete( true );
		}
		self::delete_actions_after( self::$class_first_action );
	}

	protected function setUp(): void {
		global $wpdb;
		$this->fault      = new CoolPay_IT_Fault();
		$this->suppressed = $wpdb->suppress_errors( true );
		$this->hook( 'pre_http_request', array( $this, 'fake_coolpay' ), 5, 3 );
		$this->hook( 'query', array( $this->fault, 'filter' ), PHP_INT_MAX, 1 );
		$this->hook(
			'pre_wp_mail',
			static function () {
				return true;
			},
			10,
			1
		);
		$this->hook(
			'woocommerce_email_sent',
			function ( $sent, $id ) {
				$this->mails[] = (string) $id;
			},
			10,
			2
		);
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->hooks as $hook ) {
			remove_filter( $hook[0], $hook[1], $hook[2] );
		}
		$this->hooks = array();
		foreach ( $this->orders as $order_id ) {
			$this->delete_order( $order_id );
		}
		$this->orders = array();
		$wpdb->suppress_errors( $this->suppressed );
	}

	/**
	 * Adds a hook removed in tearDown().
	 *
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted arguments.
	 */
	protected function hook( $hook, $callback, $priority, $args ) {
		add_filter( $hook, $callback, $priority, $args );
		$this->hooks[] = array( $hook, $callback, $priority );
	}

	/**
	 * Deletes an order with its notes.
	 *
	 * @param int $order_id Order ID.
	 */
	protected function delete_order( $order_id ) {
		global $wpdb;
		$order = CoolPay_WC_Order_Store::fresh_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$order->delete( true );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN (SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d)", $order_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID = %d", $order_id ) );
		// phpcs:enable
	}

	/**
	 * A pending CoolPay order of Rp 60.000 (the test product and Rp 10.000 shipping), as checkout leaves it.
	 *
	 * @return WC_Order
	 */
	protected function new_order() {
		$order = wc_create_order( array( 'status' => 'pending' ) );
		$order->add_product( wc_get_product( self::$product_id ), 1 );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Ongkos kirim' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '10000' );
		$order->add_item( $shipping );
		$order->set_address(
			array(
				'first_name' => 'Uji',
				'last_name'  => 'Integrasi',
				'email'      => 'uji.integrasi@example.com',
				'phone'      => '081234567890',
				'address_1'  => 'Jl. Uji No. 1',
				'city'       => 'Jakarta',
				'postcode'   => '10110',
				'country'    => 'ID',
			),
			'billing'
		);
		$order->set_currency( 'IDR' );
		$order->set_payment_method( 'coolpay' );
		$order->set_payment_method_title( 'Bayar dengan CoolPay' );
		$order->calculate_totals( false );
		$order->save();
		$this->orders[] = (int) $order->get_id();
		$this->assertSame( self::TOTAL, (int) $order->get_total() );
		return $order;
	}

	/**
	 * Opens a checkout session the way the pay page does (ensure()), at the fake CoolPay.
	 *
	 * @param int $order_id Order ID.
	 * @return array The session (`id`, `merchant_ref`, ...).
	 */
	protected function open_session( $order_id ) {
		$creates = count( $this->creates );
		$session = $this->ensure( $order_id );
		$this->assertIsArray( $session, 'a payment session for order ' . $order_id );
		$this->assertCount( $creates + 1, $this->creates, 'one new session at CoolPay' );
		$this->assertTrue( CoolPay_WC_Session_Payload::names_order( $session['merchant_ref'], $order_id ) );
		return $session;
	}

	/**
	 * ensure() on the order as it is in the database (the pay page, the classic and block checkout).
	 *
	 * @param int $order_id Order ID.
	 * @return array|null
	 */
	protected function ensure( $order_id ) {
		return CoolPay_WC_Checkout_Session::ensure( CoolPay_WC_Order_Store::fresh_order( $order_id ), CoolPay_WC_Plugin::instance()->logger() );
	}

	/**
	 * The customer pays a session at the fake CoolPay: it reads completed with this payment from now on.
	 *
	 * @param string $session_id Session ID.
	 * @param string $reference  Payment reference.
	 * @param array  $payment    Overrides of the payment.
	 */
	protected function pay( $session_id, $reference, array $payment = array() ) {
		$this->coolpay[ $session_id ]['status']  = 'completed';
		$this->coolpay[ $session_id ]['payment'] = array_replace(
			array(
				'reference'    => $reference,
				'merchant_ref' => $this->coolpay[ $session_id ]['merchant_ref'],
				'method'       => 'QRIS',
				'status'       => 'PAID',
				'amount'       => self::TOTAL,
				'fee'          => 420,
				'total_paid'   => self::TOTAL,
				'paid_at'      => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
				'sandbox'      => true,
			),
			$payment
		);
	}

	/**
	 * A unique payment reference.
	 *
	 * @return string
	 */
	protected static function reference() {
		return 'ITEST-' . strtoupper( wp_generate_password( 10, false ) );
	}

	/**
	 * The fake CoolPay (`pre_http_request`): creates and reads checkout sessions; every other request is refused by
	 * the bootstrap's filter.
	 *
	 * @param false|array|WP_Error $pre  Earlier answer.
	 * @param array                $args Request arguments.
	 * @param string               $url  URL.
	 * @return false|array|WP_Error
	 */
	public function fake_coolpay( $pre, $args, $url ) {
		$base = rtrim( CoolPay_WC_Settings::api_base(), '/' );
		if ( false !== $pre || 0 !== strpos( (string) $url, $base . '/v1/checkout/sessions' ) ) {
			return $pre;
		}
		$path   = (string) wp_parse_url( substr( (string) $url, strlen( $base ) ), PHP_URL_PATH );
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		if ( 'POST' === $method && '/v1/checkout/sessions' === $path ) {
			$body                 = json_decode( (string) $args['body'], true );
			$this->creates[]      = $body;
			$id                   = 'cs_it_' . strtolower( wp_generate_password( 16, false ) );
			$this->coolpay[ $id ] = array(
				'id'           => $id,
				'status'       => 'open',
				'mode'         => 'sandbox',
				'merchant_ref' => (string) $body['merchant_ref'],
				'amount'       => (int) $body['amount'],
				'expires_at'   => gmdate( 'Y-m-d\TH:i:s.000\Z', time() + 3600 ),
				'payment'      => null,
			);
			return self::http( 201, $this->coolpay[ $id ] + array( 'token' => 'tok_' . $id ) );
		}
		if ( 'GET' === $method && preg_match( '#^/v1/checkout/sessions/([A-Za-z0-9_\-]+)$#', $path, $m ) ) {
			$this->reads[] = $m[1];
			if ( isset( $this->coolpay[ $m[1] ] ) ) {
				return self::http( 200, $this->coolpay[ $m[1] ] );
			}
			return self::http(
				404,
				array(
					'error' => array(
						'code'    => 'not_found',
						'message' => 'Checkout session not found.',
					),
				)
			);
		}
		return $pre;
	}

	/**
	 * A wp_remote_request() answer.
	 *
	 * @param int   $code HTTP status.
	 * @param array $body JSON body.
	 * @return array
	 */
	private static function http( $code, array $body ) {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Sends a signed callback as CoolPay does, in a callback request: WooCommerce e-mails are deferred (queued and
	 * sent by Action Scheduler after the response), as the plugin sets them up for its callback URL.
	 *
	 * @param string $merchant_ref merchant_ref.
	 * @param string $reference    Payment reference.
	 * @param array  $overrides    Overrides of the body.
	 * @return array `status`, `body`.
	 */
	protected function send_callback( $merchant_ref, $reference, array $overrides = array() ) {
		$codes = CoolPay_WC_Settings::merchant_codes();
		$body  = (string) wp_json_encode(
			array_replace(
				array(
					'event'         => 'payment.succeeded',
					'reference'     => $reference,
					'merchant_code' => isset( $codes['sandbox'] ) ? (string) $codes['sandbox'] : 'MRC-ITEST',
					'merchant_ref'  => $merchant_ref,
					'amount'        => self::TOTAL,
					'fee'           => 420,
					'total_paid'    => self::TOTAL,
					'method'        => 'QRIS',
					'status'        => 'PAID',
					'paid_at'       => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
					'sandbox'       => true,
				),
				$overrides
			)
		);
		$this->deferred_emails( true );
		try {
			$result = CoolPay_WC_Plugin::instance()->processor()->handle_callback( 'POST', $body, Webhook::computeSignature( $body, CoolPay_WC_Settings::callback_secret( 'sandbox' ) ) );
		} finally {
			$this->deferred_emails( false );
		}
		$this->send_queued_emails();
		return $result;
	}

	/**
	 * The polling action (or a status check) on one order.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $source   `poll` or `status_check`.
	 * @return array|null|false
	 */
	protected function check( $order_id, $source = 'poll' ) {
		return CoolPay_WC_Plugin::instance()->sync_order( (int) $order_id, $source );
	}

	/**
	 * Switches WooCommerce's e-mail triggers to deferred (queued) e-mails and back.
	 *
	 * @param bool $on Deferred.
	 */
	private function deferred_emails( $on ) {
		global $wp_filter;
		if ( $on ) {
			$this->email_hooks = array();
			foreach ( $wp_filter as $hook => $callbacks ) {
				if ( $callbacks instanceof WP_Hook && isset( $callbacks->callbacks[10]['WC_Emails::send_transactional_email'] ) ) {
					$this->email_hooks[] = (string) $hook;
					remove_action( $hook, array( 'WC_Emails', 'send_transactional_email' ), 10 );
					add_action( $hook, array( 'WC_Emails', 'queue_transactional_email' ), 10, 10 );
				}
			}
			// The queue WooCommerce uses for deferred e-mails.
			add_filter( 'woocommerce_defer_transactional_emails', '__return_true', 999 );
			$queue = new ReflectionProperty( 'WC_Emails', 'deferred_queue' );
			$queue->setAccessible( true );
			$queue->setValue( null, wc_get_container()->get( DeferredEmailQueue::class ) );
			remove_filter( 'woocommerce_defer_transactional_emails', '__return_true', 999 );
			return;
		}
		foreach ( $this->email_hooks as $hook ) {
			remove_action( $hook, array( 'WC_Emails', 'queue_transactional_email' ), 10 );
			add_action( $hook, array( 'WC_Emails', 'send_transactional_email' ), 10, 10 );
		}
		$this->email_hooks = array();
	}

	/**
	 * What WooCommerce does after a callback request ended: the queued e-mails become scheduled actions (shutdown),
	 * and Action Scheduler sends them. Only the actions this test created are run.
	 */
	private function send_queued_emails() {
		wc_get_container()->get( DeferredEmailQueue::class )->dispatch();
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => 'woocommerce_send_queued_transactional_email',
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);
		sort( $ids );
		foreach ( $ids as $id ) {
			if ( (int) $id > self::$class_first_action ) {
				ActionScheduler::runner()->process_action( (int) $id, 'coolpay-integration-tests' );
			}
		}
	}

	/**
	 * E-mails sent since the last reset, by ID.
	 *
	 * @return array
	 */
	protected function mail_counts() {
		$counts = array_count_values( $this->mails );
		ksort( $counts );
		return $counts;
	}

	/**
	 * Order notes in the database: [agent, content].
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	protected function notes( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results( $wpdb->prepare( "SELECT comment_agent AS agent, comment_content AS content FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = 'order_note' ORDER BY comment_ID", $order_id ), ARRAY_A );
	}

	/**
	 * Number of notes with a CoolPay marker.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $marker   Marker after `CoolPay:`.
	 * @return int
	 */
	protected function marked_notes( $order_id, $marker ) {
		return count(
			array_filter(
				$this->notes( $order_id ),
				static function ( $note ) use ( $marker ) {
					return 'CoolPay:' . $marker === $note['agent'];
				}
			)
		);
	}

	/**
	 * The status of a session in the order's own session list ('' when it is not one of the order's sessions).
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $session_id Session ID.
	 * @return string
	 */
	protected function session_status( $order_id, $session_id ) {
		foreach ( CoolPay_WC_Order_Adapter::sessions( CoolPay_WC_Order_Store::fresh_order( $order_id ) ) as $session ) {
			if ( $session['id'] === $session_id ) {
				return $session['status'];
			}
		}
		return '';
	}

	/**
	 * The stock of the test product.
	 *
	 * @return int
	 */
	protected static function stock() {
		return (int) wc_get_product( self::$product_id )->get_stock_quantity();
	}

	/**
	 * The last Action Scheduler action ID.
	 *
	 * @return int
	 */
	private static function last_action_id() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( "SELECT MAX(action_id) FROM {$wpdb->prefix}actionscheduler_actions" );
	}

	/**
	 * Deletes the scheduled actions (and their logs) created after an action ID.
	 *
	 * @param int $first Last action ID before.
	 */
	private static function delete_actions_after( $first ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id > %d", $first ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id > %d", $first ) );
		// phpcs:enable
	}
}
