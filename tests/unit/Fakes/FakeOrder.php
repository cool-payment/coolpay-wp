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
	 * Constructor.
	 *
	 * @param int    $id         Order ID.
	 * @param int    $amount     Total in rupiah.
	 * @param string $status     WooCommerce status.
	 * @param string $session_id Session ID.
	 */
	public function __construct( $id, $amount, $status = 'pending', $session_id = 'sess-1' ) {
		$this->session_id = $session_id;
		$this->state      = array(
			'id'                 => $id,
			'status'             => $status,
			'paid'               => false,
			'paid_reference'     => '',
			'amount'             => $amount,
			'mode'               => 'sandbox',
			'processed'          => array(),
			'session_expires_at' => time() + 3600,
		);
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
		return $this->state;
	}

	/**
	 * Session ID.
	 *
	 * @return string
	 */
	public function get_session_id() {
		return $this->session_id;
	}

	/**
	 * Applies a decision.
	 *
	 * @param array  $decision Decision.
	 * @param array  $event    Event.
	 * @param string $source   Source.
	 */
	public function apply( array $decision, array $event, $source ) {
		$this->applied[] = array( $decision['action'], $decision['reason'], $event['reference'] ?? '', $source );
		if ( ! empty( $decision['record'] ) ) {
			$this->state['processed'][] = CoolPay_WC_Payment_State::event_key( $event );
		}
		switch ( $decision['action'] ) {
			case CoolPay_WC_Payment_State::COMPLETE:
				$this->state['paid']           = true;
				$this->state['paid_reference'] = $event['reference'];
				$this->state['status']         = 'processing';
				$this->notes[]                 = 'paid ' . $event['reference'];
				break;
			case CoolPay_WC_Payment_State::DUPLICATE:
				$this->notes[] = 'Pembayaran ganda ' . $event['reference'];
				break;
			case CoolPay_WC_Payment_State::HOLD:
				$this->state['status'] = 'on-hold';
				break;
			case CoolPay_WC_Payment_State::FAIL:
				$this->state['status'] = 'failed';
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
