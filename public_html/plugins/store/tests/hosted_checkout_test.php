<?php
/** @joinery-test
 * name: hosted_checkout
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/store/views/checkout.php, public_html/theme/**plugins/store/views/checkout.php]
 * timeout: 300
 */

/**
 * The hosted payments (Stripe Checkout, PayPal): what a payment was for is a
 * GatewayPaymentRecord, written by the buyer's own POST, completed by the return
 * or by the webhook. specs/easy_signup_completion.md WP1d:
 *   - a checkout page view records nothing and makes nothing at Stripe;
 *   - the hosted page's button starts the session and records it;
 *   - the return completes the order, in the browser that paid or in another
 *     (B147), signing in only the one that paid;
 *   - the webhook completes it for a buyer who never comes back (B146), and
 *     the buyer's later return shows the receipt and empties the cart;
 *   - a refusal after payment keeps the order in error (B145);
 *   - the PayPal button records through store/checkout_record_paypal;
 *   - an event that filled up, or a limited product that sold out, while the
 *     buyer was paying: they keep it, and the operator is told once.
 *
 * Stripe is a stand-in through _cart_charge_gateway(); nothing reaches Stripe
 * or PayPal.
 *
 * Run: php plugins/store/tests/hosted_checkout_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_test_mode();

require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/ShoppingCart.php'));
require_once(PathHelper::getIncludePath('plugins/store/logic/product_logic.php'));
require_once(PathHelper::getIncludePath('plugins/store/logic/cart_charge_logic.php'));

$run_id = substr(md5(uniqid('hco', true)), 0, 8);

/** Stripe Checkout as a stand-in: sessions are made and read back here. */
class HcoStripe extends StripeHelper {
	public $made = array();
	public $paid_by = array();
	/** Accounts a customer was made for, and the customer Stripe's page made. */
	public $customers_made = array();
	public $page_customer = null;
	public function __construct() { $this->test_mode = true; }
	public function build_checkout_item_array($cart, $existing_billing_user) {
		return array('client_reference_id' => $existing_billing_user ? $existing_billing_user->key : null);
	}
	public function create_stripe_checkout_session($params) {
		$id = 'cs_test_hco_' . count($this->made) . '_' . $GLOBALS['run_id'];
		$this->made[$id] = $params;
		return (object)array('id' => $id, 'url' => 'https://checkout.stripe.test/' . $id);
	}
	/** The session as Stripe reports it once paid. */
	public function session($id) {
		return \Stripe\Checkout\Session::constructFrom(array(
			'id' => $id, 'object' => 'checkout.session', 'payment_status' => 'paid',
			'client_reference_id' => $this->made[$id]['client_reference_id'] ?? null,
			'payment_intent' => 'pi_' . $id, 'subscription' => null, 'amount_total' => 2000,
			'customer' => $this->page_customer,
		));
	}
	public function validate_session_id($session_id) { return $this->session($session_id); }
	public function settle_account(): void {}
	public function get_or_create_stripe_customer($user) {
		$recorded = $this->read_customer_id($user);
		if (!$recorded) $this->customers_made[] = (int)$user->key;
		return $recorded ?: 'cus_hco';
	}
}

$admin = make_user('HcoAdmin' . $run_id, 10);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
$_SESSION['test_mode'] = true;
$_SESSION['send_emails'] = false;
EmailSender::$capture = function () { return true; }; // no order here needs its mail delivered
harness_defer(function () { EmailSender::$capture = null; });
harness_set_setting_mem('checkout_type', 'none');
harness_set_setting_mem('use_paypal_checkout', '0');
harness_set_setting_mem('products_active', '1');

$made = harness_call_logic_ok('plugins/store/admin/logic/admin_product_edit_logic.php', 'admin_product_edit_logic', array(
	'action' => 'add', 'json_confirm' => '1', 'pro_name' => 'HCO Widget ' . $run_id,
	'pro_description' => 'hosted_checkout fixture', 'pro_short_description' => 'fixture',
	'pro_is_active' => '1', 'pro_max_purchase_count' => '0', 'pro_max_cart_count' => '0', 'pro_expires' => '0',
	'pro_link' => 'hco-widget-' . $run_id, 'system_requirements' => array('FullNameRequirement', 'EmailRequirement'),
));
preg_match('/pro_product_id=(\d+)/', (string)$made->redirect, $m);
$product_id = (int)($m[1] ?? 0);
harness_defer(function () use ($product_id) {
	try { $p = new Product($product_id, TRUE); if ($p->key) $p->permanent_delete(); } catch (\Throwable $e) {}
});
harness_call_logic_ok('plugins/store/admin/logic/admin_product_edit_logic.php', 'admin_product_edit_logic', array(
	'action' => 'new_version', 'p' => $product_id, 'version_name' => 'V', 'version_price' => '20.00',
	'prv_price_type' => 'single', 'prv_trial_period_days' => '0',
), 'POST');
$made = harness_call_logic_ok('plugins/store/admin/logic/admin_product_edit_logic.php', 'admin_product_edit_logic', array(
	'action' => 'add', 'json_confirm' => '1', 'pro_name' => 'HCO Monthly ' . $run_id,
	'pro_description' => 'hosted_checkout fixture', 'pro_short_description' => 'fixture',
	'pro_is_active' => '1', 'pro_max_purchase_count' => '0', 'pro_max_cart_count' => '0', 'pro_expires' => '0',
	'pro_link' => 'hco-monthly-' . $run_id, 'system_requirements' => array('FullNameRequirement', 'EmailRequirement'),
));
preg_match('/pro_product_id=(\d+)/', (string)$made->redirect, $m);
$monthly_id = (int)($m[1] ?? 0);
harness_defer(function () use ($monthly_id) {
	try { $p = new Product($monthly_id, TRUE); if ($p->key) $p->permanent_delete(); } catch (\Throwable $e) {}
});
harness_call_logic_ok('plugins/store/admin/logic/admin_product_edit_logic.php', 'admin_product_edit_logic', array(
	'action' => 'new_version', 'p' => $monthly_id, 'version_name' => 'V', 'version_price' => '12.00',
	'prv_price_type' => 'month', 'prv_trial_period_days' => '0',
), 'POST');
check($product_id > 0 && $monthly_id > 0, 'a product and a monthly subscription are made');

