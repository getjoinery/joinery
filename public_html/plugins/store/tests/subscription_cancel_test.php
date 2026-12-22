<?php
/** @joinery-test
 * name: subscription_cancel
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Cancelling a subscription goes to the provider that bills it, and only by POST.
 *
 * B1 (specs/admin_subscription_cancel.md): the cancel called Stripe for every
 * subscription, so a PayPal, App Store or Google Play one failed with "unable
 * to cancel". B2: Cancel was a link, and the route acted on a GET, so any page
 * a signed-in buyer — or an admin, from the user page's panel — visited could
 * cancel a subscription.
 *
 * Both providers are doubled through the model's seams; nothing reaches Stripe
 * or PayPal.
 *
 * Run: php plugins/store/tests/subscription_cancel_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/logic/orders_recurring_action_logic.php'));

class ScFakeStripe {
	public $cancels = array();
	public $refreshed = 0;
	public $sides = array();
	public $refuses = '';
	private function asked() {
		$this->sides[] = TestMode::active() ? 'test' : 'live';
		if ($this->refuses !== '') { throw new Exception($this->refuses); }
	}
	public function cancel_subscription($id, $type) { $this->asked(); $this->cancels[] = array($id, $type); return (object)array('id' => $id); }
	public function reactivate_subscription($id) { $this->asked(); return true; }
	public function update_subscription_in_order_item($item) { $this->refreshed++; return true; }
}

class ScFakePaypal {
	public $cancels = array();
	public function cancel_subscription($id, $reason = '') { $this->cancels[] = $id; return true; }
}

/** An order item whose provider clients are the doubles. */
class ScOrderItem extends OrderItem {
	public static $stripe;
	public static $paypal;
	public static $made_on = array();
	protected function stripe_helper() { self::$made_on[] = TestMode::active() ? 'test' : 'live'; return self::$stripe; }
	protected function paypal_helper() { return self::$paypal; }
	public static $notices = array();
	protected function send_notice($to, array $values) { self::$notices[] = array($to, $values); }
}

$suffix = getmypid() . '-' . random_int(1000, 9999);
$buyer = make_user('SubCancel');

$order = new Order(NULL);
$order->set('ord_usr_user_id', $buyer->key);
$order->save();
$order->load();
harness_register_row('ord_orders', 'ord_order_id', $order->key);

function sc_item($order, $buyer, array $provider_fields) {
	$item = new OrderItem(NULL);
	$item->set('odi_ord_order_id', $order->key);
	$item->set('odi_pro_product_id', 999999001);
	$item->set('odi_usr_user_id', $buyer->key);
	$item->set('odi_price', '9.00');
	$item->set('odi_status', OrderItem::STATUS_PAID);
	$item->set('odi_is_subscription', true);
	$item->set('odi_subscription_status', 'active');
	foreach ($provider_fields as $field => $value) { $item->set($field, $value); }
	$item->save();
	$item->load();
	harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);
	return new ScOrderItem((int)$item->key, TRUE);
}

function sc_throws(callable $fn): string {
	try { $fn(); } catch (Throwable $e) { return $e->getMessage(); }
	return '';
}

$stripe_item = sc_item($order, $buyer, array('odi_stripe_subscription_id' => 'sub_sc_' . $suffix));
$paypal_item = sc_item($order, $buyer, array('odi_paypal_subscription_id' => 'I-SC' . $suffix));
$apple_item  = sc_item($order, $buyer, array('odi_app_store_original_transaction_id' => 'sc' . $suffix));
$play_item   = sc_item($order, $buyer, array('odi_play_purchase_token' => 'sc-' . $suffix));
$bare_item   = sc_item($order, $buyer, array());

// Acting as the buyer, who may write their own order items.
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = $buyer->key;
$_SESSION['permission'] = 0;

