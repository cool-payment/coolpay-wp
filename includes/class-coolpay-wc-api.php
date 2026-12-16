<?php
/**
 * CoolPay API access for the plugin.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use CoolPay\Client;
use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\AuthenticationException;
use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\PermissionException;
use CoolPay\Exception\RateLimitException;
use CoolPay\Exception\ServerException;

/**
 * Builds the CoolPay client from the settings and keeps the payment method list in a transient.
 */
final class CoolPay_WC_Api {

	/** Seconds the payment method list is cached. */
	const METHODS_TTL = 3600;

	/** Session create and admin calls: a create is safe to retry (Idempotency-Key). */
	const PROFILE_DEFAULT = 'default';

	/**
	 * Reads inside a customer's or CoolPay's web request (status check, pay page, a session read before a new
	 * session is created): one try, short timeout. The status reads of a key are limited, so a slow answer is not
	 * retried here; the next check or the polling action reads again.
	 */
	const PROFILE_WEB_READ = 'web_read';

	/** Reads of the background polling action. */
	const PROFILE_POLL = 'poll';

	/**
	 * Client options of each profile.
	 *
	 * @return array Profile => timeout, connect_timeout, max_retries.
	 */
	public static function profiles() {
		return array(
			self::PROFILE_DEFAULT  => array(
				'timeout'         => 20,
				'connect_timeout' => 10,
				'max_retries'     => 2,
			),
			self::PROFILE_WEB_READ => array(
				'timeout'         => 3,
				'connect_timeout' => 2,
				'max_retries'     => 0,
			),
			self::PROFILE_POLL     => array(
				'timeout'         => 10,
				'connect_timeout' => 5,
				'max_retries'     => 0,
			),
		);
	}

	/**
	 * A CoolPay client for the key of the active mode (or the given key).
	 *
	 * @param string|null $secret_key Key; the key of the active mode when null.
	 * @param string      $profile    PROFILE_DEFAULT, PROFILE_WEB_READ or PROFILE_POLL.
	 * @return Client
	 * @throws InvalidArgumentException When the key is missing or malformed.
	 * @throws CoolPay_WC_Config_Exception When COOLPAY_API_BASE or COOLPAY_JS_BASE is not allowed.
	 */
	public static function client( $secret_key = null, $profile = self::PROFILE_DEFAULT ) {
		$error = CoolPay_WC_Settings::base_url_error();
		if ( '' !== $error ) {
			throw new CoolPay_WC_Config_Exception( esc_html( $error ) );
		}
		$profiles = self::profiles();
		$key      = null === $secret_key ? CoolPay_WC_Settings::secret_key() : trim( (string) $secret_key );
		return new Client(
			$key,
			$profiles[ isset( $profiles[ $profile ] ) ? $profile : self::PROFILE_DEFAULT ] + array(
				'base_url'  => CoolPay_WC_Settings::api_base(),
				'transport' => new CoolPay_WC_WP_Transport(),
				'app_info'  => self::app_info(),
			)
		);
	}

	/**
	 * The app info sent in the User-Agent: `CoolPay-WooCommerce/<version> (WordPress x; WooCommerce y; PHP z)`.
	 *
	 * @return array
	 */
	public static function app_info() {
		$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown';
		return array(
			'name'     => 'CoolPay-WooCommerce',
			'version'  => COOLPAY_WC_VERSION,
			'platform' => sprintf( 'WordPress %s; WooCommerce %s', get_bloginfo( 'version' ), $wc_version ),
		);
	}

