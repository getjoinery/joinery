<?php
/** @joinery-test
 * name: order_refund
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A refund comes out of the payment that paid the line (B125, B151).
 *
 * specs/easy_signup_completion.md WP1b: a subscription line is refunded from
 * the subscription's own latest invoice, never the order's one-time charge; a
 * subscription-only order can be refunded at all; a refund can cancel the
 * subscription with it; the order's refund total is the lines' refunds, in
 * cents, not rounded to whole units.
 *
 * A refund the order page finds at Stripe is recorded and takes nothing back:
 * the page is a view. A button beside the line does, once, for whoever may
 * write an order line. A line that was never paid has no part in its order's
 * refund.
 *
 * The buyer gets one email for a refund made here (RefundEmail), which names a
 * plan that ends with it; the provider's event about that refund sends nothing.
 * What a refund does to an event's ticket: event_manager's event_refund_test.php.
 *
 * All of a subscription's latest payment going back, once it is over, is
 * announced (subscription.refunded); a part of it, or a refund of one that runs
 * on, is not.
 *
 * A test-mode line whose payment Stripe's test account no longer holds
 * (its test data cleared, or the test keys moved) is closed here instead:
 * recorded refunded, or a subscription ended, with nothing asked of Stripe and
 * nobody emailed. A live payment Stripe cannot find is never closed so.
 *
 * Stripe is doubled through OrderItem's stripe_helper() seam; nothing
 * reaches Stripe.
 *
 * Run: php plugins/store/tests/order_refund_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));

// What Stripe answers for something its account does not hold.
function rf_missing(string $what) {
	return \Stripe\Exception\InvalidRequestException::factory('No such ' . $what, 404, null, null, null, 'resource_missing');
}

class RfFakeSubscriptions {
	public $invoices = array();
	public $gone = array();   // subscription id => true: the account no longer holds it
	public function retrieve($id, $params = array()) {
		if (isset($this->gone[$id])) { throw rf_missing('subscription: ' . $id); }
		$invoice = $this->invoices[$id] ?? array('id' => 'in_none', 'object' => 'invoice', 'charge' => null, 'number' => null, 'created' => time());
		return \Stripe\Subscription::constructFrom(array('id' => $id, 'object' => 'subscription', 'latest_invoice' => $invoice));
	}
}

class RfStripe extends StripeHelper {
	public $charges = array();
	public $disputes = array();   // charge id => what is returned for its disputes
	public $intents = array();
	public $refunds = array();
	public $cancels = array();
	public $refuse_cancel = false;
	public $throw_cancel = '';
	public $ends_plans = false;
	public $subscriptions;
	public function __construct() {
		$this->test_mode = true;
		$this->subscriptions = new RfFakeSubscriptions();
		$client = new stdClass();
		$client->subscriptions = $this->subscriptions;
		$prop = new ReflectionProperty('StripeHelper', 'stripe');
		$prop->setValue($this, $client);
	}
	public function add_charge($id, $amount_cents) {
		$this->charges[$id] = \Stripe\Charge::constructFrom(array('id' => $id, 'object' => 'charge', 'amount' => $amount_cents, 'amount_refunded' => 0));
	}
	// A fresh copy each time, as Stripe answers: a refund made after the read
	// does not change the copy already in hand.
	public $gone = array();   // charge id => true: the account no longer holds it
	public function get_charge($id) {
		if (isset($this->gone[$id])) { throw rf_missing('charge: ' . $id); }
		return clone $this->charges[$id];
	}
	protected function get_disputes(string $charge_id): iterable { return $this->disputes[$charge_id] ?? array(); }
	public function get_charge_from_payment_intent($id) { return isset($this->intents[$id]) ? clone $this->charges[$this->intents[$id]] : false; }
	public $locks_held = 0;   // while Stripe was asked for a refund
	public function refund_charge($id, $amount) {
		$this->locks_held = (int)DbConnector::get_instance()->get_db_link()->query("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND objsubid = 1
			AND pid = pg_backend_pid()")->fetchColumn();
		$this->refunds[] = array($id, $amount);
		$this->charges[$id]->amount_refunded += (int)round($amount * 100);
		return (object)array('id' => 're_' . count($this->refunds));
	}
	public function cancel_subscription($id, $type) {
		$this->cancels[] = array($id, $type);
		if ($this->throw_cancel !== '') { throw new Exception($this->throw_cancel); }
		return $this->refuse_cancel ? false : (object)array('id' => $id);
	}
	public function update_subscription_in_order_item($item) {
		$item->set('odi_subscription_status', 'canceled');
		$item->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s'));
		// The real one keeps a checked state, which ends the plan with it.
		$this->ends_plans ? $item->save_checked_state() : $item->save();
		return true;
	}
}

class RfOrderItem extends OrderItem {
	public static $stripe;
	protected function stripe_helper() { return self::$stripe; }
	protected function send_notice($to, array $values) {}
}

$admin = make_user('RfAdmin', 10);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
$buyer = make_user('RfBuyer');

require_once(__DIR__ . '/support/refund_template.php');
rt_refund_template();
$rf_sent = array();   // the templates sent to the buyer
$rf_said = array();   // what each refund email said
EmailSender::$capture = function ($template, $to, $vars, $message = null) use (&$rf_sent, &$rf_said, $buyer) {
	if ($to === $buyer->get('usr_email')) { $rf_sent[] = $template; }
	if ($template === 'order_refunded') { $rf_said[] = $vars + array('html' => $message ? $message->getHtmlBody() : ''); }
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });
$rf_money = function (float $amount): string { return CurrencyHelper::money($amount, (string)Globalvars::get_instance()->get_setting('site_currency')); };

function rf_order(array $fields) {
	global $buyer;
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $buyer->key);
	$order->set('ord_test_mode', true);
	foreach ($fields as $k => $v) { $order->set($k, $v); }
	$order->save();
	$order->load();
	harness_register_row('ord_orders', 'ord_order_id', $order->key);
	return $order;
}

function rf_line($order, $price, array $fields = array()) {
	global $buyer;
	$item = new OrderItem(NULL);
	$item->set('odi_ord_order_id', $order->key);
	$item->set('odi_pro_product_id', 999999003);
	$item->set('odi_usr_user_id', $buyer->key);
	$item->set('odi_price', $price);
	$item->set('odi_status', OrderItem::STATUS_PAID);
	$item->set('odi_is_subscription', false);
	foreach ($fields as $k => $v) { $item->set($k, $v); }
	$item->save();
	$item->load();
	harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);
	return new RfOrderItem((int)$item->key, TRUE);
}

function rf_throws(callable $fn): string {
	try { $fn(); } catch (Throwable $e) { return $e->getMessage(); }
	return '';
}

// ===========================================================================
section('A hosting order: a domain charge and a subscription paid by its own invoice');
// ===========================================================================
$stripe = new RfStripe();
RfOrderItem::$stripe = $stripe;
$stripe->add_charge('ch_domain', 2000);
$stripe->add_charge('ch_invoice', 1299);
$stripe->subscriptions->invoices['sub_host'] = array('id' => 'in_host', 'object' => 'invoice', 'charge' => 'ch_invoice', 'number' => 'INV-1', 'created' => time());

$order = rf_order(array('ord_stripe_charge_id' => 'ch_domain', 'ord_total_cost' => '32.99'));
$domain = rf_line($order, '20.00');
$hosting = rf_line($order, '12.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_host',
	'odi_payment_source' => 'stripe', 'odi_subscription_status' => 'active'));

$found = $stripe->refundable_charge_for_item($hosting);
check(($found['charge']->id ?? '') === 'ch_invoice' && $found['is_order_charge'] === false,
	'the hosting line is refunded from its subscription\'s invoice, not the domain charge', json_encode(array_keys($found)));
$found = $stripe->refundable_charge_for_item($domain);
check(($found['charge']->id ?? '') === 'ch_domain', 'the domain line from the order\'s charge');

$result = $domain->refund_payment(5, 'partial');
check($stripe->refunds === array(array('ch_domain', 5.0)), 'a partial domain refund goes to the domain charge', json_encode($stripe->refunds));
$domain->load();
check(abs((float)$domain->get('odi_refund_amount') - 5.0) < 0.001, 'and is recorded on its line');
check(abs($domain->refundable_amount($stripe->refundable_charge_for_item($domain)) - 15.0) < 0.001, 'which can refund 15.00 more');
$over = rf_throws(function () use ($domain) { $domain->refund_payment(16); });
check(strpos($over, 'at most 15.00') !== false && count($stripe->refunds) === 1,
	'more than is left is refused before Stripe is asked', $over);
check($rf_sent === array('order_refunded') && $rf_said[0]['amount'] === $rf_money(5) && $rf_said[0]['order_id'] === (int)$order->key && $rf_said[0]['what_ends'] === ''
	&& strpos($rf_said[0]['html'], $rf_money(5)) !== false, 'the buyer is emailed the amount, once: the refused one sends nothing', json_encode(array($rf_sent, $rf_said)));
check($stripe->locks_held > 0, 'Stripe is asked while the order is held, so its own event waits for the record', (string)$stripe->locks_held);

$rf_sent = $rf_said = array();
$result = $hosting->refund_payment(12.99, 'customer left', true);
check($rf_sent === array('order_refunded') && strpos($rf_said[0]['what_ends'], 'Subscription to ') === 0, 'one email tells the refund and the end of the subscription', json_encode(array($rf_sent, $rf_said)));
check(end($stripe->refunds) === array('ch_invoice', 12.99), 'the hosting refund goes to its invoice\'s charge', json_encode($stripe->refunds));
check($stripe->cancels === array(array('sub_host', 'immediate')), 'refund and cancel cancels the subscription now', json_encode($stripe->cancels));
check($result['cancelled'] === true, 'and says so');
$order->load();
check(abs((float)$order->get('ord_refund_amount') - 17.99) < 0.001,
	'the order\'s refund total is 17.99, in cents (B151)', (string)$order->get('ord_refund_amount'));

$order->refresh_refund_amount(8.0);
check(abs((float)$order->get('ord_refund_amount') - 20.99) < 0.001,
	'a larger refund of the domain charge made in Stripe\'s dashboard is counted', (string)$order->get('ord_refund_amount'));

// ===========================================================================
section('A subscription-only order can be refunded');
// ===========================================================================
$stripe->add_charge('ch_only', 1299);
$stripe->subscriptions->invoices['sub_only'] = array('id' => 'in_only', 'object' => 'invoice', 'charge' => 'ch_only', 'number' => 'INV-2', 'created' => time());
$sub_order = rf_order(array('ord_total_cost' => '12.99'));
$sub_line = rf_line($sub_order, '12.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_only', 'odi_payment_source' => 'stripe'));
$sub_line->refund_payment(12.99);
check(end($stripe->refunds) === array('ch_only', 12.99), 'from its invoice, with no charge on the order');
check($stripe->cancels === array(array('sub_host', 'immediate')), 'and without cancelling unless asked');

$stripe->subscriptions->invoices['sub_trial'] = array('id' => 'in_trial', 'object' => 'invoice', 'charge' => null, 'number' => null, 'created' => time());
$trial_line = rf_line($sub_order, '12.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_trial', 'odi_payment_source' => 'stripe'));
$why = rf_throws(function () use ($trial_line) { $trial_line->refund_payment(1); });
check(strpos($why, 'no payment to refund') !== false, 'a subscription with nothing paid says so', $why);

// ===========================================================================
section('What Stripe already knows, and a cancel Stripe refuses');
// ===========================================================================
$stripe->add_charge('ch_dash', 2000);
$stripe->charges['ch_dash']->amount_refunded = 800;   // refunded in Stripe's dashboard
$dash_order = rf_order(array('ord_stripe_charge_id' => 'ch_dash', 'ord_total_cost' => '20.00'));
$dash_line = rf_line($dash_order, '20.00');
$dash_line->refund_payment(5);
$dash_order->load();
check(abs((float)$dash_order->get('ord_refund_amount') - 13.0) < 0.001,
	'a refund here keeps an earlier dashboard refund in the order total (R6)', (string)$dash_order->get('ord_refund_amount'));

// A chargeback lost for a part: Stripe's refunded figure leaves it out (B598).
$stripe->add_charge('ch_sub_lost', 3000);
$stripe->charges['ch_sub_lost']->disputed = true;
$stripe->disputes['ch_sub_lost'] = array((object)array('id' => 'dp_sub', 'amount' => 1000, 'status' => 'lost'));
$stripe->subscriptions->invoices['sub_lost'] = array('id' => 'in_lost', 'object' => 'invoice', 'charge' => 'ch_sub_lost', 'number' => 'INV-L', 'created' => time());
$lost_sub = rf_line(rf_order(array('ord_total_cost' => '30.00')), '30.00', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_lost',
	'odi_payment_source' => 'stripe', 'odi_subscription_status' => 'active'));
check($lost_sub->refundable_amount($stripe->refundable_charge_for_item($lost_sub)) === 20.0, 'of a subscription\'s payment, what a chargeback took cannot be refunded again',
	(string)$lost_sub->refundable_amount($stripe->refundable_charge_for_item($lost_sub)));
$stripe->add_charge('ch_lost', 2000);
$stripe->charges['ch_lost']->disputed = true;
$stripe->disputes['ch_lost'] = array((object)array('id' => 'dp_lost', 'amount' => 600, 'status' => 'lost'),
	(object)array('id' => 'dp_open', 'amount' => 300, 'status' => 'under_review'));
$lost_order = rf_order(array('ord_stripe_charge_id' => 'ch_lost', 'ord_total_cost' => '20.00'));
$lost_line = rf_line($lost_order, '20.00');
$over = rf_throws(function () use ($lost_line) { $lost_line->refund_payment(15); });
check(strpos($over, 'at most 14.00') !== false, 'what a chargeback took cannot be refunded again; one not decided took nothing', $over);
$lost_line->refund_payment(14);
$lost_order->load();
check((float)$lost_order->get('ord_refund_amount') === 20.0 && (new RfOrderItem((int)$lost_line->key, TRUE))->refunded_in_full(),
	'the rest refunded here: the whole price is back', (string)$lost_order->get('ord_refund_amount'));

$stripe->add_charge('ch_nocancel', 1299);
$stripe->subscriptions->invoices['sub_nocancel'] = array('id' => 'in_nc', 'object' => 'invoice', 'charge' => 'ch_nocancel', 'number' => 'INV-3', 'created' => time());
$nc_order = rf_order(array('ord_total_cost' => '12.99'));
$nc_line = rf_line($nc_order, '12.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_nocancel', 'odi_payment_source' => 'stripe'));
$stripe->refuse_cancel = true;
$result = $nc_line->refund_payment(12.99, '', true);
$stripe->refuse_cancel = false;
$nc_line->load();
check(end($stripe->refunds) === array('ch_nocancel', 12.99) && abs((float)$nc_line->get('odi_refund_amount') - 12.99) < 0.001,
	'a refused cancel leaves the refund made and recorded (R8)');
check($result['cancelled'] === false && strpos((string)$result['cancel_error'], 'unable to cancel') !== false,
	'and is reported beside it', json_encode($result));

// The provider throwing, not answering no: the page used to say only that
// something went wrong, with the refund made.
$stripe->add_charge('ch_throws', 1299);
$stripe->subscriptions->invoices['sub_throws'] = array('id' => 'in_th', 'object' => 'invoice', 'charge' => 'ch_throws', 'number' => 'INV-4', 'created' => time());
$th_order = rf_order(array('ord_total_cost' => '12.99'));
$th_line = rf_line($th_order, '12.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_throws', 'odi_payment_source' => 'stripe'));
$stripe->throw_cancel = 'No such subscription: sub_throws';
$said = null;
try { $result = $th_line->refund_payment(12.99, '', true); } catch (Throwable $e) { $said = $e; }
$stripe->throw_cancel = '';
check($said === null && $result['refunded'] == 12.99 && $result['cancelled'] === false
	&& strpos((string)$result['cancel_error'], 'No such subscription') !== false,
	'a cancel the provider throws at leaves the refund made and says why', $said ? get_class($said) . ': ' . $said->getMessage() : json_encode($result));

// ===========================================================================
section('All of the current payment of a subscription that is over is announced');
// ===========================================================================
class RfHeard {
	public static $heard = array();
	public static function hear($signal, array $payload): void {
		if (strpos($signal, 'subscription.') === 0) { self::$heard[] = array($signal, (int)$payload['order_item_id']); }
	}
}
$rf_bus = new ReflectionProperty('SignalBus', 'subscribers_cache');
$rf_bus_was = $rf_bus->getValue();
$rf_bus->setValue(null, array('rf' => array('signals' => array('*'), 'class' => 'RfHeard', 'method' => 'hear')));
$rf_seq = 0;
/** A subscription paid $12.99 with what was refunded before; then $do(line). The signals sent, and the line's id. */
$rf_said = function (callable $do, float $before = 0) use ($stripe, &$rf_seq): array {
	$n = ++$rf_seq;
	$stripe->add_charge('ch_said' . $n, 1299);
	$stripe->subscriptions->invoices['sub_said' . $n] = array('id' => 'in_s' . $n, 'object' => 'invoice', 'charge' => 'ch_said' . $n, 'number' => 'INV-S' . $n, 'created' => time());
	$line = rf_line(rf_order(array('ord_total_cost' => '12.99')), '12.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_said' . $n,
		'odi_payment_source' => 'stripe', 'odi_subscription_status' => 'active'));
	if ($before) { $line->refund_payment($before); }
	RfHeard::$heard = array();
	$do($line);
	return array_map(function ($h) use ($line) { return $h[1] === (int)$line->key ? $h[0] : 'another line'; }, RfHeard::$heard);
};
$rf_tell = function ($line) { $line->set('odi_subscription_status', 'canceled'); $line->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s')); $line->save(); };
$is = $rf_said(function ($line) { $line->refund_payment(12.99, '', true); });
check(in_array('subscription.refunded', $is, true), 'the whole of it back with the cancel: subscription.refunded', json_encode($is));
$is = $rf_said(function ($line) { $line->refund_payment(7.99, '', true); }, 5);
check(in_array('subscription.refunded', $is, true), 'the rest of it, after an earlier part refund, is the whole of it', json_encode($is));
$is = $rf_said(function ($line) use ($rf_tell) { $rf_tell($line); $line->refund_payment(12.99); });
check($is === array('subscription.refunded'), 'so is a refund made after the subscription was cancelled', json_encode($is));
$is = $rf_said(function ($line) { $line->refund_payment(5, 'goodwill', true); });
check(!in_array('subscription.refunded', $is, true), 'a part of it with the cancel is not', json_encode($is));
$is = $rf_said(function ($line) { $line->refund_payment(12.99, 'goodwill'); });
check($is === array(), 'nor is all of it while the subscription runs on', json_encode($is));
$stripe->refuse_cancel = true;
$is = $rf_said(function ($line) { $line->refund_payment(12.99, '', true); });
$stripe->refuse_cancel = false;
check($is === array(), 'nor when the cancel was refused: it still runs', json_encode($is));
$rf_bus->setValue(null, $rf_bus_was);

// ===========================================================================
section('Other payments');
// ===========================================================================
$stripe->add_charge('ch_hosted', 4500);
$stripe->intents['pi_hosted'] = 'ch_hosted';
$hosted_order = rf_order(array('ord_stripe_payment_intent_id' => 'pi_hosted', 'ord_total_cost' => '45.00'));
$hosted_line = rf_line($hosted_order, '45.00');
$hosted_line->refund_payment(45);
check(end($stripe->refunds) === array('ch_hosted', 45.0), 'a Stripe Checkout order is refunded from its payment\'s charge');

$paypal_order = rf_order(array('ord_paypal_order_id' => 'PP-RF-1', 'ord_total_cost' => '10.00'));
$paypal_line = rf_line($paypal_order, '10.00');
$why = rf_throws(function () use ($paypal_line) { $paypal_line->refund_payment(1); });
check(strpos($why, 'PayPal') !== false, 'a PayPal order is sent to PayPal', $why);

$live_order = rf_order(array('ord_test_mode' => false, 'ord_stripe_charge_id' => 'ch_domain', 'ord_total_cost' => '20.00'));
$live_line = rf_line($live_order, '20.00');
$why = rf_throws(function () use ($live_line) { $live_line->refund_payment(1); });
check(strpos($why, 'live mode') !== false, 'a live order is not refunded from a site in test mode', $why);

// ===========================================================================
section('An order we will not fulfil: everything back, the subscription ended');
// ===========================================================================
$stripe->add_charge('ch_full_once', 39900);
$stripe->add_charge('ch_full_inv', 999);
$stripe->subscriptions->invoices['sub_full'] = array('id' => 'in_full', 'object' => 'invoice', 'charge' => 'ch_full_inv', 'number' => 'INV-9', 'created' => time());
$full_order = rf_order(array('ord_stripe_charge_id' => 'ch_full_once', 'ord_total_cost' => '408.99'));
$full_licence = rf_line($full_order, '399.00');
$full_hosting = rf_line($full_order, '9.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_full',
	'odi_subscription_status' => 'active'));
