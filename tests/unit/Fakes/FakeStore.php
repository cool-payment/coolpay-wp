<?php
/**
 * Test double: an order store over FakeOrder objects.
 *
 * @package CoolPay_For_WooCommerce
 */

/**
 * In-memory order store.
 */
final class FakeStore implements CoolPay_WC_Order_Store_Interface {

	/**
	 * Orders by ID.
	 *
	 * @var FakeOrder[]
	 */
	public $orders = array();

	/**
	 * merchant_ref => order ID.
	 *
	 * @var array
	 */
	public $refs = array();

	/**
	 * Whether lock() succeeds.
	 *
	 * @var bool
	 */
	public $lock_available = true;

	/**
	 * Calls, for assertions.
	 *
	 * @var array
	 */
	public $calls = array();

	/**
	 * Session returned by fetch_session() (null: unreadable).
	 *
	 * @var array|null
	 */
	/**
	 * Error thrown by find_order_id(), to stand for a database fault.
	 *
	 * @var Throwable|null
	 */
	public $throw_on_find = null;

	/**
	 * Locks currently held.
	 *
	 * @var array
	 */
	public $held = array();

	/**
	 * Adds an order.
	 *
	 * @param FakeOrder $order        Order.
	 * @param string    $merchant_ref Its merchant_ref.
	 * @return FakeOrder
	 */
	public function add( FakeOrder $order, $merchant_ref ) {
		$this->orders[ $order->get_id() ] = $order;
		$this->refs[ $merchant_ref ]      = $order->get_id();
		return $order;
	}

	/**
	 * Lookup.
	 *
	 * @param string $merchant_ref merchant_ref.
	 * @return int|null
	 */
	public function find_order_id( $merchant_ref ) {
		$this->calls[] = 'find:' . $merchant_ref;
		if ( null !== $this->throw_on_find ) {
			throw $this->throw_on_find;
		}
		return $this->refs[ $merchant_ref ] ?? null;
	}

	/**
	 * Lock.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public function lock( $order_id ) {
		$this->calls[] = 'lock:' . $order_id;
		if ( ! $this->lock_available || isset( $this->held[ $order_id ] ) ) {
			return false;
		}
		$this->held[ $order_id ] = true;
		return true;
	}

	/**
	 * Unlock.
	 *
	 * @param int $order_id Order ID.
	 */
	public function unlock( $order_id ) {
		$this->calls[] = 'unlock:' . $order_id;
		unset( $this->held[ $order_id ] );
	}

	/**
	 * Load.
	 *
	 * @param int $order_id Order ID.
	 * @return FakeOrder|null
	 */
	public $merchant_codes = array();

	public function remember_merchant_code( $mode, $code ) {
		$known                         = $this->merchant_codes[ $mode ] ?? '';
		$this->merchant_codes[ $mode ] = $code;
		return $known;
	}

	public function load( $order_id ) {
		$this->calls[] = 'load:' . $order_id;
		return $this->orders[ $order_id ] ?? null;
	}

	/**
	 * Session read.
	 *
	 * @param string $session_id Session ID.
	 * @return array|null
	 */}
