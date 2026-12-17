<?php
/**
 * The CoolPay payment gateway.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Payment gateway `coolpay`: the customer places the order, lands on the order-pay page where the CoolPay popup
 * opens, and pays with QRIS or a Virtual Account. The order is marked paid only from a signed callback or a
 * server-side session read, never from the browser.
 */
class CoolPay_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'coolpay';
		$this->method_title       = __( 'CoolPay', 'coolpay-for-woocommerce' );
		$this->method_description = __( 'Accept QRIS and Virtual Account payments through the CoolPay payment popup.', 'coolpay-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled', 'no' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'              => array(
				'title'   => __( 'Enable/Disable', 'coolpay-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable CoolPay', 'coolpay-for-woocommerce' ),
				'default' => 'no',
			),
			'title'                => array(
				'title'       => __( 'Title', 'coolpay-for-woocommerce' ),
				'type'        => 'safe_text',
				'description' => __( 'The payment method name the customer sees at checkout.', 'coolpay-for-woocommerce' ),
				'default'     => __( 'Pay with CoolPay', 'coolpay-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'          => array(
				'title'       => __( 'Description', 'coolpay-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'The text under the payment method name at checkout.', 'coolpay-for-woocommerce' ),
				'default'     => __( 'QRIS and Virtual Account', 'coolpay-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'api_section'          => array(
				'title'       => __( 'CoolPay account', 'coolpay-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Copy the keys from the CoolPay dashboard, menu Integration. Fill the test pair, the live pair, or both. Test and live callbacks arrive at the same callback URL, so save the callback secret of every mode you have used: a callback that cannot be checked is refused, and CoolPay holds the next callbacks until it is accepted.', 'coolpay-for-woocommerce' ),
			),
			'mode'                 => array(
				'title'       => __( 'Mode', 'coolpay-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Test mode makes test payments only. Live takes real money. Orders are created with the keys of this mode, and only callbacks of this mode can mark an order paid.', 'coolpay-for-woocommerce' ),
				'default'     => 'sandbox',
				'options'     => array(
					'sandbox' => __( 'Test mode', 'coolpay-for-woocommerce' ),
					'live'    => __( 'Live', 'coolpay-for-woocommerce' ),
				),
			),
			'test_secret_key'      => array(
				'title'       => __( 'Test secret key', 'coolpay-for-woocommerce' ),
				'type'        => 'coolpay_secret',
				'description' => __( 'Starts with cp_test_sk_. Keep it secret: it is only used on this server.', 'coolpay-for-woocommerce' ),
				'placeholder' => 'cp_test_sk_...',
				'pattern'     => '/^cp_test_sk_[A-Za-z0-9_-]{16,256}$/',
			),
			'test_callback_secret' => array(
				'title'       => __( 'Test callback secret', 'coolpay-for-woocommerce' ),
				'type'        => 'coolpay_secret',
				'description' => __( 'Starts with cp_test_whsec_. Used to check that a test payment status really comes from CoolPay.', 'coolpay-for-woocommerce' ),
				'placeholder' => 'cp_test_whsec_...',
				'pattern'     => '/^cp_test_whsec_[A-Za-z0-9_-]{8,256}$/',
			),
			'live_secret_key'      => array(
				'title'       => __( 'Live secret key', 'coolpay-for-woocommerce' ),
				'type'        => 'coolpay_secret',
				'description' => __( 'Starts with cp_live_sk_. Keep it secret: it is only used on this server.', 'coolpay-for-woocommerce' ),
				'placeholder' => 'cp_live_sk_...',
				'pattern'     => '/^cp_live_sk_[A-Za-z0-9_-]{16,256}$/',
			),
			'live_callback_secret' => array(
				'title'       => __( 'Live callback secret', 'coolpay-for-woocommerce' ),
				'type'        => 'coolpay_secret',
				'description' => __( 'Starts with cp_live_whsec_. Used to check that a live payment status really comes from CoolPay.', 'coolpay-for-woocommerce' ),
				'placeholder' => 'cp_live_whsec_...',
				'pattern'     => '/^cp_live_whsec_[A-Za-z0-9_-]{8,256}$/',
			),
			'merchant_code'        => array(
				'title' => __( 'Merchant code', 'coolpay-for-woocommerce' ),
				'type'  => 'coolpay_merchant_code',
			),
			'callback_url'         => array(
				'title' => __( 'Callback URL', 'coolpay-for-woocommerce' ),
				'type'  => 'coolpay_callback_url',
			),
			'test_connection'      => array(
				'title' => __( 'Connection', 'coolpay-for-woocommerce' ),
				'type'  => 'coolpay_test_connection',
			),
			'payment_section'      => array(
				'title' => __( 'Payment', 'coolpay-for-woocommerce' ),
				'type'  => 'title',
			),
			'methods'              => array(
				'title'             => __( 'Payment methods', 'coolpay-for-woocommerce' ),
				'type'              => 'multiselect',
				'class'             => 'wc-enhanced-select',
				'css'               => 'min-width: 350px;',
				'description'       => __( 'Leave empty to offer every method that is active in your CoolPay account. The list comes from CoolPay: save the keys first.', 'coolpay-for-woocommerce' ),
				'options'           => $this->method_options(),
				'default'           => array(),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'data-placeholder' => __( 'All active methods', 'coolpay-for-woocommerce' ),
				),
			),
			'session_lifetime'     => array(
				'title'       => __( 'Time to pay', 'coolpay-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'How long the customer can pay after placing the order. The order stays pending until then and is cancelled when the time runs out.', 'coolpay-for-woocommerce' ),
				'default'     => '86400',
				'options'     => array(
					'3600'  => __( '1 hour', 'coolpay-for-woocommerce' ),
					'10800' => __( '3 hours', 'coolpay-for-woocommerce' ),
					'21600' => __( '6 hours', 'coolpay-for-woocommerce' ),
					'43200' => __( '12 hours', 'coolpay-for-woocommerce' ),
					'86400' => __( '24 hours', 'coolpay-for-woocommerce' ),
				),
				'desc_tip'    => true,
			),
			'merchant_ref_prefix'  => array(
				'title'       => __( 'Order reference prefix', 'coolpay-for-woocommerce' ),
				'type'        => 'safe_text',
				'description' => __( 'Put before the order ID in the CoolPay reference (merchant_ref), for example WC-123. Letters, digits, -, _, / and . only, at most 20 characters, ending with a character that is not a digit.', 'coolpay-for-woocommerce' )
					. ' ' . __( 'Use one CoolPay account per store. A second store or a staging copy of this store must use its own prefix (for example STAGING-) or its own CoolPay account, so their orders are never mixed up.', 'coolpay-for-woocommerce' ),
				'default'     => 'WC-',
				'desc_tip'    => false,
			),
			'advanced_section'     => array(
				'title' => __( 'Troubleshooting', 'coolpay-for-woocommerce' ),
				'type'  => 'title',
			),
			'debug'                => array(
				'title'       => __( 'Debug log', 'coolpay-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Write a detailed log', 'coolpay-for-woocommerce' ),
				'description' => __( 'Read it in WooCommerce, Status, Logs (source "coolpay"). Secret keys are masked. Errors are always logged.', 'coolpay-for-woocommerce' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Whether CoolPay can be offered: enabled, keys set, the store in rupiah, and the total within the CoolPay
	 * limits.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled || ! CoolPay_WC_Settings::is_configured() || 'IDR' !== get_woocommerce_currency() ) {
			return false;
		}
		// On the order-pay page the order already exists: its own currency counts, not the store's.
		$pay_order_id = absint( get_query_var( 'order-pay' ) );
		if ( $pay_order_id > 0 ) {
			$pay_order = wc_get_order( $pay_order_id );
			if ( $pay_order instanceof WC_Order && ! CoolPay_WC_Checkout_Session::is_rupiah( $pay_order ) ) {
				return false;
			}
		}
		$total = 0.0;
		if ( $pay_order_id > 0 || ( function_exists( 'WC' ) && WC()->cart ) ) {
			$total = (float) $this->get_order_total();
		}
		if ( $total > 0 && ! CoolPay_WC_Session_Payload::amount_allowed( $total ) ) {
			return false;
		}
		return parent::is_available();
	}

	/**
	 * Creates (or reuses) the checkout session and sends the customer to the order-pay page, where the popup opens.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'The order was not found. Please try again.', 'coolpay-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( ! $order->needs_payment() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		try {
			$session = CoolPay_WC_Checkout_Session::ensure( $order, CoolPay_WC_Plugin::instance()->logger() );
		} catch ( CoolPay_WC_Payment_Exception $e ) {
			wc_add_notice( $e->getMessage(), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( null === $session ) {
			// Paid on an earlier session of this order.
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/**
	 * The order-pay page: opens the CoolPay popup.
	 *
	 * @param int $order_id Order ID.
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! $order->needs_payment() ) {
			$this->render_order_state( $order );
			return;
		}

		try {
			$session = CoolPay_WC_Checkout_Session::ensure( $order, CoolPay_WC_Plugin::instance()->logger() );
		} catch ( CoolPay_WC_Payment_Exception $e ) {
			printf( '<div class="woocommerce-error coolpay-wc-notice" role="alert">%s</div>', esc_html( $e->getMessage() ) );
			return;
		}
		if ( null === $session ) {
			// The order no longer awaits payment (paid, on hold, or cancelled meanwhile): no payment window.
			$fresh = CoolPay_WC_Order_Store::fresh_order( $order->get_id() );
			$this->render_order_state( $fresh instanceof WC_Order ? $fresh : $order );
			return;
		}

		$this->enqueue_pay_scripts( $order, $session );
		?>
		<div id="coolpay-wc-pay" class="coolpay-wc-pay" data-state="ready">
			<p class="coolpay-wc-pay__message" role="status" aria-live="polite"><?php esc_html_e( 'The CoolPay payment window is opening. Choose QRIS or a Virtual Account and complete your payment.', 'coolpay-for-woocommerce' ); ?></p>
			<p class="coolpay-wc-pay__actions">
				<button type="button" class="button alt wp-element-button coolpay-wc-pay__button" id="coolpay-wc-pay-button"><?php esc_html_e( 'Pay now', 'coolpay-for-woocommerce' ); ?></button>
			</p>
			<noscript><p><?php esc_html_e( 'Turn on JavaScript in your browser to pay with CoolPay.', 'coolpay-for-woocommerce' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * The order's real state instead of the payment window, with a link to the order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_order_state( WC_Order $order ) {
		$status = CoolPay_WC_Status_Endpoint::public_status( $order );
		$text   = 'paid' === $status ? __( 'This order is already paid.', 'coolpay-for-woocommerce' ) : ( self::status_strings()[ $status ] ?? self::status_strings()['pending'] );
		printf(
			'<div class="woocommerce-info coolpay-wc-notice" data-order-status="%1$s">%2$s <a href="%3$s">%4$s</a></div>',
			esc_attr( $status ),
			esc_html( $text ),
			esc_url( $this->get_return_url( $order ) ),
			esc_html__( 'View the order', 'coolpay-for-woocommerce' )
		);
	}

	/**
	 * The thank-you page: shows the payment status and keeps checking it until CoolPay confirms.
	 *
	 * @param int $order_id Order ID.
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$status  = CoolPay_WC_Status_Endpoint::public_status( $order );
		$strings = self::status_strings();
		$this->enqueue_status_script( $order, $status );
		?>
		<section id="coolpay-wc-status" class="coolpay-wc-status" data-status="<?php echo esc_attr( $status ); ?>">
			<h2 class="coolpay-wc-status__title"><?php esc_html_e( 'Payment status', 'coolpay-for-woocommerce' ); ?></h2>
			<p class="coolpay-wc-status__text" role="status" aria-live="polite"><?php echo esc_html( $strings[ $status ] ?? $strings['pending'] ); ?></p>
			<?php if ( $order->needs_payment() && ! $order->has_status( 'pending' ) ) : ?>
				<p class="coolpay-wc-status__retry"><a class="button wp-element-button" href="<?php echo esc_url( $order->get_checkout_payment_url() ); ?>"><?php esc_html_e( 'Pay again', 'coolpay-for-woocommerce' ); ?></a></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Texts of the payment status box, by public status.
	 *
	 * @return array
	 */
	public static function status_strings() {
		return array(
			'pending'   => __( 'Waiting for payment confirmation from CoolPay. This page updates by itself.', 'coolpay-for-woocommerce' ),
			'paid'      => __( 'Payment received. Thank you! We are processing your order.', 'coolpay-for-woocommerce' ),
			'failed'    => __( 'The payment did not go through. You can try to pay again.', 'coolpay-for-woocommerce' ),
			'cancelled' => __( 'The time to pay ran out and the order was cancelled.', 'coolpay-for-woocommerce' ),
			'on-hold'   => __( 'Your payment is being checked by the store.', 'coolpay-for-woocommerce' ),
			'timeout'   => __( 'We have not received the payment confirmation yet. If you have paid, the order updates by itself; you can reload this page later.', 'coolpay-for-woocommerce' ),
		);
	}

	/**
	 * Loads the CoolPay popup script and the order-pay script.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $session Session.
	 */
	private function enqueue_pay_scripts( WC_Order $order, array $session ) {
		// The CoolPay popup loader must come from the CoolPay origin: it opens the popup on that origin.
		wp_enqueue_script( 'coolpay-js', CoolPay_WC_Settings::js_base() . '/v1/coolpay.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- remote script versioned by CoolPay.
		wp_enqueue_script( 'coolpay-wc-pay', COOLPAY_WC_URL . 'assets/js/pay.js', array( 'coolpay-js' ), COOLPAY_WC_VERSION, true );
		wp_enqueue_style( 'coolpay-wc', COOLPAY_WC_URL . 'assets/css/coolpay.css', array(), COOLPAY_WC_VERSION );

		$data = array(
			'token'         => $session['token'],
			'thankYouUrl'   => $this->get_return_url( $order ),
			'statusUrl'     => CoolPay_WC_Status_Endpoint::url( $order ),
			'popupOrigin'   => CoolPay_WC_Settings::js_base(),
			'pollInterval'  => 5000,
			'slowInterval'  => 60000,
			'slowAfter'     => 900000,
			'redirectDelay' => 10000,
			'strings'       => array(
				'opening'   => __( 'The CoolPay payment window is opening. Choose QRIS or a Virtual Account and complete your payment.', 'coolpay-for-woocommerce' ),
				'closed'    => __( 'You closed the payment window. A bill you already chose stays valid until its deadline. Press "Pay now" to open it again.', 'coolpay-for-woocommerce' ),
				'paid'      => __( 'Payment received. Taking you to your order...', 'coolpay-for-woocommerce' ),
				'expired'   => __( 'The time to pay this order ran out. Reload this page to get a new bill.', 'coolpay-for-woocommerce' ),
				'reload'    => __( 'Reload', 'coolpay-for-woocommerce' ),
				'error'     => __( 'The payment window could not be opened. Please try again.', 'coolpay-for-woocommerce' ),
				'loadError' => __( 'The CoolPay payment script could not be loaded. Check your connection and reload this page.', 'coolpay-for-woocommerce' ),
			),
		);
		wp_add_inline_script( 'coolpay-wc-pay', 'window.coolpayWcPay = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Loads the thank-you status script.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status Current public status.
	 */
	private function enqueue_status_script( WC_Order $order, $status ) {
		wp_enqueue_style( 'coolpay-wc', COOLPAY_WC_URL . 'assets/css/coolpay.css', array(), COOLPAY_WC_VERSION );
		if ( 'pending' !== $status ) {
			return;
		}
		wp_enqueue_script( 'coolpay-wc-thankyou', COOLPAY_WC_URL . 'assets/js/thankyou.js', array(), COOLPAY_WC_VERSION, true );
		$data = array(
			'statusUrl'   => CoolPay_WC_Status_Endpoint::url( $order ),
			'interval'    => 3000,
			'maxDuration' => 900000,
			'strings'     => self::status_strings(),
		);
		wp_add_inline_script( 'coolpay-wc-thankyou', 'window.coolpayWcThankyou = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Renders the settings page; fills the method list from CoolPay first when it is not cached yet.
	 */
	public function admin_options() {
		if ( CoolPay_WC_Settings::is_configured() ) {
			try {
				CoolPay_WC_Api::payment_methods();
			} catch ( Exception $e ) {
				CoolPay_WC_Plugin::instance()->logger()->log( 'warning', 'Reading the payment methods failed: ' . $e->getMessage() );
			}
			$this->init_form_fields();
		}
		parent::admin_options();
	}

	/**
	 * A secret field: never printed back; the saved value is shown masked and kept when the field is left empty.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_coolpay_secret_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$saved     = (string) $this->get_option( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'description' => '',
				'placeholder' => '',
				'desc_tip'    => false,
			)
		);
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span></legend>
					<input class="input-text regular-input coolpay-wc-secret" type="password" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( '' === $saved ? $data['placeholder'] : CoolPay_WC_Settings::mask( $saved ) ); ?>" />
					<?php if ( '' !== $saved ) : ?>
						<p class="coolpay-wc-saved-secret">
							<?php
							printf(
								/* translators: %s: the saved secret, masked. */
								esc_html__( 'Saved: %s. Leave the field empty to keep it.', 'coolpay-for-woocommerce' ),
								'<code>' . esc_html( CoolPay_WC_Settings::mask( $saved ) ) . '</code>'
							);
							?>
							<label class="coolpay-wc-clear-secret"><input type="checkbox" name="<?php echo esc_attr( $field_key . '_clear' ); ?>" value="1" /> <?php esc_html_e( 'Delete', 'coolpay-for-woocommerce' ); ?></label>
						</p>
					<?php endif; ?>
					<?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by WooCommerce. ?>
				</fieldset>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Validates a secret field: empty keeps the saved value unless "Delete" is ticked; a value in the wrong format
	 * (or of the other mode) is refused.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_coolpay_secret_field( $key, $value ) {
		$value = trim( wp_unslash( (string) $value ) );
		$saved = (string) $this->get_option( $key );
		// WooCommerce checked the settings nonce and the manage_woocommerce capability before saving.
		if ( '' === $value && ! empty( $_POST[ $this->get_field_key( $key ) . '_clear' ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return '';
		}
		if ( '' === $value ) {
			return $saved;
		}
		$field = $this->get_form_fields()[ $key ] ?? array();
		if ( ! empty( $field['pattern'] ) && 1 !== preg_match( $field['pattern'], $value ) ) {
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: field name. */
					__( '%s has the wrong format and was not saved. Copy it again from the CoolPay dashboard.', 'coolpay-for-woocommerce' ),
					$field['title'] ?? $key
				)
			);
			return $saved;
		}
		return $value;
	}

	/**
	 * Validates the merchant_ref prefix.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_merchant_ref_prefix_field( $key, $value ) {
		$value = trim( (string) $value );
		if ( CoolPay_WC_Session_Payload::prefix_is_valid( $value ) ) {
			return $value;
		}
		WC_Admin_Settings::add_error( __( 'The order reference prefix was not saved. Use 1 to 20 letters, digits, -, _, / or ., and end it with a character that is not a digit, for example WC- or TOKO-A-.', 'coolpay-for-woocommerce' ) );
		return CoolPay_WC_Settings::prefix();
	}

	/**
	 * The merchant code, read-only: learned from verified callbacks, never typed (a typo must not drop payments).
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_coolpay_merchant_code_html( $key, $data ) {
		$codes = CoolPay_WC_Settings::merchant_codes();
		$parts = array();
		foreach ( array( 'sandbox', 'live' ) as $mode ) {
			if ( ! empty( $codes[ $mode ] ) && is_string( $codes[ $mode ] ) ) {
				/* translators: 1: merchant code, 2: mode (test or live). */
				$parts[] = sprintf( __( '%1$s (%2$s mode)', 'coolpay-for-woocommerce' ), $codes[ $mode ], 'live' === $mode ? __( 'live', 'coolpay-for-woocommerce' ) : __( 'test', 'coolpay-for-woocommerce' ) );
			}
		}
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo wp_kses_post( $data['title'] ); ?></th>
			<td class="forminp">
				<strong class="coolpay-wc-merchant-code"><?php echo esc_html( array() === $parts ? __( 'Not known yet', 'coolpay-for-woocommerce' ) : implode( ', ', $parts ) ); ?></strong>
				<p class="description"><?php esc_html_e( 'Taken from the payment statuses CoolPay sends to this store, after their signature is checked. There is nothing to fill in here.', 'coolpay-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Nothing to save for the read-only merchant code.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_coolpay_merchant_code_field( $key, $value ) {
		return '';
	}

	/**
	 * The callback URL, read-only, with a copy button.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_coolpay_callback_url_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<input class="input-text regular-input coolpay-wc-callback-url" type="text" id="<?php echo esc_attr( $field_key ); ?>" value="<?php echo esc_attr( CoolPay_WC_Settings::callback_url() ); ?>" readonly="readonly" />
					<button type="button" class="button coolpay-wc-copy" data-target="<?php echo esc_attr( $field_key ); ?>"><?php esc_html_e( 'Copy', 'coolpay-for-woocommerce' ); ?></button>
					<p class="description"><?php esc_html_e( 'Set this URL as the callback URL in the CoolPay dashboard, menu Integration, for test and live. CoolPay sends every payment status to this address; without it, orders are only updated by the check that runs every 10 minutes.', 'coolpay-for-woocommerce' ); ?></p>
				</fieldset>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The "Test connection" button.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_coolpay_test_connection_html( $key, $data ) {
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo wp_kses_post( $data['title'] ); ?></th>
			<td class="forminp">
				<button type="button" class="button button-secondary" id="coolpay-wc-test-connection"><?php esc_html_e( 'Test connection', 'coolpay-for-woocommerce' ); ?></button>
				<span class="coolpay-wc-test-result" id="coolpay-wc-test-result" role="status" aria-live="polite"></span>
				<div class="coolpay-wc-test-warnings" id="coolpay-wc-test-warnings" role="status" aria-live="polite"></div>
				<p class="description"><?php esc_html_e( 'Checks the secret key of the selected mode: the key typed above, or the saved key when the field is empty.', 'coolpay-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Nothing to save for display-only fields.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_coolpay_callback_url_field( $key, $value ) {
		return '';
	}

	/**
	 * Nothing to save for display-only fields.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_coolpay_test_connection_field( $key, $value ) {
		return '';
	}

	/**
	 * Method options for the multi-select: the cached CoolPay list plus any saved codes not in it.
	 *
	 * @return array
	 */
	private function method_options() {
		$options = array();
		if ( CoolPay_WC_Settings::is_configured() ) {
			$cached = get_transient( CoolPay_WC_Api::methods_transient() );
			if ( is_array( $cached ) ) {
				foreach ( $cached as $method ) {
					$options[ $method['code'] ] = $method['name'];
				}
			}
		}
		foreach ( CoolPay_WC_Settings::methods() as $code ) {
			if ( ! isset( $options[ $code ] ) ) {
				$options[ $code ] = strtoupper( $code );
			}
		}
		return $options;
	}
}
