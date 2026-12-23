<?php
/** @joinery-test
 * name: plan_change
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A member's plan lines: which price a plan change is to, which tier is left
 * when a plan ends, what a later change does to the rest of the subscription,
 * and a plan bought for nothing.
 *
 *  - **The price chosen is the price changed to** (B214): the version named by
 *    the card, never the product's first; one price is found by itself, two
 *    are refused without a version.
 *  - **The tier left is the highest still paid for** (B215), whichever line
 *    ends and whoever ends it; the member is told only when it really changed.
 *    What was bought once has no end, so it counts until its price goes back
 *    whole (B441). A plan moved to a lower one, on the page or by Stripe, asks
 *    the same (B473).
 *  - **A cancel at once is announced by its own save** (B425), not left to an
 *    event of Stripe's or PayPal's that can be lost.
 *  - **A plan line that was replaced stays ended** (B330): its subscription pays
 *    for the new line, and looking at the old order takes nothing from it.
 *  - **A change at the period's end keeps the other items** (B216), and a
 *    waiting one is let go before the next change, cancel or resume.
 *  - **A subscription bought for nothing** (B218) shows, cancels here and is
 *    never looked up at Stripe.
 *  - **The cancel button says when the plan ends** (B329): at once for PayPal
 *    and for a plan that costs nothing, whatever the timing setting. A cancel
 *    promises no refund, because it makes none.
 *  - **A link changes no plan** (B426): only the page's own buttons, which are
 *    POSTs, cancel or change one, or ask Stripe to.
 *  - **The day a changed plan is paid to is stored in UTC** (B558), whatever
 *    PHP's zone is.
 *  - **A change made at once takes a waiting cancel back**, in the one request
 *    that changes the price, and the page says so before the button is pressed.
 *  - **A tier an admin gave by hand is kept** when a paid plan ends or moves,
 *    and goes when an admin takes it away.
 *  - **The page names both plans** when the one held is not the one the
 *    subscription is for.
 *
 * Stripe is a stand-in HTTP client. Every row is made inside one transaction
 * and rolled back.
 *
 * Run: php plugins/store/tests/plan_change_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/store/logic/change_tier_logic.php'));
$_SERVER['REQUEST_METHOD'] = 'POST';   // what is asked of the page here is asked by its buttons

/** Hears every signal, in place of the site's subscribers. */
class PcSignals {
	public static $heard = array();
	public static function handle($signal, $payload) { self::$heard[] = array($signal, (int)($payload['order_item_id'] ?? 0)); }
}

/** PayPal, which ends what it is asked to. */
class PcPaypal {
	public static $asked = array();
	public function cancel_subscription($id) { self::$asked[] = $id; return true; }
}
// The page makes its own PayPal helper, so its function is also here with the stand-in in the helper's place.
preg_match('/^function change_tier_logic\(.*?^}/ms', file_get_contents(PathHelper::getIncludePath('plugins/store/logic/change_tier_logic.php')), $page);
eval(str_replace(array('function change_tier_logic(', 'new PaypalHelper()'), array('function pc_change_tier_logic(', 'new PcPaypal()'), $page[0]));

/** Stripe: one subscription with the items given, and what was asked of it. */
class PcStripe implements \Stripe\HttpClient\ClientInterface {
	public $items = array();      // [item id => price array]
	public $prices = array();     // price id => price array
	public $schedule = null;
	public $status = 'active';
	public $cancels = array();    // subscription id => when it ends: 'period_end', or a day of its own
	public $asked = array();      // [method path, params]
	public function calls(): array { return array_column($this->asked, 0); }
	public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1') {
		$path = (string)parse_url($absUrl, PHP_URL_PATH);
		$this->asked[] = array($method . ' ' . $path, (array)$params);
		$answer = function (array $body) { return array(json_encode($body), 200, array()); };
		if ($path === '/v1/prices' && $method === 'get') {
			$of = array_values(array_filter($this->prices, function ($p) use ($params) { return $p['product'] === ($params['product'] ?? ''); }));
			return $answer(array('object' => 'list', 'url' => '/v1/prices', 'has_more' => false, 'data' => $of));
		}
		if (strpos($path, '/v1/subscription_schedules') === 0) {
			if (substr($path, -8) === '/release') {
				$this->schedule = null;
				return $answer(array('id' => 'released', 'object' => 'subscription_schedule', 'phases' => array()));
			}
			$row = array('id' => 'sub_sched_pc', 'object' => 'subscription_schedule');
			if ($path === '/v1/subscription_schedules') {
				if ($this->schedule !== null) {
					return array(json_encode(array('error' => array('type' => 'invalid_request_error',
						'message' => 'You cannot migrate a subscription that is already attached to a schedule'))), 400, array());
				}
				$this->schedule = 'sub_sched_pc';
				$items = array();
				foreach ($this->items as $price) { $items[] = array('price' => $price['id'], 'quantity' => 1); }
				return $answer($row + array('phases' => array(array('items' => $items, 'start_date' => 1, 'end_date' => 2))));
			}
			return $answer($row + array('phases' => $params['phases'] ?? array()));
		}
		if (strpos($path, '/v1/subscriptions/') === 0) {
			if ($method !== 'get' && $this->schedule !== null) {
				return array(json_encode(array('error' => array('type' => 'invalid_request_error',
					'message' => 'The subscription is managed by the subscription schedule ' . $this->schedule))), 400, array());
			}
			$sub = basename($path);
			if (isset($params['cancel_at'], $params['cancel_at_period_end'])) {
				return array(json_encode(array('error' => array('type' => 'invalid_request_error',
					'message' => 'You cannot set `cancel_at` when `cancel_at_period_end` is set'))), 400, array());
			}
			if (isset($params['cancel_at_period_end'])) {
				if (filter_var($params['cancel_at_period_end'], FILTER_VALIDATE_BOOLEAN)) { $this->cancels[$sub] = 'period_end'; }
				elseif (($this->cancels[$sub] ?? '') === 'period_end') { unset($this->cancels[$sub]); }
			} elseif (isset($params['cancel_at']) && $params['cancel_at'] === '') {
				unset($this->cancels[$sub]);
			}
			$ends = $this->cancels[$sub] ?? null;
			$period_end = time() + 30 * 86400;
			foreach ((array)($params['items'] ?? array()) as $change) {
				if (isset($this->items[$change['id']])) { $this->items[$change['id']] = $this->prices[$change['price']]; }
			}
			$data = array();
			foreach ($this->items as $id => $price) { $data[] = array('id' => $id, 'object' => 'subscription_item', 'price' => $price); }
			return $answer(array('id' => $sub, 'object' => 'subscription', 'status' => $method === 'delete' ? 'canceled' : $this->status,
				'schedule' => $this->schedule, 'cancel_at_period_end' => $ends === 'period_end',
				'cancel_at' => $ends === 'period_end' ? $period_end : $ends,
				'canceled_at' => $method === 'delete' || $ends !== null ? time() : null, 'current_period_end' => $period_end,
				'items' => array('object' => 'list', 'data' => $data)));
		}
		return array(json_encode(array('error' => array('type' => 'invalid_request_error', 'message' => 'not in this test: ' . $path))), 400, array());
	}
}

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$run = substr(bin2hex(random_bytes(4)), 0, 8);