harness_defer(function () use ($run_id) {
	$db = DbConnector::get_instance()->get_db_link();
	$db->prepare("DELETE FROM gpr_gateway_payment_records WHERE gpr_ref LIKE ?")->execute(array('cs_test_hco_%_' . $run_id));
	foreach ($GLOBALS['hco_paypal_refs'] ?? array() as $ref) {
		$db->prepare("DELETE FROM gpr_gateway_payment_records WHERE gpr_ref = ?")->execute(array($ref));
	}
});

/** A guest's fresh cart, in browser session $sid. */
function hco_cart($label, $sid, array $answers = array()) {
	hco_session($sid);
	unset($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION[ShoppingCart::SESSION_KEY]);
	harness_set_setting_mem('checkout_type', 'none');
	ShoppingCart::current()->clear_cart();
	$email = harness_fixture_email('hco_' . $label . '_' . $GLOBALS['run_id']);
	$product = new Product($GLOBALS['product_id'], TRUE);
	$post = array('product_id' => $product->key, 'product_version' => $product->get_product_versions(TRUE)->get(0)->key, 'cart' => '1',
		'full_name_first' => 'Hosted', 'full_name_last' => 'Buyer', 'email' => $email) + $answers;
	$_POST = $post; $_REQUEST = $post; product_logic($post); $_POST = array(); $_REQUEST = array();
	ShoppingCart::current()->billing_user_prefill_from_items();
	harness_set_setting_mem('checkout_type', 'stripe_checkout');
	return $email;
}

/** Act as browser session $sid (the session id the record was started in, or another). */
function hco_session($sid) {
	GatewayPaymentRecord::$session_id_stand_in = $sid;
}

function hco_request($method, array $get, array $post) {
	unset($_SESSION['saved_messages']);
	$original = array($_POST, $_REQUEST, $_GET, $_SERVER['REQUEST_METHOD'] ?? null);
	$_GET = $get; $_POST = $post; $_REQUEST = array_merge($get, $post);
	$_SERVER['REQUEST_METHOD'] = $method;
	try { $result = cart_charge_logic(array_merge($get, $post)); }
	finally {
		list($_POST, $_REQUEST, $_GET, $m) = $original;
		if ($m === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $m;
	}
	$messages = array();
	foreach ((array)($_SESSION['saved_messages'] ?? array()) as $msg) {
		$messages[] = is_object($msg) ? (string)($msg->message_text ?? $msg->message ?? '') : (string)$msg;
	}
	return array($result, implode(' | ', $messages));
}

function hco_start(HcoStripe $stripe) {
	_cart_charge_gateway('StripeHelper', $stripe);
	list($result, $messages) = hco_request('POST', array(), array('start_hosted_checkout' => '1', 'cart_cs' => ShoppingCart::current()->get_hash()));
	return array($result, $messages, array_key_last($stripe->made));
}

function hco_order($session_id) {
	$order = Order::GetByStripeSession($session_id);
	if ($order) {
		harness_register_row('ord_orders', 'ord_order_id', $order->key);
		foreach (new MultiOrderItem(array('odi_ord_order_id' => $order->key)) as $item) {
			harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);
		}
		if ($order->get('ord_usr_user_id')) {
			$u = new User((int)$order->get('ord_usr_user_id'), TRUE);
			if ($u->key) harness_register_user($u);
		}
	}
	return $order;
}

function hco_lines($order) {
	return $order ? count(iterator_to_array(new MultiOrderItem(array('odi_ord_order_id' => $order->key)))) : 0;
}

/** The payments this run's browser session recorded: another suite can be recording its own on the same database. */
$records = function (): int {
	return (int)(new MultiGatewayPaymentRecord(array('gpr_session_hash' => GatewayPaymentRecord::current_session_hash())))->count_all();
};

// ===========================================================================
section('A page view records nothing; the button starts and records');
// ===========================================================================
hco_cart('pv', 'hcosessA' . $run_id);
$stripe = new HcoStripe();
_cart_charge_gateway('StripeHelper', $stripe);
$before = $records();
harness_call_logic('plugins/store/logic/checkout_logic.php', 'checkout_logic', array(), 'GET');
check($records() === $before && count($stripe->made) === 0, 'viewing the checkout page records nothing and makes nothing at Stripe');
check(strpos((new HcoStripe())->output_stripe_checkout_form('h'), 'start_hosted_checkout') !== false, 'its Pay button posts to start the payment');