// ---------------------------------------------------------------------------
section('A Stripe subscription is cancelled at Stripe, as asked');
ScOrderItem::$stripe = new ScFakeStripe();
ScOrderItem::$paypal = new ScFakePaypal();
check($stripe_item->cancel_subscription_order_item(false, 'period_end') === true, 'the cancel succeeds');
check(ScOrderItem::$stripe->cancels === array(array('sub_sc_' . $suffix, 'period_end')), 'Stripe is asked, with its id and the timing',
	json_encode(ScOrderItem::$stripe->cancels));
check(ScOrderItem::$stripe->refreshed === 1, 'and the row is read back from Stripe');
check(ScOrderItem::$paypal->cancels === array(), 'PayPal is not asked');

// ---------------------------------------------------------------------------
section('The cancel notice reaches an address that is no user\'s');

// dev's notify list held one address with no account: the notice step called
// a method on the missing user, and the cancel page answered 500 after Stripe
// had cancelled (T-P1 cleanup, 2026-10-17).
$stranger = 'sc-nobody-' . $suffix . '@example.com';
harness_set_setting_mem('subscription_notification_emails', $stranger . ', ' . $buyer->get('usr_email'));
ScOrderItem::$stripe = new ScFakeStripe();
ScOrderItem::$notices = array();
$notify_item = sc_item($order, $buyer, array('odi_stripe_subscription_id' => 'sub_scn_' . $suffix));
$said = sc_throws(function () use ($notify_item) { $notify_item->cancel_subscription_order_item(true, 'period_end'); });
check($said === '', 'a cancel with notices on finishes', $said);
$to = array_map(function ($n) { return $n[0]; }, ScOrderItem::$notices);
check($to === array($stranger, $buyer->get('usr_email')), 'each address on the list is told, trimmed, the stranger too', json_encode($to));
check((ScOrderItem::$notices[0][1]['recipient']['usr_email'] ?? '') === $stranger
	&& (int)(ScOrderItem::$notices[1][1]['recipient']['usr_user_id'] ?? 0) === (int)$buyer->key,
	'a user\'s notice carries their record; a stranger\'s carries the address');
harness_set_setting_mem('subscription_notification_emails', '');

// ---------------------------------------------------------------------------
section('A PayPal subscription is cancelled at PayPal, never at Stripe');
ScOrderItem::$stripe = new ScFakeStripe();
ScOrderItem::$paypal = new ScFakePaypal();
check($paypal_item->cancel_subscription_order_item(false, 'period_end') === true, 'the cancel succeeds');
check(ScOrderItem::$paypal->cancels === array('I-SC' . $suffix), 'PayPal is asked, with its id', json_encode(ScOrderItem::$paypal->cancels));
check(ScOrderItem::$stripe->cancels === array(), 'Stripe is not asked');
$fresh = new OrderItem((int)$paypal_item->key, TRUE);
check($fresh->get('odi_subscription_status') === 'canceled' && (string)$fresh->get('odi_subscription_cancelled_time') !== '',
	'the row records it cancelled now: PayPal stops billing at once');

// ---------------------------------------------------------------------------
section('An app-store subscription is refused with where its buyer cancels it');
ScOrderItem::$stripe = new ScFakeStripe();
ScOrderItem::$paypal = new ScFakePaypal();
$apple = sc_throws(function () use ($apple_item) { $apple_item->cancel_subscription_order_item(false, 'period_end'); });
check(strpos($apple, 'App Store') !== false && strpos($apple, 'Apple ID') !== false, 'the App Store one names where', $apple);
$play = sc_throws(function () use ($play_item) { $play_item->cancel_subscription_order_item(false, 'period_end'); });
check(strpos($play, 'Google Play') !== false, 'the Google Play one names where', $play);
$bare = sc_throws(function () use ($bare_item) { $bare_item->cancel_subscription_order_item(false, 'period_end'); });
check(strpos($bare, 'not linked to a payment provider') !== false, 'one with no provider says so', $bare);
check(ScOrderItem::$stripe->cancels === array() && ScOrderItem::$paypal->cancels === array(), 'and no provider is asked');
check($apple_item->subscription_cancel_blocker() !== null && $stripe_item->subscription_cancel_blocker() === null
	&& $paypal_item->subscription_cancel_blocker() === null, 'the pages read the same answer to show text instead of a button');

