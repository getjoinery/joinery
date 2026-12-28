<?php
/**
 * One buyer at the checkout's card form, with Stripe stood in for:
 * event_last_place_test.php and the store's coupon_limit_test.php buy with it,
 * and run it as a process of its own for the buyer who pays at the same moment.
 * A process, since that is what two buyers are: each request has its own
 * database connection.
 *
 * Usage: php event_buyer.php <product id>[,<product id>] [<coupon code>]
 * Prints "SAID " and what eb_pay() answered, as JSON, then clears its rows
 * away: the place it bought is free again when it ends.
 */

if (php_sapi_name() !== 'cli') { exit(1); }

require_once(dirname(__DIR__, 4) . '/tests/lib/harness.php');
require_once(dirname(__DIR__, 4) . '/tests/lib/logic.php');

/**
 * Stripe's card calls, answered here, for the payment $id. Each hook runs inside its call, as Stripe
 * would be working. $amounts is what each authorization was for.
 */
function eb_stripe(array $hooks = array(), string $authorized_as = 'requires_capture', string $id = 'pi_eb') {
	$stripe = new class extends StripeHelper {
		public $calls = array();
		public $hooks = array();
		public $authorized_as = '';
		public $id = '';
		public $amounts = array();
		public $read_as = 'requires_capture';
		public function __construct() { $this->test_mode = true; }
		private function answer(string $call, string $status) {
			$this->calls[] = $call;
			if (isset($this->hooks[$call])) { ($this->hooks[$call])(); }
			return (object)array('id' => $this->id, 'status' => $status, 'client_secret' => $this->id . '_secret',
				'latest_charge' => $status === 'succeeded' ? 'ch_eb' : null);
		}
		public function get_or_create_stripe_customer($user) { return 'cus_eb'; }
		public function attach_card($payment_method_id, $stripe_customer_id): string { $this->answer('attach', ''); return 'pm_eb'; }
		public function authorize_card_payment($amount, $stripe_customer_id, $payment_method_id, $description, $order, $billing_user, bool $for_later) {
			$this->amounts[] = (float)$amount;
			return $this->answer('authorize', $this->authorized_as);
		}
		public function get_card_payment($intent_id) { return $this->answer('read', $this->read_as); }
		public function capture_card_payment($intent_id) { return $this->answer('capture', 'succeeded'); }
		public function undo_card_payment($intent): int { $this->answer('undo', 'canceled'); return 0; }
	};
	$stripe->hooks = $hooks;
	$stripe->authorized_as = $authorized_as;
	$stripe->id = $id;
	return $stripe;
}

function eb_settings(): void {
	// A network of its own for each run: the checkout counts what one network
	// orders and does not pay for, and those rows outlive the run.
	$_SERVER['REMOTE_ADDR'] = '2001:db8:' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)) . '::1';
	require_once(PathHelper::getIncludePath('plugins/store/logic/cart_charge_logic.php'));
	foreach (array('products_active' => '1', 'events_active' => '1', 'checkout_type' => 'none', 'use_paypal_checkout' => '0',
		'email_validation_mx_check' => '0') as $name => $value) {
		harness_set_setting_mem($name, $value);
	}
	EmailSender::$capture = function () { return true; };
}

/** Sign $user in with one of each product in the cart; $form is what else they fill in on the product's page. */
function eb_cart(User $user, array $product_ids, array $form = array()): void {
	$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$user->key, 'permission' => 0, 'test_mode' => true, 'send_emails' => false);
	(new ReflectionProperty('ShoppingCart', 'active'))->setValue(null, null);
	$cart = ShoppingCart::current();
	foreach ($product_ids as $id) {
		$product = new Product((int)$id, TRUE);
		$data = array('product_version' => $product->get_product_versions(TRUE)->get(0)->key);
		$cart->add_item($product, $form ? $product->validate_form($data + $form, SessionControl::get_instance())[0] : $data);
	}
	$cart->determine_billing_user(array('billing_first_name' => 'Event', 'billing_last_name' => 'Buyer', 'billing_email' => $user->get('usr_email')), true);
}