list($result, $messages, $sid) = hco_start($stripe);
$row = GatewayPaymentRecord::GetByRef((string)$sid);
check($result->redirect === 'https://checkout.stripe.test/' . $sid, 'the button sends the buyer to Stripe\'s page', (string)$result->redirect . ' ' . $messages);
check($row && $row->get('gpr_state') === 'open' && $row->started_in_this_session(), 'and records the payment, for this browser session');

list($result, $messages) = hco_request('POST', array(), array('start_hosted_checkout' => '1', 'cart_cs' => 'stale'));
check($result->redirect === StoreAddress::get('cart', 'checkout') && strpos($messages, 'cart changed') !== false, 'a cart changed since the page was shown is shown again', $messages);

// ===========================================================================
section('An address no account could take is refused before the payment');
// ===========================================================================
$kept = array(ShoppingCart::current()->billing_user, ShoppingCart::current()->items);
harness_set_setting_mem('email_validation_mx_check', '1');
$no_mail_domain = 'buyer@no-such-domain-' . $run_id . '.invalid';
foreach (array('too long' => str_repeat('a', 81) . '@example.com', 'not an address' => 'not-an-address', 'a form no account takes' => 'a..b@example.com', 'a domain that takes no mail' => $no_mail_domain) as $what => $bad) {
	foreach (array('the buyer', 'a cart line') as $whose) {
		$cart = ShoppingCart::current();
		list($cart->billing_user, $cart->items) = $kept;
		if ($whose === 'the buyer') {
			$cart->billing_user['billing_email'] = $bad;
		} else {
			$line = array_key_first($cart->items);
			$cart->items[$line][2]['email'] = $bad;
		}
		$before = $records();
		$at_stripe = count($stripe->made);
		list($result, $messages) = hco_request('POST', array(), array('start_hosted_checkout' => '1', 'cart_cs' => $cart->get_hash()));
		check($result->redirect === StoreAddress::get('cart', 'checkout') && strpos($messages, $bad) !== false
			&& $records() === $before && count($stripe->made) === $at_stripe, $what . ', for ' . $whose . ': named, and no payment starts',
			$messages . ' to ' . $result->redirect . ', recorded ' . $before . ' -> ' . $records() . ', at Stripe ' . $at_stripe . ' -> ' . count($stripe->made));
	}
}
$session = SessionControl::get_instance();
check(count($session->get_messages(StoreAddress::get('cart', 'checkout') . '?s=1')) > 0 && count($session->get_messages('/profile/billing')) === 0,
	'the refusal shows on the checkout page, with or without a query string, and on no other page');
foreach (array_merge(array('plugins/store/views/checkout.php'), array_map(function ($p) { return substr($p, strlen(PathHelper::getIncludePath(''))); },
		glob(PathHelper::getIncludePath('theme') . '/*/plugins/store/views/checkout.php'))) as $view) {
	check(strpos((string)file_get_contents(PathHelper::getIncludePath($view)), '$session->mark_shown($checkout_messages)') !== false, $view . ' shows why a payment was refused');
}
unset($_SESSION['saved_messages']);
harness_set_setting_mem('email_validation_mx_check', '0');
list(ShoppingCart::current()->billing_user, ShoppingCart::current()->items) = $kept;

// ===========================================================================
section('The return, in the browser that paid');
// ===========================================================================
list($result, $messages) = hco_request('GET', array('session_id' => $sid), array());
$order = hco_order($sid);
check($order && (int)$order->get('ord_status') === Order::STATUS_PAID && hco_lines($order) === 1, 'completes the order with its line', $messages);
$row = GatewayPaymentRecord::GetByRef((string)$sid);
check($row->get('gpr_state') === 'completed' && (int)$row->get('gpr_ord_order_id') === (int)$order->key, 'the record is spent into it');
check(count(ShoppingCart::current()->items) === 0 && !empty(ShoppingCart::current()->last_receipt), 'the cart is emptied and holds the receipt');
check(!empty($_SESSION['usr_user_id']), 'the new buyer is signed in, in the browser that paid');
list($result, $messages) = hco_request('GET', array('session_id' => $sid), array());
check($result->redirect === StoreAddress::get('cart', 'confirm') && hco_lines(hco_order($sid)) === 1, 'following the return again shows the receipt, no second order');

// ===========================================================================
section('B147: the return in another browser session');
// ===========================================================================
hco_cart('other', 'hcosessB' . $run_id);
list($result, $messages, $sid) = hco_start($stripe);
hco_session('hcosessOther' . $run_id);
unset($_SESSION['loggedin'], $_SESSION['usr_user_id']);
list($result, $messages) = hco_request('GET', array('session_id' => $sid), array());
$order = hco_order($sid);
check($order && (int)$order->get('ord_status') === Order::STATUS_PAID && hco_lines($order) === 1,
	'a return in another browser session completes the order', $messages);
check(empty($_SESSION['usr_user_id']), 'without signing that browser in');
check(!empty(ShoppingCart::current()->last_receipt) && count(ShoppingCart::current()->items) === 1,
	'that browser is shown the receipt, its cart left alone (R7)');

