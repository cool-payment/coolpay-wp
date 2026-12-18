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
 * last status read from CoolPay; `open` until a read says otherwise), `order_id` and `merchant_ref` (the order the
 * session was created on; see owned()).
 *
 * A new session is created when the stored one has under 20 minutes left, but the bills of the older session stay
 * payable until its own `expires_at`. So every session counts: a payment on any of them pays the order, and the order
 * is cancelled only when all of them have ended. Pure: no WordPress calls.
 *
 * Real money is never cancelled on an assumption:
 * - CoolPay turns an expired session into a completed one when a payment lands late, so a session counts as ended only
 *   once its own end time plus GRACE has passed; a read that says `expired` before that is not stored (the session
 *   stays `open` and is read again), so a stored `expired` is always a read made after the end time plus GRACE;
 * - a session of the active mode is read; it counts as expired only when such a read said so;
 * - a sandbox session of a store in live mode cannot be read with the live key: it counts as ended by its clock;
 * - a live session of a store in test mode cannot be read either, and may hold real money: it never counts as ended
 *   until the store is back in live mode and a read settles it (it needs no read meanwhile).
 */
final class CoolPay_WC_Sessions {

	/** Most sessions remembered per order (the oldest are dropped first). */
	const MAX = 20;

	const OPEN      = 'open';
	const COMPLETED = 'completed';
	const EXPIRED   = 'expired';

