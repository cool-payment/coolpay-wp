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
	 * Number of apply() calls that throw first, to stand for a database fault before anything was written.
	 *
	 * @var int
	 */
	public $fail_apply = 0;

	/**
	 * Number of times saving the claim of a payment fails (nothing of the payment is written then).
	 *
	 * @var int
	 */
	public $fail_claim = 0;

	/**
	 * Number of times a note is not saved (the database refused the note row).
	 *
	 * @var int
	 */
	public $fail_note_write = 0;

	/**
	 * Number of times a hook on a note throws after the note was written.
	 *
	 * @var int
	 */
	public $fail_note = 0;

	/**
	 * Number of times WooCommerce's "payment complete" step fails after the payment was claimed (another plugin's
	 * hook threw and WooCommerce returned false, or a database write in its save failed).
	 *
	 * @var int
	 */
	public $fail_complete = 0;

	/**
	 * Number of times saving the record of a duplicate payment or a hold fails (after its note).
	 *
	 * @var int
	 */
	public $fail_record = 0;

	/**
	 * The claimed payment event, for unfinished_payment().
	 *
	 * @var array|null
	 */
	public $claimed = null;

	/**
	 * Markers of the notes written (one note per marker, like the adapter's note marker).
	 *
	 * @var array
	 */
	public $markers = array();

	/**
	 * Number of `coolpay_duplicate_payment` actions fired.
	 *
	 * @var int
	 */
	public $duplicate_actions = 0;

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
			'id'                 => $id,
			'status'             => $status,
			'paid'               => false,
			'paid_reference'     => '',
			'transaction_id'     => '',
			'amount'             => $amount,
			'currency'           => 'IDR',
			'sessions'           => null === $session_id ? array() : array(
				array(
					'id'           => $session_id,
					'mode'         => $mode,
					'amount'       => $amount,
					'expires_at'   => time() + 3600,
					'attempt'      => 1,
					'status'       => 'open',
					'order_id'     => $id,
					'merchant_ref' => 'WC-' . $id,
				),
			),
			'processed'          => array(),
			'duplicates'         => array(),
			'mismatch_reference' => '',
		);
		$this->current = null === $session_id ? null : $this->state['sessions'][0];
	}

	/**
	 * Adds a session (a newer attempt) to the order.
	 */
	public function add_session( $id, array $fields = array() ) {
		$this->state['sessions'][] = $fields + array(
			'id'           => $id,
			'mode'         => 'sandbox',
			'amount'       => $this->state['amount'],
			'expires_at'   => time() + 3600,
			'attempt'      => count( $this->state['sessions'] ) + 1,
			'status'       => 'open',
			'order_id'     => $this->state['id'],
			'merchant_ref' => 'WC-' . $this->state['id'],
		);
		return $this;
	}

	public function update_session_statuses( array $statuses ) {
		$this->state['sessions'] = CoolPay_WC_Sessions::with_statuses( $this->get_state()['sessions'], $statuses );
	}

	public function record_session( array $session, array $details ) {
		$session                += array(
			'order_id'     => $this->state['id'],
			'merchant_ref' => (string) $details['merchant_ref'],
		);
		$this->state['sessions'] = CoolPay_WC_Sessions::add( $this->get_state()['sessions'], $session );
		$this->current           = $session;
		$this->tokens[ $session['id'] ] = $details['token'];
	}

	public function note_ignored_live_payment( array $event, $reason ) {
		$key = 'IGNORED_LIVE:' . $this->state['id'] . ':' . CoolPay_WC_Payment_State::event_key( $event );
		if ( ! in_array( $key, $this->state['processed'], true ) ) {
			$this->state['processed'][] = $key;
		}
		return $this->note_once( 'live:' . CoolPay_WC_Payment_State::event_key( $event ), 'ignored live ' . $event['reference'] . ' ' . $event['amount'] . ' ' . $reason );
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
		$state                         = $this->state;
		$state['sessions']             = CoolPay_WC_Sessions::with_current( $state['sessions'], null === $this->current ? array() : $this->current + array( 'order_id' => $state['id'], 'merchant_ref' => 'WC-' . $state['id'] ) );
		$state['merchant_refs']        = array_values( array_unique( array_column( $state['sessions'], 'merchant_ref' ) ) );
		$state['live_payment_review']  = CoolPay_WC_Order_Adapter::live_review_in( $state['processed'], $state['id'], false );
		// Claimed but not marked paid (state 'paid' is the "really paid" flag here).
		$state['unfinished_reference'] = '' !== $state['paid_reference'] && ! $state['paid'] ? $state['paid_reference'] : '';
		return $state;
	}

	public function unfinished_payment() {
		return '' === $this->get_state()['unfinished_reference'] ? null : $this->claimed;
	}

	public function holds_outcome( $reference ) {
		return CoolPay_WC_Payment_State::holds_outcome( $this->get_state(), $reference );
	}

	/**
	 * Adds a note once per marker, like the adapter (the marker is saved in the same row as the note).
	 *
	 * @param string $marker Marker.
	 * @param string $text   Note.
	 * @return bool Whether the note was added now.
	 */
	private function note_once( $marker, $text ) {
		if ( isset( $this->markers[ $marker ] ) ) {
			return false;
		}
		if ( $this->fail_note_write > 0 ) {
			--$this->fail_note_write;
			throw new RuntimeException( 'Order ' . $this->get_id() . ': the note ' . $marker . ' was not saved (database error).' );
		}
		$this->markers[ $marker ] = true;
		$this->notes[]            = $text;
		if ( $this->fail_note > 0 ) {
			--$this->fail_note;
			throw new Error( 'A woocommerce_order_note_added hook failed.' );
		}
		return true;
	}

	/**
	 * Throws for a failed write when a counter says so.
	 *
	 * @param string $counter Property name.
	 * @param string $what    What failed.
	 */
	private function maybe_fail( $counter, $what ) {
		if ( $this->$counter > 0 ) {
			--$this->$counter;
			throw new RuntimeException( 'Order ' . $this->get_id() . ': ' . $what . ' is not saved (database error).' );
		}
	}

	/**
	 * Applies a decision with the adapter's order of steps: each step can run again, the outcome comes last.
	 *
	 * @param array  $decision Decision.
	 * @param array  $event    Event.
	 * @param string $source   Source.
	 */
	public function apply( array $decision, array $event, $source ) {
		$this->maybe_fail( 'fail_apply', 'the order' );
		$this->applied[] = array( $decision['action'], $decision['reason'], $event['reference'] ?? '', $source );
		$reference       = (string) ( $event['reference'] ?? '' );
		switch ( $decision['action'] ) {
			case CoolPay_WC_Payment_State::COMPLETE:
				if ( $this->state['paid_reference'] !== $reference ) {
					$this->maybe_fail( 'fail_claim', 'the claim' );
					$this->state['paid_reference'] = $reference;
					$this->claimed                 = $event;
				}
				$this->note_once( 'paid:' . $reference, 'paid ' . $reference );
				if ( ! $this->state['paid'] ) {
					if ( $this->fail_complete > 0 ) {
						--$this->fail_complete;
						throw new RuntimeException( 'Order ' . $this->get_id() . ': WooCommerce did not complete payment ' . $reference . ' (payment_complete failed).' );
					}
					$this->state['paid']           = true;
					$this->state['status']         = 'processing';
					$this->state['transaction_id'] = $reference;
				}
				break;
			case CoolPay_WC_Payment_State::DUPLICATE:
				$this->note_once( 'duplicate:' . $reference, 'Pembayaran ganda ' . $reference );
				if ( in_array( $reference, $this->state['duplicates'], true ) ) {
					break;
				}
				$this->maybe_fail( 'fail_record', 'the duplicate payment' );
				$this->state['duplicates'][] = $reference;
				++$this->duplicate_actions;
				break;
			case CoolPay_WC_Payment_State::HOLD:
				$this->note_once( 'hold:' . $reference, 'hold ' . $reference );
				$this->state['status'] = 'on-hold';
				$this->maybe_fail( 'fail_record', 'the held payment' );
				$this->state['mismatch_reference'] = $reference;
				break;
			case CoolPay_WC_Payment_State::CANCEL:
				$this->note_once( 'cancel:' . $reference, 'cancel ' . $reference );
				$this->state['status'] = 'cancelled';
				break;
			case CoolPay_WC_Payment_State::NOTE:
				$this->note_once( 'note:' . $decision['reason'] . ':' . CoolPay_WC_Payment_State::event_key( $event ), $decision['reason'] );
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