// ===========================================================================
section('B146: the webhook, for a buyer who never comes back');
// ===========================================================================
$email = hco_cart('wh', 'hcosessC' . $run_id);
list($result, $messages, $sid) = hco_start($stripe);
SystemBase::$allow_get_mutation = true;
hco_session('hcoWebhook' . $run_id);
$ran = Order::with_payment_lock($sid, function () use ($stripe, $sid) { return cart_charge_complete_from_webhook($stripe->session($sid)); });
SystemBase::$allow_get_mutation = false;
$order = hco_order($sid);
check($ran === null && $order && (int)$order->get('ord_status') === Order::STATUS_PAID && hco_lines($order) === 1,
	'the webhook completes the order with its line');
hco_session('hcosessC' . $run_id);
check(count(ShoppingCart::current()->items) === 1, 'the buyer\'s cart is not touched by the webhook');
list($result, $messages) = hco_request('GET', array('session_id' => $sid), array());
check($result->redirect === StoreAddress::get('cart', 'confirm') && hco_lines(hco_order($sid)) === 1, 'the buyer\'s later return shows the receipt, no second order');
check(count(ShoppingCart::current()->items) === 0 && !empty(ShoppingCart::current()->last_receipt), 'and empties the cart of what was paid for');
check((int)($_SESSION['usr_user_id'] ?? 0) === (int)hco_order($sid)->get('ord_usr_user_id'),
	'and signs the guest into the account the checkout made for them (R1)');

// ===========================================================================
section('The customer Stripe\'s page made is the account\'s');
// ===========================================================================
foreach (array('return', 'webhook') as $way) {
	hco_cart('cu' . $way, 'hcosessF' . $way . $run_id);
	list($result, $messages, $sid) = hco_start($stripe);
	$stripe->page_customer = 'cus_page_' . $way . '_' . $run_id;
	$stripe->customers_made = array();
	if ($way === 'return') {
		hco_request('GET', array('session_id' => $sid), array());
	} else {
		SystemBase::$allow_get_mutation = true;
		hco_session('hcoWebhook' . $run_id);
		Order::with_payment_lock($sid, function () use ($stripe, $sid) { return cart_charge_complete_from_webhook($stripe->session($sid)); });
		SystemBase::$allow_get_mutation = false;
	}
	$order = hco_order($sid);
	$buyer = $order ? new User((int)$order->get('ord_usr_user_id'), TRUE) : null;
	check($buyer && $stripe->read_customer_id($buyer) === $stripe->page_customer && $stripe->customers_made === array(),
		'by the ' . $way . ': recorded for the account, and no second one made', $buyer ? (string)$stripe->read_customer_id($buyer) : 'no order');
}
$stripe->page_customer = null;
hco_cart('cunone', 'hcosessG' . $run_id);
list($result, $messages, $sid) = hco_start($stripe);
$stripe->customers_made = array();
hco_request('GET', array('session_id' => $sid), array());
$order = hco_order($sid);
check($order && $stripe->customers_made === array((int)$order->get('ord_usr_user_id')), 'a payment Stripe made no customer for has one made');

// ===========================================================================
section('B145: a refusal after payment');
// ===========================================================================
$email = hco_cart('rf', 'hcosessD' . $run_id);
list($result, $messages, $sid) = hco_start($stripe);
$taken = make_user('HcoTaken' . $run_id);
$taken->set('usr_email', $email);
$taken->save();
list($result, $messages) = hco_request('GET', array('session_id' => $sid), array());
$order = hco_order($sid);
check($result->redirect === StoreAddress::get('cart', 'confirm'), 'a payment that cannot be completed lands where no second payment is offered', $messages);
check($order && (int)$order->get('ord_status') === Order::STATUS_ERROR && strpos((string)$order->get('ord_error'), 'Paid but not completed') === 0,
	'its order is kept, in error, with the reason', $order ? (string)$order->get('ord_error') : 'no order');
check(GatewayPaymentRecord::GetByRef((string)$sid)->get('gpr_state') === 'refused', 'and its record is marked refused');
$error_before = (string)$order->get('ord_error');
list($result, $messages) = hco_request('GET', array('session_id' => $sid), array());
$order->load();
check($result->redirect === StoreAddress::get('cart', 'confirm') && strpos($messages, 'belongs to an account') !== false
	&& (string)$order->get('ord_error') === $error_before && hco_lines($order) === 0,
	'a reload shows the same reason, and changes nothing (R2)', $messages);

list($result, $messages) = hco_request('GET', array('session_id' => 'cs_test_unknown_' . $run_id), array());
check($result->redirect === StoreAddress::get('cart', 'confirm'), 'a paid session with no record lands on the confirmation page too');

// ===========================================================================
section('PayPal: the button records through its action');
// ===========================================================================
hco_cart('pp', 'hcosessE' . $run_id);
harness_set_setting_mem('use_paypal_checkout', '1');
harness_set_setting_mem('paypal_api_key_test', 'hco_fake_key');
harness_set_setting_mem('paypal_api_secret_test', 'hco_fake_secret');
$before = $records();
$stale = harness_call_logic('plugins/store/logic/checkout_record_paypal_logic.php', 'checkout_record_paypal_logic', array('cart_cs' => 'stale'), 'POST');
check($stale->error && strpos((string)$stale->error, 'cart changed') !== false && $records() === $before,
	'a page showing a changed cart is refused before PayPal is asked (R3)', (string)$stale->error);