$stripe = new PcStripe();
\Stripe\ApiRequestor::setHttpClient($stripe);
$sent = array();
EmailSender::$capture = function ($template, $to, $vars) use (&$sent) { $sent[] = array($template, $to, $vars); return true; };
$subscribers = new ReflectionProperty('SignalBus', 'subscribers_cache');
$subscribers->setValue(null, array('pc' => array('class' => 'PcSignals', 'method' => 'handle', 'signals' => array('*'))));
harness_defer(function () use ($subscribers) {
	\Stripe\ApiRequestor::setHttpClient(null);
	EmailSender::$capture = null;
	$subscribers->setValue(null, null);
});
// Stand-in keys, not real ones; the prefix is what the helper reads.
foreach (array('' => 'live', '_test' => 'test') as $end => $side) {
	harness_set_setting_mem('stripe_api_key' . $end, 'pk_' . $side . '_pc');
	harness_set_setting_mem('stripe_api_pkey' . $end, 'sk_' . $side . '_pc');
}
foreach (array('products_active' => '1', 'subscriptions_active' => '1', 'subscription_downgrades_enabled' => '1',
	'subscription_cancellation_enabled' => '1', 'subscription_reactivation_enabled' => '1',
	'subscription_cancellation_timing' => 'immediate', 'subscription_downgrade_timing' => 'end_of_period') as $name => $value) {
	harness_set_setting_mem($name, $value);
}

function pc_tier(int $level, string $name, string $run): SubscriptionTier {
	$tier = new SubscriptionTier(NULL);
	$tier->set('sbt_tier_level', $level);
	$tier->set('sbt_name', 'pc_' . $name . '_' . $run);
	$tier->set('sbt_display_name', 'PC ' . $name . ' ' . $run);
	$tier->set('sbt_is_active', true);
	$tier->save();
	$tier->load();
	return $tier;
}

function pc_product(string $name, string $run, ?SubscriptionTier $tier): Product {
	$p = new Product(NULL);
	$p->set('pro_name', 'PC ' . $name . ' ' . $run);
	$p->set('pro_link', 'pc-' . $name . '-' . $run);
	$p->set('pro_is_active', true);
	$p->set('pro_stripe_product_id', 'prod_pc_' . $name . $run);
	$p->set('pro_stripe_product_id_test', 'prod_pc_' . $name . $run);
	if ($tier) { $p->set('pro_sbt_subscription_tier_id', (int)$tier->key); }
	$p->save();
	$p->load();
	return $p;
}

/** A version, and the price Stripe holds for it. */
function pc_version(Product $p, string $period, string $price, PcStripe $stripe, int $status = 1): ProductVersion {
	$v = new ProductVersion(NULL);
	$v->set('prv_pro_product_id', $p->key);
	$v->set('prv_version_name', 'PC ' . $period . ' ' . $price);
	$v->set('prv_version_price', $price);
	$v->set('prv_status', $status);
	$v->set('prv_price_type', $period);
	$v->save();
	$v->load();
	$id = 'price_pc_' . $v->key;
	$stripe->prices[$id] = array('id' => $id, 'object' => 'price', 'product' => $p->get('pro_stripe_product_id'),
		'unit_amount' => (int)round((float)$price * 100), 'currency' => strtolower((string)Globalvars::get_instance()->get_setting('site_currency')), 'active' => true, 'recurring' => array('interval' => $period, 'interval_count' => 1, 'trial_period_days' => null));
	return $v;
}

function pc_line($user, Product $p, array $fields = array()): OrderItem {
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $user->key);
	$order->set('ord_status', Order::STATUS_PAID);
	$order->set('ord_payment_method', 'stripe');
	$order->set('ord_total_cost', 10);
	$order->set('ord_test_mode', StripeHelper::isTestMode());
	$order->save();
	$item = new OrderItem(NULL);
	$item->set('odi_ord_order_id', $order->key);
	$item->set('odi_usr_user_id', $user->key);
	$item->set('odi_pro_product_id', $p->key);
	$item->set('odi_price', 10);
	$item->set('odi_status', OrderItem::STATUS_PAID);
	$item->set('odi_is_subscription', true);
	$item->set('odi_subscription_status', 'active');
	$item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', time() + 20 * 86400));
	foreach ($fields as $k => $v) { $item->set($k, $v); }
	$item->save();
	return new OrderItem((int)$item->key, TRUE);
}

function pc_as($user): void {
	$_SESSION['usr_user_id'] = (int)$user->key;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = 0;
	SessionControl::get_instance();
}

/** The member's lines, newest first: [product, version, price, status]. */
function pc_lines($user): array {
	$out = array();
	foreach (new MultiOrderItem(array('user_id' => (int)$user->key), array('order_item_id' => 'DESC')) as $l) {
		$out[] = array((int)$l->get('odi_pro_product_id'), (int)$l->get('odi_prv_product_version_id'), (float)$l->get('odi_price'), (string)$l->get('odi_subscription_status'));
	}
	return $out;
}

function pc_tier_of($user): int {
	$tier = SubscriptionTier::GetUserTier((int)$user->key);
	return $tier ? (int)$tier->key : 0;
}

$low = pc_tier(9300, 'Low', $run);
$mid = pc_tier(9400, 'Mid', $run);
$high = pc_tier(9500, 'High', $run);
$low_product = pc_product('low', $run, $low);
$mid_product = pc_product('mid', $run, $mid);
$high_product = pc_product('high', $run, $high);
$host_product = pc_product('host', $run, null);
$low_month = pc_version($low_product, 'month', '5.00', $stripe);
$mid_month = pc_version($mid_product, 'month', '7.00', $stripe);
// The yearly price first, as on this site's own plans, so "the first" is the wrong one for a monthly choice.
$high_year = pc_version($high_product, 'year', '90.00', $stripe);
$high_month = pc_version($high_product, 'month', '9.00', $stripe);
$high_retired = pc_version($high_product, 'month', '1.00', $stripe, 0);
$host_month = pc_version($host_product, 'month', '20.00', $stripe);

// ---------------------------------------------------------------------------
section('A plan change is to the price that was chosen');

$buyer = make_user_row('pc-a-' . $run);
pc_as($buyer);
$line = pc_line($buyer, $mid_product, array('odi_stripe_subscription_id' => 'sub_pc_a_' . $run, 'odi_prv_product_version_id' => $mid_month->key));
$mid->addUser((int)$buyer->key, 'purchase', 'order', (int)$line->get('odi_ord_order_id'));
$stripe->items = array('si_plan' => $stripe->prices['price_pc_' . $mid_month->key]);

$said = change_tier_logic(array('action' => 'upgrade', 'product_id' => (int)$high_product->key))->data['error_message'] ?? '';
check(strpos($said, 'more than one price') !== false && strpos($said, 'product_version_id') !== false && count(pc_lines($buyer)) === 1,
	'a product with two prices and none named is refused, saying what is missing', $said);
