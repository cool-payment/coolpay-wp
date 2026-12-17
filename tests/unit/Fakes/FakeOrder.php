<?php
/**
 * Test double: an order that applies decisions to an in-memory state, like the WooCommerce adapter does.
 *
 * @package CoolPay_For_WooCommerce
 */

/**
 * In-memory order.
 */
final class FakeOrder implements CoolPay_WC_Order_Interface {

	/**
	 * State as CoolPay_WC_Payment_State expects it.
	 *
	 * @var array
	 */
	public $state;

	/**
	 * Session ID.
	 *
	 * @var string
	 */
	public $session_id;

	/**
	 * Applied decisions as [action, reason, reference, source].
	 *
	 * @var array
	 */
	public $applied = array();

	/**
	 * Order notes.
	 *
	 * @var array
	 */
	public $notes = array();

	/**
	 * The current session (the single session fields of the adapter), or null.
	 *
	 * @var array|null
	 */
	public $current = null;

	/**
	 * Number of apply() calls that throw first, to stand for a database fault.
	 *
	 * @var int
	 */
	public $fail_apply = 0;

	/**
	 * Number of times WooCommerce's "payment complete" step fails after the payment was claimed (another plugin's
	 * hook threw and WooCommerce returned false).
	 *
	 * @var int
	 */
	public $fail_complete = 0;

	/**
	 * Number of times a hook on the "payment received" note throws after the note was written.
	 *
	 * @var int
	 */
	public $fail_note = 0;

	/**
	 * The claimed payment event, for unfinished_payment().
	 *
	 * @var array|null
	 */
	public $claimed = null;

	/**
	 * Reference whose "payment received" note was written.
	 *
	 * @var string
	 */
	public $noted = '';

	/**
	 * Tokens of recorded sessions, by session ID.
	 *
	 * @var array
	 */
	public $tokens = array();

	/**
	 * Constructor.
	 *
	 * @param int    $id         Order ID.
	 * @param int    $amount     Total in rupiah.
	 * @param string $status     WooCommerce status.
	 * @param string $session_id Session ID.
	 */
	public function __construct( $id, $amount, $status = 'pending', $session_id = 'sess-1', $mode = 'sandbox' ) {
		$this->session_id = $session_id;
		$this->state      = array(
			'id'             => $id,
			'status'         => $status,
			'paid'           => false,
			'paid_reference' => '',
			'amount'         => $amount,
			'currency'       => 'IDR',
			'sessions'       => null === $session_id ? array() : array(
				array(
					'id'         => $session_id,
					'mode'       => $mode,
					'amount'     => $amount,
					'expires_at' => time() + 3600,
					'attempt'    => 1,
					'status'     => 'open',
				),
			),
			'processed'      => array(),
		);
		$this->current = null === $session_id ? null : $this->state['sessions'][0];
	}

	/**
	 * Adds a session (a newer attempt) to the order.
	 */
	public function add_session( $id, array $fields = array() ) {
		$this->state['sessions'][] = $fields + array(
			'id'         => $id,
			'mode'       => 'sandbox',
			'amount'     => $this->state['amount'],
			'expires_at' => time() + 3600,
			'attempt'    => count( $this->state['sessions'] ) + 1,
			'status'     => 'open',
		);
		return $this;
	}

	public function update_session_statuses( array $statuses ) {
		$this->state['sessions'] = CoolPay_WC_Sessions::with_statuses( $this->get_state()['sessions'], $statuses );
	}

	public function record_session( array $session, array $details ) {
		$this->state['sessions'] = CoolPay_WC_Sessions::add( $this->get_state()['sessions'], $session );
		$this->current           = $session;
		$this->tokens[ $session['id'] ] = $details['token'];
	}

	public function note_ignored_live_payment( array $event, $reason ) {
		$key = 'IGNORED_LIVE:' . CoolPay_WC_Payment_State::event_key( $event );
		if ( in_array( $key, $this->state['processed'], true ) ) {
			return false;
		}
		$this->state['processed'][] = $key;
		$this->notes[]              = 'ignored live ' . $event['reference'] . ' ' . $event['amount'] . ' ' . $reason;
		return true;
	}

	/**
	 * Order ID.
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->state['id'];
	}

	/**
	 * State.
	 *
	 * @return array
	 */
	public function get_state() {
		$state             = $this->state;
		$state['sessions'] = CoolPay_WC_Sessions::with_current( $state['sessions'], null === $this->current ? array() : $this->current );
		$state['live_payment_review'] = (bool) preg_grep( '/^IGNORED_LIVE:/', $state['processed'] );
		// Claimed but not marked paid (state 'paid' is the "really paid" flag here).
		$state['unfinished_reference'] = '' !== $state['paid_reference'] && ! $state['paid'] ? $state['paid_reference'] : '';
		return $state;
	}

	public function unfinished_payment() {
		return '' === $this->get_state()['unfinished_reference'] ? null : $this->claimed;
	}

	/**
	 * Applies a decision.
	 *
	 * @param array  $decision Decision.
	 * @param array  $event    Event.
	 * @param string $source   Source.
	 */
	public function apply( array $decision, array $event, $source ) {
		if ( $this->fail_apply > 0 ) {
			--$this->fail_apply;
			throw new RuntimeException( 'Order ' . $this->get_id() . ': database error' );
		}
		$this->applied[] = array( $decision['action'], $decision['reason'], $event['reference'] ?? '', $source );
		if ( ! empty( $decision['record'] ) ) {
			$this->state['processed'][] = CoolPay_WC_Payment_State::event_key( $event );
		}
		switch ( $decision['action'] ) {
			case CoolPay_WC_Payment_State::COMPLETE:
				if ( 'resume' !== $decision['reason'] ) {
					$this->state['paid_reference'] = $event['reference'];
					$this->claimed                 = $event;
				}
				if ( $this->noted !== $event['reference'] ) {
					$this->noted   = $event['reference'];
					$this->notes[] = 'paid ' . $event['reference'];
					if ( $this->fail_note > 0 ) {
						--$this->fail_note;
						throw new Error( 'A woocommerce_order_note_added hook failed.' );
					}
				}
				if ( ! $this->state['paid'] ) {
					if ( $this->fail_complete > 0 ) {
						--$this->fail_complete;
						throw new RuntimeException( 'Order ' . $this->get_id() . ': WooCommerce did not complete payment ' . $event['reference'] . ' (payment_complete failed).' );
					}
					$this->state['paid']   = true;
					$this->state['status'] = 'processing';
				}
				break;
			case CoolPay_WC_Payment_State::DUPLICATE:
				$this->notes[] = 'Pembayaran ganda ' . $event['reference'];
				break;
			case CoolPay_WC_Payment_State::HOLD:
				$this->state['status'] = 'on-hold';
				break;
			case CoolPay_WC_Payment_State::CANCEL:
				$this->state['status'] = 'cancelled';
				break;
			case CoolPay_WC_Payment_State::NOTE:
				$this->notes[] = $decision['reason'];
				break;
		}
	}

	/**
	 * The actions applied so far.
	 *
	 * @return array
	 */
	public function actions() {
		return array_map(
			function ( $applied ) {
				return $applied[0] . ':' . $applied[1];
			},
			$this->applied
		);
	}
}