$cancels_before = count($stripe->cancels);
$rf_sent = array();
check(abs($full_licence->refund_in_full('refused') - 399.00) < 0.001 && end($stripe->refunds) === array('ch_full_once', 399.0),
	'a one-time line is refunded whole from the order\'s charge', json_encode(end($stripe->refunds)));
check(abs($full_hosting->refund_in_full('refused') - 9.99) < 0.001 && end($stripe->refunds) === array('ch_full_inv', 9.99)
	&& count($stripe->cancels) === $cancels_before + 1 && end($stripe->cancels)[0] === 'sub_full',
	'a subscription line is refunded from its invoice and cancelled now', json_encode(array(end($stripe->refunds), end($stripe->cancels))));
check(!$rf_sent, 'the store sends nothing: whoever will not fulfil the order tells the buyer', json_encode($rf_sent));
// The whole price back takes back what the line bought; a part refund does not.
$own_full = new Ownership(NULL);
$own_full->set('own_usr_user_id', $buyer->key); $own_full->set('own_tag', 'rf-test-licence');
$own_full->set('own_odi_order_item_id', $full_licence->key); $own_full->set('own_ord_order_id', $full_order->key);
$own_full->save(); $own_full->load();
harness_register_row('own_ownerships', 'own_ownership_id', $own_full->key);
$stripe->add_charge('ch_part', 5000);
$part_order = rf_order(array('ord_stripe_charge_id' => 'ch_part', 'ord_total_cost' => '50.00'));
$part_line = rf_line($part_order, '50.00');
$own_part = new Ownership(NULL);
$own_part->set('own_usr_user_id', $buyer->key); $own_part->set('own_tag', 'rf-test-part');
$own_part->set('own_odi_order_item_id', $part_line->key); $own_part->set('own_ord_order_id', $part_order->key);
$own_part->save(); $own_part->load();
harness_register_row('own_ownerships', 'own_ownership_id', $own_part->key);
$part_line->refund_payment(20);
check(!(new Ownership($own_part->key, TRUE))->get('own_revoked_time'), 'a part refund leaves what the line bought');
$part_line = new RfOrderItem((int)$part_line->key, TRUE);
$part_line->refund_payment(30);
check((bool)(new Ownership($own_part->key, TRUE))->get('own_revoked_time'), 'the rest of the price back revokes it');
// Part of it back in Stripe's dashboard, the rest here: whole all the same.
$stripe->add_charge('ch_both', 5000);
$both_order = rf_order(array('ord_stripe_charge_id' => 'ch_both', 'ord_total_cost' => '50.00'));
$both_line = rf_line($both_order, '50.00');
$own_both = new Ownership(NULL);
$own_both->set('own_usr_user_id', $buyer->key); $own_both->set('own_tag', 'rf-test-both');
$own_both->set('own_odi_order_item_id', $both_line->key); $own_both->set('own_ord_order_id', $both_order->key);
$own_both->save(); $own_both->load();
harness_register_row('own_ownerships', 'own_ownership_id', $own_both->key);
$stripe->charges['ch_both']->amount_refunded = 2000;
$both_line->refund_payment(30);
check((bool)(new Ownership($own_both->key, TRUE))->get('own_revoked_time'), 'so does the rest here after a part in Stripe\'s dashboard');
check((new RfOrderItem((int)$full_licence->key, TRUE))->revoke_ownerships() === 1
	&& (bool)(new Ownership($own_full->key, TRUE))->get('own_revoked_time'), 'revoke_ownerships revokes what is still held, once');