foreach (array('a retired version' => $high_retired, 'another product\'s version' => $low_month) as $what => $wrong) {
	$said = change_tier_logic(array('action' => 'upgrade', 'product_id' => (int)$high_product->key, 'product_version_id' => (int)$wrong->key))->data['error_message'] ?? '';
	check(strpos($said, 'not for sale') !== false && count(pc_lines($buyer)) === 1, $what . ' is refused', $said);
}
/** $change made on a server whose PHP is in another zone; Stripe's plan runs 30 days. How far the stored end is from it, in seconds. */
$end_off = function ($user, callable $change): int {
	$zone = date_default_timezone_get();
	date_default_timezone_set('America/New_York');
	try { $change(); } finally { date_default_timezone_set($zone); }
	$newest = (new MultiOrderItem(array('user_id' => (int)$user->key), array('order_item_id' => 'DESC')))->first();
	return abs(strtotime($newest->get('odi_subscription_period_end') . ' UTC') - (time() + 30 * 86400));
};
$off = $end_off($buyer, function () use (&$done, $high_product, $high_month) {
	$done = change_tier_logic(array('action' => 'upgrade', 'product_id' => (int)$high_product->key, 'product_version_id' => (int)$high_month->key));
});
check($off < 300, 'an upgrade stores the day it is paid to in UTC', $off . ' s off');
$now = pc_lines($buyer);
check(empty($done->data['error_message']) && $now[0] === array((int)$high_product->key, (int)$high_month->key, 9.0, 'active'),
	'the new line is the monthly version at its own price', json_encode(array($done->data['error_message'] ?? null, $now)));
check($stripe->items['si_plan']['id'] === 'price_pc_' . $high_month->key, 'and Stripe bills the monthly price', $stripe->items['si_plan']['id']);
check(pc_tier_of($buyer) === (int)$high->key, 'and the tier is the higher one');

$refresh = function (OrderItem $l): OrderItem {
	(new StripeHelper())->update_subscription_in_order_item(new OrderItem((int)$l->key, TRUE)); // as the admin's order page does
	return new OrderItem((int)$l->key, TRUE);
};
$add_on = pc_line($buyer, $host_product, array('odi_stripe_subscription_id' => 'sub_pc_a_' . $run, 'odi_subscription_status' => 'past_due'));
$sent = array();
$old = $refresh($line);
check($old->get('odi_subscription_status') === 'canceled' && $old->subscription_has_ended(),
	'looking at the old order leaves the replaced line ended', $old->get('odi_subscription_status'));
check($refresh($add_on)->get('odi_subscription_status') === 'active' && pc_lines($buyer)[1][3] === 'active',
	'while the other lines the subscription pays for take its state', json_encode(pc_lines($buyer)));
$line->load();
$line->set('odi_subscription_status', 'active');
$line->set('odi_subscription_cancelled_time', null);
$line->save();
$old = $refresh($line);
check($old->get('odi_subscription_status') === 'canceled' && $old->subscription_has_ended(), 'one an earlier look marked active is ended again',
	$old->get('odi_subscription_status'));
check(pc_tier_of($buyer) === (int)$high->key && !$sent, 'and the member keeps their tier and hears nothing', json_encode(array_column($sent, 0)));
$said = '';
try { (new OrderItem((int)$line->key, TRUE))->cancel_subscription_order_item(false, 'immediate'); } catch (Throwable $e) { $said = $e->getMessage(); }
check(strpos($said, 'pays for the newer plan') !== false && pc_tier_of($buyer) === (int)$high->key && pc_lines($buyer)[0][3] === 'active',
	'cancelling the replaced line is refused: it would end the plan that took its place', $said . ' ' . json_encode(pc_lines($buyer)));

$other = make_user_row('pc-b-' . $run);
pc_as($other);
$line = pc_line($other, $low_product, array('odi_stripe_subscription_id' => 'sub_pc_b_' . $run));
$low->addUser((int)$other->key, 'purchase', 'order', (int)$line->get('odi_ord_order_id'));
$stripe->items = array('si_plan' => $stripe->prices['price_pc_' . $low_month->key]);
$done = change_tier_logic(array('action' => 'upgrade', 'product_id' => (int)$mid_product->key));
check(empty($done->data['error_message']) && pc_lines($other)[0][1] === (int)$mid_month->key,
	'a product with one price needs no version named', $done->data['error_message'] ?? '');

$new_member = make_user_row('pc-c-' . $run);
pc_as($new_member);
$to = (string)change_tier_logic(array('action' => 'upgrade', 'product_version_id' => (int)$high_month->key))->redirect;
check(strpos($to, 'pc-high-' . $run) !== false && strpos($to, 'product_version_id=' . $high_month->key) !== false,
	'a member with no plan is sent to buy the version they chose', $to);
$offered = change_tier_logic(array())->data;
$cards = json_encode($offered['tier_display_data'] ?? $offered);
check(strpos($cards, '"version_id":' . (int)$high_month->key) !== false, 'the page\'s card carries the id of the version whose price it shows');

$order_of = function () use ($high_product) {
	$ids = array();
	foreach ($high_product->get_product_versions() as $v) { $ids[] = (int)$v->key; }
	return $ids;
};
$before = $order_of();
$db->exec('UPDATE prv_product_versions SET prv_version_name = prv_version_name WHERE prv_product_version_id = ' . (int)$high_year->key);
check($order_of() === $before && $before === array((int)$high_year->key, (int)$high_month->key),
	'a product\'s versions come in one order, whichever was written last', json_encode(array($before, $order_of())));

// ---------------------------------------------------------------------------
section('When a plan ends, the member keeps the highest tier still paid for');

$two = make_user_row('pc-d-' . $run);
pc_as($two);
$kept = pc_line($two, $mid_product, array('odi_stripe_subscription_id' => 'sub_pc_keep_' . $run));
$hosting = pc_line($two, $host_product, array('odi_stripe_subscription_id' => 'sub_pc_host_' . $run));
$ends = pc_line($two, $high_product, array('odi_stripe_subscription_id' => 'sub_pc_end_' . $run));
$high->addUser((int)$two->key, 'purchase', 'order', (int)$ends->get('odi_ord_order_id'));

$sent = array();
$over = function (OrderItem $l) {
	$l->set('odi_subscription_status', 'canceled');
	$l->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', time() - 5));
	$l->save();
};
$over($hosting);
$expire = function ($user, OrderItem $l) {
	// As a webhook does it: the write is the provider's, not a person's.
	SystemBase::$allow_get_mutation = true;
	try { TierBilling::handleSubscriptionExpired((int)$user->key, $l); } finally { SystemBase::$allow_get_mutation = false; }
};
$expire($two, $hosting);
check(pc_tier_of($two) === (int)$high->key && !$sent, 'a hosting line ending changes nothing and tells nobody');
$over($ends);
$expire($two, $ends);
check(pc_tier_of($two) === (int)$mid->key, 'the higher plan ending leaves the tier the other plan pays for', (string)pc_tier_of($two));
check(count($sent) === 1 && $sent[0][0] === 'subscription_downgraded' && $sent[0][2]['tier_name'] === $mid->get('sbt_display_name')
	&& $sent[0][2]['previous_tier_name'] === $high->get('sbt_display_name'), 'and the member is told which tier they have, not that they have none', json_encode($sent));
$expire($two, $ends);
check(pc_tier_of($two) === (int)$mid->key && count($sent) === 1, 'the same ending again changes nothing and says nothing');

