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

		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_blocks' ) );
		add_action( 'woocommerce_api_coolpay', array( $this, 'handle_callback' ) );
		add_action( 'rest_api_init', array( 'CoolPay_WC_Status_Endpoint', 'register' ) );
		add_action( CoolPay_WC_Poller::HOOK, array( 'CoolPay_WC_Poller', 'run' ) );
		add_action( 'init', array( 'CoolPay_WC_Poller', 'schedule' ), 20 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_payable_orders' ), 10, 2 );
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
				'merchant_code'    => CoolPay_WC_Settings::merchant_code(),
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
	 * Reads the checkout session of an order from CoolPay and applies it.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $source   `status_check` or `poll`.
	 * @return array|null|false The decision, null when the session is still open, false when it could not be read.
	 */
	public function sync_order( $order_id, $source ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$session_id = (string) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_ID );
		if ( '' === $session_id || ! CoolPay_WC_Settings::is_configured() ) {
			return false;
		}
		$session = $this->store()->fetch_session( $session_id );
		if ( null === $session ) {
			return false;
		}
		return $this->processor()->sync_session( (int) $order_id, $session, $source );
	}

	/**
	 * Keeps WooCommerce from cancelling an unpaid CoolPay order (hold stock setting) while its bill can still be paid.
	 *
	 * @param bool     $cancel Whether WooCommerce cancels the order.
	 * @param WC_Order $order  Order.
	 * @return bool
	 */
	public function keep_payable_orders( $cancel, $order ) {
		if ( $cancel && $order instanceof WC_Order && 'coolpay' === $order->get_payment_method() ) {
			$expires_at = (int) $order->get_meta( CoolPay_WC_Order_Adapter::META_SESSION_EXPIRES_AT );
			if ( $expires_at > time() ) {
				return false;
			}
		}
		return $cancel;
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
