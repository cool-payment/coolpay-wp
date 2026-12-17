<?php
/**
 * The list of CoolPay checkout sessions of one order.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every checkout session created for an order, oldest first, as plain arrays: `id`, `mode` (`sandbox`|`live`),
 * `amount` (int rupiah), `expires_at` (Unix time), `attempt` (int), `status` (`open`, `completed`, `expired`: the
 * last status read from CoolPay; `open` until a read says otherwise).
 *
 * A new session is created when the stored one has under 20 minutes left, but the bills of the older session stay
 * payable until its own `expires_at`. So every session counts: a payment on any of them pays the order, and the order
 * is cancelled only when all of them have ended. Pure: no WordPress calls.
 */
final class CoolPay_WC_Sessions {

	/** Most sessions remembered per order (the oldest are dropped first). */
	const MAX = 20;

	const OPEN      = 'open';
	const COMPLETED = 'completed';
	const EXPIRED   = 'expired';

	/**
	 * A clean list from stored meta.
	 *
	 * @param mixed $sessions Stored value.
	 * @return array
	 */
	public static function normalize( $sessions ) {
		$out = array();
		foreach ( is_array( $sessions ) ? $sessions : array() as $session ) {
			if ( ! is_array( $session ) || empty( $session['id'] ) || ! is_string( $session['id'] ) ) {
				continue;
			}
			$status = (string) ( $session['status'] ?? self::OPEN );
			$out[]  = array(
				'id'         => $session['id'],
				'mode'       => 'live' === ( $session['mode'] ?? '' ) ? 'live' : 'sandbox',
				'amount'     => (int) ( $session['amount'] ?? 0 ),
				'expires_at' => (int) ( $session['expires_at'] ?? 0 ),
				'attempt'    => (int) ( $session['attempt'] ?? 0 ),
				'status'     => in_array( $status, array( self::OPEN, self::COMPLETED, self::EXPIRED ), true ) ? $status : self::OPEN,
			);
		}
		return $out;
	}

	/**
	 * The list with one more session (replacing an entry with the same ID), at most MAX entries.
	 *
	 * @param array $sessions    Sessions.
	 * @param array $session `id`, `mode`, `amount`, `expires_at`, `attempt`.
	 * @return array
	 */
	public static function add( array $sessions, array $session ) {
		$sessions   = array_values(
			array_filter(
				self::normalize( $sessions ),
				function ( $known ) use ( $session ) {
					return (string) ( $session['id'] ?? '' ) !== $known['id'];
				}
			)
		);
		$sessions[] = $session + array( 'status' => self::OPEN );
		return array_slice( self::normalize( $sessions ), -self::MAX );
	}

	/**
	 * The list with the order's current session (the one whose token the customer got) added when it is missing,
	 * as an open session. A current session that is not in the list is never treated as ended: it is read like any
	 * other open session, and the order is cancelled only after CoolPay says it expired.
	 *
	 * @param array $sessions Sessions.
	 * @param array $current  `id`, `mode`, `amount`, `expires_at`, `attempt` of the current session (`id` '' for none).
	 * @return array
	 */
	public static function with_current( array $sessions, array $current ) {
		$sessions = self::normalize( $sessions );
		$id       = (string) ( $current['id'] ?? '' );
		if ( '' === $id || in_array( $id, array_column( $sessions, 'id' ), true ) ) {
			return $sessions;
		}
		$current['status'] = self::OPEN;
		$sessions[]        = $current;
		return self::normalize( $sessions );
	}

	/**
	 * The session IDs.
	 *
	 * @param array $sessions Sessions.
	 * @return array
	 */
	public static function ids( array $sessions ) {
		return array_column( self::normalize( $sessions ), 'id' );
	}