$recorded = harness_call_logic('plugins/store/logic/checkout_record_paypal_logic.php', 'checkout_record_paypal_logic',
	array('cart_cs' => ShoppingCart::current()->get_hash()), 'POST');
$custom_id = (string)($recorded->data['custom_id'] ?? '');
check(strpos($custom_id, 'pp_') === 0 && $records() === $before + 1, 'the action records the cart and answers the reference', json_encode($recorded->data) . ' ' . (string)$recorded->error);
$pp = ShoppingCart::recorded_payment($custom_id);
check($pp && $pp['gateway'] === 'paypal' && count($pp['items']) === 1, 'the record holds the cart, for PayPal\'s return');
$GLOBALS['hco_paypal_refs'][] = $custom_id;

/** PayPal as a stand-in: the payment its return reads back. */
class HcoPaypal extends PaypalHelper {
	public $payment;
	public function validatePayment($id) { return $this->payment; }
	/** The HTTP status and body a subscription is read back with; a list of them, one for each time it is asked. */
	public $answer = array(503, '', '');
	public $asked = 0;
	public $waited = 0;
	public function wait_to_ask_again(): void { $this->waited++; }
	protected function get(string $path): array {
		$this->asked++;
		return is_array($this->answer[0]) ? $this->answer[min($this->asked, count($this->answer)) - 1] : $this->answer;
	}
}
/** An order as PayPal answers about it: each part [amount, capture status (null: none was made)]. */
function hco_paypal_order(string $custom_id, array $parts, string $intent = 'CAPTURE'): array {
	$units = array();
	foreach ($parts as list($value, $status)) {
		$amount = array('value' => $value, 'currency_code' => 'USD');
		$units[] = array('custom_id' => $custom_id, 'amount' => $amount, 'payments' => $status === null
			? array('authorizations' => array(array('id' => 'AUTH1', 'status' => 'CREATED', 'amount' => $amount)))
			: array('captures' => array(array('id' => 'CAP1', 'status' => $status, 'amount' => $amount))));
	}
	return array('intent' => $intent, 'status' => 'COMPLETED', 'purchase_units' => $units);
}
$paypal = new HcoPaypal();
_cart_charge_gateway('PaypalHelper', $paypal);
$paypal_id = 'PPHCO' . strtoupper($run_id);
$of_paypal = function (string $id) {
	$order = null;
	foreach (new MultiOrder(array('ord_paypal_order_id' => $id)) as $o) { $order = $o; harness_register_row('ord_orders', 'ord_order_id', $o->key); }
	return $order;
};
// PayPal calls an order COMPLETED when it is done with it, paid or not.
foreach (array(
	'money only held'      => hco_paypal_order($custom_id, array(array('20.00', null)), 'AUTHORIZE'),
	'a capture declined'   => hco_paypal_order($custom_id, array(array('20.00', 'DECLINED'))),
	'a capture given back' => hco_paypal_order($custom_id, array(array('20.00', 'REFUNDED'))),
	'no capture at all'    => array('intent' => 'CAPTURE', 'status' => 'COMPLETED', 'purchase_units' => array(array('custom_id' => $custom_id, 'amount' => array('value' => '20.00', 'currency_code' => 'USD')))),
) as $what => $answer) {
	$paypal->payment = $answer;
	list($result, $messages) = hco_request('GET', array('id' => $paypal_id), array());
	check($result->redirect === StoreAddress::get('cart', 'checkout') && strpos($messages, 'could not be verified') !== false && $of_paypal($paypal_id) === null
		&& ShoppingCart::recorded_payment($custom_id) !== null, "a COMPLETED order with $what: no order, and the checkout stays open", $messages . ' ' . (string)$result->redirect);
}
$recorded_again = function (string $label) use ($run_id): string {
	hco_cart($label, 'hcosess' . $label . $run_id);
	$recorded = harness_call_logic('plugins/store/logic/checkout_record_paypal_logic.php', 'checkout_record_paypal_logic', array('cart_cs' => ShoppingCart::current()->get_hash()), 'POST');
	return $GLOBALS['hco_paypal_refs'][] = (string)($recorded->data['custom_id'] ?? '');
};
foreach (array(
	'pending' => array(array(array('20.00', 'PENDING')), 'has not finished the payment (PENDING)', 'still processing your payment'),
	'split'   => array(array(array('1.00', 'COMPLETED'), array('19.00', 'COMPLETED')), 'split in 2 parts', 'payment was received'),
) as $what => list($parts, $why, $told)) {
	$ref = $recorded_again('pp' . $what);
	$paypal->payment = hco_paypal_order($ref, $parts);
	$id = 'PPHCO' . strtoupper($what . $run_id);
	list($result, $messages) = hco_request('GET', array('id' => $id), array());
	$kept = $of_paypal($id);
	check($kept && (int)$kept->get('ord_status') === Order::STATUS_ERROR && hco_lines($kept) === 0 && strpos((string)$kept->get('ord_error'), $why) !== false && strpos($messages, $told) !== false,
		"one PayPal calls COMPLETED but whose payment is $what: kept in error, nothing delivered", ($kept ? $kept->get('ord_status') . ' ' . $kept->get('ord_error') : 'no order') . ' / ' . $messages);
}
hco_cart('ppagain', 'hcosessE' . $run_id);
$paypal->payment = hco_paypal_order($custom_id, array(array('1.00', 'COMPLETED')));
list($result, $messages) = hco_request('GET', array('id' => $paypal_id), array());
$pp_order = null;
foreach (new MultiOrder(array('ord_paypal_order_id' => $paypal_id)) as $o) { $pp_order = $o; harness_register_row('ord_orders', 'ord_order_id', $o->key); }
check($result->redirect === StoreAddress::get('cart', 'confirm') && $pp_order && (int)$pp_order->get('ord_status') === Order::STATUS_ERROR
	&& strpos((string)$pp_order->get('ord_error'), 'amount paid') !== false,
	'a PayPal payment of the wrong amount is kept as an order in error, not lost (R3)', $pp_order ? (string)$pp_order->get('ord_error') : $messages);