$lower = pc_line($two, $low_product, array('odi_stripe_subscription_id' => 'sub_pc_low_' . $run));
$over($lower);
$sent = array();
$expire($two, $lower);
check(pc_tier_of($two) === (int)$mid->key && !$sent, 'a lower plan ending under a higher one changes nothing and tells nobody');
$over($kept);
$expire($two, $kept);
check(pc_tier_of($two) === 0 && count($sent) === 1 && $sent[0][0] === 'subscription_expired', 'the last plan ending ends the tier, and says so', json_encode($sent));

$pair = make_user_row('pc-e-' . $run);
pc_as($pair);
pc_line($pair, $mid_product, array('odi_stripe_subscription_id' => 'sub_pc_stay_' . $run));
$newest = pc_line($pair, $high_product, array('odi_stripe_subscription_id' => 'sub_pc_go_' . $run));
$high->addUser((int)$pair->key, 'purchase', 'order', (int)$newest->get('odi_ord_order_id'));
$stripe->items = array('si_plan' => $stripe->prices['price_pc_' . $high_month->key]);
$sent = array();
$done = change_tier_logic(array('action' => 'cancel'));
check(empty($done->data['error_message']) && pc_tier_of($pair) === (int)$mid->key,
	'a cancel at once on the page leaves the other plan\'s tier too', json_encode(array($done->data['error_message'] ?? null, pc_tier_of($pair))));
check(count($sent) === 1 && $sent[0][0] === 'subscription_cancelled' && $sent[0][2]['tier_name'] === $high->get('sbt_display_name'),
	'with one email, naming the plan cancelled', json_encode($sent));
check(count(array_keys(PcSignals::$heard, array('subscription.cancelled', (int)$newest->key), true)) === 1,
	'and it is announced once, by the cancel itself', json_encode(PcSignals::$heard));
$at_paypal = pc_line($pair, $high_product, array('odi_paypal_subscription_id' => 'I-PC-GO-' . $run));
$high->addUser((int)$pair->key, 'purchase', 'order', (int)$at_paypal->get('odi_ord_order_id'));
$done = pc_change_tier_logic(array('action' => 'cancel'));
check(empty($done->data['error_message']) && PcPaypal::$asked === array('I-PC-GO-' . $run) && pc_tier_of($pair) === (int)$mid->key
	&& count(array_keys(PcSignals::$heard, array('subscription.cancelled', (int)$at_paypal->key), true)) === 1,
	'so is a PayPal plan\'s, and it leaves the other plan\'s tier too', json_encode(array($done->data['error_message'] ?? null, PcPaypal::$asked, PcSignals::$heard)));

// ---------------------------------------------------------------------------
section('A tier bought once outlasts a plan');

$once = array('odi_is_subscription' => false, 'odi_subscription_status' => null, 'odi_subscription_period_end' => null);
/** A member who bought $bought once and holds a plan that has just ended; returns the tier left. */
$plan_ends = function (string $name, Product $bought, array $fields, Product $plan, SubscriptionTier $held) use ($run, $once, $over, $expire) {
	$user = make_user_row('pc-once-' . $name . '-' . $run);
	pc_as($user);
	pc_line($user, $bought, $fields + $once);
	$line = pc_line($user, $plan, array('odi_stripe_subscription_id' => 'sub_pc_once_' . $name . $run));
	$held->addUser((int)$user->key, 'purchase', 'order', (int)$line->get('odi_ord_order_id'));
	$over($line);
	$expire($user, $line);
	return pc_tier_of($user);
};
$sent = array();
$left = $plan_ends('under', $high_product, array(), $low_product, $high);
check($left === (int)$high->key && !$sent, 'a plan ending beside a higher tier bought once changes nothing and tells nobody', $left . ' ' . json_encode($sent));
$left = $plan_ends('over', $mid_product, array(), $high_product, $high);
check($left === (int)$mid->key && array_column($sent, 0) === array('subscription_downgraded'), 'a higher plan ending leaves the tier bought once, and says so',
	$left . ' ' . json_encode(array_column($sent, 0)));
$left = $plan_ends('part', $mid_product, array('odi_refund_amount' => 1), $high_product, $high);
check($left === (int)$mid->key, 'also when part of its price went back', (string)$left);
foreach (array('back' => array('odi_refund_amount' => 10, 'odi_price' => 10), 'unpaid' => array('odi_status' => OrderItem::STATUS_UNPAID)) as $name => $fields) {
	$left = $plan_ends($name, $mid_product, $fields, $high_product, $high);
	check($left === 0, $name === 'back' ? 'one whose price went back whole is not paid for' : 'nor is one that was never paid', (string)$left);
}

// ---------------------------------------------------------------------------
section('A link changes no plan');

/** The member's page itself, opened by a link or sent by a button. */
$visit = function (string $method, string $page, array $fields): string {
	$kept = array($_GET, $_POST, $_REQUEST, $_SERVER);
	$_GET = $method === 'GET' ? $fields : array();
	$_POST = $method === 'POST' ? $fields : array();
	$_REQUEST = $fields;
	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['REQUEST_URI'] = '/profile/store/' . $page . ($_GET ? '?' . http_build_query($_GET) : '');
	ob_start();
	try {
		include(PathHelper::getIncludePath('plugins/store/views/profile/' . $page . '.php'));
	} finally {
		$html = (string)ob_get_clean();
		list($_GET, $_POST, $_REQUEST, $_SERVER) = $kept;
	}
	return $html;
};
/** What Stripe was asked to change: every call that is not a look. */
$changes = function () use ($stripe): array {
	return array_values(array_filter($stripe->calls(), function ($c) { return strpos($c, 'get ') !== 0; }));
};
/** A member on the middle plan, paid monthly at Stripe. */
$member = function (string $name) use ($run, $mid_product, $mid_month, $mid, $stripe) {
	$user = make_user_row('pc-' . $name . '-' . $run);
	pc_as($user);
	$plan = pc_line($user, $mid_product, array('odi_stripe_subscription_id' => 'sub_pc_' . $name . '_' . $run, 'odi_prv_product_version_id' => $mid_month->key));
	$mid->addUser((int)$user->key, 'purchase', 'order', (int)$plan->get('odi_ord_order_id'));
	$stripe->items = array('si_plan' => $stripe->prices['price_pc_' . $mid_month->key]);
	$stripe->schedule = null;
	return array($user, $plan);
};
$mid_year = pc_version($mid_product, 'year', '70.00', $stripe);   // the other cycle the billing page offers
foreach (array(
	'cancel'    => array(),
	'upgrade'   => array('product_id' => (int)$high_product->key, 'product_version_id' => (int)$high_month->key),
	'downgrade' => array('product_id' => (int)$low_product->key, 'product_version_id' => (int)$low_month->key),
	'change_billing_cycle' => array('new_version_id' => (int)$mid_year->key),
) as $action => $fields) {
	list($linked, $plan) = $member('l' . strlen($action));
	$was = pc_lines($linked);
	$stripe->asked = array();
	$sent = array();
	if ($action === 'change_billing_cycle') {   // it answers with a redirect, which would end this process
		$opened = !harness_call_logic('plugins/store/logic/billing_logic.php', 'billing_logic',
			array('action' => $action, 'odi_order_item_id' => (int)$plan->key) + $fields, 'GET')->redirect;
	} else {
		$opened = strpos($visit('GET', 'change-tier', array('action' => $action) + $fields), '<h1') !== false;
	}
	check($opened && pc_lines($linked) === $was && pc_tier_of($linked) === (int)$mid->key && !$changes() && !$sent,
		"a link with action=$action opens the page and nothing else: the plan stays, Stripe is asked to change nothing, no mail goes out",
		json_encode(array($opened, pc_lines($linked), pc_tier_of($linked), $changes(), array_column($sent, 0))));
}
$mid_year->set('prv_status', 0);
$mid_year->save();