check((new RfOrderItem((int)$full_licence->key, TRUE))->revoke_ownerships() === 0, 'and nothing twice');

$refunds_before = count($stripe->refunds);
$again_licence = new RfOrderItem((int)$full_licence->key, TRUE);
$again_hosting = new RfOrderItem((int)$full_hosting->key, TRUE);
check($again_licence->refund_in_full('refused') === 0.0 && $again_hosting->refund_in_full('refused') === 0.0
	&& count($stripe->refunds) === $refunds_before && count($stripe->cancels) === $cancels_before + 1,
	'asked again, nothing is refunded or cancelled twice');

// ===========================================================================
section('A tier bought once goes with the whole price back');
// ===========================================================================
$rf_run = substr(bin2hex(random_bytes(4)), 0, 8);
harness_defer(function () use ($buyer) { SubscriptionTier::removeUserFromAllTiers($buyer->key); });
$rf_plan = function (string $name, int $level) use ($rf_run): array {
	$tier = new SubscriptionTier(NULL);
	foreach (array('sbt_name' => 'rf_' . $name . '_' . $rf_run, 'sbt_display_name' => 'RF ' . $name, 'sbt_tier_level' => $level, 'sbt_is_active' => true) as $k => $v) { $tier->set($k, $v); }
	$tier->save();
	$tier->load();
	harness_register_row('grp_groups', 'grp_group_id', $tier->get('sbt_grp_group_id'));
	harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', $tier->key);
	$product = new Product(NULL);
	foreach (array('pro_name' => harness_fixture_name('RF ' . $name), 'pro_link' => 'rf-' . $name . '-' . $rf_run, 'pro_is_active' => false,
		'pro_sbt_subscription_tier_id' => $tier->key) as $k => $v) { $product->set($k, $v); }
	$product->save();
	$product->load();
	harness_register_row('pro_products', 'pro_product_id', $product->key);
	return array($tier, $product);
};
list($silver, $silver_product) = $rf_plan('silver', 9010);
list($gold, $gold_product) = $rf_plan('gold', 9020);
$rf_holds = function () use ($buyer): string {
	$tier = SubscriptionTier::GetUserTier($buyer->key);
	return $tier ? (string)$tier->get('sbt_display_name') : 'none';
};
/** The buyer's purchase of $product for 40.00, paid on its own charge, with the tier it gives. */
$rf_buys = function (string $charge, Product $product, SubscriptionTier $tier, array $fields = array()) use ($stripe, $buyer) {
	$stripe->add_charge($charge, 4000);
	$order = rf_order(array('ord_stripe_charge_id' => $charge, 'ord_total_cost' => '40.00', 'ord_status' => Order::STATUS_PAID));
	$line = rf_line($order, '40.00', array('odi_pro_product_id' => $product->key) + $fields);
	$tier->addUser($buyer->key, 'purchase', 'order', $order->key);
	return $line;
};
$gold_line = $rf_buys('ch_gold', $gold_product, $gold);
check($rf_holds() === 'RF gold', 'bought once, the tier is held', $rf_holds());
$rf_sent = $rf_said = array();
$gold_line->refund_payment(15);
check($rf_holds() === 'RF gold' && $rf_sent === array('order_refunded') && $rf_said[0]['what_ends'] === '', 'a part of its price back leaves it', $rf_holds() . ' ' . json_encode($rf_said));
$gold_line = new RfOrderItem((int)$gold_line->key, TRUE);
$rf_sent = $rf_said = array();
$gold_line->refund_payment(25);
check($rf_holds() === 'none' && $rf_sent === array('order_refunded') && $rf_said[0]['what_ends'] === 'RF gold plan' && $rf_said[0]['amount'] === $rf_money(25),
	'the rest back takes it, and one email tells the member of the money and the plan', $rf_holds() . ' ' . json_encode(array($rf_sent, $rf_said)));
