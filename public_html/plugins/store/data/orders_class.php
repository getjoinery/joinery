<?php

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
$settings = Globalvars::get_instance();
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));

class OrderException extends SystemBaseException {}

class Order extends SystemBase {	public static $prefix = 'ord';
	public static $tablename = 'ord_orders';
	public static $access_class = 'personal';
	public static $pkey_column = 'ord_order_id';

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'The user\'s purchase orders.';
	public static $ai_excluded_fields = ['ord_raw_response', 'ord_raw_cart', 'ord_serialized_cart', 'ord_error', 'ord_stripe_session_id', 'ord_stripe_payment_intent_id', 'ord_stripe_charge_id', 'ord_stripe_invoice_id', 'ord_stripe_subscription_id_temp', 'ord_paypal_order_id'];

	protected static $foreign_key_actions = [
		'ord_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED]
	];

	public const STATUS_UNPAID = 1;
	public const STATUS_PAID = 2;
	public const STATUS_ERROR = 3;

		/**
	 * Field specifications define database column properties and validation rules
	 * 
	 * Database schema properties (used by update_database):
	 *   'type' => 'varchar(255)' | 'int4' | 'int8' | 'text' | 'timestamp' | 'bool' | etc.
	 *   'is_nullable' => true/false - Whether NULL values are allowed
	 *   'serial' => true/false - Auto-incrementing field
	 * 
	 * Validation and behavior properties (used by SystemBase):
	 *   'required' => true/false - Field must have non-empty value on save
	 *   'default' => mixed - Default value for new records (applied on INSERT only)
	 *   'zero_on_create' => true/false - Set to 0 when creating if NULL (INSERT only)
	 * 
	 * Note: Timestamp fields are auto-detected based on type for smart_get() and export_as_array()
	 */
	public static $field_specifications = array(
	    'ord_order_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'ord_usr_user_id' => array('type'=>'int4'),
	    'ord_timestamp' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'ord_total_cost' => array('type'=>'numeric(10,2)'),
	    'ord_billing_address_id' => array('type'=>'int4'),
	    'ord_stripe_session_id' => array('type'=>'varchar(70)'),
	    'ord_stripe_payment_intent_id' => array('type'=>'varchar(32)'),
	    'ord_raw_response' => array('type'=>'text'),
	    'ord_raw_cart' => array('type'=>'text'),
	    'ord_serialized_cart' => array('type'=>'text'),
	    'ord_status' => array('type'=>'int4'),
	    'ord_error' => array('type'=>'varchar(255)'),
	    'ord_refund_amount' => array('type'=>'numeric(10,2)'),
	    'ord_refund_time' => array('type'=>'timestamp(6)'),
	    'ord_refund_note' => array('type'=>'varchar(255)'),
	    'ord_stripe_charge_id' => array('type'=>'varchar(64)'),
	    'ord_stripe_invoice_id' => array('type'=>'varchar(64)'),
	    'ord_test_mode' => array('type'=>'bool', 'default'=>false),
	    'ord_stripe_subscription_id_temp' => array('type'=>'varchar(255)'),
	    'ord_paypal_order_id' => array('type'=>'varchar(64)', 'is_nullable'=>true),
	    'ord_payment_method' => array('type'=>'varchar(32)', 'is_nullable'=>true),
	);

function is_stripe_order(){
		if($this->get('ord_stripe_session_id') || $this->get('ord_stripe_payment_intent_id') || $this->get('ord_stripe_charge_id') || $this->get('ord_stripe_invoice_id')){
			return true;
		}
		else{
			return false;
		}
	}

	/*
	function save_serialized_cart($cart){
		$cart_serialized = serialize($cart->get_items());

		$dbhelper = DbConnector::get_instance(); 
		$dblink = $dbhelper->get_db_link();
		$sql = 'UPDATE ord_orders SET ord_serialized_cart=:ord_serialized_cart WHERE ord_order_id='.$this->key;
		try{
			$q = $dblink->prepare($sql);
			$q->bindParam(':ord_serialized_cart', $cart_serialized, PDO::PARAM_STR);
			$q->execute();
		}
		catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}		
		
		return $cart_serialized;
	}
	*/