list($sender) = $member('m');
$stripe->asked = array();
$sent = array();
$visit('POST', 'change-tier', array('action' => 'cancel'));
check(pc_lines($sender)[0][3] === 'canceled' && pc_tier_of($sender) === 0 && $changes() === array('delete /v1/subscriptions/sub_pc_m_' . $run),
	'a cancel sent by the page\'s button ends the plan at Stripe', json_encode(array(pc_lines($sender), pc_tier_of($sender), $changes())));
check(array_column($sent, 0) === array('subscription_cancelled'), 'with its email', json_encode(array_column($sent, 0)));

// ---------------------------------------------------------------------------
section('A plan changed at once while its cancel waits carries on');

/** What the change-tier page says when it is opened: [its text, the card of each tier with a button to press => its message]. */
$opened = function () use ($visit): array {
	$cards = array();
	foreach (change_tier_logic(array())->data['tier_display_data'] as $card) {
		if ($card['button_enabled']) { $cards[(int)$card['tier']->key] = $card['message']; }
	}
	return array(html_entity_decode(strip_tags($visit('GET', 'change-tier', array())), ENT_QUOTES), $cards);
};
$words = 'Choosing this plan takes back your cancellation. It renews until you cancel it.';
/** A member on the middle plan whose cancel waits, at Stripe and here: for the period's end, or for $day. */
$leaving = function (string $name, $day = 'period_end') use ($member, $stripe) {
	list($user, $plan) = $member($name);
	$stripe->cancels[(string)$plan->get('odi_stripe_subscription_id')] = $day;
	$plan->set('odi_subscription_cancel_at_period_end', $day === 'period_end');
	$plan->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', $day === 'period_end' ? time() + 20 * 86400 : $day));
	$plan->save();
	$stripe->asked = array();
	return array($user, (string)$plan->get('odi_stripe_subscription_id'));
};
/** The changes asked of subscription $sub: the parameters of each. */
$asked_to_change = function (string $sub) use ($stripe): array {
	return array_values(array_map(function ($a) { return $a[1]; }, array_filter($stripe->asked, function ($a) use ($sub) {
		return $a[0] === 'post /v1/subscriptions/' . $sub;
	})));
};
/** The member's newest line: [product, when its subscription ends, whether a cancel waits]. */
$newest = function ($user): array {
	$l = (new MultiOrderItem(array('user_id' => (int)$user->key), array('order_item_id' => 'DESC')))->first();
	return array((int)$l->get('odi_pro_product_id'), $l->get('odi_subscription_cancelled_time'), (bool)$l->get('odi_subscription_cancel_at_period_end'));
};
$to_high = array('action' => 'upgrade', 'product_id' => (int)$high_product->key, 'product_version_id' => (int)$high_month->key);
$to_low = array('action' => 'downgrade', 'product_id' => (int)$low_product->key, 'product_version_id' => (int)$low_month->key);

list($up, $sub) = $leaving('up');
list($text, $cards) = $opened();
check(($cards[(int)$high->key] ?? null) === $words && strpos($text, $words) !== false, 'the page says an upgrade takes the cancel back, before it is pressed',
	json_encode($cards));
check(($cards[(int)$low->key] ?? null) === '', 'and says no such thing of a downgrade at the period\'s end', json_encode($cards));
$sent = array();
$done = change_tier_logic($to_high)->data;
$asks = $asked_to_change($sub);
check(count($asks) === 1 && isset($asks[0]['items']) && ($asks[0]['cancel_at_period_end'] ?? null) === 'false' && !isset($stripe->cancels[$sub]),
	'one request to Stripe changes the price and takes the cancel back', json_encode($asks));
check($newest($up) === array((int)$high_product->key, null, false) && array_column($sent, 0) === array('subscription_upgraded'),
	'the new plan has no end, as its email\'s next billing date says', json_encode(array($newest($up), array_column($sent, 0))));
check(strpos($done['success_message'] ?? '', 'Your cancellation was taken back') !== false && !$done['has_cancelled_subscription'] && !$done['show_reactivate_button'],
	'the page says the cancel was taken back, and offers no way to take it back again',
	json_encode(array($done['success_message'] ?? $done['error_message'] ?? null, $done['has_cancelled_subscription'], $done['show_reactivate_button'])));

list($dated, $sub) = $leaving('day', time() + 9 * 86400);
change_tier_logic($to_high);
$asks = $asked_to_change($sub);
check(count($asks) === 1 && isset($asks[0]['items']) && ($asks[0]['cancel_at'] ?? null) === '' && !isset($stripe->cancels[$sub]) && $newest($dated)[1] === null,
	'so is an end on a day of its own, set in Stripe\'s dashboard', json_encode(array($asks, $newest($dated))));

harness_set_setting_mem('subscription_downgrade_timing', 'immediate');
list($down, $sub) = $leaving('down');
list(, $cards) = $opened();
$done = change_tier_logic($to_low)->data;
$asks = $asked_to_change($sub);
harness_set_setting_mem('subscription_downgrade_timing', 'end_of_period');
check(($cards[(int)$low->key] ?? null) === $words && count($asks) === 1 && ($asks[0]['cancel_at_period_end'] ?? null) === 'false'
	&& $newest($down) === array((int)$low_product->key, null, false) && strpos($done['success_message'] ?? '', 'Your cancellation was taken back') !== false,
	'a downgrade at once does the same, and says so', json_encode(array($cards, $asks, $newest($down), $done['success_message'] ?? $done['error_message'] ?? null)));

$member('stay');
list($text, $cards) = $opened();
check(array_unique(array_values($cards)) === array(''), 'a member who has not cancelled is told nothing of it', json_encode($cards));
$done = change_tier_logic($to_high)->data;
check(($done['success_message'] ?? '') === 'Successfully upgraded to ' . $high->get('sbt_display_name'), 'before or after', $done['success_message'] ?? $done['error_message'] ?? '');
list(, $sub) = $leaving('cycle');
(new StripeHelper())->change_subscription($sub, 'si_plan', 'price_pc_' . $mid_year->key);
check(isset($stripe->cancels[$sub]) && array_keys($asked_to_change($sub)[0]) === array('items'), 'a new price asked for alone leaves the cancel waiting',
	json_encode($asked_to_change($sub)));

// ---------------------------------------------------------------------------
section('A tier given by hand outlasts a paid plan');

