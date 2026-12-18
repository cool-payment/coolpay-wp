<?php
/**
 * Builds the checkout session request from an order snapshot.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use CoolPay\Util\CheckoutItems;
use CoolPay\Util\Money;
use CoolPay\Util\Phone;

/**
 * Pure function from an order snapshot (plain arrays, no WooCommerce objects) to the body of
 * `POST /v1/checkout/sessions` and its Idempotency-Key, so it can be tested without WordPress.
 */
final class CoolPay_WC_Session_Payload {

	/** Smallest order total CoolPay accepts, rupiah. */
	const MIN_AMOUNT = 10000;

	/** Largest order total CoolPay accepts, rupiah. */
	const MAX_AMOUNT = 100000000;

	/** Shortest session lifetime the API accepts, seconds. */
	const MIN_LIFETIME = 600;

	/** Longest session lifetime the API accepts, seconds. */
	const MAX_LIFETIME = 86400;

	/** A stored session is reused only with at least this many seconds left (QRIS needs 15 minutes). */
	const REUSE_MARGIN = 1200;

	/** The email pattern of the API (`customer.email`). */
	const EMAIL_PATTERN = "/^(?:[A-Za-z0-9_'+\\-]+\\.)*[A-Za-z0-9_'+\\-]*[A-Za-z0-9_+-]@(?:[A-Za-z0-9][A-Za-z0-9\\-]*\\.)+[A-Za-z]{2,}$/";

	/**
	 * Builds the session request.
	 *
	 * @param array $order  Snapshot: `id` (int), `currency` (must be IDR), `total`, `shipping_total`,
	 *                      `shipping_tax` (numbers or numeric strings), `lines` (list of `name`, `qty`, `subtotal`, `subtotal_tax`, optional `image_url`),
	 *                      `billing` (`first_name`, `last_name`, `email`, `phone`).
	 * @param array $config `prefix` (merchant_ref prefix), `methods` (list of method codes, empty for all),
	 *                      `lifetime` (seconds), `fallback_name` (summary line name), `attempt` (int, from 1).
	 * @return array `payload` (the request body), `idempotency_key`, `amount` (int rupiah), `merchant_ref`,
	 *               `payload_hash` (sha256 of the body), `attempt`.
	 * @throws InvalidArgumentException When the total is outside the CoolPay limits.
	 */
	public static function build( array $order, array $config ) {
		if ( 'IDR' !== strtoupper( (string) ( $order['currency'] ?? '' ) ) ) {
			throw new InvalidArgumentException( 'CoolPay only takes rupiah: the order is not in IDR.' );
		}
		$amount = Money::toRupiah( self::number( $order['total'] ?? 0 ) );
		if ( $amount < self::MIN_AMOUNT || $amount > self::MAX_AMOUNT ) {
			throw new InvalidArgumentException( 'The order total is outside the CoolPay limits.' );
		}

		$shipping = Money::toRupiah( self::number( $order['shipping_total'] ?? 0 ) + self::number( $order['shipping_tax'] ?? 0 ) );
		if ( $shipping > $amount ) {
			$shipping = 0;
		}

		$merchant_ref = self::merchant_ref( (string) ( $config['prefix'] ?? '' ), (int) $order['id'] );
		$lines        = array();
		foreach ( (array) ( $order['lines'] ?? array() ) as $line ) {
			$qty   = (int) ( $line['qty'] ?? 0 );
			$gross = self::number( $line['subtotal'] ?? 0 ) + self::number( $line['subtotal_tax'] ?? 0 );
			$item  = array(
				'name'  => (string) ( $line['name'] ?? '' ),
				'qty'   => $qty,
				// The unit price before discounts: with coupons, taxes, or fees the lines no longer add up
				// to the amount, and CheckoutItems sends one summary line instead.
				'price' => $qty > 0 ? self::unit_price( $gross, $qty ) : null,
			);
			if ( ! empty( $line['image_url'] ) ) {
				$item['image_url'] = (string) $line['image_url'];
			}
			$lines[] = $item;
		}

		$payload = array(
			'merchant_ref' => $merchant_ref,
			'amount'       => $amount,
			'shipping_fee' => $shipping,
			'items'        => CheckoutItems::build( $lines, $amount, $shipping, (string) $config['fallback_name'] ),
		);

		$customer = self::customer( (array) ( $order['billing'] ?? array() ) );
		if ( array() !== $customer ) {
			$payload['customer'] = $customer;
		}

		$methods = self::methods( (array) ( $config['methods'] ?? array() ) );
		if ( array() !== $methods ) {
			$payload['methods'] = $methods;
		}

		$payload['expires_in'] = self::lifetime( (int) ( $config['lifetime'] ?? self::MAX_LIFETIME ) );

		$payload_hash = hash( 'sha256', (string) self::json( $payload ) );
		$attempt      = max( 1, (int) ( $config['attempt'] ?? 1 ) );

		return array(
			'payload'         => $payload,
			'amount'          => $amount,
			'merchant_ref'    => $merchant_ref,
			'payload_hash'    => $payload_hash,
			'attempt'         => $attempt,
			'idempotency_key' => self::idempotency_key( $merchant_ref, $amount, $attempt ),
		);
	}