$gold_line->get_order()->money_went_back(40.0, 'Refunded in Stripe');
check(count($rf_sent) === 1, 'Stripe\'s own event about that refund sends no second one', json_encode($rf_sent));
$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT cht_change_reason || ' ' || cht_changed_by_usr_user_id FROM cht_change_tracking
	WHERE cht_usr_user_id = ? AND cht_field_name = 'tier_removed' ORDER BY cht_change_tracking_id DESC LIMIT 1");
$q->execute(array((int)$buyer->key));
$logged = (string)$q->fetchColumn();
check($logged === 'refunded ' . (int)$admin->key, 'and the tier\'s history says it was refunded, and by whom', $logged);

$rf_buys('ch_silver', $silver_product, $silver);
$rf_sent = $rf_said = array();
$gold_line = $rf_buys('ch_gold2', $gold_product, $gold);
$gold_line->refund_payment(40);
check($rf_holds() === 'RF silver' && $rf_sent === array('order_refunded') && $rf_said[0]['what_ends'] === 'RF gold plan (you have RF silver instead)',
	'a lower tier also bought is what the member is left with, and the email says so', $rf_holds() . ' ' . json_encode(array($rf_sent, $rf_said)));
$rf_sent = $rf_said = array();
$gold->addUser($buyer->key, 'manual');
$silver_again = $rf_buys('ch_silver2', $silver_product, $silver);
$silver_again->refund_payment(40);
check($rf_holds() === 'RF gold' && $rf_sent === array('order_refunded') && $rf_said[0]['what_ends'] === '', 'a tier this purchase did not give stays', $rf_holds() . ' ' . json_encode($rf_said));
SubscriptionTier::removeUserFromAllTiers($buyer->key);
$stripe->subscriptions->invoices['sub_gold'] = array('id' => 'in_gold', 'object' => 'invoice', 'charge' => 'ch_gold3', 'number' => 'INV-G', 'created' => time());
$gold_plan = $rf_buys('ch_gold3', $gold_product, $gold, array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_gold',
	'odi_payment_source' => 'stripe', 'odi_subscription_status' => 'active'));