$admin = make_user_row('pc-admin-' . $run, 10);
$given_of = function ($user): int { $t = SubscriptionTier::GetGivenTier((int)$user->key); return $t ? (int)$t->key : 0; };
/** A member given $given by hand, who then buys $plan: [user, the plan's line]. */
$given_member = function (string $name, SubscriptionTier $given, Product $plan) use ($run, $admin) {
	$user = make_user_row('pc-given-' . $name . '-' . $run);
	SystemBase::rule_checked_write(function () use ($given, $user, $admin) { $given->giveByHand((int)$user->key, (int)$admin->key); });
	pc_as($user);
	$line = pc_line($user, $plan, array('odi_stripe_subscription_id' => 'sub_pc_given_' . $name . $run));
	SystemBase::rule_checked_write(function () use ($user, $plan, $line) { TierBilling::handleProductPurchase($user, $plan, $line, $line->get_order()); });
	return array($user, $line);
};
list($gifted, $line) = $given_member('under', $mid, $high_product);
check(pc_tier_of($gifted) === (int)$high->key && $given_of($gifted) === (int)$mid->key, 'a member given the middle plan who buys the higher one has that, and the gift is remembered',
	json_encode(array(pc_tier_of($gifted), $given_of($gifted))));
$sent = array();
$over($line);
$expire($gifted, $line);
check(pc_tier_of($gifted) === (int)$mid->key && $given_of($gifted) === (int)$mid->key, 'when the paid plan ends they are back on the one they were given', (string)pc_tier_of($gifted));
check(array_column($sent, 0) === array('subscription_downgraded') && $sent[0][2]['tier_name'] === $mid->get('sbt_display_name'), 'and the email names it', json_encode(array_column($sent, 0)));
$again = pc_line($gifted, $low_product, array('odi_stripe_subscription_id' => 'sub_pc_given_again' . $run));
$over($again);
$expire($gifted, $again);
check(pc_tier_of($gifted) === (int)$mid->key, 'however many plans of theirs end', (string)pc_tier_of($gifted));

list($gifted, $line) = $given_member('over', $high, $mid_product);
check(pc_tier_of($gifted) === (int)$high->key, 'a cheaper plan bought takes nothing from a member given the higher one', (string)pc_tier_of($gifted));
SystemBase::rule_checked_write(function () use ($gifted, $line, $low) { TierBilling::settlePlanChange((int)$gifted->key, $line, $low, 'order_item', $line->key); });
check(pc_tier_of($gifted) === (int)$high->key, 'nor does that plan moved lower by its provider', (string)pc_tier_of($gifted));

$stripe->items = array('si_plan' => $stripe->prices['price_pc_' . $mid_month->key]);
$stripe->schedule = null;
list($text, ) = $opened();
$both = 'You have ' . $high->get('sbt_display_name') . '. The subscription you manage on this page is for ' . $mid->get('sbt_display_name') . '.';
check(strpos(preg_replace('/\s+/', ' ', $text), $both) !== false, 'the page names the plan they have and the one their subscription is for', trim(preg_replace('/\s+/', ' ', substr($text, (int)strpos($text, 'Choose Your'), 300))));
$card = array();
foreach (change_tier_logic(array())->data['tier_display_data'] as $c) { $card[(int)$c['tier']->key] = array($c['button_text'], $c['button_enabled'], $c['is_current'], $c['is_paid_for']); }
check($card[(int)$high->key] === array('Current Plan', false, true, false) && $card[(int)$mid->key] === array('Your Subscription', false, false, true),
	'the card of the one they pay for says so, with nothing to press', json_encode(array($card[(int)$high->key], $card[(int)$mid->key])));

harness_set_setting_mem('subscription_downgrade_timing', 'immediate');
$done = change_tier_logic($to_low)->data;
harness_set_setting_mem('subscription_downgrade_timing', 'end_of_period');
check(pc_tier_of($gifted) === (int)$high->key && strpos($done['success_message'] ?? '', 'You keep ' . $high->get('sbt_display_name') . ', which was given to you.') !== false,
	'their own downgrade leaves the given plan, and says why', $done['success_message'] ?? $done['error_message'] ?? '');

// Given before gifts were remembered: the change log knows (store_005).
$store_005 = array_column(include PathHelper::getIncludePath('plugins/store/migrations/migrations.php'), 'up', 'id')['store_005_tiers_given_by_hand_before'];
$forgotten = function ($user) use ($store_005, $given_of, $db): array {
	$db->prepare('UPDATE grm_group_members SET grm_sbt_subscription_tier_id_given = NULL WHERE grm_foreign_key_id = ?')->execute(array((int)$user->key));
	$before = $given_of($user);
	$store_005(DbConnector::get_instance(), (int)$user->key);
	return array($before, $given_of($user));
};
$early = make_user_row('pc-early-' . $run);
SystemBase::rule_checked_write(function () use ($mid, $early, $admin) { $mid->giveByHand((int)$early->key, (int)$admin->key); });
check($forgotten($early) === array(0, (int)$mid->key), 'a plan given before gifts were remembered is remembered from the change log', json_encode($forgotten($early)));
list($bought, ) = $given_member('bought', $low, $high_product);
check($forgotten($bought) === array(0, 0) && pc_tier_of($bought) === (int)$high->key, 'a member whose newest change is a purchase has nothing marked as given');
pc_as($gifted);

/** An admin's page about $user, as text. */
$admin_page = function ($user, string $page = 'admin_tier_edit', string $id = 'user_id') use ($admin): string {
	$kept = array($_GET, $_SESSION, $_SERVER);
	pc_as($admin);
	$_SESSION['permission'] = 10;
	$_GET = array($id => (string)$user->key);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/admin/' . $page . '?' . $id . '=' . $user->key;
	ob_start();
	try { include(PathHelper::getIncludePath('adm/' . $page . '.php')); }
	finally { $html = (string)ob_get_clean(); list($_GET, $_SESSION, $_SERVER) = $kept; }
	return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
};
$text = $admin_page($gifted);
check(strpos($text, 'Given by hand: ' . $high->get('sbt_display_name')) !== false && strpos($text, $low->get('sbt_display_name') . ' (Level 9300), the plan they bought') !== false,
	'the admin\'s page says the plan was given by hand, and which one they bought', substr($text, (int)strpos($text, 'Change Subscription Tier'), 600));
$text = $admin_page($gifted, 'admin_user', 'usr_user_id');
check(preg_match('/' . preg_quote($high->get('sbt_display_name'), '/') . '[^,]{0,20}, given by hand/', $text) === 1, 'so does the user\'s own page, beside the plan',
	substr($text, max(0, (int)strpos($text, $high->get('sbt_display_name')) - 100), 300));

SystemBase::rule_checked_write(function () use ($low, $gifted, $admin) { $low->giveByHand((int)$gifted->key, (int)$admin->key); });
check(pc_tier_of($gifted) === (int)$low->key && $given_of($gifted) === 0, 'an admin who chooses the plan they pay for takes the given one away', json_encode(array(pc_tier_of($gifted), $given_of($gifted))));
check(strpos($admin_page($gifted), 'Given by hand:') === false, 'and the page says nothing is given any more');
list($text, ) = $opened();
check(strpos($text, 'Current tier: ' . $low->get('sbt_display_name')) !== false && strpos($text, 'The subscription you manage') === false, 'with one plan held and paid for, the page names one');
$line = (new MultiOrderItem(array('user_id' => (int)$gifted->key), array('order_item_id' => 'DESC')))->first();
$over($line);
$expire($gifted, $line);
check(pc_tier_of($gifted) === 0, 'and that one goes with its subscription', (string)pc_tier_of($gifted));

