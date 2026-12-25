<?php
/** @joinery-test
 * name: coupon_limit
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/store/data/coupon_codes_class.php, public_html/plugins/store/data/coupon_code_uses_class.php, public_html/plugins/store/includes/ShoppingCart.php, public_html/plugins/store/includes/LimitedSupply.php, public_html/plugins/store/logic/cart_charge_logic.php, public_html/plugins/event_manager/tests/support/event_buyer.php]
 */
/**
 * A coupon code that may be used so many times gives its discount that many
 * times.
 *
 * The uses are counted from what is written, and a use is written after the
 * payment. So a code is held while a cart that carries it is paid for, as the
 * last place of an event is (event_last_place):
 *  - a buyer who pays while another uses the last of a code is refused before
 *    their card is tried, and one with a free order the same;
 *  - two buyers stopped by their banks are asked again when they come back, and
 *    the second is charged nothing;
 *  - a payment on the gateway's page is not started with a used-up code;
 *  - a code for one use still takes its discount off every line of one cart, and
 *    a code for two is used by two at once, but not by three lines;
 *  - a code that ended while the buyer was at their bank still counts;
 *  - a buyer whose money is taken keeps the order, and the operator is told.
 *
 * Stripe is stood in for; nothing reaches it.
 *
 * Run: php plugins/store/tests/coupon_limit_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../event_manager/tests/support/event_buyer.php');
harness_boot();
harness_test_mode();
if (!PluginHelper::isPluginActive('event_manager') || !PluginHelper::isPluginActive('store')) {
	section('A code with a limit');
	harness_skip('event_manager and store active', 'a plugin is inactive on this deployment');
	harness_finish();
	return;
}
eb_settings();
harness_set_setting_mem('coupons_active', '1');
harness_defer(function () { EmailSender::$capture = null; });
$run = bin2hex(random_bytes(3));

$product = function (string $price) use ($run): Product {
	$_SESSION = array(); // the last buyer signs out: the shop makes this
	$slug = bin2hex(random_bytes(4));
	$p = new Product(NULL);
	foreach (array('pro_name' => harness_fixture_name('Coupon ' . $slug), 'pro_link' => 'harnesstest-coupon-' . $slug, 'pro_is_active' => true) as $k => $v) { $p->set($k, $v); }
	$p->save();
	$p->load();
	harness_register_row('pro_products', 'pro_product_id', $p->key);
	$version = new ProductVersion(NULL);
	foreach (array('prv_pro_product_id' => $p->key, 'prv_version_name' => 'One', 'prv_version_price' => $price, 'prv_status' => 1, 'prv_price_type' => 'single') as $k => $v) { $version->set($k, $v); }
	$version->save();
	$version->load();
	harness_register_row('prv_product_versions', 'prv_product_version_id', $version->key);
	return $p;
};
$coupon = function (int $percent, int $uses, array $fields = array()): CouponCode {
	$_SESSION = array();
	$c = new CouponCode(NULL);
	foreach ($fields + array('ccd_code' => 'clt' . bin2hex(random_bytes(4)), 'ccd_percent_discount' => $percent, 'ccd_is_active' => true, 'ccd_max_num_uses' => $uses, 'ccd_applies_to' => 0) as $k => $v) { $c->set($k, $v); }
	$c->prepare();
	$c->save();
	$c->load();
	harness_register_row('ccd_coupon_codes', 'ccd_coupon_code_id', $c->key);
	return $c;
};
$uses = function (CouponCode $c): int { return (int)(new MultiCouponCodeUse(array('coupon_code_id' => $c->key)))->count_all(); };
/** A new buyer, signed in, with $products in the cart and the code typed in. */
$buyer = function (array $products, CouponCode $c) use ($run): User {
	static $n = 0;
	$user = make_user('Clt' . (++$n) . $run);
	eb_cart($user, array_map(function ($p) { return $p->key; }, $products));
	$took = ShoppingCart::current()->add_coupon($c->get('ccd_code'));
	if ($took !== 1) { throw new RuntimeException('the code was not taken: ' . $took); }
	return $user;
};
$stripe = function (string $authorized_as = 'requires_capture', array $hooks = array()) {
	$id = 'pi_clt' . bin2hex(random_bytes(5));
	harness_defer(function () use ($id) { // what the stop for the bank recorded
		$record = GatewayPaymentRecord::GetByRef($id);
		if ($record) { $record->permanent_delete(); }
	});
	return eb_stripe($hooks, $authorized_as, $id);
};
$back_in = function (array $browser): void {
	$_SESSION = $browser;
	(new ReflectionProperty('ShoppingCart', 'active'))->setValue(null, null);
};
$text = function ($answer): string { return (string)json_encode($answer); };
$shirt = $product('20.00');
$mug = $product('30.00');