	/**
	 * Run $fn holding a lock on one gateway payment reference (a Stripe
	 * Checkout session id, a PayPal order or subscription id). The buyer's
	 * return and the gateway's webhook can arrive together, and a return can be
	 * followed twice: whoever holds the lock decides whether that payment's
	 * order exists yet, so it is made, and completed, once.
	 */
	public static function with_payment_lock(string $ref, callable $fn) {
		$dblink = DbConnector::get_instance()->get_db_link();
		// The one ahead may be waiting for the card company, which can take
		// longer than a page's time limit on a lock.
		DbConnector::without_time_limits(function () use ($dblink, $ref) {
			$lock = $dblink->prepare('SELECT pg_advisory_lock(hashtext(?))');
			$lock->execute(array('payment:' . $ref));
		});
		try {
			return $fn();
		} finally {
			$unlock = $dblink->prepare('SELECT pg_advisory_unlock(hashtext(?))');
			$unlock->execute(array('payment:' . $ref));
		}
	}

	/** Whether this order has been completed into its lines (a return has fulfilled it). */
	public function is_fulfilled(): bool {
		if (!$this->key) {
			return false;
		}
		return (new MultiOrderItem(array('odi_ord_order_id' => $this->key)))->count_all() > 0;
	}

	public static function GetByStripeSession($session_id) {
		$data = SingleRowFetch('ord_orders', 'ord_stripe_session_id',
			$session_id, PDO::PARAM_STR, SINGLE_ROW_ALL_COLUMNS);

		if ($data === NULL) {
			return NULL;
		}

		$order = new Order($data->ord_order_id);
		$order->load_from_data($data, array_keys(Order::$field_specifications));
		return $order;
	}
	
	public static function GetByStripePaymentIntent($payment_intent) {
		$data = SingleRowFetch('ord_orders', 'ord_stripe_payment_intent_id',
			$payment_intent, PDO::PARAM_STR, SINGLE_ROW_ALL_COLUMNS);

		if ($data === NULL) {
			return NULL;
		}

		$order = new Order($data->ord_order_id);
		$order->load_from_data($data, array_keys(Order::$field_specifications));
		return $order;
	}	

	public static function GetByStripeCharge($charge) {
		$data = SingleRowFetch('ord_orders', 'ord_stripe_charge_id',
			$charge, PDO::PARAM_STR, SINGLE_ROW_ALL_COLUMNS);

		if ($data === NULL) {
			return NULL;
		}

		$order = new Order($data->ord_order_id);
		$order->load_from_data($data, array_keys(Order::$field_specifications));
		return $order;
	}	

	/**
	 * Set the order's refund total from its lines and, when known, from what
	 * Stripe reports refunded on the order's own charge.
	 *
	 * An order is paid by up to two kinds of Stripe payment: the charge for its
	 * one-time lines (ord_stripe_charge_id or ord_stripe_payment_intent_id) and
	 * each subscription line's own invoices. A refund of the order's charge can
	 * also be made in Stripe's dashboard, and a chargeback lost, where no line
	 * records it, so that part is the larger of the one-time lines' recorded
	 * refunds and Stripe's figure. Subscription lines' refunds are added on top.
	 *
	 * @param float|null $order_charge_back all that went back on the order's own
	 *        charge (StripeHelper::amount_gone_back()), in currency units; null
	 *        when not at hand.
	 */
	public function refresh_refund_amount(?float $order_charge_back = null) {
		$one_time = 0.0;
		$subscriptions = 0.0;
		foreach (new MultiOrderItem(array('odi_ord_order_id' => $this->key)) as $line) {
			if ($line->get('odi_is_subscription')) {
				$subscriptions += (float)$line->get('odi_refund_amount');
			} else {
				$one_time += (float)$line->get('odi_refund_amount');
			}
		}
		$charge_part = ($order_charge_back === null) ? $one_time : max($one_time, $order_charge_back);
		$this->set('ord_refund_amount', round($charge_part + $subscriptions, 2));
	}