section('A plan moved to a lower one leaves the higher tier they also pay for');

$source = file_get_contents(PathHelper::getIncludePath('plugins/store/ajax/stripe_webhook.php'));
eval(substr($source, (int)strpos($source, "/**\n * Handle one verified event")));
foreach (array('', '_test') as $end) { $low_month->set('prv_stripe_price_id' . $end, 'price_pc_' . $low_month->key); }
$low_month->save();
$moves = 0;
/** The plan $plan moved to Low, on the page or by Stripe's own event, by a member with $also; returns array(the tier left, the line's product, what the page said). */
$moved_to_low = function (string $how, Product $plan, SubscriptionTier $held, ?Product $also, array $also_fields)
	use ($run, $once, $stripe, $low_product, $low_month, $end_off, &$moves) {
	$user = make_user_row('pc-move-' . ++$moves . '-' . $run);
	pc_as($user);
	if ($also) { pc_line($user, $also, $also_fields); }
	$sub = 'sub_pc_move_' . $moves . $run;
	$line = pc_line($user, $plan, array('odi_stripe_subscription_id' => $sub));
	$held->addUser((int)$user->key, 'purchase', 'order', (int)$line->get('odi_ord_order_id'));
	$of_plan = array_values(array_filter($stripe->prices, function ($p) use ($plan) { return $p['product'] === $plan->get('pro_stripe_product_id'); }));
	$stripe->items = array('si_plan' => end($of_plan));
	$stripe->schedule = null;
	$said = '';
	$off = 0;
	if ($how === 'page') {
		harness_set_setting_mem('subscription_downgrade_timing', 'immediate');
		$off = $end_off($user, function () use (&$done, $low_product) {
			$done = change_tier_logic(array('action' => 'downgrade', 'product_id' => (int)$low_product->key));
		});
		harness_set_setting_mem('subscription_downgrade_timing', 'end_of_period');
		$said = (string)($done->data['error_message'] ?? '') . (string)($done->data['success_message'] ?? '');
	} else {
		unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission']);
		SystemBase::$allow_get_mutation = true;
		try {
			@_stripe_webhook_handle(\Stripe\Event::constructFrom(array('id' => 'evt_pc_' . $moves . $run, 'object' => 'event', 'type' => 'customer.subscription.updated',
				'created' => time(), 'livemode' => true, 'data' => array('object' => array('id' => $sub, 'object' => 'subscription', 'status' => 'active',
					'current_period_end' => time() + 30 * 86400, 'cancel_at_period_end' => false,
					'items' => array('object' => 'list', 'data' => array(array('id' => 'si_plan', 'object' => 'subscription_item',
						'price' => $stripe->prices['price_pc_' . $low_month->key]))))))), new StripeHelper());
		} finally { SystemBase::$allow_get_mutation = false; }
	}
	return array(pc_tier_of($user), pc_lines($user)[0][0], $said, $off);
};
foreach (array('page' => 'on the page', 'event' => 'by Stripe') as $how => $where) {
	$sent = array();
	$got = $moved_to_low($how, $mid_product, $high, $high_product, $once);
	check($got[0] === (int)$high->key && $got[1] === (int)$low_product->key, "a plan lowered $where leaves the higher tier bought once", json_encode($got));
	if ($how === 'page') {
		check($got[3] < 300, 'and stores the day the new plan is paid to in UTC', $got[3] . ' s off');
		check(strpos($got[2], 'You keep ' . $high->get('sbt_display_name')) !== false && count($sent) === 1 && $sent[0][2]['tier_name'] === $low->get('sbt_display_name')
			&& $sent[0][2]['previous_tier_name'] === $mid->get('sbt_display_name'), 'the page says so, and the email names the two plans',
			$got[2] . ' ' . json_encode(array($sent[0][2]['tier_name'] ?? null, $sent[0][2]['previous_tier_name'] ?? null)));
	}
	$got = $moved_to_low($how, $high_product, $high, $mid_product, $once);
	check($got[0] === (int)$mid->key, "a plan lowered $where below a tier bought once leaves that one", json_encode($got));
	$got = $moved_to_low($how, $high_product, $high, $mid_product, array('odi_stripe_subscription_id' => 'sub_pc_other_' . $how . $run));
	check($got[0] === (int)$mid->key, "and one lowered $where below another running plan leaves that plan's", json_encode($got));
	$got = $moved_to_low($how, $high_product, $high, null, array());
	check($got[0] === (int)$low->key && $got[1] === (int)$low_product->key && strpos($got[2], 'You keep') === false,
		"with nothing else paid for, a plan lowered $where lowers the tier", json_encode($got));
}

// ---------------------------------------------------------------------------
section('A change at the period\'s end keeps the rest of the subscription');

$bundle = make_user_row('pc-f-' . $run);
pc_as($bundle);
$sub = 'sub_pc_bundle_' . $run;
$plan_line = pc_line($bundle, $high_product, array('odi_stripe_subscription_id' => $sub));
$host_line = pc_line($bundle, $host_product, array('odi_stripe_subscription_id' => $sub));
$high->addUser((int)$bundle->key, 'purchase', 'order', (int)$plan_line->get('odi_ord_order_id'));
$host_price = 'price_pc_' . $host_month->key;
$stripe->items = array('si_host' => $stripe->prices[$host_price], 'si_plan' => $stripe->prices['price_pc_' . $high_month->key]);
$stripe->asked = array();
$phases_asked = function () use ($stripe) {
	$out = null;
	foreach ($stripe->asked as list($call, $params)) {
		if (isset($params['phases'])) { $out = array_map(function ($p) { return array_column($p['items'], 'price'); }, $params['phases']); }
	}
	return $out;
};
$done = change_tier_logic(array('action' => 'downgrade', 'product_id' => (int)$mid_product->key));
check(empty($done->data['error_message']) && $phases_asked() === array(
	array($host_price, 'price_pc_' . $high_month->key), array($host_price, 'price_pc_' . $mid_month->key)),
	'the second phase bills the hosting as before and the plan at its new price',
	json_encode(array($done->data['error_message'] ?? null, $phases_asked())));
check(pc_tier_of($bundle) === (int)$high->key, 'and the member keeps the tier they paid for until then');

$done = change_tier_logic(array('action' => 'downgrade', 'product_id' => (int)$low_product->key));
check(empty($done->data['error_message']) && ($phases_asked()[1] ?? null) === array($host_price, 'price_pc_' . $low_month->key),
	'a second choice before then takes the first one\'s place', json_encode(array($done->data['error_message'] ?? null, $phases_asked())));