$rf_sent = $rf_said = array();
$gold_plan->refund_payment(40);
check($rf_holds() === 'RF gold' && $rf_sent === array('order_refunded') && $rf_said[0]['what_ends'] === '', 'a month of a plan refunded, with the plan running on, leaves its tier', $rf_holds() . ' ' . json_encode($rf_said));
list($ruby, $ruby_product) = $rf_plan('ruby', 9025);
$stripe->subscriptions->invoices['sub_ruby'] = array('id' => 'in_ruby', 'object' => 'invoice', 'charge' => 'ch_ruby', 'number' => 'INV-R', 'created' => time());
$ruby_plan = $rf_buys('ch_ruby', $ruby_product, $ruby, array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_ruby',
	'odi_payment_source' => 'stripe', 'odi_subscription_status' => 'active'));
$rf_sent = $rf_said = array();
$stripe->ends_plans = true;
$ruby_plan->refund_payment(40, '', true);
$stripe->ends_plans = false;
check($rf_holds() === 'RF gold' && $rf_sent === array('order_refunded')
	&& $rf_said[0]['what_ends'] === 'Subscription to ' . $ruby_plan->buyer_label() . ', RF ruby plan (you have RF gold instead)',
	'refunded and cancelled in one, a plan\'s end is in the refund\'s email and has none of its own', $rf_holds() . ' ' . json_encode(array($rf_sent, $rf_said)));

// ===========================================================================
section('A subscription set to end later is still running: money back can end it now');
// ===========================================================================
$later = gmdate('Y-m-d H:i:s', time() + 20 * 86400);
$ending = array('odi_is_subscription' => true, 'odi_subscription_status' => 'active',
	'odi_subscription_cancel_at_period_end' => true, 'odi_subscription_cancelled_time' => $later);
