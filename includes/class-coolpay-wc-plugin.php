<?php
/**
 * Plugin bootstrap.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the gateway, the blocks integration, the callback endpoint, the status endpoint, and the polling action.
 */
final class CoolPay_WC_Plugin {

	/** Most sessions read from CoolPay in one customer request. */
	const WEB_READS = 3;

	/**
	 * Every class of the CoolPay PHP library this plugin names (kept complete by a unit test): each must come from
	 * this plugin's own copy.
	 */
	const LIBRARY_CLASSES = array(
		\CoolPay\Client::class,
		\CoolPay\Webhook::class,
		\CoolPay\Exception\ApiErrorException::class,
		\CoolPay\Exception\AuthenticationException::class,
		\CoolPay\Exception\ConflictException::class,
		\CoolPay\Exception\CoolPayException::class,
		\CoolPay\Exception\NetworkException::class,
		\CoolPay\Exception\PermissionException::class,
		\CoolPay\Exception\RateLimitException::class,
		\CoolPay\Exception\ServerException::class,
		\CoolPay\Exception\SignatureVerificationException::class,
		\CoolPay\Exception\UnexpectedValueException::class,
		\CoolPay\Exception\ValidationException::class,
		\CoolPay\Http\Request::class,
		\CoolPay\Http\Response::class,
		\CoolPay\Http\TransportInterface::class,
		\CoolPay\Util\CheckoutItems::class,
		\CoolPay\Util\Money::class,
		\CoolPay\Util\Phone::class,
	);

	/**
	 * The instance.
	 *
	 * @var CoolPay_WC_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Logger.
	 *
	 * @var CoolPay_WC_Logger|null
	 */
	private $logger = null;

	/**
	 * Order store.
	 *
	 * @var CoolPay_WC_Order_Store|null
	 */
	private $store = null;

	/**
	 * Path of the CoolPay library when it was loaded from outside this plugin, else null.
	 *
	 * @var string|null
	 */
	private $foreign_library = null;