$helper = new StripeHelper();
$tries = array(
	'a cancel at the period\'s end' => function () use ($helper, $sub) { return $helper->cancel_subscription($sub, 'period_end'); },
	'a cancel at once' => function () use ($helper, $sub) { return $helper->cancel_subscription($sub, 'immediate'); },
	'a resume' => function () use ($helper, $sub) { return $helper->reactivate_subscription($sub); },
	'a change at once' => function () use ($helper, $sub, $mid_month) { return $helper->change_subscription($sub, 'si_plan', 'price_pc_' . $mid_month->key); },
);
foreach ($tries as $what => $try) {
	$stripe->schedule = 'sub_sched_pc';
	$said = '';
	try { $ok = (bool)$try(); } catch (Throwable $e) { $ok = false; $said = $e->getMessage(); }
	check($ok && $stripe->schedule === null, $what . ' lets the waiting change go first', $said);
}
$stripe->items = array('si_host' => $stripe->prices[$host_price], 'si_other' => $stripe->prices[$host_price]);
$refused = $helper->schedule_subscription_change($sub, 'price_pc_' . $high_month->key, 'price_pc_' . $low_month->key);
check($refused === false && $stripe->schedule === null, 'a subscription that does not bill the plan is left as it was, with no schedule on it');

// ---------------------------------------------------------------------------
section('A subscription bought for nothing');

harness_set_setting_mem('subscription_cancellation_timing', 'end_of_period');
$guest = make_user_row('pc-g-' . $run);
pc_as($guest);
$free = pc_line($guest, $mid_product, array('odi_price' => 0, 'odi_subscription_period_end' => null, 'odi_prv_product_version_id' => $mid_month->key));
$mid->addUser((int)$guest->key, 'purchase', 'order', (int)$free->get('odi_ord_order_id'));
$stripe->asked = array();
check($free->is_free_subscription() && $free->check_subscription_status() === true && !$stripe->asked,
	'it runs with no end date, and Stripe is not asked about it', json_encode($stripe->calls()));
$paid_nowhere = pc_line($guest, $host_product);
check(!$paid_nowhere->is_free_subscription() && $paid_nowhere->subscription_cancel_blocker() !== null,
	'one that costs something and has no provider on record is not taken for a free one');
check($free->subscription_cancel_blocker() === null, 'its page offers a cancel');
$listed = array();
foreach (new MultiOrderItem(array('user_id' => (int)$guest->key, 'is_current_subscription' => true)) as $l) { $listed[] = (int)$l->key; }
check(in_array((int)$free->key, $listed, true), 'it is one of the member\'s current subscriptions');

$to = (string)change_tier_logic(array('action' => 'upgrade', 'product_id' => (int)$high_product->key, 'product_version_id' => (int)$high_month->key))->redirect;
check(strpos($to, 'product_version_id=' . $high_month->key) !== false, 'an upgrade from it is a purchase of the plan chosen', $to);
$said = change_tier_logic(array('action' => 'downgrade', 'product_id' => (int)$low_product->key))->data['error_message'] ?? '';
check(strpos($said, 'costs nothing') !== false, 'a downgrade from it says how to move', $said);
$sent = array();
$done = change_tier_logic(array('action' => 'cancel'));
$free = new OrderItem((int)$free->key, TRUE);
check(empty($done->data['error_message']) && $free->get('odi_subscription_status') === 'canceled' && $free->subscription_has_ended(),
	'a cancel ends it here', $done->data['error_message'] ?? '');
check(pc_tier_of($guest) === 0 && !$stripe->asked, 'its tier goes with it, and Stripe was never asked', json_encode($stripe->calls()));
check(count($sent) === 1, 'and the member gets one email', json_encode(array_column($sent, 0)));

$again = pc_line($guest, $mid_product, array('odi_price' => 0, 'odi_subscription_period_end' => null));
$mid->addUser((int)$guest->key, 'purchase', 'order', (int)$again->get('odi_ord_order_id'));
$said = '';
try { $ok = $again->cancel_subscription_order_item(false, 'period_end'); } catch (Throwable $e) { $ok = false; $said = $e->getMessage(); }
check($ok === true && pc_tier_of($guest) === 0, 'the Cancel button on the subscriptions page ends it the same way', $said);

// ---------------------------------------------------------------------------
section('The cancel button says when the plan ends');

$leaver = make_user_row('pc-h-' . $run);
pc_as($leaver);
$offer = function (string $timing, array $fields) use ($leaver, $mid_product): array {
	harness_set_setting_mem('subscription_cancellation_timing', $timing);
	$line = pc_line($leaver, $mid_product, $fields);
	$data = change_tier_logic(array())->data;
	ob_start();
	$kept = array($_GET, $_POST);
	$_GET = $_POST = array();
	$_SERVER['REQUEST_URI'] = '/profile/change-tier';
	include(PathHelper::getIncludePath('plugins/store/views/profile/change-tier.php'));
	list($_GET, $_POST) = $kept;
	$html = html_entity_decode((string)ob_get_clean(), ENT_QUOTES);
	$over_now = array('odi_subscription_status' => 'canceled', 'odi_subscription_cancelled_time' => gmdate('Y-m-d H:i:s', time() - 5));
	foreach ($over_now as $k => $v) { $line->set($k, $v); }
	$line->save();
	return array($data['show_cancel_button'], $data['cancel_button_text'], preg_match('/data-jy-confirm="([^"]*)"/', $html, $m) ? $m[1] : null);
};
$paypal = array('odi_paypal_subscription_id' => 'I-PC-' . $run);
$at_stripe = array('odi_stripe_subscription_id' => 'sub_pc_h_' . $run);
$ends_later = 'Cancel your subscription? It stays active until the end of the period you have paid for.';
$got = $offer('end_of_period', array('odi_payment_source' => 'app_store', 'odi_app_store_original_transaction_id' => 'pc' . $run));
check($got[0] === false && $got[2] === null, 'a plan the App Store bills has no cancel button here', json_encode($got));
foreach (array(
	'a PayPal plan ends at once, also where cancels wait for the period\'s end' => array('end_of_period', $paypal, 'Cancel Immediately', 'Cancel your subscription? PayPal ends it now.'),
	'a card plan stays until the period\'s end' => array('end_of_period', $at_stripe, 'Cancel at Period End', $ends_later),
	'or ends at once where the site says so' => array('immediate', $at_stripe, 'Cancel Immediately', 'Cancel your subscription? It ends now.'),
	'a plan that costs nothing ends at once' => array('end_of_period', array('odi_price' => 0, 'odi_subscription_period_end' => null), 'Cancel Immediately', 'Cancel your subscription? It ends now.'),
) as $what => list($timing, $fields, $button, $question)) {
	$got = $offer($timing, $fields);
	check($got === array(true, $button, $question), $what . ': the button and its question say so', json_encode($got));
}

harness_set_setting_mem('subscription_cancellation_timing', 'immediate');
$stripe->asked = array();
pc_line($leaver, $mid_product, $at_stripe);
$done = change_tier_logic(array('action' => 'cancel'))->data;
check(($done['success_message'] ?? '') === 'Your subscription has been cancelled successfully.' && in_array('delete /v1/subscriptions/sub_pc_h_' . $run, $stripe->calls(), true),
	'a paid plan cancelled at once is cancelled at Stripe, and no refund is promised', json_encode(array($done['success_message'] ?? null, $done['error_message'] ?? null, $stripe->calls())));

$_SESSION = array();
$db->rollBack();
harness_finish();