foreach (array('refund_in_full' => function ($line) { $line->refund_in_full('refused'); },
		'a refund with the cancel box ticked' => function ($line) { $line->refund_payment(9.99, '', true); }) as $what => $refund) {
	$n = count($stripe->cancels);
	$stripe->add_charge('ch_later_' . $n, 999);
	$stripe->subscriptions->invoices['sub_later_' . $n] = array('id' => 'in_later_' . $n, 'object' => 'invoice',
		'charge' => 'ch_later_' . $n, 'number' => 'INV-L' . $n, 'created' => time());
	$line = rf_line(rf_order(array('ord_total_cost' => '9.99')), '9.99', array('odi_stripe_subscription_id' => 'sub_later_' . $n) + $ending);
	check(!$line->subscription_has_ended(), 'set to end in 20 days, it has not ended');
	$refund($line);
	check(count($stripe->cancels) === $n + 1 && end($stripe->cancels) === array('sub_later_' . $n, 'immediate'),
		$what . ' cancels it now', json_encode(end($stripe->cancels)));
}
$over = rf_line($full_order, '9.99', array('odi_subscription_cancelled_time' => gmdate('Y-m-d H:i:s', time() - 60)) + $ending);
check($over->subscription_has_ended(), 'one whose end has passed is over');
$over = rf_line($full_order, '9.99', array('odi_subscription_status' => 'canceled') + $ending);
check($over->subscription_has_ended(), 'and so is one Stripe says is cancelled, whatever day is stored');

// ===========================================================================
section('What of a line went back, a refund in Stripe\'s dashboard included');
// ===========================================================================
$dash = rf_order(array('ord_stripe_charge_id' => 'ch_dash', 'ord_total_cost' => '39.99'));
$dash_line = rf_line($dash, '30.00');
$dash_sub = rf_line($dash, '9.99', array('odi_is_subscription' => true, 'odi_refund_amount' => '4.00'));
$given_back = function ($order, $line, ?float $at_stripe) {
	$order->refresh_refund_amount($at_stripe);
	$order->save();
	return round((new RfOrderItem((int)$line->key, TRUE))->amount_given_back(), 2);
};
check($given_back($dash, $dash_line, null) === 0.0, 'a subscription line\'s refund on the same order is not the one-time line\'s');
check($given_back($dash, $dash_line, 30.0) === 30.0, 'the order\'s one one-time line, refunded in the dashboard');
check($given_back($dash, $dash_line, 12.5) === 12.5, 'and a part of it');
check(round($dash_sub->amount_given_back(), 2) === 4.0, 'a subscription line answers from its own record');
$two = rf_order(array('ord_stripe_charge_id' => 'ch_two', 'ord_total_cost' => '50.00'));
$two_a = rf_line($two, '30.00');
$two_b = rf_line($two, '20.00');
check($given_back($two, $two_a, 20.0) === 0.0 && $given_back($two, $two_b, 20.0) === 0.0,
	'of two, a dashboard refund of part names neither');
check($given_back($two, $two_a, 50.0) === 30.0 && $given_back($two, $two_b, 50.0) === 20.0, 'and the whole charge back names both, each its price');
$unpaid = rf_order(array('ord_stripe_charge_id' => 'ch_unpaid', 'ord_total_cost' => '30.00'));
$unpaid_a = rf_line($unpaid, '30.00');
$unpaid_b = rf_line($unpaid, '20.00', array('odi_status' => OrderItem::STATUS_UNPAID));
$unpaid_c = rf_line($unpaid, '10.00', array('odi_status' => OrderItem::STATUS_ERROR));
check($given_back($unpaid, $unpaid_a, 30.0) === 30.0, 'a line beside others that were never paid is the only one a refund can mean',
	(string)$given_back($unpaid, $unpaid_a, 30.0));
check($given_back($unpaid, $unpaid_b, 30.0) === 0.0 && $given_back($unpaid, $unpaid_c, 30.0) === 0.0, 'and nothing went back on those');

// ===========================================================================
section('The order page finds a refund made at Stripe: a person takes back what the line gave');
// ===========================================================================
$rf_sent = array();
// Their running gold plan is what they are left with.
list($platinum, $platinum_product) = $rf_plan('platinum', 9030);
$found_line = $rf_buys('ch_found', $platinum_product, $platinum);
$found_own = new Ownership(NULL);
foreach (array('own_usr_user_id' => $buyer->key, 'own_tag' => 'rf-test-found', 'own_odi_order_item_id' => $found_line->key,
	'own_ord_order_id' => $found_line->get('odi_ord_order_id')) as $k => $v) { $found_own->set($k, $v); }
$found_own->save();
$found_own->load();
harness_register_row('own_ownerships', 'own_ownership_id', $found_own->key);
$found_order = new Order((int)$found_line->get('odi_ord_order_id'), TRUE);
$found_now = function () use ($found_line, $found_own, $rf_holds): array {
	return array((new RfOrderItem((int)$found_line->key, TRUE))->refund_unsettled(), $rf_holds(), !(new Ownership($found_own->key, TRUE))->get('own_revoked_time'));
};
$stripe->charges['ch_found']->amount_refunded = 1500;
$stripe->update_order_refund_amount_from_stripe($found_order);
check($found_now() === array(false, 'RF platinum', true), 'a part refunded there calls for nothing', json_encode($found_now()));
$stripe->charges['ch_found']->amount_refunded = 4000;
$stripe->update_order_refund_amount_from_stripe($found_order);
$found_order->load();
check((float)$found_order->get('ord_refund_amount') === 40.0 && $found_now() === array(true, 'RF platinum', true),
	'the whole of it is recorded, takes nothing back, and says it is unsettled', json_encode($found_now()));

require_once(PathHelper::getIncludePath('plugins/store/admin/logic/admin_order_logic.php'));
$press = function (array $input) use ($found_order): string {
	$_REQUEST['ord_order_id'] = (int)$found_order->key;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	try {
		return (string)admin_order_logic($input + array('ord_order_id' => (int)$found_order->key, 'action' => 'settle_refund'))->redirect;
	} catch (SystemAuthenticationError $e) {
		return 'refused';
	} finally {
		unset($_REQUEST['ord_order_id'], $_SERVER['REQUEST_METHOD']);
	}
};
$_SESSION['permission'] = 5;
$_SESSION['usr_user_id'] = (int)$buyer->key;
$said = $press(array('odi_order_item_id' => (int)$found_line->key));
$_SESSION['permission'] = 10;
$_SESSION['usr_user_id'] = (int)$admin->key;
check($said === 'refused' && $found_now() === array(true, 'RF platinum', true), 'the button is refused to someone who may not write an order line', $said . ' ' . json_encode($found_now()));
$press(array('odi_order_item_id' => (int)$gold_line->key));
check($found_now() === array(true, 'RF platinum', true), 'and acts on no line of another order');
$to = $press(array('odi_order_item_id' => (int)$found_line->key));
check($found_now() === array(false, 'RF gold', false) && $rf_sent === array('subscription_downgraded') && strpos($to, 'ord_order_id=' . $found_order->key) !== false,
	'pressed, it takes the tier and the licence, tells the member, and returns to the order', json_encode(array($found_now(), $rf_sent, $to)));