	/**
	 * The instance.
	 *
	 * @return CoolPay_WC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers the hooks.
	 */
	public function boot() {
		add_action( 'init', array( $this, 'load_textdomain' ), 0 );

		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Payment_Gateway' ) || ! defined( 'WC_VERSION' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}
		if ( version_compare( WC_VERSION, COOLPAY_WC_MIN_WC_VERSION, '<' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_old_woocommerce' ) );
			return;
		}
		if ( ! class_exists( \CoolPay\Client::class ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_library' ) );
			return;
		}
		$this->check_library_source();

		if ( self::is_callback_request() ) {
			// CoolPay drops a callback delivery after 10 seconds: order e-mails are queued, not sent in the callback.
			add_filter( 'woocommerce_defer_transactional_emails', '__return_true' );
		}

		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_blocks' ) );
		add_action( 'woocommerce_api_coolpay', array( $this, 'handle_callback' ) );
		add_action( 'rest_api_init', array( 'CoolPay_WC_Status_Endpoint', 'register' ) );
		add_action( CoolPay_WC_Poller::HOOK, array( 'CoolPay_WC_Poller', 'run' ) );
		add_action( 'init', array( 'CoolPay_WC_Poller', 'schedule' ), 20 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_payable_orders' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'check_returning_order' ), 10, 4 );
		// CoolPay data belongs to one order: WooCommerce Subscriptions does not copy it to renewal or resubscribe orders
		// (the plugin ignores copied data anyway; this keeps the copies clean).
		foreach ( array( 'wc_subscriptions_renewal_order_data', 'wc_subscriptions_resubscribe_order_data', 'wc_subscriptions_subscription_data', 'wcs_renewal_order_meta', 'wcs_resubscribe_order_meta', 'wcs_subscription_meta' ) as $copy ) {
			add_filter( $copy, array( 'CoolPay_WC_Order_Adapter', 'without_coolpay_meta' ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( COOLPAY_WC_FILE ), array( $this, 'action_links' ) );

		if ( is_admin() ) {
			CoolPay_WC_Admin::init();
		}
	}

	/**
	 * Loads the translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'coolpay-for-woocommerce', false, dirname( plugin_basename( COOLPAY_WC_FILE ) ) . '/languages' );
	}

	/**
	 * Adds the gateway.
	 *
	 * @param array $gateways Gateway classes.
	 * @return array
	 */
	public function add_gateway( $gateways ) {
		$gateways[] = 'CoolPay_WC_Gateway';
		return $gateways;
	}

	/**
	 * Registers the Checkout block integration.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Registry.
	 */
	public function register_blocks( $registry ) {
		$registry->register( new CoolPay_WC_Blocks_Support() );
	}

	/**
	 * The logger.
	 *
	 * @return CoolPay_WC_Logger
	 */
	public function logger() {
		if ( null === $this->logger ) {
			$this->logger = new CoolPay_WC_Logger();
		}
		return $this->logger;
	}

	/**
	 * The payment processor with the current settings.
	 *
	 * @return CoolPay_WC_Payment_Processor
	 */
	public function processor() {
		return new CoolPay_WC_Payment_Processor(
			$this->store(),
			$this->logger(),
			array(
				'callback_secrets' => CoolPay_WC_Settings::callback_secrets(),
				'mode'             => CoolPay_WC_Settings::mode(),
			),
			new CoolPay_WC_Log_Throttle()
		);
	}

	/**
	 * Whether this request is a CoolPay callback (`?wc-api=coolpay` or `/wc-api/coolpay/`). Checked early, before
	 * WooCommerce sets up its e-mails.
	 *
	 * @return bool
	 */
	public static function is_callback_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the callback is verified by its signature.
		if ( isset( $_GET['wc-api'] ) && 'coolpay' === strtolower( sanitize_text_field( wp_unslash( $_GET['wc-api'] ) ) ) ) {
			return true;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		return 1 === preg_match( '#/wc-api/coolpay/?$#i', $path );
	}

	/**
	 * Warns when the CoolPay PHP library was loaded from another plugin (another copy, maybe another version):
	 * this plugin then runs on that copy, or on a mix of both. Every library class the plugin names is checked; an
	 * admin notice names the other path, and the error log gets one line per foreign class at most once an hour.
	 */
	private function check_library_source() {
		$own     = wp_normalize_path( COOLPAY_WC_DIR );
		$foreign = array();
		foreach ( self::LIBRARY_CLASSES as $class ) {
			$exists = class_exists( $class ) || interface_exists( $class );
			$file   = $exists ? ( new ReflectionClass( $class ) )->getFileName() : false;
			$file   = false === $file ? '' : wp_normalize_path( $file );
			if ( '' !== $file && 0 !== strpos( $file, $own ) ) {
				$foreign[ $class ] = $file;
			}
		}
		if ( array() === $foreign ) {
			return;
		}
		$this->foreign_library = reset( $foreign );
		add_action( 'admin_notices', array( $this, 'notice_foreign_library' ) );
		$logged = 'coolpay_wc_foreign_library_' . md5( (string) wp_json_encode( $foreign ) );
		if ( false !== get_transient( $logged ) ) {
			return;
		}
		set_transient( $logged, 1, HOUR_IN_SECONDS );
		foreach ( $foreign as $class => $file ) {
			$this->logger()->log( 'error', 'The CoolPay PHP library class ' . $class . ' was loaded from ' . $file . ', not from this plugin. CoolPay for WooCommerce runs on that copy; deactivate the other plugin that bundles it, or keep both up to date. (Logged at most once an hour.)' );
		}
	}

	/**
	 * Notice: the CoolPay PHP library comes from another plugin.
	 */
	public function notice_foreign_library() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: file path of the other copy of the library. */
					__( 'CoolPay for WooCommerce is using a CoolPay PHP library loaded by another plugin (%s), not its own copy. Payments may behave differently. Deactivate the other plugin that bundles the CoolPay library, or make sure both are up to date.', 'coolpay-for-woocommerce' ),
					(string) $this->foreign_library
				)
			)
		);
	}

	/**
	 * The order store.
	 *
	 * @return CoolPay_WC_Order_Store
	 */
	public function store() {
		if ( null === $this->store ) {
			$this->store = new CoolPay_WC_Order_Store( $this->logger() );
		}
		return $this->store;
	}

	/**
	 * The callback endpoint (`?wc-api=coolpay`): verifies the signature on the raw body and answers JSON.
	 */
	public function handle_callback() {
		$raw_body  = file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the raw body is needed for the signature.
		$signature = isset( $_SERVER['HTTP_X_COOLPAY_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_COOLPAY_SIGNATURE'] ) ) : null;
		$method    = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

		$result = $this->processor()->handle_callback( $method, false === $raw_body ? '' : $raw_body, $signature );

		nocache_headers();
		wp_send_json( $result['body'], $result['status'] );
	}