// ---------------------------------------------------------------------------
section('A cancel goes to the side of Stripe the order was bought on');

// getjoinery took a test-mode order and then ran on live keys: its cancel asked
// the live account for a subscription only the test one has (2026-12-22).
harness_set_setting_mem('debug', '0');
$test_order = new Order(NULL);
$test_order->set('ord_usr_user_id', $buyer->key);
$test_order->set('ord_test_mode', true);
$test_order->save();
$test_order->load();
harness_register_row('ord_orders', 'ord_order_id', $test_order->key);
foreach (array('test' => $test_order, 'live' => $order) as $side => $of) {
	ScOrderItem::$stripe = new ScFakeStripe();
	ScOrderItem::$made_on = array();
	$sided = sc_item($of, $buyer, array('odi_stripe_subscription_id' => 'sub_sc_' . $side . $suffix));
	$sided->cancel_subscription_order_item(false, 'period_end');
	check(ScOrderItem::$stripe->sides === array($side) && ScOrderItem::$made_on === array($side),
		"a $side order's cancel makes its client and asks on the $side side", json_encode(array(ScOrderItem::$made_on, ScOrderItem::$stripe->sides)));
	$sided->set('odi_payment_source', 'stripe');
	$sided->set('odi_subscription_cancel_at_period_end', true);
	$sided->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', time() + 86400));
	$sided->save();
	$sided->resume_subscription_order_item();
	check(ScOrderItem::$stripe->sides === array($side, $side), 'and so does taking the cancel back', json_encode(ScOrderItem::$stripe->sides));
	check(TestMode::active() === false, 'the request itself stays on the live side');
	ScOrderItem::$stripe->refuses = 'No such subscription';
	$refused = null;
	try { $sided->cancel_subscription_order_item(false, 'period_end'); } catch (Throwable $e) { $refused = $e; }
	check($refused instanceof SystemDisplayablePermanentError && strpos($refused->getMessage(), 'No such subscription') !== false,
		'what the provider throws is said to the person cancelling', $refused ? get_class($refused) . ': ' . $refused->getMessage() : 'nothing thrown');
	check(TestMode::active() === false, 'and the side is given back after it');
}
harness_set_setting_mem('debug', '1');

// ---------------------------------------------------------------------------
section('The cancel route refuses a GET');
$settings = Globalvars::get_instance();
$was_method = $_SERVER['REQUEST_METHOD'] ?? null;
$_SERVER['REQUEST_METHOD'] = 'GET';
try {
	$stripe_before = new OrderItem((int)$stripe_item->key, TRUE);
	$result = orders_recurring_action_logic(array('order_item_id' => (int)$stripe_item->key));
	if ($settings->get_setting('products_active')) {
		check((string)$result->error === 'Cancel a subscription with the Cancel button on your subscriptions page.',
			'a GET is refused, before anything is asked of a provider', (string)$result->error);
	} else {
		check(false, 'products_active is on for this check', 'the store is switched off on this site');
	}
	$stripe_after = new OrderItem((int)$stripe_item->key, TRUE);
	check((string)$stripe_after->get('odi_subscription_status') === (string)$stripe_before->get('odi_subscription_status'),
		'and the subscription is untouched');
} finally {
	if ($was_method === null) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD'] = $was_method; }
}

// ---------------------------------------------------------------------------
section('Nothing links to the cancel route');
$root = PathHelper::getIncludePath('');
$links = array();
foreach (array('plugins', 'theme', 'views', 'adm') as $dir) {
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $file) {
		if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/tests/') !== false) { continue; }
		// The cancel page is named by its address or by its page key.
		if (preg_match('#href=["\']?[^>]{0,200}(/profile/orders_recurring_action|recurring_action)#', (string)file_get_contents($file->getPathname()))) {
			$links[] = substr($file->getPathname(), strlen($root));
		}
	}
}
check($links === array(), 'no page offers a cancel as a link', implode(', ', $links));

harness_finish();