/** The order page, for an order paid at PayPal: nothing of it is asked of Stripe. */
$page_of = function (Order $order): string {
	$_REQUEST['ord_order_id'] = (int)$order->key;
	$_SERVER['REQUEST_URI'] = '/plugins/store/admin/admin_order';
	ob_start();
	try {
		include PathHelper::getIncludePath('plugins/store/admin/admin_order.php');
	} catch (Throwable $e) {
		echo 'RENDER FAILED: ' . $e->getMessage();
	}
	unset($_REQUEST['ord_order_id'], $_SERVER['REQUEST_URI']);
	return (string)ob_get_clean();
};
$shown_order = rf_order(array('ord_paypal_order_id' => 'PP-RF-SHOWN', 'ord_total_cost' => '10.00'));
$shown_line = rf_line($shown_order, '10.00', array('odi_pro_product_id' => $silver_product->key));
$page_before = $page_of($shown_order);
$shown_order->refresh_refund_amount(10.0);
$shown_order->save();
$page_after = $page_of($shown_order);
check(strpos($page_before, 'Order #' . $shown_order->key) !== false && strpos($page_before, 'Take back what it gave') === false,
	'the page of an order with nothing back has no such button', substr(trim(strip_tags($page_before)), -200));
check(strpos($page_after, 'Take back what it gave') !== false && preg_match('/name="odi_order_item_id" value="' . (int)$shown_line->key . '"/', $page_after) === 1,
	'one whose whole price went back has it, for that line');
$found_own->load();
$found_own->set('own_revoked_time', NULL);
$found_own->save();
$press(array('odi_order_item_id' => (int)$found_line->key));
check($found_now()[2] === true && count($rf_sent) === 1, 'pressed again from an old page, it takes back nothing a person restored since', json_encode($found_now()));

// ===========================================================================
section('PayPal names no total, and a try that fails part way (B600)');
// ===========================================================================
class RfPaypal extends PaypalHelper {
	public $orders = array();   // capture id => PayPal order id
	public function __construct() {}
	public function order_of_capture($capture_id): string { return $this->orders[$capture_id] ?? ''; }
}
class RfWebhook extends PaypalWebhook {
	public static $paypal;
	protected static function paypal_helper() { return self::$paypal; }
}
RfWebhook::$paypal = new RfPaypal();
$sum_run = bin2hex(random_bytes(4));
RfWebhook::$paypal->orders['CAP-' . $sum_run] = 'PP-SUM-' . $sum_run;
$sum_order = rf_order(array('ord_paypal_order_id' => 'PP-SUM-' . $sum_run, 'ord_total_cost' => '30.00'));
$sum_line = rf_line($sum_order, '30.00');
$sum_own = new Ownership(NULL);
foreach (array('own_usr_user_id' => $buyer->key, 'own_tag' => 'rf-sum-' . $sum_run, 'own_odi_order_item_id' => $sum_line->key, 'own_ord_order_id' => $sum_order->key) as $k => $v) { $sum_own->set($k, $v); }
$sum_own->save();
$sum_own->load();
harness_register_row('own_ownerships', 'own_ownership_id', $sum_own->key);
$own_amount = function (string $id, string $amount) use ($sum_run): int {
	$code = RfWebhook::handle(array('id' => 'WH-RF-' . $sum_run . '-' . $id, 'event_type' => 'PAYMENT.CAPTURE.REVERSED', 'resource' => array('id' => 'RF' . $id,
		'amount' => array('value' => $amount, 'currency_code' => 'USD'), 'links' => array(array('rel' => 'up', 'href' => 'https://api.paypal.com/v2/payments/captures/CAP-' . $sum_run)))));
	foreach (new MultiWebhookLog(array('wbh_event_id' => 'WH-RF-' . $sum_run . '-' . $id)) as $row) { harness_register_row('wbh_webhook_logs', 'wbh_webhook_log_id', $row->key); }
	return $code;
};
$sum_now = function () use ($sum_order, $sum_own): array {
	return array((float)(new Order((int)$sum_order->key, TRUE))->get('ord_refund_amount'), !(new Ownership((int)$sum_own->key, TRUE))->get('own_revoked_time'));
};
check($own_amount('part', '10.00') === 200 && $sum_now() === array(10.0, true), 'its own amount is added to what is recorded', json_encode($sum_now()));
$db = DbConnector::get_instance()->get_db_link();
$db->exec("CREATE FUNCTION pg_temp.rf_refuse() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''no room''; END'");
$db->exec("CREATE TRIGGER rf_refuse BEFORE UPDATE ON own_ownerships FOR EACH ROW WHEN (OLD.own_tag = 'rf-sum-$sum_run') EXECUTE FUNCTION pg_temp.rf_refuse()");
$said = $own_amount('rest', '20.00');
$db->exec('DROP TRIGGER rf_refuse ON own_ownerships');
check($said === 500 && $sum_now() === array(10.0, true), 'a try that fails counts for nothing, and is answered so that it comes again', $said . ' ' . json_encode($sum_now()));
check($own_amount('rest', '20.00') === 200 && $sum_now() === array(30.0, false), 'and counts once when it does', json_encode($sum_now()));