section('One use left, two buyers');
$code = $coupon(50, 1);
$user = $buyer(array($shirt), $code);
$second = null;
$pays = $stripe('requires_capture', array('capture' => function () use (&$second, $shirt, $code) { $second = eb_other_buyer((string)$shirt->key, $code->get('ccd_code')); }));
$first = eb_pay($user, $pays);
check($first['paid'] && $pays->amounts === array(10.0) && $uses($code) === 1, 'the first pays half and has the use', $text($first));
check($second['code'] === 1 && $second['paid'] === false && $second['calls'] === '', 'one who pays at the same moment is refused before their card is tried', $text($second));
check($second['back'] === true && $second['took'] < 5 && strpos($second['told'], 'Someone else is using the last of the code ' . $code->get('ccd_code') . ' right now.') !== false, 'at once, and told why', $text($second));

$free = $coupon(100, 1);
$user = $buyer(array($shirt), $free);
check(LimitedSupply::hold(ShoppingCart::current()) === null, 'a buyer completes a free order');
$second = eb_other_buyer((string)$shirt->key, $free->get('ccd_code'));
LimitedSupply::release();
check((float)$second['total'] === 0.0 && $second['paid'] === false && strpos($second['told'], 'Someone else is using the last') !== false, 'another with the same code for nothing gets none meanwhile', $text($second));
$first = eb_pay($user, $stripe());
check($first['paid'] && $first['calls'] === '' && $uses($free) === 1, 'the first has it', $text($first));

section('Two buyers at their banks');
$code = $coupon(50, 1);
$left = array();
foreach (array('one', 'other') as $who) {
	$user = $buyer(array($shirt), $code);
	$pays = $stripe('requires_action');
	$said = eb_pay($user, $pays);
	$left[] = array($user, $pays, $_SESSION);
	check($said['back'] && $said['told'] === '' && $pays->amounts === array(10.0), "the $who is sent to confirm half the price", $text($said));
}
$answers = array();
foreach ($left as list($user, $pays, $browser)) {
	$back_in($browser);
	$answers[] = eb_pay($user, $pays, array('card_payment_confirm' => '1'));
}
check($answers[0]['paid'] && $answers[0]['calls'] === 'read,capture' && $uses($code) === 1, 'the first back is charged, and has the use', $text($answers[0]));
check($answers[1]['paid'] === false && $answers[1]['calls'] === 'read,undo'
	&& strpos($answers[1]['told'], 'The code ' . $code->get('ccd_code') . ' has been used up. Remove it from your cart to continue. Nothing was charged.') !== false,
	'the second is charged nothing: the authorization is let go', $text($answers[1]));
check((string)ShoppingCart::current()->payment_start_refusal() === 'The code ' . $code->get('ccd_code') . ' has been used up. Remove it from your cart to continue.',
	'nor is a payment on the gateway\'s page started with it', (string)ShoppingCart::current()->payment_start_refusal());
ShoppingCart::current()->remove_coupon($code->get('ccd_code'));
check(ShoppingCart::current()->supply_refusal() === null && (float)ShoppingCart::current()->get_total() === 20.0, 'taken out of the cart, the rest can be bought at its price', (string)ShoppingCart::current()->get_total());

