<?php
/**
 * Limits repeated log lines.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * At most LIMIT log lines of one kind per minute; the first line of the next minute says how many were left out.
 * Used for refused callbacks: anyone can send unsigned requests to the callback URL, and each must not add a line.
 * The counter lives in a transient (shared by all requests); tests pass their own get/set callables and clock.
 */
final class CoolPay_WC_Log_Throttle {

	/** Lines per kind per minute. */
	const LIMIT = 5;

	/** Window length in seconds. */
	const WINDOW = 60;

	/**
	 * Reads the stored counters of a kind (returns an array or false).
	 *
	 * @var callable
	 */
	private $get;

	/**
	 * Stores the counters of a kind.
	 *
	 * @var callable
	 */
	private $set;

	/**
	 * Unix time source.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor. Without arguments the counters live in transients.
	 *
	 * @param callable|null $get   function ( string $key ): array|false.
	 * @param callable|null $set   function ( string $key, array $value ): void.
	 * @param callable|null $clock function (): int.
	 */
	public function __construct( $get = null, $set = null, $clock = null ) {
		$this->get   = is_callable( $get ) ? $get : function ( $key ) {
			return get_transient( 'coolpay_wc_throttle_' . $key );
		};
		$this->set   = is_callable( $set ) ? $set : function ( $key, $value ) {
			set_transient( 'coolpay_wc_throttle_' . $key, $value, 2 * self::WINDOW );
		};
		$this->clock = is_callable( $clock ) ? $clock : 'time';
	}

	/**
	 * Counts one event of a kind.
	 *
	 * @param string $kind Kind of line, e.g. `refused_callback`.
	 * @return array `log` (bool: write this line), `suppressed` (int: lines left out in the previous window, to
	 *               mention in this line), `last` (bool: this is the last line written in this window).
	 */
	public function hit( $kind ) {
		$now    = (int) call_user_func( $this->clock );
		$window = (int) floor( $now / self::WINDOW );
		$state  = call_user_func( $this->get, $kind );
		$state  = is_array( $state ) ? $state : array();
		$carry  = 0;
		if ( ( $state['window'] ?? null ) !== $window ) {
			$carry = (int) ( $state['suppressed'] ?? 0 );
			$state = array(
				'window'     => $window,
				'count'      => 0,
				'suppressed' => 0,
			);
		}
		$state['count'] = (int) $state['count'] + 1;
		$log            = $state['count'] <= self::LIMIT;
		if ( ! $log ) {
			$state['suppressed'] = (int) $state['suppressed'] + 1;
		}
		call_user_func( $this->set, $kind, $state );
		return array(
			'log'        => $log,
			'suppressed' => $log ? $carry : 0,
			'last'       => self::LIMIT === $state['count'],
		);
	}
}
