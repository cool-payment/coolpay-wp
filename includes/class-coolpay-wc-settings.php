<?php
/**
 * Read access to the gateway settings without building the gateway.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings of the `coolpay` gateway (option `woocommerce_coolpay_settings`) and the environment constants.
 */
final class CoolPay_WC_Settings {

	const OPTION = 'woocommerce_coolpay_settings';

	const DEFAULT_API_BASE = 'https://api.coolpay.id';

	const DEFAULT_JS_BASE = 'https://coolpay.id';

	const SECRET_KEY_PATTERN = '/^cp_(test|live)_sk_[A-Za-z0-9_-]{16,256}$/';

	const CALLBACK_SECRET_PATTERN = '/^cp_(test|live)_whsec_[A-Za-z0-9_-]{8,256}$/';

	/**
	 * One setting.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Value when not set.
	 * @return mixed
	 */
	public static function get( $key, $fallback = '' ) {
		$settings = get_option( self::OPTION, array() );
		return is_array( $settings ) && array_key_exists( $key, $settings ) ? $settings[ $key ] : $fallback;
	}

	/**
	 * The secret key.
	 *
	 * @return string
	 */
	public static function secret_key() {
		return trim( (string) self::get( 'secret_key' ) );
	}

	/**
	 * The callback secret.
	 *
	 * @return string
	 */
	public static function callback_secret() {
		return trim( (string) self::get( 'callback_secret' ) );
	}

	/**
	 * Whether both secrets are set and look valid.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return 1 === preg_match( self::SECRET_KEY_PATTERN, self::secret_key() )
			&& 1 === preg_match( self::CALLBACK_SECRET_PATTERN, self::callback_secret() );
	}

	/**
	 * `live` for a `cp_live_sk_` key, `sandbox` otherwise.
	 *
	 * @param string|null $secret_key Key; the saved key when null.
	 * @return string
	 */
	public static function mode( $secret_key = null ) {
		$key = null === $secret_key ? self::secret_key() : (string) $secret_key;
		return 0 === strpos( $key, 'cp_live_' ) ? 'live' : 'sandbox';
	}

	/**
	 * The merchant_ref prefix.
	 *
	 * @return string
	 */
	public static function prefix() {
		return CoolPay_WC_Session_Payload::clean_prefix( (string) self::get( 'merchant_ref_prefix', 'WC-' ) );
	}

	/**
	 * Allowed method codes (empty for every method).
	 *
	 * @return array
	 */
	public static function methods() {
		$methods = self::get( 'methods', array() );
		return is_array( $methods ) ? array_values( array_filter( array_map( 'strval', $methods ) ) ) : array();
	}

	/**
	 * Session lifetime in seconds.
	 *
	 * @return int
	 */
	public static function lifetime() {
		$lifetime = (int) self::get( 'session_lifetime', 86400 );
		return max( CoolPay_WC_Session_Payload::MIN_LIFETIME, min( CoolPay_WC_Session_Payload::MAX_LIFETIME, $lifetime ) );
	}

	/**
	 * The optional merchant code (MRC-...) checked against callbacks.
	 *
	 * @return string
	 */
	public static function merchant_code() {
		return strtoupper( trim( (string) self::get( 'merchant_code' ) ) );
	}

	/**
	 * Whether debug logging is on.
	 *
	 * @return bool
	 */
	public static function debug() {
		return 'yes' === self::get( 'debug', 'no' );
	}

	/**
	 * Base URL of the CoolPay API: the COOLPAY_API_BASE constant for local testing, otherwise production.
	 *
	 * @return string
	 */
	public static function api_base() {
		return untrailingslashit( defined( 'COOLPAY_API_BASE' ) && is_string( COOLPAY_API_BASE ) && '' !== COOLPAY_API_BASE ? COOLPAY_API_BASE : self::DEFAULT_API_BASE );
	}

	/**
	 * Origin of the popup script: the COOLPAY_JS_BASE constant for local testing, otherwise production.
	 *
	 * @return string
	 */
	public static function js_base() {
		return untrailingslashit( defined( 'COOLPAY_JS_BASE' ) && is_string( COOLPAY_JS_BASE ) && '' !== COOLPAY_JS_BASE ? COOLPAY_JS_BASE : self::DEFAULT_JS_BASE );
	}

	/**
	 * The callback URL to set in the CoolPay dashboard.
	 *
	 * @return string
	 */
	public static function callback_url() {
		return add_query_arg( 'wc-api', 'coolpay', trailingslashit( home_url() ) );
	}

	/**
	 * A secret shown masked: prefix, dots, and the last four characters.
	 *
	 * @param string $secret Secret.
	 * @return string
	 */
	public static function mask( $secret ) {
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return '';
		}
		if ( 1 === preg_match( '/^(cp_(?:test|live)_(?:sk|whsec)_)/', $secret, $match ) ) {
			return $match[1] . str_repeat( '•', 8 ) . substr( $secret, -4 );
		}
		return str_repeat( '•', 8 ) . substr( $secret, -4 );
	}
}