// Two lines, and what the second one bought cannot be taken back the first time.
SubscriptionTier::removeUserFromAllTiers($buyer->key);
list($diamond, $diamond_product) = $rf_plan('diamond', 9040);
RfWebhook::$paypal->orders['CAP2-' . $sum_run] = 'PP-TWO-' . $sum_run;
$both_order = rf_order(array('ord_paypal_order_id' => 'PP-TWO-' . $sum_run, 'ord_total_cost' => '40.00', 'ord_status' => Order::STATUS_PAID));
rf_line($both_order, '30.00', array('odi_pro_product_id' => $diamond_product->key));
$licence = rf_line($both_order, '10.00');
$diamond->addUser($buyer->key, 'purchase', 'order', $both_order->key);
$both_own = new Ownership(NULL);
foreach (array('own_usr_user_id' => $buyer->key, 'own_tag' => 'rf-both-' . $sum_run, 'own_odi_order_item_id' => $licence->key, 'own_ord_order_id' => $both_order->key) as $k => $v) { $both_own->set($k, $v); }
$both_own->save();
$both_own->load();
harness_register_row('own_ownerships', 'own_ownership_id', $both_own->key);
$all_back = function () use ($sum_run): int {
	$code = RfWebhook::handle(array('id' => 'WH-RF-' . $sum_run . '-both', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => array('id' => 'RFBOTH', 'status' => 'COMPLETED',
		'amount' => array('value' => '40.00', 'currency_code' => 'USD'), 'seller_payable_breakdown' => array('total_refunded_amount' => array('value' => '40.00', 'currency_code' => 'USD')),
		'links' => array(array('rel' => 'up', 'href' => 'https://api.paypal.com/v2/payments/captures/CAP2-' . $sum_run)))));
	foreach (new MultiWebhookLog(array('wbh_event_id' => 'WH-RF-' . $sum_run . '-both')) as $row) { harness_register_row('wbh_webhook_logs', 'wbh_webhook_log_id', $row->key); }
	return $code;
};
$rf_sent = array();
$db->exec("CREATE TRIGGER rf_refuse BEFORE UPDATE ON own_ownerships FOR EACH ROW WHEN (OLD.own_tag = 'rf-both-$sum_run') EXECUTE FUNCTION pg_temp.rf_refuse()");
$said = $all_back();
$db->exec('DROP TRIGGER rf_refuse ON own_ownerships');
check($said === 500 && $rf_holds() === 'RF diamond' && !$rf_sent, 'of two lines, one that fails keeps the other as it was, and nobody is told', json_encode(array($said, $rf_holds(), $rf_sent)));
$said = $all_back();
check($said === 200 && $rf_holds() !== 'RF diamond' && count($rf_sent) === 1, 'the next try takes back both, and the member is told once', json_encode(array($said, $rf_holds(), $rf_sent)));

section('A test payment Stripe\'s test account no longer holds');
$stripe->test_mode = true;
$stripe->add_charge('ch_lost', 3999);
$stripe->gone['ch_lost'] = true;
$lost_order = rf_order(array('ord_stripe_charge_id' => 'ch_lost', 'ord_total_cost' => '39.99'));
$lost_line = rf_line($lost_order, '39.99');
$found = $stripe->refundable_charge_for_item($lost_line);
check(!empty($found['test_payment_gone']) && $found['charge'] === null && strpos($found['reason'], 'record it as refunded') !== false,
	'the refund page is told the test payment is gone, not an error', json_encode($found));
$refunds_before = count($stripe->refunds);
$why = rf_throws(function () use ($lost_line) { $lost_line->refund_payment(1); });
check(strpos($why, 'no longer holds') !== false && count($stripe->refunds) === $refunds_before, 'a refund of it is refused, as before', $why);
$rf_sent = $rf_said = array();
$closed = $stripe->close_gone_test_payment($lost_line, 'gone');
$lost_line->load();
$lost_order->load();
check($closed['refunded'] === 39.99 && $closed['ended_subscription'] === false && $lost_line->refunded_in_full()
	&& abs((float)$lost_order->get('ord_refund_amount') - 39.99) < 0.001,
	'closing it records the whole price refunded, on the line and the order', json_encode(array($closed, $lost_line->get('odi_refund_amount'), $lost_order->get('ord_refund_amount'))));
check(count($stripe->refunds) === $refunds_before && !$rf_sent, 'with no refund asked of Stripe, and nobody emailed', json_encode($rf_sent));
$again = $stripe->close_gone_test_payment($lost_line, 'gone');
$lost_line->load();
check($again['refunded'] === 0.0 && abs((float)$lost_line->get('odi_refund_amount') - 39.99) < 0.001, 'closed twice, it is recorded once');

$stripe->subscriptions->gone['sub_lost'] = true;
$lost_sub_order = rf_order(array('ord_total_cost' => '9.99'));
$lost_sub = rf_line($lost_sub_order, '9.99', array('odi_is_subscription' => true, 'odi_stripe_subscription_id' => 'sub_lost',
	'odi_payment_source' => 'stripe', 'odi_subscription_status' => 'active'));
$found = $stripe->refundable_charge_for_item($lost_sub);
check(!empty($found['test_payment_gone']) && strpos($found['reason'], 'record it as ended') !== false, 'a test subscription the account lost is gone too', json_encode($found));
$cancels_before = count($stripe->cancels);
$closed = $stripe->close_gone_test_payment($lost_sub);
$lost_sub->load();
check($closed['ended_subscription'] === true && $lost_sub->subscription_is_cancelled() && $lost_sub->subscription_has_ended()
	&& count($stripe->cancels) === $cancels_before,
	'closing it records the subscription ended, with no cancel asked of Stripe', json_encode(array($closed, $lost_sub->get('odi_subscription_status'), $stripe->cancels)));

$held_order = rf_order(array('ord_stripe_charge_id' => 'ch_domain', 'ord_total_cost' => '20.00'));
$held_line = rf_line($held_order, '20.00');
$why = rf_throws(function () use ($stripe, $held_line) { $stripe->close_gone_test_payment($held_line); });
$held_line->load();
check(strpos($why, 'Stripe holds it') !== false && (float)$held_line->get('odi_refund_amount') == 0, 'a payment Stripe still holds is not closed here', $why);

$stripe->test_mode = false;
$live_lost = rf_order(array('ord_test_mode' => false, 'ord_stripe_charge_id' => 'ch_lost', 'ord_total_cost' => '39.99'));
$live_lost_line = rf_line($live_lost, '39.99');
$threw = '';
try { $stripe->refundable_charge_for_item($live_lost_line); } catch (StripeHelperException $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'No such charge') !== false, 'a live payment Stripe cannot find is an error, never gone', $threw);
$why = rf_throws(function () use ($stripe, $live_lost_line) { $stripe->close_gone_test_payment($live_lost_line); });
$live_lost_line->load();
check($why !== '' && (float)$live_lost_line->get('odi_refund_amount') == 0, 'and is never closed here', $why);
$stripe->test_mode = true;

section('An order that was paid, and an attempt that was not');
$rf_attempt = rf_order(array('ord_status' => Order::STATUS_ERROR));
rf_line($rf_attempt, 10, array('odi_status' => OrderItem::STATUS_ERROR));
check(!$rf_attempt->was_paid() && !rf_order(array('ord_status' => Order::STATUS_UNPAID))->was_paid(), 'a declined card and an order nobody paid are attempts, so no line is added to them');
$rf_part = rf_order(array('ord_status' => Order::STATUS_UNPAID));
rf_line($rf_part, 10);
check($rf_part->was_paid() && rf_order(array('ord_status' => Order::STATUS_PAID))->was_paid(), 'a paid one is an order, and so is one that holds a paid line');
check(!(new Order(NULL))->was_paid(), 'and one not saved yet is not');

harness_finish();