foreach (array('PayPal down' => array(503, '', ''), 'an answer with no status' => array(200, '{}', ''), 'one PayPal does not know' => array(404, '{"name":"RESOURCE_NOT_FOUND"}', '')) as $what => $answer) {
	$paypal->answer = $answer;
	list($result, $messages) = hco_request('GET', array('subscription' => '1', 'paypal_subscription_id' => 'I-HCO' . strtoupper($run_id)), array());
	check($result->redirect === StoreAddress::get('cart', 'checkout') && strpos($messages, 'could not be verified') !== false,
		"a subscription's return with $what: the buyer is told it could not be verified", $messages . ' ' . (string)$result->redirect);
}

// A subscription is made in the browser too, where its price and its start can be changed.
$sub_line = new class { public function is_subscription() { return 'month'; } };
$sub_cart = (object)array('items' => array(array(1, null, array(), 20.0, 0.0, $sub_line)));
$honest = array('status' => 'ACTIVE', 'plan_id' => 'P-1', 'plan_overridden' => false, 'quantity' => '1', 'start_time' => gmdate('Y-m-d\TH:i:s\Z', time() - 5));
check(_cart_charge_paypal_subscription_mismatch($honest, $sub_cart, 'P-1') === null
	&& _cart_charge_paypal_subscription_mismatch(array('status' => 'ACTIVE', 'plan_id' => 'P-1'), $sub_cart, 'P-1') === null, 'a subscription on the recorded plan, as it is, is taken');
foreach (array('another plan' => array('plan_id' => 'P-2'), 'the price changed' => array('plan_overridden' => true), 'a quantity of two' => array('quantity' => '2'),
	'a first payment years away' => array('start_time' => gmdate('Y-m-d\TH:i:s\Z', time() + 90000000)), 'a start nobody can read' => array('start_time' => 'some day')) as $what => $change) {
	check(_cart_charge_paypal_subscription_mismatch($change + $honest, $sub_cart, 'P-1') !== null, "one with $what is not");
}

// ===========================================================================
section('A PayPal subscription completes an order once PayPal has started it');
// ===========================================================================
$single_id = $product_id;
$product_id = $monthly_id;
foreach (array(
	'ACTIVE' => array('a', array('ACTIVE'), true, 1),
	'APPROVED, then ACTIVE' => array('b', array('APPROVED', 'ACTIVE'), true, 2),
	'APPROVED, then not reached, then ACTIVE' => array('c', array('APPROVED', null, 'ACTIVE'), true, 3),
	'APPROVED every time' => array('d', array('APPROVED'), false, 3),
) as $what => list($n, $says, $delivered, $times)) {
	hco_cart('sub' . $n, 'hcosessSub' . $n . $run_id);
	$GLOBALS['hco_paypal_refs'][] = $ref = 'pp_hco' . $n . $run_id;
	SystemBase::rule_checked_write(function () use ($ref) { ShoppingCart::current()->record_payment($ref, 'paypal', array('plan_id' => 'P-HCO')); });
	$paypal->answer = array_map(function ($status) use ($ref) {
		return $status === null ? array(503, '', '') : array(200, json_encode(array('status' => $status, 'custom_id' => $ref, 'plan_id' => 'P-HCO', 'quantity' => '1')), '');
	}, $says);
	$paypal->asked = $paypal->waited = 0;
	$id = 'I-HCO' . strtoupper($n . $run_id);
	$get = array('subscription' => '1', 'paypal_subscription_id' => $id);
	list($result, $messages) = hco_request('GET', $get, array());
	$asked = $paypal->asked;
	check($paypal->waited === $times - 1, "$what: PayPal is given a second before it is asked again", $paypal->waited);
	$order = null;
	foreach (new MultiOrder(array('ord_paypal_order_id' => $id)) as $o) { $order = $o; harness_register_row('ord_orders', 'ord_order_id', $o->key); }
	foreach ($order ? new MultiOrderItem(array('odi_ord_order_id' => $order->key)) : array() as $item) { harness_register_row('odi_order_items', 'odi_order_item_id', $item->key); }
	if ($order && $order->get('ord_usr_user_id')) { harness_register_user(new User((int)$order->get('ord_usr_user_id'), TRUE)); }
	$seen = ($order ? $order->get('ord_status') . ' ' . $order->get('ord_error') . ' lines ' . hco_lines($order) : 'no order') . ' asked ' . $asked . ' / ' . $messages;
	if ($delivered) {
		check($order && (int)$order->get('ord_status') === Order::STATUS_PAID && hco_lines($order) === 1 && $asked === $times, "$what: the order is made", $seen);
		$paypal->answer = array(200, json_encode(array('status' => 'CANCELLED', 'custom_id' => $ref)), '');
		list($result, $messages) = hco_request('GET', $get, array());
		check($result->redirect === StoreAddress::get('cart', 'confirm') && $messages === '', "$what: its return, opened again after the subscription ended, shows the receipt", $messages . ' ' . (string)$result->redirect);
	} else {
		check($order && (int)$order->get('ord_status') === Order::STATUS_ERROR && hco_lines($order) === 0 && $asked === $times
			&& strpos((string)$order->get('ord_error'), 'has not started the subscription (APPROVED)') !== false, "$what: the order is kept in error and nothing is delivered", $seen);
		check(strpos($messages, 'still processing your payment') !== false, "$what: the buyer is told PayPal is still at it", $messages);
	}
}
$product_id = $single_id;