	/**
	 * The list with new statuses from CoolPay reads (unknown IDs are left out).
	 *
	 * @param array $sessions     Sessions.
	 * @param array $statuses Session ID => `open`|`completed`|`expired`.
	 * @return array
	 */
	public static function with_statuses( array $sessions, array $statuses ) {
		$sessions = self::normalize( $sessions );
		foreach ( $sessions as $i => $session ) {
			if ( isset( $statuses[ $session['id'] ] ) && in_array( $statuses[ $session['id'] ], array( self::OPEN, self::COMPLETED, self::EXPIRED ), true ) ) {
				$sessions[ $i ]['status'] = $statuses[ $session['id'] ];
			}
		}
		return $sessions;
	}

	/**
	 * Whether a session has ended: CoolPay said so, or its expiry time has passed.
	 *
	 * @param array $session Session.
	 * @param int   $now     Unix time.
	 * @return bool
	 */
	public static function has_ended( array $session, $now ) {
		return self::OPEN !== $session['status'] || ( $session['expires_at'] > 0 && $session['expires_at'] <= $now );
	}

	/**
	 * Whether every session of the order has ended (from stored data only, no CoolPay call). False without sessions.
	 *
	 * @param array $sessions Sessions.
	 * @param int   $now  Unix time.
	 * @return bool
	 */
	public static function all_ended( array $sessions, $now ) {
		$sessions = self::normalize( $sessions );
		if ( array() === $sessions ) {
			return false;
		}
		foreach ( $sessions as $session ) {
			if ( ! self::has_ended( $session, $now ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the order can be cancelled after a status check: every session of the active mode was read as expired,
	 * and every session of the other mode (which this key cannot read) has passed its expiry time. A session that
	 * could not be read keeps the order open until the next check.
	 *
	 * @param array  $sessions Sessions.
	 * @param string $mode Active mode.
	 * @param int    $now  Unix time.
	 * @return bool
	 */
	public static function all_expired( array $sessions, $mode, $now ) {
		$sessions = self::normalize( $sessions );
		if ( array() === $sessions ) {
			return false;
		}
		foreach ( $sessions as $session ) {
			if ( $session['mode'] === $mode ? self::EXPIRED !== $session['status'] : ! self::has_ended( $session, $now ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Sessions a status check should read: those of the active mode whose final status is not known yet. That is
	 * every session that has not passed its expiry time, and an expired one until a read confirms how it ended.
	 *
	 * @param array  $sessions Sessions.
	 * @param string $mode Active mode.
	 * @return array
	 */
	public static function to_read( array $sessions, $mode ) {
		return array_values(
			array_filter(
				self::normalize( $sessions ),
				function ( $session ) use ( $mode ) {
					return $session['mode'] === $mode && self::OPEN === $session['status'];
				}
			)
		);
	}

	/**
	 * Whether the order still needs status checks: a session of the active mode whose final status is not known yet,
	 * or a session of the other mode (which this key cannot read) that has not passed its expiry time.
	 *
	 * @param array  $sessions Sessions.
	 * @param string $mode Active mode.
	 * @param int    $now  Unix time.
	 * @return bool
	 */
	public static function any_unsettled( array $sessions, $mode, $now ) {
		foreach ( self::normalize( $sessions ) as $session ) {
			if ( $session['mode'] === $mode ? self::OPEN === $session['status'] : ! self::has_ended( $session, $now ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The latest expiry time of all sessions (0 without sessions).
	 *
	 * @param array $sessions Sessions.
	 * @return int
	 */
	public static function latest_expiry( array $sessions ) {
		$times = array_column( self::normalize( $sessions ), 'expires_at' );
		return array() === $times ? 0 : max( $times );
	}

	/**
	 * Whether a session of the mode exists, and with the amount when given.
	 *
	 * @param array    $sessions   Sessions.
	 * @param string   $mode   Mode.
	 * @param int|null $amount Amount in rupiah, or null for any.
	 * @return bool
	 */
	public static function has( array $sessions, $mode, $amount = null ) {
		foreach ( self::normalize( $sessions ) as $session ) {
			if ( $session['mode'] === $mode && ( null === $amount || $session['amount'] === (int) $amount ) ) {
				return true;
			}
		}
		return false;
	}
}
