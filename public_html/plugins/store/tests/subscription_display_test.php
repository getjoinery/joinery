<?php
/** @joinery-test
 * name: subscription_display
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * What a buyer sees of a subscription, and the end time it rests on.
 *
 * - B91: a subscription cancelled to end at the period end is still the
 *   buyer's until then. odi_subscription_cancelled_time is when it ENDS (as the
 *   change-tier page writes it), so the Stripe sync stores Stripe's cancel_at,
 *   not canceled_at (the moment the cancel was asked for), and the
 *   subscriptions page lists 'current' subscriptions, not only uncancelled ones.
 * - B92: the price shows the plan's own period and the site's currency, never
 *   a hardcoded '$X/month'.
 *
 * - The member dashboard says where a subscription stands in the buyer's words,
 *   never the payment provider's code for it ('past_due').
 *
 * - One PayPal suspended after failed payments is on the buyer's page, in the
 *   apps' summary and on the admin's panel as suspended, with Cancel: PayPal can
 *   take it up again and charge for it. Change Plan says so before a new plan is
 *   chosen.
 *
 * Run: php tests/run.php test-db --filter=subscription_display
 *
 * @version 1.2
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));

$owner = new User(NULL);
$owner->set('usr_first_name', 'Sub');
$owner->set('usr_last_name', 'Display');
$owner->set('usr_email', harness_fixture_email('subdisplay'));
$owner->set('usr_password', User::GeneratePassword(bin2hex(random_bytes(8))));
$owner->save();
harness_register_user($owner);

$product = new Product(NULL);
$product->set('pro_name', 'Subscription display ' . substr(md5((string)microtime(true)), 0, 6));
$product->set('pro_created_by', $owner->key);
$product->set('pro_link', 'sub-display-' . substr(md5((string)microtime(true)), 0, 8));
$product->save();
harness_register_row('pro_products', 'pro_product_id', $product->key);

$version = new ProductVersion(NULL);
$version->set('prv_pro_product_id', $product->key);
$version->set('prv_version_name', 'Yearly');
$version->set('prv_version_price', '29.99');
$version->set('prv_price_type', 'year');
$version->set('prv_status', 1);
$version->save();
harness_register_row('prv_product_versions', 'prv_product_version_id', $version->key);

$order = new Order(NULL);
$order->set('ord_usr_user_id', $owner->key);
$order->set('ord_status', Order::STATUS_PAID);
$order->set('ord_total_cost', '29.99');
$order->save();
harness_register_row('ord_orders', 'ord_order_id', $order->key);

$item = new OrderItem(NULL);
$item->set('odi_ord_order_id', $order->key);
$item->set('odi_usr_user_id', $owner->key);
$item->set('odi_pro_product_id', $product->key);
$item->set('odi_prv_product_version_id', $version->key);
$item->set('odi_price', '29.99');
$item->set('odi_status', OrderItem::STATUS_PAID);
$item->set('odi_is_subscription', true);
$item->set('odi_subscription_status', 'active');
$item->save();
harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);

section('B92: the price reads in the plan\'s own period');

$label = $item->subscription_price_label();
$symbol = CurrencyHelper::symbol_text(Globalvars::get_instance()->get_setting('site_currency'));
check($label === $symbol . '29.99/year', 'a yearly plan reads ' . $symbol . '29.99/year', $label);

section('B91: a cancel at period end ends at the period end');

$stripe = new StripeHelper();
$period_end = time() + 30 * 86400;
$asked = time() - 60;
$stripe->apply_subscription_to_order_item($item, array(
	'status' => 'active', 'cancel_at_period_end' => true, 'cancel_at' => $period_end,
	'canceled_at' => $asked, 'current_period_end' => $period_end,
));
$item = new OrderItem($item->key, TRUE);
check((string)$item->get('odi_subscription_cancelled_time') === gmdate('Y-m-d H:i:s', $period_end),
	'the stored end is cancel_at, not the moment it was asked for', (string)$item->get('odi_subscription_cancelled_time'));
check((bool)$item->get('odi_subscription_cancel_at_period_end'), 'and it is marked as ending at the period end');

$ids = function ($filter) use ($owner) {
	$out = array();
	foreach (new MultiOrderItem(array('user_id' => $owner->key, $filter => true)) as $o) { $out[] = (int)$o->key; }
	return $out;
};
check(in_array((int)$item->key, $ids('is_current_subscription'), true), 'it is still a current subscription');

require_once(PathHelper::getIncludePath('plugins/store/logic/subscriptions_logic.php'));
$_SESSION = array('usr_user_id' => $owner->key, 'loggedin' => true, 'permission' => 0);
harness_set_setting_mem('products_active', '1');
harness_set_setting_mem('subscriptions_active', '1');
$page = subscriptions_logic(array());
$listed = array();
foreach ($page->data['active_subscriptions'] as $o) { $listed[] = (int)$o->key; }
check(in_array((int)$item->key, $listed, true), 'and the subscriptions page lists it', json_encode($listed));

section('A cancel on a chosen date ends on that date');

$chosen = time() + 10 * 86400;
$stripe->apply_subscription_to_order_item($item, array(
	'status' => 'active', 'cancel_at_period_end' => false, 'cancel_at' => $chosen,
	'canceled_at' => $asked, 'current_period_end' => $period_end,
));
$item = new OrderItem($item->key, TRUE);
check((string)$item->get('odi_subscription_cancelled_time') === gmdate('Y-m-d H:i:s', $chosen),
	'cancel_at wins over canceled_at', (string)$item->get('odi_subscription_cancelled_time'));
$stripe->apply_subscription_to_order_item($item, array(
	'status' => 'active', 'cancel_at_period_end' => false, 'cancel_at' => null, 'canceled_at' => null, 'current_period_end' => null,
));
$item = new OrderItem($item->key, TRUE);
check(strpos((string)$item->get('odi_subscription_period_end'), '1970') !== 0, 'an answer with no period end never writes 1970',
	(string)$item->get('odi_subscription_period_end'));

section('A cancel taken back, and one that ends at once');

$stripe->apply_subscription_to_order_item($item, array(
	'status' => 'active', 'cancel_at_period_end' => false, 'cancel_at' => null,
	'canceled_at' => null, 'current_period_end' => $period_end,
));
$item = new OrderItem($item->key, TRUE);
check($item->get('odi_subscription_cancelled_time') === null && !$item->get('odi_subscription_cancel_at_period_end'),
	'a cancel taken back clears the end', var_export($item->get('odi_subscription_cancelled_time'), true));

$stripe->apply_subscription_to_order_item($item, array(
	'status' => 'canceled', 'cancel_at_period_end' => false, 'cancel_at' => null,
	'canceled_at' => $asked, 'current_period_end' => $period_end,
));
$item = new OrderItem($item->key, TRUE);
check((string)$item->get('odi_subscription_cancelled_time') === gmdate('Y-m-d H:i:s', $asked),
	'one cancelled at once ends when it was cancelled', (string)$item->get('odi_subscription_cancelled_time'));
check(!in_array((int)$item->key, $ids('is_current_subscription'), true), 'and is no longer current');

section('One set to end later that ends early');

$ended = time() - 5;
$item->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', $period_end));
$item->save();
$stripe->apply_subscription_to_order_item($item, array(
	'status' => 'canceled', 'cancel_at_period_end' => true, 'cancel_at' => $period_end,
	'canceled_at' => $asked, 'ended_at' => $ended, 'current_period_end' => $period_end,
));
$item = new OrderItem($item->key, TRUE);
check((string)$item->get('odi_subscription_cancelled_time') === gmdate('Y-m-d H:i:s', $ended),
	'ends when Stripe says it ended, not on the day it was set for', (string)$item->get('odi_subscription_cancelled_time'));

$item->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', $period_end));
$item->subscription_ends_by_now();
$item->save();
check(strtotime($item->get('odi_subscription_cancelled_time') . ' UTC') <= time() && !in_array((int)$item->key, $ids('is_current_subscription'), true),
	'the webhook that says it ended leaves no end still to come', (string)$item->get('odi_subscription_cancelled_time'));
$item->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', $asked));
$item->subscription_ends_by_now();
check((string)$item->get('odi_subscription_cancelled_time') === gmdate('Y-m-d H:i:s', $asked), 'an end already passed stands');
$item->set('odi_subscription_cancelled_time', null);
$item->subscription_ends_by_now();
check(abs(strtotime($item->get('odi_subscription_cancelled_time') . ' UTC') - time()) < 5, 'with none on record it is now');
$item->save();

section('The dashboard says it in the buyer\'s words');
harness_set_setting_mem('products_active', '1');
harness_set_setting_mem('subscriptions_active', '1');
$shown = function (string $status, ?string $ends) use ($item, $owner): string {
	$item->set('odi_subscription_status', $status);
	$item->set('odi_subscription_cancelled_time', $ends);
	$item->save();
	return (string)(StoreDashboard::subscriptions($owner)->items[0]->subtitle ?? '');
};
check($shown('active', null) === 'Active', 'a running one', $shown('active', null));
check(strpos($shown('past_due', null), 'Payment failed') === 0, 'one whose renewal failed', $shown('past_due', null));
$until = $shown('active', gmdate('Y-m-d H:i:s', time() + 86400));
check(strpos($until, 'Active until ') === 0, 'one cancelled to end later', $until);
check($shown('canceled', gmdate('Y-m-d H:i:s', time() - 86400)) === 'Cancelled', 'and one that has ended', $shown('canceled', gmdate('Y-m-d H:i:s', time() - 86400)));

require_once(PathHelper::getIncludePath('plugins/store/logic/subscription_summary_logic.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/admin_user_panels/SubscriptionsPanel.php'));
section('One PayPal suspended is listed as that, and can be cancelled');
$item = new class((int)$item->key, TRUE) extends OrderItem {
	public $cancelled_at_paypal = array();
	protected function paypal_helper() {
		$line = $this;
		return new class($line) {
			private $line;
			public function __construct($line) { $this->line = $line; }
			public function cancel_subscription($id) { $this->line->cancelled_at_paypal[] = $id; return true; }
		};
	}
	protected function send_notice($to, array $values) {}
};
foreach (array('odi_paypal_subscription_id' => 'I-SUBDISPLAY', 'odi_stripe_subscription_id' => null, 'odi_payment_source' => 'paypal', 'odi_subscription_status' => 'suspended',
	'odi_subscription_cancelled_time' => gmdate('Y-m-d H:i:s', time() - 86400), 'odi_subscription_period_end' => gmdate('Y-m-d H:i:s', time() - 86400)) as $k => $v) { $item->set($k, $v); }
$item->save();
$subs_page = function (): string {
	$_GET = $_POST = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/profile/store/subscriptions';
	ob_start();
	include(PathHelper::getIncludePath('plugins/store/views/profile/subscriptions.php'));
	return (string)ob_get_clean();
};
$cancels = 'name="order_item_id" value="' . (int)$item->key . '"';
$summary = function (): array {
	$data = subscription_summary_logic(array())->data;
	return array(array_map(function ($r) { return array($r['order_item_id'], $r['status'], $r['renewal_or_end_date'], $r['can_cancel']); }, $data['active_subscriptions']),
		array_column($data['cancelled_subscriptions'], 'order_item_id'));
};
$html = $subs_page();
check(strpos($html, 'Suspended by PayPal after a failed payment') !== false && strpos($html, $cancels) !== false && strpos($html, 'Canceled on') === false,
	'the subscriptions page says so and has its Cancel button', substr(strip_tags($html), 0, 900));
check(strpos((string)(StoreDashboard::subscriptions($owner)->items[0]->subtitle ?? ''), 'Suspended by PayPal') === 0, 'so does the dashboard');
check(!in_array((int)$item->key, $ids('is_current_subscription'), true) && !in_array((int)$item->key, $ids('is_cancelled_subscription'), true),
	'it counts as neither running nor cancelled');
check($summary() === array(array(array((int)$item->key, 'suspended', null, true)), array()), 'the apps are told the same, and that it can be cancelled', json_encode($summary()));
$panel = new SubscriptionsPanel();
$admin_sees = function () use ($panel, $owner): string { return $panel->render(new User((int)$owner->key, TRUE), new AdminPage()); };
$html = $admin_sees();
check(strpos($html, 'suspended by PayPal after a failed payment') !== false && strpos($html, $cancels) !== false && strpos($html, 'No cancelled subscriptions') !== false,
	'and so is an admin, with the button', substr(strip_tags($html), 0, 900));
$tier = new SubscriptionTier(NULL);
foreach (array('sbt_name' => 'subdisplay' . bin2hex(random_bytes(4)), 'sbt_display_name' => 'Display plan', 'sbt_tier_level' => random_int(500000, 900000), 'sbt_is_active' => true) as $k => $v) { $tier->set($k, $v); }
$tier->save();
harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', $tier->key);
$change_page = function (): string {
	$_GET = $_POST = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = StoreAddress::get('account', 'change_tier');
	ob_start();
	include(PathHelper::getIncludePath('plugins/store/views/profile/change-tier.php'));
	return (string)ob_get_clean();
};
$told = 'PayPal suspended your subscription after a failed payment';
check(strpos($change_page(), $told) === false, 'Change Plan says nothing of a suspended subscription that is not for a plan');
$product->set('pro_sbt_subscription_tier_id', $tier->key);
$product->save();
$html = $change_page();
check(strpos($html, $told) !== false && strpos($html, 'href="' . StoreAddress::get('account', 'subscriptions') . '">cancel that subscription') !== false,
	'of a plan\'s it does, with the way to cancel it', substr(strip_tags($html), 0, 600));
$item->cancel_subscription_order_item(true, 'period_end');
check(strpos($change_page(), $told) === false, 'and no more once it is cancelled');
$product->load();
$product->set('pro_sbt_subscription_tier_id', NULL);
$product->save();
check($item->cancelled_at_paypal === array('I-SUBDISPLAY') && $item->subscription_is_cancelled(), 'its buyer cancels it: PayPal is told, and it is cancelled',
	json_encode(array($item->cancelled_at_paypal, $item->get('odi_subscription_status'))));
check(strpos($subs_page(), $cancels) === false && $summary() === array(array(), array((int)$item->key)), 'then it is among the cancelled, with nothing left to press', json_encode($summary()));

harness_finish();