$ends = $coupon(50, 1);
$user = $buyer(array($shirt), $ends);
$pays = $stripe('requires_action');
eb_pay($user, $pays);
$browser = $_SESSION;
$_SESSION = array();
$ends->set('ccd_end_time', gmdate('Y-m-d H:i:s', time() - 60));
$ends->save();
$back_in($browser);
$said = eb_pay($user, $pays, array('card_payment_confirm' => '1'));
check($said['paid'] && $said['calls'] === 'read,capture', 'a code that ended while its buyer was at the bank still counts for them', $text($said));

section('Room for what there is room for');
$code = $coupon(50, 1);
$user = $buyer(array($shirt, $mug), $code);
$pays = $stripe();
$said = eb_pay($user, $pays);
check($said['paid'] && $pays->amounts === array(25.0) && $uses($code) === 1, 'a code for one use takes half off both lines of one cart', $text($said) . $text($pays->amounts));

$code = $coupon(50, 2);
$user = $buyer(array($shirt), $code);
$second = null;
$first = eb_pay($user, $stripe('requires_capture', array('capture' => function () use (&$second, $shirt, $code) { $second = eb_other_buyer((string)$shirt->key, $code->get('ccd_code')); })));
check($first['paid'] && $second['paid'] === true && (float)$second['total'] === 10.0, 'a code for two is used by two at the same moment', $text(array($first, $second)));

$code = $coupon(50, 2);
$user = $buyer(array($shirt, $mug), $code);
$second = null;
$first = eb_pay($user, $stripe('requires_capture', array('capture' => function () use (&$second, $shirt, $code) { $second = eb_other_buyer((string)$shirt->key, $code->get('ccd_code')); })));
check($first['paid'] && $second['paid'] === false && $second['calls'] === '' && $uses($code) === 2, 'a cart with two lines takes both, and a third line is refused', $text(array($first, $second)));

$only_mug = $coupon(50, 1, array('ccd_applies_to' => 3));
$row = new CouponCodeProduct(NULL);
$row->set('ccp_ccd_coupon_code_id', $only_mug->key);
$row->set('ccp_pro_product_id', $mug->key);
$row->save();
$row->load();
harness_register_row('ccp_coupon_code_products', 'ccp_coupon_code_product_id', $row->key);
$buyer(array($shirt, $mug), $only_mug);
$takes = ShoppingCart::current()->limited_supplies();
check($takes === array('coupon:' . $only_mug->key => 1), 'only the lines a code is for are held of it', $text($takes));
$buyer(array($shirt), $coupon(50, 0));
check(ShoppingCart::current()->limited_supplies() === array(), 'and nothing of a code without a limit', $text(ShoppingCart::current()->limited_supplies()));

section('The money is taken already');
$code = $coupon(50, 1);
$user = $buyer(array($shirt), $code);
$pays = $stripe('requires_action');
eb_pay($user, $pays);
$browser = $_SESSION;
$other = eb_pay($buyer(array($shirt), $code), $stripe());
check($other['paid'] && $uses($code) === 1, 'another buyer has the last use meanwhile', $text($other));
$back_in($browser);
$pays->read_as = 'succeeded'; // charged before the page could say so
$said = eb_pay($user, $pays, array('card_payment_confirm' => '1'));
$order = (new MultiOrder(array('ord_usr_user_id' => $user->key), array('ord_order_id' => 'DESC')))->first();
$told = 'The code ' . $code->get('ccd_code') . ' gave its discount here after its last use was gone (limit 1).';
check($said['paid'] && strpos((string)$order->get('ord_error'), $told) !== false, 'the buyer keeps what they paid for, and the order says what happened', $text($said) . $order->get('ord_error'));
check($uses($code) === 1, 'no use is written past the limit', (string)$uses($code));
$clean = eb_pay($buyer(array($shirt), $coupon(50, 1)), $stripe());
$order = (new MultiOrder(array(), array('ord_order_id' => 'DESC')))->first();
check($clean['paid'] && trim((string)$order->get('ord_error')) === '', 'an order that had the last use itself says nothing', (string)$order->get('ord_error'));

harness_finish();