	/**
	 * Money went back on this order's own payment away from this site (a refund
	 * in the provider's dashboard, a chargeback lost): record it and act on it,
	 * as one write, and tell the member what ended once that is kept. Run again
	 * with the same figure, it changes nothing.
	 *
	 * @param float  $total all that has gone back on that payment so far, in currency units
	 * @param string $note  where it went back, kept on each line it covers
	 */
	public function money_went_back(float $total, string $note): void {
		// A refund this site is making itself is recorded first (OrderItem::refund_payment()).
		$ended = self::with_payment_lock('refund:' . (int)$this->key, function () use ($total, $note) {
			return DbConnector::transaction(function () use ($total, $note) {
				$this->refresh_refund_amount($total);
				if (!$this->get('ord_refund_time')) {
					$this->set('ord_refund_time', gmdate('Y-m-d H:i:s'));
				}
				$this->save();
				return $this->settle_refunds($note);
			});
		});
		foreach ($ended as list($line, $taken)) {
			$line->tell_taken_back($taken);
		}
	}

	/**
	 * Take back what this order's lines bought with money that has all gone
	 * back (OrderItem::take_back()): each line the order's refund total
	 * covers and that does not say so itself. One that does was settled then,
	 * and what a person gave back since stays. Returns what to tell
	 * (OrderItem::tell_taken_back()), [line, what take_back() returned] for each line.
	 */
	private function settle_refunds(string $note): array {
		$ended = array();
		foreach ($this->get_order_items() as $line) {
			if ($line->refund_unsettled()) {
				$ended[] = array($line, $line->take_back(null, $note));
			}
		}
		return $ended;
	}

	function permanent_delete($debug = false){
		if (!$this->key) {
			return true;   // never saved, or deleted already: nothing to remove
		}
		//REMOVE ALL ORDER ITEMS FIRST
		$order_items = $this->get_order_items();
		foreach($order_items as $order_item) {
			$order_item->permanent_delete();
		}
		parent::permanent_delete($debug);
	}

	/** Whether it is an order and not an attempt: paid itself, or holding a line that was (MultiOrder's 'paid'). */
	public function was_paid(): bool {
		return $this->key && (new MultiOrder(array('order_id' => (int)$this->key, 'paid' => true)))->count_all() > 0;
	}

	function get_order_items() {
		// An order without a key has no lines: -1 matches none, NULL would match every line there is.
		$multi_order_item = new MultiOrderItem(array('order_id' => (int)($this->key ?? -1)));
		$multi_order_item->load();
		return $multi_order_item;
	}
	
}

class MultiOrder extends SystemMultiBase {
	protected static $model_class = 'Order';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['order_id'])) {
			$filters['ord_order_id'] = [$this->options['order_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['user_id'])) {
			$filters['ord_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['event_id'])) {
			$filters['ord_evt_event_id'] = [$this->options['event_id'], PDO::PARAM_INT];
		}

		// Pairs, not keys: with both given, both ends hold.
		if (isset($this->options['created_before'])) {
			$filters[] = ['ord_timestamp', SqlCondition::bind('< ?', (string)$this->options['created_before'])];
		}

		if (isset($this->options['created_after'])) {
			$filters[] = ['ord_timestamp', SqlCondition::bind('>= ?', (string)$this->options['created_after'])];
		}

		if (isset($this->options['test_mode'])) {
			if ($this->options['test_mode'] == true) {
				$filters['ord_test_mode'] = "IS TRUE";
			} else {
				$filters['ord_test_mode'] = "IS NOT TRUE";
			}
		}

		// What its buyer calls an order of theirs: one that was paid, or that
		// holds a line that was, whatever the order itself says. An attempt
		// whose card was declined is neither.
		if (!empty($this->options['paid'])) {
			$filters['(ord_status'] = SqlCondition::bind(
				'= ? OR ord_order_id IN (SELECT odi_ord_order_id FROM odi_order_items WHERE odi_status = ?))',
				Order::STATUS_PAID, OrderItem::STATUS_PAID);
		}

		if (isset($this->options['order_finished'])) {
			if ($this->options['order_finished']) {
				$filters['ord_order_id'] = SqlCondition::bind('IN (SELECT odi_ord_order_id FROM odi_order_items WHERE odi_status = ?)', OrderItem::STATUS_PAID);
			} else {
				$filters['ord_order_id'] = SqlCondition::bind('IN (SELECT odi_ord_order_id FROM odi_order_items WHERE odi_status = ? OR odi_status = ?)', OrderItem::STATUS_UNPAID, OrderItem::STATUS_ERROR);
			}
		}

		return $this->_get_resultsv2('ord_orders', $filters, $this->order_by, $only_count, $debug);
	}

	// CHANGED: Updated load method

	// NEW: Added count_all method

}

?>