	/**
	 * The payment methods of the account (`items` of GET /v1/payment-methods), cached for an hour per key.
	 *
	 * @param bool        $refresh    Skip the cache.
	 * @param string|null $secret_key Key; the saved key when null.
	 * @return array List of methods (code, name, group, min_amount, max_amount, available).
	 * @throws CoolPayException|InvalidArgumentException When the list cannot be read.
	 */
	public static function payment_methods( $refresh = false, $secret_key = null ) {
		$key       = null === $secret_key ? CoolPay_WC_Settings::secret_key() : trim( (string) $secret_key );
		$transient = self::methods_transient( $key );
		if ( ! $refresh ) {
			$cached = get_transient( $transient );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$response = self::client( $key )->paymentMethods->all();
		$methods  = array();
		foreach ( (array) ( $response['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['code'] ) ) {
				continue;
			}
			$methods[] = array(
				'code'       => (string) $item['code'],
				'name'       => (string) ( $item['name'] ?? $item['code'] ),
				'group'      => (string) ( $item['group'] ?? '' ),
				'min_amount' => (int) ( $item['min_amount'] ?? 0 ),
				'max_amount' => (int) ( $item['max_amount'] ?? 0 ),
				'available'  => ! isset( $item['available'] ) || (bool) $item['available'],
			);
		}
		set_transient( $transient, $methods, self::METHODS_TTL );
		return $methods;
	}

	/**
	 * Name of the transient that caches the method list of a key (the key of the active mode by default).
	 *
	 * @param string|null $secret_key Key.
	 * @return string
	 */
	public static function methods_transient( $secret_key = null ) {
		$key = null === $secret_key ? CoolPay_WC_Settings::secret_key() : trim( (string) $secret_key );
		return 'coolpay_wc_methods_' . substr( hash( 'sha256', CoolPay_WC_Settings::api_base() . '|' . $key ), 0, 16 );
	}

	/**
	 * The display name of a method code (`VA_BCA` or `va_bca`) from the cached list, or the code itself.
	 *
	 * @param string $code Method code.
	 * @return string
	 */
	public static function method_name( $code ) {
		$code = strtolower( (string) $code );
		if ( '' === $code ) {
			return '';
		}
		$cached = get_transient( self::methods_transient() );
		if ( is_array( $cached ) ) {
			foreach ( $cached as $method ) {
				if ( isset( $method['code'] ) && strtolower( $method['code'] ) === $code ) {
					$name = (string) $method['name'];
					return strtoupper( $name ) === strtoupper( $code ) ? $name : $name . ' (' . strtoupper( $code ) . ')';
				}
			}
		}
		return strtoupper( $code );
	}

	/**
	 * A message for the shop admin about an API error, in plain words.
	 *
	 * @param Throwable $error Error.
	 * @return string
	 */
	public static function admin_message( $error ) {
		if ( $error instanceof CoolPay_WC_Config_Exception ) {
			return $error->getMessage();
		}
		if ( $error instanceof InvalidArgumentException ) {
			return __( 'The secret key is not valid. Copy the secret key (cp_test_sk_ or cp_live_sk_) again from the CoolPay dashboard, menu Integration.', 'coolpay-for-woocommerce' );
		}
		if ( $error instanceof AuthenticationException ) {
			return __( 'CoolPay does not recognise this secret key. It may have been rotated: copy the current secret key from the CoolPay dashboard, menu Integration.', 'coolpay-for-woocommerce' );
		}
		if ( $error instanceof PermissionException ) {
			if ( 'live_mode_unavailable' === $error->getErrorCode() ) {
				return __( 'Live mode is not open for your account yet. Use a test key (cp_test_sk_) for now.', 'coolpay-for-woocommerce' );
			}
			$details = $error->getDetails();
			if ( is_array( $details ) && isset( $details['reason'] ) && 'ip_not_allowed' === $details['reason'] ) {
				return __( 'The IP address of this server is not on the allowed list of your CoolPay account. Add it in the CoolPay dashboard, Settings, Security, API access.', 'coolpay-for-woocommerce' );
			}
			return __( 'CoolPay refused this request for your account. Check your account in the CoolPay dashboard.', 'coolpay-for-woocommerce' );
		}
		if ( $error instanceof RateLimitException ) {
			return __( 'Too many requests to CoolPay. Wait a moment and try again.', 'coolpay-for-woocommerce' );
		}
		if ( $error instanceof NetworkException ) {
			return __( 'This server cannot reach CoolPay. Check the internet connection or the firewall of the server.', 'coolpay-for-woocommerce' );
		}
		if ( $error instanceof ServerException ) {
			return __( 'CoolPay is not answering normally right now. Try again in a few minutes.', 'coolpay-for-woocommerce' );
		}
		if ( $error instanceof ApiErrorException ) {
			/* translators: %s: error code from the CoolPay API. */
			return sprintf( __( 'CoolPay refused the request (code %s).', 'coolpay-for-woocommerce' ), (string) $error->getErrorCode() );
		}
		return __( 'Something went wrong while contacting CoolPay. Check the CoolPay log in WooCommerce, Status, Logs.', 'coolpay-for-woocommerce' );
	}
}
