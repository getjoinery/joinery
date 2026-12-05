<?php
/** @joinery-test
 * name: tier_offers
 * tier: db
 * env: any
 * needs: []
 * covers: plugins/store/includes/TierBilling.php, includes/TierOfferRegistry.php, logic/pricing_logic.php
 */
/**
 * What the store offers core's plans page (TierBilling::tierOffers()):
 *
 *  - a visitor buys, at the product page with the period's highest-priority
 *    public version;
 *  - a period with no version offers nothing;
 *  - a subscriber sees their tier as current and switches to the others on
 *    the change-tier page, with the period;
 *  - one cancelled at period end, still entitled, is a subscriber;
 *  - one whose tier no product sells switches to every listed plan;
 *  - one subscribed in an app store is a subscriber like any other;
 *  - a hosting subscription beside no tier one leaves the member a buyer;
 *  - TierOfferRegistry::plans() lists the store's offers once it registered.
 *
 * Every row is made inside one transaction and rolled back.
 *
 * @version 1.0.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$suffix = substr(bin2hex(random_bytes(4)), 0, 8);

harness_set_setting_mem('products_active', '1');
harness_set_setting_mem('subscriptions_active', '1');

$make_tier = function (string $name, int $level) use ($suffix) {
	$t = new SubscriptionTier(NULL);
	$t->set('sbt_tier_level', $level);
	$t->set('sbt_name', $name . '_' . $suffix);
	$t->set('sbt_display_name', strtoupper($name) . ' ' . $suffix);
	$t->set('sbt_is_active', true);
	$t->save();
	$t->load();
	return $t;
};
$make_product = function (string $name, $tier_id) use ($suffix) {
	$p = new Product(NULL);
	$p->set('pro_name', $name . ' ' . $suffix);
	$p->set('pro_link', strtolower(str_replace(' ', '-', $name)) . '-' . $suffix);
	$p->set('pro_is_active', true);
	if ($tier_id) {
		$p->set('pro_sbt_subscription_tier_id', (int)$tier_id);
	}
	$p->save();
	$p->load();
	return $p;
};
$make_version = function ($product, string $period, string $price, int $priority) {
	$v = new ProductVersion(NULL);
	$v->set('prv_pro_product_id', $product->key);
	$v->set('prv_version_name', $period . ' ' . $priority);
	$v->set('prv_version_price', $price);
	$v->set('prv_status', 1);
	$v->set('prv_price_type', $period);
	$v->set('prv_display_priority', $priority);
	$v->save();
	$v->load();
	return $v;
};
$make_line = function (int $uid, $product, array $extra = array()) {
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
	$item->set('odi_subscription_status', 'active');
	$item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', time() + 20 * 86400));
	foreach ($extra as $k => $v) {
		$item->set($k, $v);
	}
	$item->save();
	return $item;
};
/** The one offer for a tier, or null. */
$offer = function ($tier, string $period, ?int $uid) {
	$offers = TierBilling::tierOffers($tier, $period, $uid);
	return count($offers) === 1 ? $offers[0] : (count($offers) === 0 ? null : 'many');
};
$change_tier = function (string $period) {
	return StoreAddress::get('account', 'change_tier', array('period' => $period));
};

$basic = $make_tier('tobasic', 961);
$pro = $make_tier('topro', 962);
$unsold = $make_tier('tounsold', 963);
$basic_product = $make_product('TO Basic', $basic->key);
$pro_product = $make_product('TO Pro', $pro->key);
$hosting_product = $make_product('TO Hosting', null);
$make_version($basic_product, 'month', '3.00', 1);
$basic_month_top = $make_version($basic_product, 'month', '4.00', 5);
$make_version($basic_product, 'month', '9.00', 0);   // priority 0: never public
$basic_year = $make_version($basic_product, 'year', '30.00', 1);
$pro_month = $make_version($pro_product, 'month', '8.00', 1);
// TO Pro sells no yearly price.

section('A visitor buys, at the period\'s highest-priority public version');
$o = $offer($basic, 'month', null);
check(is_array($o) && $o['action'] === 'buy'
	&& $o['url'] === $basic_product->get_url() . '?product_version_id=' . $basic_month_top->key,
	'monthly: buy, at the priority-5 version', json_encode($o));