	/**
	 * The Idempotency-Key of a session: `<merchant_ref>-<amount>-<attempt>`, for example `WC-45-60000-2`.
	 *
	 * CoolPay replays the answer of a key for 24 hours, even when that session has expired since, and refuses the
	 * key with another body. So the key is never the order and amount alone: each new session of an order gets the
	 * next attempt number, and a double click or a retry of the same attempt gets the same session.
	 *
	 * @param string $merchant_ref merchant_ref of the order (prefix and order ID).
	 * @param int    $amount       Amount in rupiah.
	 * @param int    $attempt      Attempt number, from 1.
	 * @return string
	 */
	public static function idempotency_key( $merchant_ref, $amount, $attempt ) {
		return sprintf( '%s-%d-%d', (string) $merchant_ref, (int) $amount, max( 1, (int) $attempt ) );
	}

	/**
	 * Whether the session stored with an order can be shown again instead of creating a new one: the same amount,
	 * the same order content, the same mode, and at least REUSE_MARGIN seconds left.
	 *
	 * @param array|null $stored `amount`, `hash`, `mode`, `expires_at` (Unix time) of the stored session, or null.
	 * @param array      $built  The request built for the order now (`amount`, `payload_hash`).
	 * @param string     $mode   The active mode.
	 * @param int        $now    Unix time.
	 * @return bool
	 */
	public static function can_reuse( $stored, array $built, $mode, $now ) {
		return is_array( $stored )
			&& (int) ( $stored['amount'] ?? 0 ) === (int) $built['amount']
			&& (string) ( $stored['hash'] ?? '' ) === (string) $built['payload_hash']
			&& (string) ( $stored['mode'] ?? '' ) === (string) $mode
			&& (int) ( $stored['expires_at'] ?? 0 ) - (int) $now >= self::REUSE_MARGIN;
	}

	/**
	 * The attempt number of the next session to create. The counter is saved before each create call, so it can be
	 * ahead of the stored session: that attempt was started but its session never saved (the request died, or the
	 * key was refused), and it is sent again (CoolPay replays the session for the same key and body; a refused key
	 * moves on to the next number). Otherwise one more than the counter when the stored session cannot be reused,
	 * and the counter (from 1) while the order has no session.
	 *
	 * @param array|null $stored  The stored session (with `attempt` when known), or null.
	 * @param int        $counter The saved attempt counter (0 when none).
	 * @return int
	 */
	public static function next_attempt( $stored, $counter ) {
		$counter = max( 1, (int) $counter );
		if ( null === $stored ) {
			return $counter;
		}
		$stored_attempt = isset( $stored['attempt'] ) ? (int) $stored['attempt'] : $counter;
		return $counter > $stored_attempt ? $counter : $counter + 1;
	}

	/**
	 * The merchant_ref of an order: prefix and order ID, at most 64 characters.
	 *
	 * @param string $prefix   Prefix from the settings.
	 * @param int    $order_id Order ID.
	 * @return string
	 */
	public static function merchant_ref( $prefix, $order_id ) {
		$prefix = self::clean_prefix( $prefix );
		return substr( $prefix, 0, 64 - strlen( (string) $order_id ) ) . $order_id;
	}

	/**
	 * Whether a merchant_ref was made for an order: it ends with the order ID, after a prefix that ends with a
	 * character that is not a digit (see merchant_ref() and prefix_is_valid()). Any prefix counts, so a reference
	 * made before the prefix was changed still names its order; `WC-212` never names order 12 or 2120.
	 *
	 * @param string $merchant_ref merchant_ref.
	 * @param int    $order_id     Order ID.
	 * @return bool
	 */
	public static function names_order( $merchant_ref, $order_id ) {
		$merchant_ref = (string) $merchant_ref;
		$id           = (string) (int) $order_id;
		if ( (int) $order_id <= 0 || '' === $merchant_ref ) {
			return false;
		}
		$prefix_length = strlen( $merchant_ref ) - strlen( $id );
		return $prefix_length >= 0 && substr( $merchant_ref, $prefix_length ) === $id
			&& ( 0 === $prefix_length || ! ctype_digit( $merchant_ref[ $prefix_length - 1 ] ) );
	}