	/** Seconds after its end time before a session counts as ended (a late payment can still complete it). */
	const GRACE = 120;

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
				'id'           => $session['id'],
				'mode'         => 'live' === ( $session['mode'] ?? '' ) ? 'live' : 'sandbox',
				'amount'       => (int) ( $session['amount'] ?? 0 ),
				'expires_at'   => (int) ( $session['expires_at'] ?? 0 ),
				'attempt'      => (int) ( $session['attempt'] ?? 0 ),
				'status'       => in_array( $status, array( self::OPEN, self::COMPLETED, self::EXPIRED ), true ) ? $status : self::OPEN,
				'order_id'     => (int) ( $session['order_id'] ?? 0 ),
				'merchant_ref' => is_string( $session['merchant_ref'] ?? null ) ? $session['merchant_ref'] : '',
			);
		}
		return $out;
	}

	/**
	 * The sessions that belong to an order: created on that order (`order_id`) with a merchant_ref made for it.
	 * Sessions copied from another order (order duplication, import, subscription renewals that copy order meta) are
	 * left out, so they never pay, block, or keep the order. A session stored before sessions carried their order
	 * (no `order_id`) is kept only when `$unbound` names the merchant_ref proven to be the order's own; it then gets
	 * that merchant_ref.
	 *
	 * @param array  $sessions Sessions.
	 * @param int    $order_id Order ID.
	 * @param string $unbound  merchant_ref for sessions stored without their order, or '' to leave them out.
	 * @return array
	 */
	public static function owned( array $sessions, $order_id, $unbound = '' ) {
		$out = array();
		foreach ( self::normalize( $sessions ) as $session ) {
			if ( 0 === $session['order_id'] && '' === $session['merchant_ref'] && '' !== $unbound ) {
				$session['order_id']     = (int) $order_id;
				$session['merchant_ref'] = (string) $unbound;
			}
			if ( (int) $order_id === $session['order_id'] && CoolPay_WC_Session_Payload::names_order( $session['merchant_ref'], $order_id ) ) {
				$out[] = $session;
			}
		}
		return $out;
	}

	/**
	 * The latest end time of the sessions (0 without sessions).
	 *
	 * @param array $sessions Sessions.
	 * @return int
	 */
	public static function latest_end( array $sessions ) {
		$ends = array_column( self::normalize( $sessions ), 'expires_at' );
		return array() === $ends ? 0 : (int) max( $ends );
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
	 * The list with new statuses from CoolPay reads (unknown IDs are left out). `completed` is final and is never
	 * overwritten; `expired` is written only over `open` (CoolPay turns an expired session into a completed one when a
	 * payment lands late, never the other way round).
	 *
	 * @param array $sessions Sessions.
	 * @param array $statuses Session ID => `open`|`completed`|`expired`.
	 * @return array
	 */
	public static function with_statuses( array $sessions, array $statuses ) {
		$sessions = self::normalize( $sessions );
		foreach ( $sessions as $i => $session ) {
			$new = $statuses[ $session['id'] ] ?? null;
			if ( self::COMPLETED === $new || ( self::EXPIRED === $new && self::OPEN === $session['status'] ) ) {
				$sessions[ $i ]['status'] = $new;
			}
		}
		return $sessions;
	}

	/**
	 * Whether a session's end time plus GRACE has passed (false when the end time is not known).
	 *
	 * @param array $session Session.
	 * @param int   $now     Unix time.
	 * @return bool
	 */
	public static function past_end( array $session, $now ) {
		return $session['expires_at'] > 0 && $session['expires_at'] + self::GRACE <= $now;
	}

	/**
	 * Whether a read status may be stored now: `expired` only once the session's end time plus GRACE has passed (before
	 * that, a late payment can still turn it into completed, so the session is read again).
	 *
	 * @param array  $session Stored session.
	 * @param string $status  Read status.
	 * @param int    $now     Unix time.
	 * @return bool
	 */
	public static function may_store( array $session, $status, $now ) {
		return self::EXPIRED !== $status || self::past_end( $session, $now );
	}

	/**
	 * Whether the store can read a session now: only sessions of its active mode.
	 *
	 * @param array  $session Session.
	 * @param string $mode    Active mode.
	 * @return bool
	 */
	private static function readable( array $session, $mode ) {
		return $session['mode'] === $mode;
	}

	/**
	 * Whether a session has ended, from stored data only (the callback path): completed, or past its end time plus
	 * GRACE. A live session of a store in test mode never ends by its clock (it cannot be read and may hold real money).
	 *
	 * @param array  $session Session.
	 * @param string $mode    Active mode.
	 * @param int    $now     Unix time.
	 * @return bool
	 */
	public static function has_ended( array $session, $mode, $now ) {
		if ( self::COMPLETED === $session['status'] ) {
			return true;
		}
		if ( 'live' === $session['mode'] && 'live' !== $mode ) {
			return false;
		}
		return self::past_end( $session, $now );
	}

	/**
	 * Whether every session of the order has ended (from stored data only, no CoolPay call). False without sessions.
	 *
	 * @param array  $sessions Sessions.
	 * @param string $mode     Active mode.
	 * @param int    $now      Unix time.
	 * @return bool
	 */
	public static function all_ended( array $sessions, $mode, $now ) {
		$sessions = self::normalize( $sessions );
		if ( array() === $sessions ) {
			return false;
		}
		foreach ( $sessions as $session ) {
			if ( ! self::has_ended( $session, $mode, $now ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the order can be cancelled after a status check: every session of the active mode was read as expired
	 * and is past its end time plus GRACE, and every sandbox session of a live store is past its end time plus GRACE.
	 * A live session of a store in test mode, a session that could not be read, and a completed session keep the order.
	 *
	 * @param array  $sessions Sessions.
	 * @param string $mode     Active mode.
	 * @param int    $now      Unix time.
	 * @return bool
	 */
	public static function all_expired( array $sessions, $mode, $now ) {
		$sessions = self::normalize( $sessions );
		if ( array() === $sessions ) {
			return false;
		}
		foreach ( $sessions as $session ) {
			if ( self::COMPLETED === $session['status'] || ! self::has_ended( $session, $mode, $now ) ) {
				return false;
			}
			if ( self::readable( $session, $mode ) && self::EXPIRED !== $session['status'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Sessions a status check should read: those of the active mode whose final status is not known yet, that is
	 * every open session (also one past its end time: only a read tells how it ended).
	 *
	 * @param array  $sessions Sessions.
	 * @param string $mode     Active mode.
	 * @return array
	 */
	public static function to_read( array $sessions, $mode ) {
		return array_values(
			array_filter(
				self::normalize( $sessions ),
				function ( $session ) use ( $mode ) {
					return self::readable( $session, $mode ) && self::OPEN === $session['status'];
				}
			)
		);
	}

	/**
	 * Whether the order still needs status checks: a session to read, a session not past its end time plus GRACE
	 * (also a sandbox session of a live store), or a live session of a store in test mode that is not completed (it
	 * needs no read now, but it keeps the order until the store is back in live mode).
	 *
	 * @param array  $sessions Sessions.
	 * @param string $mode     Active mode.
	 * @param int    $now      Unix time.
	 * @return bool
	 */
	public static function any_unsettled( array $sessions, $mode, $now ) {
		if ( array() !== self::to_read( $sessions, $mode ) ) {
			return true;
		}
		foreach ( self::normalize( $sessions ) as $session ) {
			// Not ended yet: a stored `expired` still within the grace, or a session this store cannot read.
			if ( self::COMPLETED !== $session['status'] && ! self::has_ended( $session, $mode, $now ) ) {
				return true;
			}
		}
		return false;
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