hco_cart('refunded', 'hcosessRefunded' . $run_id);
$GLOBALS['hco_paypal_refs'][] = $ref = 'pp_hcorefunded' . $run_id;
SystemBase::rule_checked_write(function () use ($ref) { ShoppingCart::current()->record_payment($ref, 'paypal', array('plan_id' => null)); });
$paypal->payment = hco_paypal_order($ref, array(array('20.00', 'COMPLETED')));
$id = 'PPHCOREFUNDED' . strtoupper($run_id);
hco_request('GET', array('id' => $id), array());
$order = $of_paypal($id);
foreach ($order ? new MultiOrderItem(array('odi_ord_order_id' => $order->key)) : array() as $item) { harness_register_row('odi_order_items', 'odi_order_item_id', $item->key); }
if ($order) { harness_register_user(new User((int)$order->get('ord_usr_user_id'), TRUE)); }
$paypal->payment = hco_paypal_order($ref, array(array('20.00', 'REFUNDED')));
list($result, $messages) = hco_request('GET', array('id' => $id), array());
check($order && $order->is_fulfilled() && $result->redirect === StoreAddress::get('cart', 'confirm') && $messages === '',
	'a paid order\'s return, opened again after the money was given back, shows its receipt', $messages . ' ' . (string)$result->redirect);

// ===========================================================================
section('Two hosted payments for the last one of a product');
// ===========================================================================
harness_set_setting_mem('defaultemail', 'operator_' . $run_id . '@example.com');
$mailed = array();
EmailSender::$capture = function ($template, $to, $vars) use (&$mailed, $run_id) {
	if ($to === 'operator_' . $run_id . '@example.com') { $mailed[] = ($vars['subject'] ?? '') . ' / ' . ($vars['body'] ?? ''); }
	return true;
};
$ticket = new Product($product_id, TRUE);
$limit = (int)$ticket->get_number_purchased() + 1;
$ticket->set('pro_max_purchase_count', $limit);
$ticket->save();
$paying = array();
foreach (array('last', 'over') as $which) {
	hco_cart($which, 'hcosessLimit' . $which . $run_id);
	list($result, $messages, $paying[$which]) = hco_start($stripe);
}
hco_session('hcosessLimitOther' . $run_id);
hco_request('GET', array('session_id' => $paying['last']), array());
$order = hco_order($paying['last']);
check($order && hco_lines($order) === 1 && $mailed === array() && !$order->get('ord_error'), 'the one who takes exactly the last one is not reported',
	json_encode($mailed) . ' ' . ($order ? $order->get('ord_error') : 'no order'));
hco_request('GET', array('session_id' => $paying['over']), array());
hco_request('GET', array('session_id' => $paying['over']), array());
$order = hco_order($paying['over']);
$said = $ticket->get('pro_name') . ' is over its limit: ' . ($limit + 1) . ' sold, limit ' . $limit . '.';
check($order && (int)$order->get('ord_status') === Order::STATUS_PAID && hco_lines($order) === 1, 'the next has paid too, and keeps it', $order ? (string)$order->get('ord_status') : 'no order');
check(count($mailed) === 1 && strpos($mailed[0], $said) !== false && strpos($mailed[0], 'Order #' . $order->key) !== false, 'the operator is told, once', json_encode($mailed));
check((string)$order->get('ord_error') === $said, 'and the order says so', (string)$order->get('ord_error'));
$ticket->set('pro_max_purchase_count', 0);
$ticket->save();

