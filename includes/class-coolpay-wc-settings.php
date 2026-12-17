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

	/** Default merchant_ref prefix. */
	const DEFAULT_PREFIX = 'WC-';

	/** Option with the merchant codes learned from verified callbacks. */
	const MERCHANT_CODES_OPTION = 'coolpay_wc_merchant_codes';

	/** Option: the store address where the first CoolPay session was created (to notice a copied store). */
	const SITE_URL_OPTION = 'coolpay_wc_site_url';

	/** Any secret key, test or live (a key typed for "Test connection"). */
	const SECRET_KEY_PATTERN = '/^cp_(test|live)_sk_[A-Za-z0-9_-]{16,256}$/';

	/** Any callback secret, test or live. */
	const CALLBACK_SECRET_PATTERN = '/^cp_(test|live)_whsec_[A-Za-z0-9_-]{8,256}$/';

	/** Modes: CoolPay test (sandbox) and live. */
	const MODES = array( 'sandbox', 'live' );

	/**
	 * Key prefix of each mode in the settings and in CoolPay secrets.
	 *
	 * @var array
	 */
	const MODE_PREFIX = array(
		'sandbox' => 'test',
		'live'    => 'live',
	);

	/** Hosts allowed over plain http for COOLPAY_API_BASE and COOLPAY_JS_BASE (local testing only). */
	const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '::1', '[::1]' );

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
	 * The active mode chosen in the settings: `sandbox` (Mode uji) or `live`.
	 *
	 * @return string
	 */
	public static function mode() {
		return 'live' === self::get( 'mode', 'sandbox' ) ? 'live' : 'sandbox';
	}

	/**
	 * A valid mode, or the active one.
	 *
	 * @param string|null $mode Mode.
	 * @return string
	 */
	private static function mode_or_active( $mode ) {
		return in_array( $mode, self::MODES, true ) ? $mode : self::mode();
	}

	/**
	 * Setting key of a secret: `test_secret_key`, `live_callback_secret`, ...
	 *
	 * @param string $kind `secret_key` or `callback_secret`.
	 * @param string $mode `sandbox` or `live`.
	 * @return string
	 */
	public static function field( $kind, $mode ) {
		return self::MODE_PREFIX[ 'live' === $mode ? 'live' : 'sandbox' ] . '_' . $kind;
	}

	/**
	 * The secret key of a mode (the active mode by default).
	 *
	 * @param string|null $mode Mode.
	 * @return string
	 */
	public static function secret_key( $mode = null ) {
		return trim( (string) self::get( self::field( 'secret_key', self::mode_or_active( $mode ) ) ) );
	}

	/**
	 * The callback secret of a mode (the active mode by default).
	 *
	 * @param string|null $mode Mode.
	 * @return string
	 */
	public static function callback_secret( $mode = null ) {
		return trim( (string) self::get( self::field( 'callback_secret', self::mode_or_active( $mode ) ) ) );
	}

	/**
	 * Every saved callback secret, by mode (empty ones left out). Callbacks of both modes arrive at the same URL, so
	 * each one is checked against all of them; the callback handler skips and logs a secret that cannot verify.
	 *
	 * @return array `sandbox` and/or `live` => secret.
	 */
	public static function callback_secrets() {
		$secrets = array();
		foreach ( self::MODES as $mode ) {
			$secret = self::callback_secret( $mode );
			if ( '' !== $secret ) {
				$secrets[ $mode ] = $secret;
			}
		}
		return $secrets;
	}

	/**
	 * The mode of a secret key (`cp_test_sk_`, `cp_live_sk_`), or '' when it is not a valid key.
	 *
	 * @param string $secret_key Key.
	 * @return string
	 */
	public static function key_mode( $secret_key ) {
		if ( 1 !== preg_match( self::SECRET_KEY_PATTERN, (string) $secret_key, $match ) ) {
			return '';
		}
		return 'live' === $match[1] ? 'live' : 'sandbox';
	}

	/**
	 * The mode of a callback secret (`cp_test_whsec_`, `cp_live_whsec_`), or '' when it is not a valid secret.
	 *
	 * @param string $secret Callback secret.
	 * @return string
	 */
	public static function secret_mode( $secret ) {
		if ( 1 !== preg_match( self::CALLBACK_SECRET_PATTERN, (string) $secret, $match ) ) {
			return '';
		}
		return 'live' === $match[1] ? 'live' : 'sandbox';
	}

	/**
	 * Whether a mode (the active one by default) has a valid secret key and callback secret, and the CoolPay
	 * addresses are acceptable.
	 *
	 * @param string|null $mode Mode.
	 * @return bool
	 */
	public static function is_configured( $mode = null ) {
		$mode = self::mode_or_active( $mode );
		return self::key_mode( self::secret_key( $mode ) ) === $mode
			&& self::secret_mode( self::callback_secret( $mode ) ) === $mode
			&& '' === self::base_url_error();
	}

	/**
	 * The merchant_ref prefix.
	 *
	 * @return string
	 */
	public static function prefix() {
		$prefix = (string) self::get( 'merchant_ref_prefix', self::DEFAULT_PREFIX );
		return CoolPay_WC_Session_Payload::prefix_is_valid( $prefix ) ? $prefix : self::DEFAULT_PREFIX;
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
	 * The merchant codes learned from verified callbacks: `sandbox` and/or `live` => code, plus `changed` (the last
	 * change: `mode`, `from`, `to`, `at`) when a verified callback carried another code than before.
	 *
	 * @return array
	 */
	public static function merchant_codes() {
		$codes = get_option( self::MERCHANT_CODES_OPTION, array() );
		return is_array( $codes ) ? $codes : array();
	}

	/**
	 * Records the store address when the first CoolPay session is created (kept afterwards).
	 */
	public static function remember_site_url() {
		if ( false === get_option( self::SITE_URL_OPTION, false ) ) {
			add_option( self::SITE_URL_OPTION, home_url(), '', 'no' );
		}
	}

	/**
	 * Takes the current store address as the store's address (the store moved; it is not a copy).
	 */
	public static function accept_site_url() {
		update_option( self::SITE_URL_OPTION, home_url(), 'no' );
	}

	/**
	 * The address where this store created its first CoolPay session, when the store now runs at another address
	 * (a staging copy, or a moved store); '' otherwise.
	 *
	 * @return string
	 */
	public static function first_site_url_elsewhere() {
		$recorded = get_option( self::SITE_URL_OPTION, '' );
		if ( ! is_string( $recorded ) || '' === $recorded ) {
			return '';
		}
		return self::same_site( $recorded, home_url() ) ? '' : $recorded;
	}

	/**
	 * Whether two store addresses are the same store: same host (and port) and path; http and https count as one.
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 * @return bool
	 */
	public static function same_site( $a, $b ) {
		$key = static function ( $url ) {
			$parts = wp_parse_url( trim( (string) $url ) );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return strtolower( rtrim( trim( (string) $url ), '/' ) );
			}
			$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
			return strtolower( $parts['host'] ) . $port . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		};
		return $key( $a ) === $key( $b );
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
	 * Base URL of the CoolPay API: the COOLPAY_API_BASE constant (local testing), otherwise production.
	 *
	 * @return string
	 */
	public static function api_base() {
		return untrailingslashit( self::override( 'COOLPAY_API_BASE' ) ?? self::DEFAULT_API_BASE );
	}

	/**
	 * Origin of the popup script: the COOLPAY_JS_BASE constant (local testing), otherwise production.
	 *
	 * @return string
	 */
	public static function js_base() {
		return untrailingslashit( self::override( 'COOLPAY_JS_BASE' ) ?? self::DEFAULT_JS_BASE );
	}

	/**
	 * A message when COOLPAY_API_BASE or COOLPAY_JS_BASE is not an https URL (plain http only for loopback hosts).
	 * CoolPay is then not used at all, rather than sending keys or customers to an unsafe address.
	 *
	 * @return string '' when both are fine.
	 */
	public static function base_url_error() {
		foreach ( array( 'COOLPAY_API_BASE', 'COOLPAY_JS_BASE' ) as $constant ) {
			$value = self::override( $constant );
			if ( null !== $value && ! self::is_allowed_base_url( $value ) ) {
				return sprintf(
					/* translators: %s: name of a wp-config.php constant. */
					__( '%s in wp-config.php must be an https address (plain http only for localhost). CoolPay is turned off until it is fixed.', 'coolpay-for-woocommerce' ),
					$constant
				);
			}
		}
		return '';
	}

	/**
	 * Whether a CoolPay base URL is acceptable: https, or http on a loopback host; no query or fragment.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_allowed_base_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && in_array( strtolower( $parts['host'] ), self::LOOPBACK_HOSTS, true );
	}

	/**
	 * The value of an address constant, or null when it is not set.
	 *
	 * @param string $constant Constant name.
	 * @return string|null
	 */
	private static function override( $constant ) {
		if ( ! defined( $constant ) ) {
			return null;
		}
		$value = constant( $constant );
		return is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : null;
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