check(is_array($o) && $o['name'] === $basic_product->get('pro_name') && $o['period_suffix'] !== '' && $o['price'] !== '',
	'with the product\'s name, a price and a period');
$o = $offer($basic, 'year', null);
check(is_array($o) && $o['url'] === $basic_product->get_url() . '?product_version_id=' . $basic_year->key, 'yearly: the yearly version', json_encode($o));
check($offer($pro, 'year', null) === null, 'a product with no version for the period offers nothing that period');
check($offer($unsold, 'month', null) === null, 'a tier no product sells offers nothing');

section('A subscriber: their tier is current, the others switch on change-tier');
$sub = make_user_row('tosub' . $suffix);
$sub_line = $make_line((int)$sub->key, $basic_product);
$basic->addUser((int)$sub->key, 'purchase', 'order', (int)$sub_line->get('odi_ord_order_id'));
$o = $offer($basic, 'month', (int)$sub->key);
check(is_array($o) && $o['action'] === 'current', 'their own tier is current', json_encode($o));
$o = $offer($pro, 'month', (int)$sub->key);
check(is_array($o) && $o['action'] === 'switch' && $o['url'] === $change_tier('month'), 'another tier switches, at change-tier with the period', json_encode($o));

section('Cancelled at period end, still entitled: still a subscriber (review F2)');
$cancelled = make_user_row('tocan' . $suffix);
$can_line = $make_line((int)$cancelled->key, $pro_product,
	array('odi_subscription_cancelled_time' => gmdate('Y-m-d H:i:s', time() + 10 * 86400)));
$pro->addUser((int)$cancelled->key, 'purchase', 'order', (int)$can_line->get('odi_ord_order_id'));
check(($offer($pro, 'month', (int)$cancelled->key)['action'] ?? null) === 'current', 'their tier is current, not a second purchase');
check(($offer($basic, 'month', (int)$cancelled->key)['action'] ?? null) === 'switch', 'the others switch');

section('A tier no product sells: every listed plan switches');
$orphan = make_user_row('toorph' . $suffix);
$orphan_line = $make_line((int)$orphan->key, $basic_product);
$unsold->addUser((int)$orphan->key, 'manual', 'admin', null);
check(SubscriptionTier::GetUserTier((int)$orphan->key) && (int)SubscriptionTier::GetUserTier((int)$orphan->key)->key === (int)$unsold->key,
	'the member is in the unsold tier');
check(($offer($basic, 'month', (int)$orphan->key)['action'] ?? null) === 'switch'
	&& ($offer($pro, 'month', (int)$orphan->key)['action'] ?? null) === 'switch', 'both listed plans switch');

section('An app-store subscriber is a subscriber like any other');
$app = make_user_row('toapp' . $suffix);
$app_line = $make_line((int)$app->key, $basic_product,
	array('odi_app_store_original_transaction_id' => 'to_' . $suffix));
$basic->addUser((int)$app->key, 'purchase', 'order', (int)$app_line->get('odi_ord_order_id'));
check(($offer($basic, 'month', (int)$app->key)['action'] ?? null) === 'current'
	&& ($offer($pro, 'month', (int)$app->key)['action'] ?? null) === 'switch', 'current and switch');

section('A hosting subscription alone leaves the member a buyer');
$host = make_user_row('tohost' . $suffix);
$make_line((int)$host->key, $hosting_product);
check(($offer($basic, 'month', (int)$host->key)['action'] ?? null) === 'buy', 'buy, not switch');

section('The registry lists the store\'s offers');
check(TierOfferRegistry::hasProvider(), 'the store registered while products and subscriptions are on');
$names = array();
foreach (TierOfferRegistry::plans('month', null) as $plan) {
	if (strpos($plan['name'], $suffix) !== false) {
		$names[] = $plan['name'] . '@' . $plan['tier_name'];
	}
}
check($names === array($basic_product->get('pro_name') . '@' . $basic->get('sbt_display_name'),
	$pro_product->get('pro_name') . '@' . $pro->get('sbt_display_name')), 'plans(): each offer with its tier, in tier order', json_encode($names));

$db->rollBack();
harness_finish();
