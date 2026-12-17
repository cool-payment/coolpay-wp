<?php
/**
 * Admin: settings page assets, "Test connection", and notices.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin side of the plugin.
 */
final class CoolPay_WC_Admin {

	const AJAX_ACTION = 'coolpay_wc_test_connection';

	/** admin-post action: the store moved to its current address (it is not a copy). */
	const ACCEPT_SITE_URL_ACTION = 'coolpay_wc_accept_site_url';

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'test_connection' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_' . self::ACCEPT_SITE_URL_ACTION, array( __CLASS__, 'accept_site_url' ) );
	}

	/**
	 * Whether the current screen is the CoolPay settings section.
	 *
	 * @return bool
	 */
	private static function is_settings_screen() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads which screen is open.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return 'wc-settings' === $page && 'checkout' === $tab && 'coolpay' === $section;
	}

	/**
	 * Loads the settings page script.
	 */
	public static function enqueue() {
		if ( ! self::is_settings_screen() ) {
			return;
		}
		wp_enqueue_style( 'coolpay-wc-admin', COOLPAY_WC_URL . 'assets/css/admin.css', array(), COOLPAY_WC_VERSION );
		wp_enqueue_script( 'coolpay-wc-admin', COOLPAY_WC_URL . 'assets/js/admin.js', array(), COOLPAY_WC_VERSION, true );
		$data = array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'action'    => self::AJAX_ACTION,
			'nonce'     => wp_create_nonce( self::AJAX_ACTION ),
			'modeField' => 'woocommerce_coolpay_mode',
			'keyFields' => array(
				'sandbox' => 'woocommerce_coolpay_test_secret_key',
				'live'    => 'woocommerce_coolpay_live_secret_key',
			),
			'strings'   => array(
				'testing' => __( 'Testing...', 'coolpay-for-woocommerce' ),
				'failed'  => __( 'The test could not run. Reload the page and try again.', 'coolpay-for-woocommerce' ),
				'copied'  => __( 'Copied', 'coolpay-for-woocommerce' ),
			),
		);
		wp_add_inline_script( 'coolpay-wc-admin', 'window.coolpayWcAdmin = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * AJAX: tests the secret key with GET /v1/payment-methods and reports the mode and the methods.
	 */
	public static function test_connection() {
		check_ajax_referer( self::AJAX_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'coolpay-for-woocommerce' ) ), 403 );
		}

		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$mode = in_array( $mode, CoolPay_WC_Settings::MODES, true ) ? $mode : CoolPay_WC_Settings::mode();
		$key  = isset( $_POST['secret_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['secret_key'] ) ) ) : '';
		if ( '' === $key ) {
			$key = CoolPay_WC_Settings::secret_key( $mode );
		}
		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Enter the secret key first.', 'coolpay-for-woocommerce' ) ) );
		}
		$key_mode = CoolPay_WC_Settings::key_mode( $key );
		if ( '' !== $key_mode && $key_mode !== $mode ) {
			wp_send_json_error( array( 'message' => __( 'This secret key is for the other mode. Test keys start with cp_test_sk_, live keys with cp_live_sk_.', 'coolpay-for-woocommerce' ) ) );
		}

		try {
			$methods = CoolPay_WC_Api::payment_methods( true, $key );
		} catch ( Exception $e ) {
			CoolPay_WC_Plugin::instance()->logger()->log( 'warning', 'Test connection failed: ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => CoolPay_WC_Api::admin_message( $e ) ) );
		}

		$names = array();
		foreach ( $methods as $method ) {
			if ( ! empty( $method['available'] ) ) {
				$names[] = $method['name'];
			}
		}
		$label   = 'live' === $mode ? __( 'live', 'coolpay-for-woocommerce' ) : __( 'test', 'coolpay-for-woocommerce' );
		$message = sprintf(
			/* translators: 1: mode (test or live), 2: number of payment methods, 3: list of payment methods. */
			_n( 'Connected to CoolPay in %1$s mode. %2$d payment method is active: %3$s.', 'Connected to CoolPay in %1$s mode. %2$d payment methods are active: %3$s.', count( $names ), 'coolpay-for-woocommerce' ),
			$label,
			count( $names ),
			implode( ', ', $names )
		);
		// The success line and the warnings are shown apart: a warning must not look like part of the success.
		$warnings = array();
		if ( CoolPay_WC_Settings::secret_mode( CoolPay_WC_Settings::callback_secret( $mode ) ) !== $mode ) {
			$warnings[] = __( 'The callback secret of this mode is not saved yet: without it, payments cannot be confirmed.', 'coolpay-for-woocommerce' );
		}
		$other = self::other_mode_warning( $mode );
		if ( '' !== $other ) {
			$warnings[] = $other;
		}
		wp_send_json_success(
			array(
				'message'  => $message,
				'warnings' => $warnings,
				'mode'     => $mode,
				'count'    => count( $names ),
			)
		);
	}

	/**
	 * admin-post: the store moved to its current address, so the copy warning stops.
	 */
	public static function accept_site_url() {
		check_admin_referer( self::ACCEPT_SITE_URL_ACTION );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'coolpay-for-woocommerce' ), 403 );
		}
		CoolPay_WC_Settings::accept_site_url();
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=coolpay' ) );
		exit;
	}

	/**
	 * A warning when the callback secret of the other mode is not saved: callbacks of both modes arrive at the same
	 * URL, and one that no saved secret verifies is refused (401) and holds the callback queue of the account.
	 *
	 * @param string $mode The mode in use.
	 * @return string Empty when that secret is saved.
	 */
	public static function other_mode_warning( $mode ) {
		$other = 'live' === $mode ? 'sandbox' : 'live';
		if ( CoolPay_WC_Settings::secret_mode( CoolPay_WC_Settings::callback_secret( $other ) ) === $other ) {
			return '';
		}
		$label = static function ( $value ) {
			return 'live' === $value ? __( 'live', 'coolpay-for-woocommerce' ) : __( 'test', 'coolpay-for-woocommerce' );
		};
		return sprintf(
			/* translators: 1: the other mode (test or live), 2: the mode in use. */
			__( 'The callback secret of %1$s mode is not saved. CoolPay sends the callbacks of both modes to the same callback URL, so a %1$s mode callback will be refused and will hold the callback queue of your CoolPay account for up to an hour. Save the %1$s mode callback secret too, even if you only use %2$s mode.', 'coolpay-for-woocommerce' ),
			$label( $other ),
			$label( $mode )
		);
	}

	/**
	 * Warnings that keep CoolPay from showing at checkout, and configuration faults.
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! self::is_settings_screen() && ! ( $screen && in_array( $screen->id, array( 'plugins', 'woocommerce_page_wc-settings' ), true ) ) ) {
			return;
		}
		// Shown also while the payment method is hidden: callbacks and status checks keep running.
		self::notice_copied_store();
		if ( 'yes' !== CoolPay_WC_Settings::get( 'enabled', 'no' ) ) {
			return;
		}
		$messages = array();
		if ( 'IDR' !== get_woocommerce_currency() ) {
			$messages[] = __( 'CoolPay only accepts Indonesian rupiah (IDR), so it is hidden at checkout. Change the store currency in WooCommerce, Settings, General.', 'coolpay-for-woocommerce' );
		}
		$url_error = CoolPay_WC_Settings::base_url_error();
		if ( '' !== $url_error ) {
			$messages[] = $url_error;
		} elseif ( ! CoolPay_WC_Settings::is_configured() ) {
			$messages[] = __( 'CoolPay is enabled but the secret key or the callback secret of the selected mode is missing, so it is hidden at checkout.', 'coolpay-for-woocommerce' );
		} else {
			$other = self::other_mode_warning( CoolPay_WC_Settings::mode() );
			if ( '' !== $other ) {
				$messages[] = $other;
			}
		}
		$codes = CoolPay_WC_Settings::merchant_codes();
		if ( isset( $codes['changed']['at'], $codes['changed']['from'], $codes['changed']['to'] ) && time() - (int) $codes['changed']['at'] < 7 * DAY_IN_SECONDS ) {
			$messages[] = sprintf(
				/* translators: 1: new merchant code, 2: earlier merchant code, 3: mode (test or live). */
				__( 'CoolPay sent a payment status for merchant code %1$s (%3$s mode), while earlier ones were for %2$s. It was signed with your callback secret, so it was applied. Use one CoolPay account per store: check the keys in the CoolPay settings.', 'coolpay-for-woocommerce' ),
				(string) $codes['changed']['to'],
				(string) $codes['changed']['from'],
				( 'live' === ( $codes['changed']['mode'] ?? '' ) ) ? __( 'live', 'coolpay-for-woocommerce' ) : __( 'test', 'coolpay-for-woocommerce' )
			);
		}
		foreach ( $messages as $message ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * Warning when this store runs at another address than where its first CoolPay session was created: a copy
	 * (staging) shares the reference prefix and keys of the original. Only the explicit confirmation clears it (saving
	 * the settings does not); it covers both cases: the copy now has its own prefix or account, or the store moved.
	 */
	private static function notice_copied_store() {
		$first_url = CoolPay_WC_Settings::first_site_url_elsewhere();
		if ( '' !== $first_url ) {
			printf(
				'<div class="notice notice-warning coolpay-wc-copy-notice"><p>%1$s</p><p><a class="button" href="%2$s">%3$s</a></p><p class="description">%4$s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: current store address, 2: address where the first CoolPay payment session was created. */
						__( 'This store now runs at %1$s, but its first CoolPay payment session was created at %2$s. If this is a copy of that store (for example a staging site), it uses the same order reference prefix and CoolPay keys as the original, so CoolPay payment statuses can reach the wrong store: give this copy its own order reference prefix or its own CoolPay account.', 'coolpay-for-woocommerce' ),
						home_url(),
						$first_url
					)
				),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACCEPT_SITE_URL_ACTION ), self::ACCEPT_SITE_URL_ACTION ) ),
				esc_html__( 'Mark as checked', 'coolpay-for-woocommerce' ),
				esc_html__( 'Press this after this copy uses its own prefix or CoolPay account, or when the store really moved to this address.', 'coolpay-for-woocommerce' )
			);
		}
	}
}