	/**
	 * Whether a prefix can be used: 1 to 20 letters, digits, `-`, `_`, `/`, or `.`, ending with a character that is
	 * not a digit (so `WC-1` + `23` can never equal `WC-` + `123`).
	 *
	 * @param string $prefix Prefix.
	 * @return bool
	 */
	public static function prefix_is_valid( $prefix ) {
		return 1 === preg_match( '/^[A-Za-z0-9_\-\/.]{0,19}[A-Za-z_\-\/.]$/', (string) $prefix );
	}

	/**
	 * A merchant_ref prefix with only letters, digits, `-`, `_`, `/`, and `.`, at most 20 characters.
	 *
	 * @param string $prefix Raw prefix.
	 * @return string
	 */
	public static function clean_prefix( $prefix ) {
		return substr( (string) preg_replace( '/[^A-Za-z0-9_\-\/.]/', '', (string) $prefix ), 0, 20 );
	}

	/**
	 * The order ID in a merchant_ref, or null when it does not start with the prefix.
	 *
	 * @param string $merchant_ref merchant_ref from a callback.
	 * @param string $prefix       Prefix from the settings.
	 * @return int|null
	 */
	public static function order_id_from_ref( $merchant_ref, $prefix ) {
		$prefix = self::clean_prefix( $prefix );
		if ( '' !== $prefix && 0 !== strpos( $merchant_ref, $prefix ) ) {
			return null;
		}
		$rest = substr( $merchant_ref, strlen( $prefix ) );
		// Digits only, to the very end (no trailing line break), compared case-sensitively with the prefix above.
		if ( ! is_string( $rest ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}\z/', $rest ) ) {
			return null;
		}
		return (int) $rest;
	}

	/**
	 * Whether an order total in rupiah can be paid with CoolPay.
	 *
	 * @param float|int|string $total Order total.
	 * @return bool
	 */
	public static function amount_allowed( $total ) {
		try {
			$amount = Money::toRupiah( self::number( $total ) );
		} catch ( InvalidArgumentException $e ) {
			return false;
		}
		return $amount >= self::MIN_AMOUNT && $amount <= self::MAX_AMOUNT;
	}

	/**
	 * The customer object: name (at most 100 characters), email when the API accepts it, and an Indonesian
	 * mobile number; empty fields are left out.
	 *
	 * @param array $billing Billing fields.
	 * @return array
	 */
	private static function customer( array $billing ) {
		$customer = array();
		$name     = trim( (string) preg_replace( '/[\p{Cc}\p{Cf}]+/u', '', trim( ( $billing['first_name'] ?? '' ) . ' ' . ( $billing['last_name'] ?? '' ) ) ) );
		$name     = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		if ( '' !== $name ) {
			$customer['name'] = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
		}
		$email = trim( (string) ( $billing['email'] ?? '' ) );
		if ( '' !== $email && strlen( $email ) <= 254 && 1 === preg_match( self::EMAIL_PATTERN, $email ) ) {
			$customer['email'] = $email;
		}
		$phone = Phone::normalize( isset( $billing['phone'] ) ? (string) $billing['phone'] : null );
		if ( null !== $phone ) {
			$customer['phone'] = $phone;
		}
		return $customer;
	}

	/**
	 * Method codes: lower case, unique, at most 20.
	 *
	 * @param array $methods Codes from the settings.
	 * @return array
	 */
	private static function methods( array $methods ) {
		$codes = array();
		foreach ( $methods as $method ) {
			$code = strtolower( trim( (string) $method ) );
			if ( '' !== $code && 1 === preg_match( '/^[a-z0-9_]{1,50}$/', $code ) && ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}
		return array_slice( $codes, 0, 20 );
	}

	/**
	 * Session lifetime within the API limits.
	 *
	 * @param int $seconds Seconds.
	 * @return int
	 */
	private static function lifetime( $seconds ) {
		return max( self::MIN_LIFETIME, min( self::MAX_LIFETIME, $seconds ) );
	}

	/**
	 * A unit price: a whole number when the gross line price divides evenly, a fraction otherwise (which
	 * CheckoutItems refuses, falling back to one summary line).
	 *
	 * @param float $gross Line price with tax.
	 * @param int   $qty   Quantity.
	 * @return float|int
	 */
	private static function unit_price( $gross, $qty ) {
		$cents = (int) round( $gross * 100 );
		if ( 0 === $cents % ( 100 * $qty ) ) {
			return intdiv( $cents, 100 * $qty );
		}
		return $gross / $qty;
	}

	/**
	 * A machine number from an int, float, or numeric string.
	 *
	 * @param mixed $value Value.
	 * @return float
	 */
	private static function number( $value ) {
		return is_numeric( $value ) ? (float) $value : 0.0;
	}

	/**
	 * JSON the same way the SDK encodes the request body.
	 *
	 * @param array $data Data.
	 * @return string|false
	 */
	private static function json( array $data ) {
		return json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- must match the SDK encoding byte for byte.
	}
}