	/**
	 * Reads the checkout sessions of an order from CoolPay and applies them: every session of the active mode whose
	 * final status is not known yet (an older session stays payable until its own expiry). Not used by callbacks.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $source   `status_check` (a customer's request: one short try per session) or `poll`.
	 * @return array|null|false The decision, null when nothing changed, false when no session could be read.
	 */
	public function sync_order( $order_id, $source ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! CoolPay_WC_Settings::is_configured() ) {
			return false;
		}
		$mode     = CoolPay_WC_Settings::mode();
		$sessions = CoolPay_WC_Order_Adapter::sessions( $order );
		if ( array() === $sessions ) {
			// No CoolPay session of its own (also CoolPay data copied from another order): nothing to read or apply.
			self::mark_checked( (int) $order_id, $mode );
			return false;
		}
		$profile = 'poll' === $source ? CoolPay_WC_Api::PROFILE_POLL : CoolPay_WC_Api::PROFILE_WEB_READ;
		$to_read = CoolPay_WC_Sessions::to_read( $sessions, $mode );
		if ( 'poll' !== $source ) {
			// A customer's request reads at most the newest few sessions; the polling action reads them all.
			$to_read = array_slice( $to_read, -self::WEB_READS );
		}
		// Read before the order lock is taken: the lock is never held across a CoolPay request.
		$reads = array();
		foreach ( $to_read as $session ) {
			$read = $this->store()->fetch_session( $session['id'], $profile );
			if ( is_array( $read ) ) {
				$reads[] = $read;
			}
		}
		try {
			if ( array() !== $reads || '' !== CoolPay_WC_Order_Adapter::unfinished_reference( $order ) ) {
				// Also without a read: a payment claimed earlier but not marked paid is finished from stored data.
				$decision = $this->processor()->sync_sessions( (int) $order_id, $reads, $source );
			} elseif ( array() !== $to_read ) {
				$decision = false;
			} elseif ( CoolPay_WC_Sessions::all_expired( $sessions, $mode, time() ) ) {
				$decision = $this->processor()->sync_sessions( (int) $order_id, array(), $source );
			} else {
				// Nothing to read and nothing ended (a live session while the store is in test mode, or a session
				// within its grace): no lock, no CoolPay call; the order stays in the check set.
				$decision = null;
			}
		} catch ( Throwable $e ) {
			// Nothing was settled: the sessions are read again on the next check.
			$this->logger()->log( 'error', sprintf( 'Order %d: applying the session status failed, it is checked again later: %s', (int) $order_id, $e->getMessage() ) );
			$decision = false;
		}
		self::mark_checked( (int) $order_id, $mode );
		return $decision;
	}

	/**
	 * Records when an order was last checked (it moves to the back of the polling queue), and takes it out of the
	 * status-check set once nothing can change any more: it is really paid, the final status of every one of its
	 * sessions is known, or CoolPay_WC_Poller::MAX_AGE has passed since the latest end time of its sessions. An order
	 * with a claimed payment that is not marked paid yet never leaves the set.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $mode     Active mode.
	 */
	public static function mark_checked( $order_id, $mode ) {
		$order = CoolPay_WC_Order_Store::fresh_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( self::stays_in_check_set( $order, $mode, time() ) ) {
			$order->update_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED, time() );
		} else {
			$order->delete_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED );
		}
		// Only this meta: the order itself may have been changed by another request meanwhile.
		$order->save_meta_data();
	}

	/**
	 * Whether an order belongs in the status-check set (see mark_checked()). The window is bounded by the order's own
	 * sessions, not by its creation time: a new session for an old order keeps it checked.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $mode  Active mode.
	 * @param int      $now   Unix time.
	 * @return bool
	 */
	public static function stays_in_check_set( WC_Order $order, $mode, $now ) {
		if ( '' !== CoolPay_WC_Order_Adapter::unfinished_reference( $order ) ) {
			return true;
		}
		$sessions = CoolPay_WC_Order_Adapter::sessions( $order );
		return ! CoolPay_WC_Order_Adapter::is_paid_order( $order ) && CoolPay_WC_Sessions::any_unsettled( $sessions, $mode, $now )
			&& CoolPay_WC_Sessions::latest_end( $sessions ) + CoolPay_WC_Poller::MAX_AGE > $now;
	}

	/**
	 * An order that comes back to awaiting payment (staff moved it from on hold or cancelled back to pending) is
	 * checked again: it goes to the front of the polling queue when its own sessions are still within the window, so
	 * a payment that arrived meanwhile is applied and an ended order is cancelled again.
	 *
	 * @param int      $order_id Order ID.
	 * @param string   $from     Previous status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public static function check_returning_order( $order_id, $from, $to, $order = null ) {
		if ( ! in_array( $to, array( 'pending', 'failed' ), true ) || in_array( $from, array( 'pending', 'failed' ), true ) ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'coolpay' !== $order->get_payment_method() ) {
			return;
		}
		$sessions = CoolPay_WC_Order_Adapter::sessions( $order );
		if ( array() === $sessions || CoolPay_WC_Order_Adapter::is_paid_order( $order ) || CoolPay_WC_Sessions::latest_end( $sessions ) + CoolPay_WC_Poller::MAX_AGE <= time() ) {
			return;
		}
		$order->update_meta_data( CoolPay_WC_Order_Adapter::META_LAST_CHECKED, 0 );
		$order->save_meta_data();
	}

	/**
	 * Keeps WooCommerce from cancelling an unpaid CoolPay order (hold stock setting) by the same rule as the plugin's
	 * own check: never while the order has a claimed payment reference, a live payment waiting for staff review, or a
	 * session that is not settled as expired (also one that passed its end time but was never read, and a live
	 * session the store cannot read in test mode). An order without any CoolPay session is left to WooCommerce.
	 *
	 * @param bool     $cancel Whether WooCommerce cancels the order.
	 * @param WC_Order $order  Order.
	 * @return bool
	 */
	public function keep_payable_orders( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof WC_Order || 'coolpay' !== $order->get_payment_method() ) {
			return $cancel;
		}
		$state = ( new CoolPay_WC_Order_Adapter( $order ) )->get_state();
		return CoolPay_WC_Payment_State::may_auto_cancel( $state, CoolPay_WC_Settings::mode(), time() );
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=coolpay' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'coolpay-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Notice: WooCommerce is missing.
	 */
	public function notice_missing_woocommerce() {
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'CoolPay for WooCommerce needs WooCommerce. Install and activate WooCommerce first.', 'coolpay-for-woocommerce' ) );
	}

	/**
	 * Notice: WooCommerce is too old.
	 */
	public function notice_old_woocommerce() {
		/* translators: %s: required WooCommerce version. */
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( sprintf( __( 'CoolPay for WooCommerce needs WooCommerce %s or newer.', 'coolpay-for-woocommerce' ), COOLPAY_WC_MIN_WC_VERSION ) ) );
	}

	/**
	 * Notice: the bundled library is missing (a development copy without `composer install`).
	 */
	public function notice_missing_library() {
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'CoolPay for WooCommerce is incomplete: the vendor folder is missing. Install the plugin from the release zip.', 'coolpay-for-woocommerce' ) );
	}
}