/**
 * Pay for the cart, or carry on after the bank with $post: whether it went
 * through, what the buyer is told, what Stripe was asked, and how long it took.
 * The rows it made are registered for deletion.
 */
function eb_pay(User $user, $stripe, array $post = array('stripePaymentMethod' => 'pm_eb')): array {
	_cart_charge_gateway('StripeHelper', $stripe);
	harness_set_setting_mem('checkout_type', 'stripe_regular');
	unset($_SESSION['saved_messages']);
	$stripe->calls = array();
	$began = microtime(true);
	$threw = '';
	try { $result = harness_call_logic('plugins/store/logic/cart_charge_logic.php', 'cart_charge_logic', $post); }
	catch (Throwable $e) { $result = LogicResult::render(); $threw = 'threw ' . get_class($e); }   // a fault, which no page catches
	$took = microtime(true) - $began;
	harness_set_setting_mem('checkout_type', 'none');
	$told = array();
	foreach ((array)($_SESSION['saved_messages'] ?? array()) as $m) { $told[] = is_object($m) ? (string)($m->message_text ?? $m->message ?? '') : (string)$m; }

	static $known = array();
	$places = 0;
	foreach (new MultiOrder(array('ord_usr_user_id' => $user->key), array('ord_order_id' => 'ASC')) as $order) {
		if (!isset($known['o' . $order->key])) { harness_register_row('ord_orders', 'ord_order_id', $order->key); }
		$known['o' . $order->key] = true;
		$last = $order;
	}
	foreach (new MultiEventRegistrant(array('user_id' => $user->key)) as $registrant) {
		$places++;
		if (!isset($known['r' . $registrant->key])) { harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $registrant->key); }
		$known['r' . $registrant->key] = true;
	}
	// Last in, first out: the line that names a registration goes before it.
	foreach (new MultiOrderItem(array('odi_usr_user_id' => $user->key)) as $item) {
		if (!isset($known['i' . $item->key])) { harness_register_row('odi_order_items', 'odi_order_item_id', $item->key); }
		$known['i' . $item->key] = true;
	}
	return array(
		'paid'   => isset($last) && (int)$last->get('ord_status') === Order::STATUS_PAID,
		'back'   => $result->redirect === StoreAddress::get('cart', 'checkout'),
		'told'   => trim($threw . $result->error . ' ' . implode(' ', $told)),
		'calls'  => implode(',', $stripe->calls),
		'places' => $places,
		'took'   => round($took, 2),
	);
}

/** Another buyer, in another process, buys one of each product ("12" or "12,13"), with a coupon code or none: what eb_pay() answered there. */
function eb_other_buyer(string $product_ids, string $coupon = ''): array {
	$out = array();
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($product_ids) . ' ' . escapeshellarg($coupon) . ' 2>&1', $out, $code);
	// It ends with 0 only when its rows are gone too.
	foreach ($code === 0 ? $out : array() as $line) {
		if (strpos($line, 'SAID ') === 0) { return (array)json_decode(substr($line, 5), true); }
	}
	return array('paid' => null, 'back' => null, 'told' => 'the other buyer ended with ' . $code . ': ' . implode(' / ', array_slice($out, -5)),
		'calls' => '', 'places' => -1, 'took' => 0);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	harness_boot(array('name' => 'event_buyer', 'tier' => 'db', 'env' => 'dev-only', 'needs' => array()));
	harness_test_mode();
	eb_settings();
	$buyer = make_user('EbOther' . bin2hex(random_bytes(3)));
	eb_cart($buyer, array_map('intval', explode(',', (string)($argv[1] ?? '0'))));
	$took = ($argv[2] ?? '') === '' ? null : ShoppingCart::current()->add_coupon($argv[2]);
	$total = ShoppingCart::current()->get_total();
	$said = eb_pay($buyer, eb_stripe()) + array('code' => $took, 'total' => $total);
	echo 'SAID ' . json_encode($said) . "\n";
	check(true, 'asked');
	harness_finish();
}
