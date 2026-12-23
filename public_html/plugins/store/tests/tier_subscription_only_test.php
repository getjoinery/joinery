<?php
/** @joinery-test
 * name: tier_subscription_only
 * tier: db
 * env: any
 * needs: []
 */
/**
 * Tier billing reads only tier subscriptions (hosting_paid_launch B10).
 *
 * A getjoinery buyer can hold a hosting subscription beside a tier one. The
 * tier side (change tier, the app store's exclusivity rule, revoking the tier
 * when a subscription ends) must act on the tier's own line and never on the
 * hosting line, even when the hosting line is the newer one.
 *
 *  - **MultiOrderItem grants_tier** keeps only lines whose product grants a tier.
 *  - **change_tier_logic** picks the tier subscription, not the newer hosting one.
 *  - **getActiveSubscriptionSource / userHasActiveSubscription** ignore a
 *    hosting subscription, so it never blocks a tier bought in an app.
 *  - **handleSubscriptionExpired** leaves the tier alone when the hosting line ends,
 *    and revokes it when the tier's line ends.
 *  - **The billing page** shows each subscription in its own section, and a cycle
 *    change acts only on a subscription of the buyer's own, to a cycle it offers (B12).
 *  - **One Stripe subscription can pay for two lines**: a change finds the item
 *    that bills its own line (StripeHelper::subscription_item_for_line).
 *  - **A plan change's order** says whether it was paid on Stripe's test side.
 *
 * Every row is made inside one transaction and rolled back.
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/store/logic/change_tier_logic.php'));
require_once(PathHelper::getIncludePath('plugins/store/logic/billing_logic.php'));
$_SERVER['REQUEST_METHOD'] = 'POST';   // what is asked of the page here is asked by its buttons

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$suffix = substr(bin2hex(random_bytes(4)), 0, 8);

harness_set_setting_mem('products_active', '1');
harness_set_setting_mem('subscriptions_active', '1');

$user = make_user_row('tso' . $suffix);
$uid = (int)$user->key;

$tier = new SubscriptionTier(NULL);
$tier->set('sbt_tier_level', 950);
$tier->set('sbt_name', 'tso_' . $suffix);
$tier->set('sbt_display_name', 'TSO ' . $suffix);
$tier->set('sbt_is_active', true);
$tier->save();
$tier->load();

$make_product = function (string $name, $tier_id) use ($suffix) {
	$p = new Product(NULL);
	$p->set('pro_name', $name . ' ' . $suffix);
	$p->set('pro_link', str_replace(' ', '-', strtolower($name)) . '-' . $suffix);
	if ($tier_id) {
		$p->set('pro_sbt_subscription_tier_id', (int)$tier_id);
	}
	$p->save();
	return $p;
};
$tier_product = $make_product('TSO tier', $tier->key);
$hosting_product = $make_product('TSO hosting', null);

$make_line = function ($product, string $stripe_sub) use ($uid) {
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $uid);
	$order->set('ord_status', Order::STATUS_PAID);
	$order->set('ord_payment_method', 'stripe');
	$order->set('ord_total_cost', 5);
	$order->save();
	$item = new OrderItem(NULL);
	$item->set('odi_ord_order_id', $order->key);
	$item->set('odi_usr_user_id', $uid);
	$item->set('odi_pro_product_id', $product->key);
	$item->set('odi_price', 5);
	$item->set('odi_status', OrderItem::STATUS_PAID);
	$item->set('odi_is_subscription', true);
	$item->set('odi_stripe_subscription_id', $stripe_sub);
	$item->set('odi_subscription_status', 'active');
	$item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', time() + 20 * 86400));
	$item->save();
	return $item;
};

section('A buyer with only a hosting subscription has no tier subscription');
$hosting_line = $make_line($hosting_product, 'sub_tso_hosting_' . $suffix);
$ids = function (array $opts) use ($uid) {
	$out = array();
	foreach (new MultiOrderItem(array_merge(array('user_id' => $uid), $opts)) as $i) { $out[] = (int)$i->key; }
	return $out;
};
check($ids(array('is_current_subscription' => true)) === array((int)$hosting_line->key), 'the hosting line is a current subscription');
check($ids(array('is_current_subscription' => true, 'grants_tier' => true)) === array(), 'but not a tier subscription');
check(TierBilling::getActiveSubscriptionSource($uid) === null, 'no active tier source, so nothing to conflict with');
check(TierBilling::sourceConflict($uid, 'app_store') === null, 'a tier bought in an app is not refused because of hosting');
check(!TierBilling::userHasActiveSubscription($uid), 'userHasActiveSubscription reads no tier subscription');

section('The tier line, older than the hosting line, is the one change tier acts on');
$db->exec('DELETE FROM odi_order_items WHERE odi_order_item_id = ' . (int)$hosting_line->key);
$tier_line = $make_line($tier_product, 'sub_tso_tier_' . $suffix);
$hosting_line = $make_line($hosting_product, 'sub_tso_hosting2_' . $suffix);
$tier->addUser($uid, 'purchase', 'order', (int)$tier_line->get('odi_ord_order_id'));
check((int)$hosting_line->key > (int)$tier_line->key, 'the hosting line is the newer one');
check($ids(array('is_current_subscription' => true, 'grants_tier' => true)) === array((int)$tier_line->key), 'grants_tier keeps only the tier line');
check(TierBilling::getActiveSubscriptionSource($uid) === 'stripe' && TierBilling::userHasActiveSubscription($uid), 'the tier line is the active tier subscription');

section('Edges: a product filter beside grants_tier, a retired tier product, a product gone for good');
check($ids(array('odi_pro_product_id' => (int)$tier_product->key, 'grants_tier' => true)) === array((int)$tier_line->key)
	&& $ids(array('odi_pro_product_id' => (int)$hosting_product->key, 'grants_tier' => true)) === array(),
	'grants_tier and a product filter both apply');
$db->exec("UPDATE pro_products SET pro_delete_time = now() WHERE pro_product_id = " . (int)$tier_product->key);
check($ids(array('is_current_subscription' => true, 'grants_tier' => true)) === array((int)$tier_line->key)
	&& TierBilling::lineGrantsTier($tier_line), 'a soft-deleted tier product\'s line is still a tier line');
$db->exec("UPDATE pro_products SET pro_delete_time = NULL WHERE pro_product_id = " . (int)$tier_product->key);
$ghost = new OrderItem(NULL);
$ghost->set('odi_pro_product_id', 2147480000);
check(TierBilling::lineGrantsTier($ghost) === false, 'a line whose product is gone for good grants no tier, without throwing');

section('A hosting subscription ending leaves the tier; the tier\'s own line ending revokes it');
check(TierBilling::lineGrantsTier($tier_line) && !TierBilling::lineGrantsTier($hosting_line), 'lineGrantsTier tells the two apart');
TierBilling::handleSubscriptionExpired($uid, $hosting_line);
$t = SubscriptionTier::GetUserTier($uid);
check($t && (int)$t->key === (int)$tier->key, 'the hosting line ending leaves the buyer in their tier');
TierBilling::handleSubscriptionExpired($uid, $tier_line);
check(SubscriptionTier::GetUserTier($uid) === null, 'the tier line ending revokes the tier');

section('Change tier, signed in as the buyer, acts on the tier line');
$_SESSION['usr_user_id'] = $uid;
$_SESSION['loggedin'] = true;
SessionControl::get_instance();
$result = change_tier_logic(array());
$picked = $result->data['current_subscription'] ?? null;
check($picked && (int)$picked->key === (int)$tier_line->key, 'change_tier_logic picks the tier subscription, not the newer hosting one',
	$picked ? 'picked #' . $picked->key : 'none (' . json_encode(array_keys((array)$result->data)) . ')');

section('The billing page shows each subscription, and changes only the one it names');
$billing = billing_logic(array());
$listed = array_map(function ($sec) { return (int)$sec['item']->key; }, $billing->data['subscriptions'] ?? array());
check(in_array((int)$tier_line->key, $listed, true) && in_array((int)$hosting_line->key, $listed, true) && count($listed) === 2,
	'both the tier and the hosting subscription get a section', json_encode($listed));
check(!empty($billing->data['has_tier_subscription']), 'the change-tier link is offered for the tier subscription');
$other = make_user_row('tso2' . $suffix);
$_SESSION['usr_user_id'] = (int)$other->key;
$theirs = billing_logic(array());
check(($theirs->data['subscriptions'] ?? null) === array() && empty($theirs->data['has_tier_subscription']),
	'another buyer sees none of them');
$refused = billing_logic(array('action' => 'change_billing_cycle', 'odi_order_item_id' => (int)$tier_line->key, 'new_version_id' => 1));
check(strpos((string)($refused->data['error_message'] ?? ''), 'your own Stripe subscriptions') !== false,
	'a cycle change naming someone else\'s subscription is refused', json_encode($refused->data['error_message'] ?? null));
$_SESSION['usr_user_id'] = $uid;
$bad_version = billing_logic(array('action' => 'change_billing_cycle', 'odi_order_item_id' => (int)$hosting_line->key, 'new_version_id' => 1));
check(strpos((string)($bad_version->data['error_message'] ?? ''), 'your own Stripe subscriptions') !== false
	|| strpos((string)($bad_version->data['error_message'] ?? ''), 'Invalid billing option') !== false,
	'a cycle the page does not offer that line is refused', json_encode($bad_version->data['error_message'] ?? null));

section('The history says when a payment was given back');
check(billing_payment_status('paid', 12.0, 0.0) === 'paid', 'nothing back: paid');
check(billing_payment_status('paid', 12.0, 12.0) === 'refunded', 'all of it back: refunded');
check(billing_payment_status('paid', 12.0, 5.5) === 'partly refunded', 'some of it back: partly refunded');
check(billing_payment_status('open', 12.0, 0.0) === 'open' && billing_payment_status('void', 0.0, 0.0) === 'void', 'an invoice not paid keeps its own word');
check(billing_paypal_status('COMPLETED') === 'paid' && billing_paypal_status('PARTIALLY_REFUNDED') === 'partly refunded'
	&& billing_paypal_status('REFUNDED') === 'refunded' && billing_paypal_status('PENDING') === 'pending', 'PayPal\'s words become the same ones');
$history = function () { return array_column(billing_logic(array())->data['invoices'], 'status', 'description'); };
$old_order = new Order(NULL);
$old_order->set('ord_usr_user_id', $uid);
$old_order->set('ord_total_cost', 30);
$old_order->set('ord_status', Order::STATUS_PAID);
$old_order->set('ord_timestamp', 'now()');
$old_order->save();
check(($history()['Order #' . $old_order->key] ?? null) === 'paid', 'an order is listed as paid', json_encode($history()));
$old_order->set('ord_refund_amount', 30);
$old_order->save();
check(($history()['Order #' . $old_order->key] ?? null) === 'refunded', 'and as refunded once its money went back', json_encode($history()));

section('One Stripe subscription paying for two lines: each line finds its own item');
$sh = (new ReflectionClass('StripeHelper'))->newInstanceWithoutConstructor();
$sh->test_mode = false;
$db->exec("UPDATE pro_products SET pro_stripe_product_id = 'prod_tso_tier_" . $suffix . "' WHERE pro_product_id = " . (int)$tier_product->key);
$db->exec("UPDATE pro_products SET pro_stripe_product_id = 'prod_tso_host_" . $suffix . "' WHERE pro_product_id = " . (int)$hosting_product->key);
$tier_line = new OrderItem((int)$tier_line->key, TRUE);
$hosting_line = new OrderItem((int)$hosting_line->key, TRUE);
$item = function ($id, $product) { return (object)array('id' => $id, 'price' => (object)array('id' => 'price_x_' . $id, 'product' => $product)); };
$two = (object)array('items' => (object)array('data' => array(
	$item('si_tier', 'prod_tso_tier_' . $suffix),
	$item('si_host', (object)array('id' => 'prod_tso_host_' . $suffix)),
)));
check($sh->subscription_item_for_line($two, $hosting_line)->id === 'si_host' && $sh->subscription_item_for_line($two, $tier_line)->id === 'si_tier',
	'the hosting line finds the hosting item (first or second, string or expanded product), the tier line the tier item');
$none = (object)array('items' => (object)array('data' => array($item('si_a', 'prod_other'), $item('si_b', 'prod_other2'))));
$why = '';
try { $sh->subscription_item_for_line($none, $tier_line); } catch (Exception $e) { $why = $e->getMessage(); }
check(strpos($why, 'no item for this plan') !== false, 'no matching item refuses rather than taking the first', $why);
$dup = (object)array('items' => (object)array('data' => array($item('si_a', 'prod_tso_tier_' . $suffix), $item('si_b', 'prod_tso_tier_' . $suffix))));
$why = '';
try { $sh->subscription_item_for_line($dup, $tier_line); } catch (Exception $e) { $why = $e->getMessage(); }
check(strpos($why, 'more than once') !== false, 'two matching items refuse', $why);
$one = (object)array('items' => (object)array('data' => array($item('si_only', 'prod_renamed'))));
check($sh->subscription_item_for_line($one, $tier_line)->id === 'si_only', 'a one-item subscription is that item');

section('A tier change replaces the tier line only: the hosting line bought beside it stays current');
$sub = 'sub_tso_cart_' . $suffix;
$cart = new Order(NULL);
$cart->set('ord_usr_user_id', $uid);
$cart->set('ord_status', Order::STATUS_PAID);
$cart->set('ord_total_cost', 10);
$cart->save();
$line_on = function ($order, $product) use ($uid, $sub) {
	$i = new OrderItem(NULL);
	$i->set('odi_ord_order_id', $order->key);
	$i->set('odi_usr_user_id', $uid);
	$i->set('odi_pro_product_id', $product->key);
	$i->set('odi_price', 5);
	$i->set('odi_status', OrderItem::STATUS_PAID);
	$i->set('odi_is_subscription', true);
	$i->set('odi_stripe_subscription_id', $sub);
	$i->set('odi_subscription_status', 'active');
	$i->save();
	return (int)$i->key;
};
$cart_tier = $line_on($cart, $tier_product);
$cart_host = $line_on($cart, $hosting_product);
$ids_now = function () use ($sub) {
	return array_map(function ($l) { return (int)$l->key; }, StripeHelper::subscription_current_lines($sub));
};
check($ids_now() === array($cart_host, $cart_tier), 'one cart: both lines are current');
$change = new Order(NULL);
$change->set('ord_usr_user_id', $uid);
$change->set('ord_status', Order::STATUS_PAID);
$change->set('ord_total_cost', 5);
$change->save();
$new_tier = $line_on($change, $tier_product);
check($ids_now() === array($new_tier, $cart_host), 'after a tier change: the new tier line and the hosting line, not the replaced tier line',
	json_encode($ids_now()));
$change2 = new Order(NULL);
$change2->set('ord_usr_user_id', $uid);
$change2->set('ord_status', Order::STATUS_PAID);
$change2->set('ord_total_cost', 5);
$change2->save();
$newer_tier = $line_on($change2, $tier_product);
check($ids_now() === array($newer_tier, $cart_host), 'and after a second change, still the hosting line');
$second_host = $line_on($change2, $hosting_product);
$in_place_of = function (int $line_id): int { $l = StripeHelper::replacing_line(new OrderItem($line_id, TRUE)); return $l ? (int)$l->key : 0; };
check($in_place_of($cart_tier) === $newer_tier && $in_place_of($new_tier) === $newer_tier,
	'what stands in a replaced tier line\'s place is the tier line, not a newer line for something else', json_encode(array($in_place_of($cart_tier), $newer_tier, $second_host)));
check($in_place_of($newer_tier) === 0 && $in_place_of($cart_host) === 0, 'and nothing stands in a current line\'s');

section('The order a plan change makes says which side of Stripe it was paid on');
/** Stripe, answering what a plan change asks: the price, the subscription, its new price. */
class TsoStripe implements \Stripe\HttpClient\ClientInterface {
	public $product = '';
	public $seen = array();
	public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1') {
		$path = (string)parse_url($absUrl, PHP_URL_PATH);
		$this->seen[] = $method . ' ' . $path;
		$price = array('id' => 'price_' . $this->product, 'object' => 'price', 'product' => $this->product, 'unit_amount' => 700, 'active' => true,
			'recurring' => array('interval' => 'month', 'trial_period_days' => null));
		if ($path === '/v1/prices') {
			$body = array('object' => 'list', 'url' => '/v1/prices', 'has_more' => false, 'data' => array($price));
		} elseif (strpos($path, '/v1/subscriptions/') === 0) {
			$body = array('id' => basename($path), 'object' => 'subscription', 'status' => 'active', 'current_period_end' => time() + 30 * 86400,
				'items' => array('object' => 'list', 'data' => array(array('id' => 'si_tso', 'object' => 'subscription_item', 'price' => $price))));
		} else {
			return array(json_encode(array('error' => array('type' => 'invalid_request_error', 'message' => 'not in this test'))), 400, array());
		}
		return array(json_encode($body), 200, array());
	}
}
$stripe = new TsoStripe();
\Stripe\ApiRequestor::setHttpClient($stripe);
harness_defer(function () { \Stripe\ApiRequestor::setHttpClient(null); });
// Stand-in keys, not real ones; the prefix is what the helper reads.
foreach (array('' => 'live', '_test' => 'test') as $end => $side) {
	harness_set_setting_mem('stripe_api_key' . $end, 'pk_' . $side . '_tso');
	harness_set_setting_mem('stripe_api_pkey' . $end, 'sk_' . $side . '_tso');
}
harness_set_setting_mem('subscription_downgrades_enabled', '1');
harness_set_setting_mem('debug', '0'); // so the live side can be asked for
harness_set_setting_mem('subscription_downgrade_timing', 'immediate');
$above = new SubscriptionTier(NULL);
$above->set('sbt_tier_level', 960);
$above->set('sbt_name', 'tso_up_' . $suffix);
$above->set('sbt_display_name', 'TSO up ' . $suffix);
$above->set('sbt_is_active', true);
$above->save();
$above->load();
$above_product = $make_product('TSO above', $above->key);
foreach (array(array($tier_product, 'tier'), array($above_product, 'above')) as list($p, $name)) {
	$db->exec("UPDATE pro_products SET pro_is_active = true, pro_stripe_product_id = 'prod_tso_{$name}_$suffix', pro_stripe_product_id_test = 'prod_tso_{$name}_$suffix' WHERE pro_product_id = " . (int)$p->key);
	$v = new ProductVersion(NULL);
	$v->set('prv_pro_product_id', (int)$p->key);
	$v->set('prv_version_name', 'TSO ' . $name);
	$v->set('prv_version_price', 7);
	$v->set('prv_price_type', 'month');
	$v->set('prv_status', 1);
	$v->save();
}
foreach (array('test' => true, 'live' => false) as $side => $is_test) {
	$changer = make_user_row('tsoc' . $side . $suffix);
	$uid = (int)$changer->key;
	$_SESSION['usr_user_id'] = $uid;
	$first = $make_line($tier_product, 'sub_tso_' . $side . '_' . $suffix);
	$first->set('odi_usr_user_id', $uid);
	$first->save();
	$tier->addUser($uid, 'purchase', 'order', (int)$first->get('odi_ord_order_id'));
	foreach (array('upgrade' => array($above_product, 'above'), 'downgrade' => array($tier_product, 'tier')) as $action => list($to, $name)) {
		$from = $action === 'upgrade' ? 'tier' : 'above';
		$stripe->product = 'prod_tso_' . $name . '_' . $suffix;
		$change = function () use ($action, $to) { return change_tier_logic(array('action' => $action, 'product_id' => (int)$to->key)); };
		$done = $is_test ? TestMode::on_test_side($change) : TestMode::on_live_side($change);
		$lines = $db->query('SELECT o.ord_test_mode FROM ord_orders o JOIN odi_order_items i ON i.odi_ord_order_id = o.ord_order_id'
			. ' WHERE i.odi_usr_user_id = ' . $uid . ' ORDER BY i.odi_order_item_id')->fetchAll(PDO::FETCH_COLUMN);
		check(empty($done->data['error_message']) && count($lines) === ($action === 'upgrade' ? 2 : 3) && (bool)end($lines) === $is_test,
			"$action on the $side side: its order is " . ($is_test ? '' : 'not ') . 'a test order',
			json_encode(array($done->data['error_message'] ?? null, $lines, $stripe->seen)));
	}
}

$_SESSION = array();
$db->rollBack();
harness_finish();