// ===========================================================================
section('An event that filled up while the buyer was paying');
// ===========================================================================
if (!PluginHelper::isPluginActive('event_manager')) {
	harness_skip('event_manager active', 'the plugin is inactive on this deployment');
} else {
	$registrants = function ($event) {
		$ids = array();
		foreach (new MultiEventRegistrant(array('event_id' => $event->key)) as $r) { $ids[(int)$r->get('evr_usr_user_id')] = (int)$r->key; }
		return $ids;
	};
	// Its survey is asked before the purchase, on the product's page.
	$survey = new Survey(NULL);
	$survey->set('svy_name', harness_fixture_name('HCO survey ' . $run_id));
	$survey->save();
	$survey->load();
	harness_register_row('svy_surveys', 'svy_survey_id', $survey->key);
	$question = new Question(NULL);
	$question->set('qst_question', 'Why this one?');
	$question->set('qst_type', Question::TYPE_SHORT_TEXT);
	$question->save();
	$question->load();
	harness_register_row('qst_questions', 'qst_question_id', $question->key);
	$asks = new SurveyQuestion(NULL);
	foreach (array('srq_svy_survey_id' => $survey->key, 'srq_qst_question_id' => $question->key, 'srq_order' => 1) as $field => $value) { $asks->set($field, $value); }
	$asks->save();
	$asks->load();
	harness_register_row('srq_survey_questions', 'srq_survey_question_id', $asks->key);
	foreach (array('the return', 'the webhook, then the return', 'PayPal', 'the return, with room') as $n => $way) {
		$event = new Event(NULL);
		foreach (array('evt_name' => harness_fixture_name('HCO Event ' . $n), 'evt_start_time' => gmdate('Y-m-d H:i:s', time() + 86400),
			'evt_end_time' => gmdate('Y-m-d H:i:s', time() + 90000), 'evt_status' => Event::STATUS_ACTIVE,
			'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_max_signups' => $way === 'the return, with room' ? 2 : 1,
			'evt_is_accepting_signups' => true, 'evt_svy_survey_id' => $survey->key, 'evt_survey_display' => 'required_before_purchase') as $field => $value) { $event->set($field, $value); }
		$event->save();
		$event->load();
		harness_register_row('evt_events', 'evt_event_id', $event->key);
		$ticket->set('pro_fulfillment_provider', 'event_registration');
		$ticket->set('pro_fulfillment_ref', $event->key);
		$ticket->save();

		hco_cart('full' . $n, 'hcosessFull' . $n . $run_id, array('question_' . $question->key => 'The hills ' . $n));
		if ($way === 'PayPal') {
			$recorded = harness_call_logic('plugins/store/logic/checkout_record_paypal_logic.php', 'checkout_record_paypal_logic', array('cart_cs' => ShoppingCart::current()->get_hash()), 'POST');
			$GLOBALS['hco_paypal_refs'][] = $custom_id = (string)($recorded->data['custom_id'] ?? '');
			$get = array('id' => 'PPHCOFULL' . strtoupper($run_id));
			$paypal->payment = hco_paypal_order($custom_id, array(array('20.00', 'COMPLETED')));
		} else {
			list($result, $messages, $sid) = hco_start($stripe);
			$get = array('session_id' => $sid);
		}
		$event->add_registrant(make_user('HcoFirst' . $n . $run_id)->key);

		$mailed = array();
		if ($way === 'the webhook, then the return') {
			SystemBase::$allow_get_mutation = true;
			Order::with_payment_lock($sid, function () use ($stripe, $sid) { return cart_charge_complete_from_webhook($stripe->session($sid)); });
			SystemBase::$allow_get_mutation = false;
		}
		hco_request('GET', $get, array());
		hco_request('GET', $get, array());
		$seated = $registrants($event);
		foreach ($seated as $registrant_id) { harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $registrant_id); }
		$order = null;
		if ($way === 'PayPal') {
			foreach (new MultiOrder(array('ord_paypal_order_id' => $get['id'])) as $o) { $order = $o; }
			if ($order) {
				harness_register_row('ord_orders', 'ord_order_id', $order->key);
				foreach (new MultiOrderItem(array('odi_ord_order_id' => $order->key)) as $item) { harness_register_row('odi_order_items', 'odi_order_item_id', $item->key); }
				harness_register_user(new User((int)$order->get('ord_usr_user_id'), TRUE));
			}
		} else {
			$order = hco_order($sid);
		}
		check($order && (int)$order->get('ord_status') === Order::STATUS_PAID && isset($seated[(int)$order->get('ord_usr_user_id')]) && count($seated) === 2,
			$way . ': the buyer has paid and has the place', json_encode($seated) . ' ' . ($order ? $order->get('ord_status') : 'no order'));
		$answers = array();
		foreach ($order ? new MultiSurveyAnswer(array('sva_svy_survey_id' => $survey->key, 'sva_usr_user_id' => (int)$order->get('ord_usr_user_id'))) : array() as $answer) {
			harness_register_row('sva_survey_answers', 'sva_survey_answer_id', $answer->key);
			$answers[] = $answer->get('sva_answer');
		}
		check($answers === array('The hills ' . $n) && (new EventRegistrant($seated[(int)$order->get('ord_usr_user_id')], TRUE))->get('evr_survey_completed'),
			$way . ': their survey answers are saved, once, and the survey marked completed', json_encode($answers));
		if ($way === 'the return, with room') {
			check($mailed === array() && !$order->get('ord_error'), $way . ': nobody is told anything', json_encode($mailed));
			continue;
		}
		$said = $event->get('evt_name') . ' is over its limit: 2 registered, 1 place.';
		check(count($mailed) === 1 && strpos($mailed[0], $said) !== false && strpos($mailed[0], 'Order #' . $order->key) !== false,
			$way . ': the operator is told, once', json_encode($mailed));
		check((string)$order->get('ord_error') === $said, $way . ': and the order says so', (string)$order->get('ord_error'));
	}
}
EmailSender::$capture = null;
harness_set_setting_mem('use_paypal_checkout', '0');

ShoppingCart::current()->clear_cart();
harness_finish();
