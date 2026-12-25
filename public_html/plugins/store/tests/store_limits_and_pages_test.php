<?php
/** @joinery-test
 * name: store_limits_and_pages
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/store/includes/ShoppingCart.php, theme/scrolldaddy/plugins/store/views/checkout.php, plugins/items/admin/admin_item.php, plugins/store/admin/admin_orders.php, plugins/store/views/profile/orders.php]
 */
/**
 * What the store sells, and what its pages show of it.
 *
 *  - **A limited product is not oversold** (B221): the cart counts, below zero
 *    is sold out, and it is asked again right before payment.
 *  - **A donation is its own product's line** at its own version (B219).
 *  - **A coupon taken out twice takes out nothing else** (B225).
 *  - **A link changes no cart** (B426): taking out a coupon and changing whom
 *    the order bills are the pages' buttons, which are POSTs.
 *  - **A subscription a coupon made free is paid and active** (B218), and is
 *    listed on the member's Subscriptions page.
 *  - **Codes cannot be found by trying them**: twenty wrong ones from one
 *    network, typed or in a link, and none is looked up for a while.
 *  - **The coupon form can clear** a percent, a start and an end, and refuses a
 *    date with no hour (B220).
 *  - **Date ranges are whole days, both ends** on the Orders page (B222) and the
 *    donations report (B223).
 *  - **The apps' order list is the web page's** (B224).
 *  - **An order with a paid item is on its buyer's lists** whatever the order
 *    itself says: the Orders page, the apps' list, the Subscriptions page and
 *    the payment history. What was given back on it is shown.
 *  - **An item's admin page** reads the columns an item has: published, description (B226).
 *
 * No payment provider is asked anything.
 *
 * Run: php plugins/store/tests/store_limits_and_pages_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_test_mode();

require_once(PathHelper::getIncludePath('plugins/store/logic/product_logic.php'));
require_once(PathHelper::getIncludePath('plugins/store/logic/cart_charge_logic.php'));

$run = substr(md5(uniqid('slp', true)), 0, 8);
foreach (array('products_active' => '1', 'subscriptions_active' => '1', 'coupons_active' => '1', 'checkout_type' => 'none',
	'use_paypal_checkout' => '0', 'cart_intermediate_page' => '0', 'email_validation_mx_check' => '0') as $name => $value) {
	harness_set_setting_mem($name, $value);
}
EmailSender::$capture = function () { return true; };
harness_defer(function () { EmailSender::$capture = null; });

$admin = make_user('SlpAdmin' . $run, 10);
$buyer = make_user('SlpBuyer' . $run);
$as = function ($user, int $level) {
	$_SESSION['loggedin'] = 1;
	$_SESSION['usr_user_id'] = (int)$user->key;
	$_SESSION['permission'] = $level;
	$_SESSION['test_mode'] = true;
	$_SESSION['send_emails'] = false;
};
$as($admin, 10);

function slp_product(string $name, string $run, array $fields = array(), array $prices = array('single' => '10.00')): array {
	$p = new Product(NULL);
	$p->set('pro_name', 'SLP ' . $name . ' ' . $run);
	$p->set('pro_link', 'slp-' . $name . '-' . $run);
	$p->set('pro_is_active', true);
	foreach ($fields as $k => $v) { $p->set($k, $v); }
	$p->save();
	$p->load();
	harness_register_row('pro_products', 'pro_product_id', $p->key);
	$versions = array();
	foreach ($prices as $type => $price) {
		$v = new ProductVersion(NULL);
		$v->set('prv_pro_product_id', $p->key);
		$v->set('prv_version_name', 'SLP ' . $type);
		$v->set('prv_version_price', $price);
		$v->set('prv_status', 1);
		$v->set('prv_price_type', $type);
		$v->save();
		$v->load();
		harness_register_row('prv_product_versions', 'prv_product_version_id', $v->key);
		$versions[] = $v;
	}
	return array($p, $versions);
}

/** An order with one paid line. */
function slp_sold(Product $p, $user, array $order_fields = array(), array $line_fields = array()): Order {
	$order = new Order(NULL);
	foreach ($order_fields + array('ord_usr_user_id' => $user->key, 'ord_status' => Order::STATUS_PAID, 'ord_total_cost' => 10) as $k => $v) { $order->set($k, $v); }
	$order->save();
	$order->load();
	harness_register_row('ord_orders', 'ord_order_id', $order->key);
	$line = new OrderItem(NULL);
	foreach ($line_fields + array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $user->key, 'odi_pro_product_id' => $p->key,
		'odi_price' => 10, 'odi_status' => OrderItem::STATUS_PAID) as $k => $v) { $line->set($k, $v); }
	$line->save();
	harness_register_row('odi_order_items', 'odi_order_item_id', $line->key);
	return $order;
}

/** Post the product form; returns the refusal shown, or ''. */
$add = function (Product $p, ProductVersion $v, array $more = array()): string {
	$post = $more + array('product_id' => $p->key, 'product_version' => $v->key, 'cart' => '1');
	unset($_SESSION['saved_messages']);
	try { $result = harness_call_logic('plugins/store/logic/product_logic.php', 'product_logic', $post); }
	catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); }
	return (string)($result->data['form_error'] ?? $result->error);
};
/** Pay for the cart as $user: [the result, what the buyer is told]. */
$pay = function ($user): array {
	$cart = ShoppingCart::current();
	$cart->determine_billing_user(array('billing_first_name' => 'Slp', 'billing_last_name' => 'Buyer', 'billing_email' => $user->get('usr_email')), true);
	unset($_SESSION['saved_messages']);
	$result = harness_call_logic('plugins/store/logic/cart_charge_logic.php', 'cart_charge_logic', array('cart_cs' => $cart->get_hash()));
	$told = array();
	foreach ((array)($_SESSION['saved_messages'] ?? array()) as $m) { $told[] = is_object($m) ? (string)($m->message_text ?? $m->message ?? '') : (string)$m; }
	return array($result, trim($result->error . ' ' . implode(' ', $told)));
};
$cart_lines = function () {
	return array_values(array_map(function ($i) { return array((int)$i[1]->key, (int)$i[5]->key, (float)$i[3]); }, ShoppingCart::current()->items));
};

// ---------------------------------------------------------------------------
section('A limited product is not oversold');

list($few, $few_versions) = slp_product('few', $run, array('pro_max_purchase_count' => 2));
slp_sold($few, $buyer);
$few = new Product((int)$few->key, TRUE);
ShoppingCart::current()->clear_cart();
$first = $add($few, $few_versions[0]);
$second = $add($few, $few_versions[0]);
check($first === '' && count(ShoppingCart::current()->items) === 1 && strpos($second, 'Only 1 left') !== false,
	'with one left, one goes in the cart and a second is refused', json_encode(array($first, $second, count(ShoppingCart::current()->items))));
check(ShoppingCart::current()->supply_refusal() === null, 'the one in the cart can be paid for');
slp_sold($few, $buyer);
$said = (string)ShoppingCart::current()->supply_refusal();
check(strpos($said, 'sold out') !== false && strpos($said, $few->get('pro_name')) !== false, 'sold to someone else meanwhile, it is refused by name before payment', $said);
list($paid, $said) = $pay($admin);
check(strpos($said, 'sold out') !== false && (new Product((int)$few->key, TRUE))->get_number_purchased() === 2,
	'and the payment step turns back for that, with nothing taken', $paid->redirect . ' ' . $said);
slp_sold($few, $buyer);
$few = new Product((int)$few->key, TRUE);
check($few->number_left() === 0 && $few->is_sold_out(), 'more sold than there were is sold out, not some left', var_export($few->number_left(), true));
ShoppingCart::current()->clear_cart();
$said = $add($few, $few_versions[0]);
check(strpos($said, 'sold out') !== false && !ShoppingCart::current()->items, 'and none can be added', $said);
list($any, $any_versions) = slp_product('any', $run);
check($any->number_left() === null && !$any->is_sold_out(), 'a product with no limit has none');

// ---------------------------------------------------------------------------
section('A donation beside a product is the donation\'s own line');

list($gift, $gift_versions) = slp_product('gift', $run, array(), array('user' => '0.00'));
harness_set_setting_mem('store_optional_donation_product_id', (string)$gift->key);
ShoppingCart::current()->clear_cart();
$said = $add($any, $any_versions[0], array('user_price' => '5'));
$lines = $cart_lines();
check($said === '' && $lines === array(array((int)$gift->key, (int)$gift_versions[0]->key, 5.0), array((int)$any->key, (int)$any_versions[0]->key, 10.0)),
	'the donation is at its own version and the amount given, the product at its price', $said . ' ' . json_encode($lines));
ShoppingCart::current()->clear_cart();
harness_set_setting_mem('store_optional_donation_product_id', '');

// ---------------------------------------------------------------------------
section('Taking out a coupon that is not there');

$coupon = function (string $code, array $fields) use ($run) {
	$c = new CouponCode(NULL);
	$c->set('ccd_code', $code . $run);
	$c->set('ccd_is_active', true);
	$c->set('ccd_applies_to', 0);
	foreach ($fields as $k => $v) { $c->set($k, $v); }
	$c->save();
	$c->load();
	harness_register_row('ccd_coupon_codes', 'ccd_coupon_code_id', $c->key);
	return $c;
};
$cart = ShoppingCart::current();
$cart->coupon_codes = array('keep' . $run);
$cart->remove_coupon('gone' . $run);
check($cart->coupon_codes === array('keep' . $run), 'the coupon in the cart stays', json_encode($cart->coupon_codes));
$cart->remove_coupon('keep' . $run);
check($cart->coupon_codes === array(), 'and one that is there comes out');

// ---------------------------------------------------------------------------
section('A link changes no cart');

$add($any, $any_versions[0]);
$someone = array('billing_first_name' => 'Slp', 'billing_last_name' => 'Buyer', 'billing_email' => strtolower((string)$buyer->get('usr_email')));
/** What is left of the coupon and of whom the order bills after one request. */
$after = function (string $page, array $fields, string $method) use ($run, $someone): array {
	$cart = ShoppingCart::current();
	$cart->coupon_codes = array('keep' . $run);
	$cart->billing_user = $someone;
	harness_call_logic('plugins/store/logic/' . $page . '_logic.php', $page . '_logic', $fields, $method);
	return array($cart->coupon_codes, $cart->billing_user['billing_email'] ?? null);
};
$as_it_was = array(array('keep' . $run), $someone['billing_email']);
$own = (string)$admin->get('usr_email');
foreach (array(
	'cart?clear_coupon_code'     => array('cart', array('clear_coupon_code' => 'keep' . $run)),
	'checkout?clear_coupon_code' => array('checkout', array('clear_coupon_code' => 'keep' . $run)),
	'checkout?use_current_user'  => array('checkout', array('use_current_user' => 1)),
	'checkout?newbilling'        => array('checkout', array('newbilling' => 1)),
) as $what => list($page, $fields)) {
	$got = $after($page, $fields, 'GET');
	check($got === $as_it_was, "a link to $what leaves the coupon and whom the order bills", json_encode($got));
	$got = $after($page, $fields, 'POST');
	check(isset($fields['clear_coupon_code']) ? $got[0] === array() : $got === array(array('keep' . $run), $own),
		'the button that sends it does what it says', json_encode($got));
}
ShoppingCart::current()->coupon_codes = array();
ShoppingCart::current()->billing_user = $someone;
$html = (function () {
	$kept = $_SERVER;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/checkout';
	ob_start();
	try { include(PathHelper::getIncludePath('plugins/store/views/checkout.php')); } finally { $html = (string)ob_get_clean(); $_SERVER = $kept; }
	return $html;
})();
check(preg_match('#<form id="jy-cart-act" method="post"#', $html) === 1
	&& preg_match('#<button type="submit" form="jy-cart-act" name="use_current_user" value="1"[^>]*>Bill your own account</button>#', $html) === 1,
	'the checkout page offers "Bill your own account" as a button of its POST form');
// The ScrollDaddy theme has a checkout of its own.
$own_checkout = function (): string {
	$kept = $_SERVER;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/checkout';
	$_GET = $_POST = array();
	$is_valid_page = false;
	ob_start();
	try { include(PathHelper::getIncludePath('theme/scrolldaddy/plugins/store/views/checkout.php')); }
	catch (Throwable $e) { echo 'CRASHED: ' . $e->getMessage(); }
	finally { $html = (string)ob_get_clean(); $_SERVER = $kept; }
	return $html;
};
ShoppingCart::current()->billing_user = $someone;
$html = $own_checkout();
check(strpos($html, 'CRASHED') === false && strpos($html, 'already exists in our system') !== false && strpos($html, 'name="complete_order"') === false,
	'ScrollDaddy\'s own checkout asks a buyer with another\'s address to sign in, and offers no payment', substr(strstr($html, 'CRASHED') ?: '', 0, 200));
ShoppingCart::current()->billing_user = null;
unset($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission']);
$html = $own_checkout();
check(strpos($html, 'name="billing_email"') !== false && strpos($html, 'name="password"') === false,
	'it asks a guest who they are and for no password: a new account sets its own from the welcome mail', substr(strstr($html, 'CRASHED') ?: '', 0, 200));
$as($admin, 10);
ShoppingCart::current()->clear_cart();

// ---------------------------------------------------------------------------
section('A subscription a coupon made free');

list($plan, $plan_versions) = slp_product('plan', $run, array(), array('month' => '10.00'));
$all = $coupon('all', array('ccd_percent_discount' => 100));
$as($buyer, 0);
$cart->clear_cart();
$said = $add($plan, $plan_versions[0]);
$cart = ShoppingCart::current();
$cart->add_coupon('all' . $run);
$total = $cart->get_total();
$html = $own_checkout();
check(preg_match('#<form[^>]*action="[^"]*charge"[^>]*>(?:(?!</form>).)*name="complete_order"[^>]*value="1"(?:(?!</form>).)*Complete Order#s', $html) === 1,
	'ScrollDaddy\'s own checkout has a button that completes it', substr(strstr($html, 'CRASHED') ?: '', 0, 200));
list($paid, $told) = $pay($buyer);
$line = null;
foreach (new MultiOrderItem(array('odi_pro_product_id' => (int)$plan->key), array('order_item_id' => 'DESC')) as $l) {
	$line = $line ?: $l;
	harness_register_row('odi_order_items', 'odi_order_item_id', $l->key);
	harness_register_row('ord_orders', 'ord_order_id', (int)$l->get('odi_ord_order_id'));
}
check($line && (float)$total === 0.0 && (int)$line->get('odi_status') === OrderItem::STATUS_PAID && $line->get('odi_subscription_status') === 'active',
	'its line is paid and active', $line ? $line->get('odi_status') . ' ' . $line->get('odi_subscription_status') : "no line: $said total $total " . $paid->redirect . ' ' . $told);
if ($line) {
	$shown = harness_call_logic('plugins/store/logic/subscriptions_logic.php', 'subscriptions_logic', array(), 'GET')->data;
	$listed = array();
	foreach ($shown['active_subscriptions'] as $l) { $listed[] = (int)$l->key; }
	check(in_array((int)$line->key, $listed, true), 'and the member\'s Subscriptions page lists it', json_encode($listed));
	$due = SubscriptionEmails::remind_due(3650, true, (int)$line->get('odi_ord_order_id'));
	check($due['due'] === array(), 'with no renewal to be reminded of', json_encode($due));
}

// ---------------------------------------------------------------------------
section('Trying codes');

$kept_from = $_SERVER['REMOTE_ADDR'] ?? null;
$from = function (string $address) { $_SERVER['REMOTE_ADDR'] = $address; };
$clear_tries = function () { DbConnector::get_instance()->get_db_link()->exec("DELETE FROM rql_request_logs WHERE rql_feature = 'coupon_code' AND rql_ip_network IN ('203.0.113.41', '203.0.113.42')"); };
$clear_tries();
harness_defer($clear_tries);
$coupon('real', array('ccd_percent_discount' => 10));
$by_link = function (string $code) {
	unset($_SESSION[ShoppingCart::COUPON_PENDING_KEY], $_SESSION[ShoppingCart::COUPON_FLASH_KEY]);
	$_GET['coupon'] = $code;
	ShoppingCart::capture_coupon_word($code);
	unset($_GET['coupon']);
	return $_SESSION[ShoppingCart::COUPON_PENDING_KEY] ?? null;
};
$as($buyer, 0);
$cart = ShoppingCart::current();
$cart->clear_cart();
$from('203.0.113.41');
$said = array();
for ($i = 0; $i < 10; $i++) {
	$said[] = $cart->add_coupon('wrong' . $i . $run);
	$by_link('wronglink' . $i . $run);
}
check(array_unique($said) === array('Coupon code not found.'), 'a wrong code is said to be wrong', json_encode(array_unique($said)));
check(strpos((string)$cart->add_coupon('real' . $run), 'Too many coupon codes') === 0 && $cart->coupon_codes === array(),
	'after twenty, ten typed and ten in links, even a right one is not looked up', json_encode($cart->coupon_codes));
check($by_link('real' . $run) === null, 'nor one in a link');
$from('203.0.113.42');
check($by_link('real' . $run) === 'real' . $run, 'a visitor from elsewhere is not kept from theirs');
check($cart->add_coupon('real' . $run) === 1, 'typed as well', json_encode($cart->coupon_codes));
if ($kept_from === null) { unset($_SERVER['REMOTE_ADDR']); } else { $from($kept_from); }
unset($_SESSION[ShoppingCart::COUPON_PENDING_KEY], $_SESSION[ShoppingCart::COUPON_FLASH_KEY]);
$cart->clear_cart();

// ---------------------------------------------------------------------------
section('The coupon form');

$as($admin, 10);
$c = $coupon('form', array('ccd_percent_discount' => 20, 'ccd_start_time' => '2026-01-01 10:00:00', 'ccd_end_time' => '2026-02-01 10:00:00'));
$form = array('edit_primary_key_value' => (string)$c->key, 'ccd_coupon_code_id' => (string)$c->key, 'ccd_code' => $c->get('ccd_code'), 'ccd_is_active' => '1', 'ccd_max_num_uses' => '',
	'ccd_is_stackable' => '0', 'ccd_applies_to' => '0', 'ccd_amount_discount' => '', 'ccd_percent_discount' => '20', 'ccd_usr_user_id_affiliate' => '');
$time = function (string $field, string $date, string $hour) {
	return array($field . '_dateinput' => $date, $field . '_timeinput_hour' => $hour, $field . '_timeinput_minute' => '00', $field . '_timeinput_ampm' => 'AM');
};
$save = function (array $post) use ($c) {
	$said = '';
	try { $said = (string)harness_call_logic('plugins/store/admin/logic/admin_coupon_code_edit_logic.php', 'admin_coupon_code_edit_logic', $post)->error; }
	catch (Throwable $e) { $said = $e->getMessage(); }
	return array($said, new CouponCode((int)$c->key, TRUE));
};
list($said, $now) = $save($form);
check($said === '' && (string)$now->get('ccd_start_time') !== '' && (string)$now->get('ccd_end_time') !== '', 'a form without the date fields leaves the dates', $said);
list($said, $now) = $save($form + $time('ccd_start_time', '2026-03-01', '') + $time('ccd_end_time', '', ''));
check(strpos($said, 'Start time') !== false && strpos($said, 'hour') !== false && strpos((string)$now->get('ccd_start_time'), '2026-01-01') === 0 && (string)$now->get('ccd_end_time') !== '',
	'a date with no hour is refused, and nothing is saved', $said . ' / ' . $now->get('ccd_start_time') . ' / ' . $now->get('ccd_end_time'));
list($said, $now) = $save(array_merge($form, array('ccd_percent_discount' => '')) + $time('ccd_start_time', '', '10') + $time('ccd_end_time', '', ''));
check($said === '' && $now->get('ccd_percent_discount') === null && $now->get('ccd_start_time') === null && $now->get('ccd_end_time') === null,
	'emptied, the percent, the start and the end are cleared', $said . ' ' . json_encode(array($now->get('ccd_percent_discount'), $now->get('ccd_start_time'), $now->get('ccd_end_time'))));
list($said, $now) = $save($form + $time('ccd_start_time', '2026-03-01', '9'));
check($said === '' && strpos((string)$now->get('ccd_start_time'), '2026-03-01') === 0, 'and a whole one is kept', $said . ' ' . $now->get('ccd_start_time'));

// ---------------------------------------------------------------------------
section('The Orders page: whole days, both ends');

$zone = SessionControl::get_instance()->get_timezone();
$at = function (string $local) use ($zone) { return LibraryFunctions::convert_time($local, $zone, 'UTC', 'Y-m-d H:i:s'); };
$orders = array();
foreach (array('before' => '2031-03-09 23:59:30', 'first' => '2031-03-10 00:00:20', 'evening' => '2031-03-12 21:00:00', 'last' => '2031-03-12 23:59:50', 'after' => '2031-03-13 00:00:10') as $when => $local) {
	$orders[$when] = (int)slp_sold($any, $buyer, array('ord_timestamp' => $at($local)))->key;
}
/** An admin page as it is drawn. */
$page = function (string $path, array $get) {
	$was = array($_GET, $_REQUEST, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null);
	$_GET = $get;
	$_REQUEST = $get;
	$_SERVER['REQUEST_URI'] = '/' . substr($path, 0, -4);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	ob_start();
	try { (function () use ($path) { require(PathHelper::getIncludePath($path)); })(); }
	finally {
		$html = (string)ob_get_clean();
		list($_GET, $_REQUEST, $uri, $method) = $was;
		if ($uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $uri; }
		if ($method === null) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD'] = $method; }
	}
	return $html;
};
$html = $page('plugins/store/admin/admin_orders.php', array('startdate' => '2031-03-10', 'enddate' => '2031-03-12', 'u' => (string)$buyer->key));
$found = array();
foreach ($orders as $when => $id) { if (preg_match('/ord_order_id=' . $id . '\b/', $html)) { $found[] = $when; } }
check($found === array('first', 'evening', 'last'), 'the 10th to the 12th is all of those three days and no more', json_encode($found));
$between = array();
foreach (new MultiOrder(array('user_id' => (int)$buyer->key, 'created_after' => $at('2031-03-10 00:00:00'), 'created_before' => $at('2031-03-13 00:00:00'), 'test_mode' => false)) as $o) { $between[] = (int)$o->key; }
sort($between);
check($between === array($orders['first'], $orders['evening'], $orders['last']), 'and it holds beside the filter an admin below 10 gets', json_encode($between));

// ---------------------------------------------------------------------------
section('The donations report: the last day is in it');

slp_sold($any, $buyer, array(), array('odi_price' => 40, 'odi_status_change_time' => $at('2032-12-31 18:00:00')));
slp_sold($any, $buyer, array(), array('odi_price' => 3, 'odi_status_change_time' => $at('2033-01-01 00:30:00')));
$report = harness_call_logic('plugins/store/admin/logic/admin_yearly_report_donations_logic.php', 'admin_yearly_report_donations_logic',
	array('startdate' => '2032-01-01', 'enddate' => '2032-12-31'), 'GET')->data;
check((float)($report['results'][(int)$buyer->key]['total'] ?? 0) === 40.0, 'a payment on the evening of December 31 counts, one after midnight does not',
	json_encode($report['results'][(int)$buyer->key]['total'] ?? null));

// ---------------------------------------------------------------------------
section('The apps list the orders the web page lists');

$as($buyer, 0);
$declined = (int)slp_sold($any, $buyer, array('ord_status' => Order::STATUS_ERROR), array('odi_status' => OrderItem::STATUS_ERROR))->key;
$app = harness_call_logic('plugins/store/logic/order_list_logic.php', 'order_list_logic', array())->data;
$web = harness_call_logic('plugins/store/logic/orders_profile_logic.php', 'orders_profile_logic', array(), 'GET')->data;
$web_ids = array();
foreach ($web['orders'] as $o) { $web_ids[] = (int)$o->key; }
$app_ids = array_column($app['orders'], 'order_id');
check($app_ids === $web_ids && !in_array($declined, $app_ids, true) && (int)$app['total_count'] === (int)$web['numorders'],
	'a declined card\'s attempt is on neither', json_encode(array($app_ids, $web_ids)));

$holder = make_user('SlpHolder' . $run);
$as($holder, 0);
$paid_item = array();
foreach (array('unpaid' => Order::STATUS_UNPAID, 'an error' => Order::STATUS_ERROR, 'nothing' => null, 'paid' => Order::STATUS_PAID) as $status) {
	$paid_item[] = (int)slp_sold($any, $holder, array('ord_status' => $status))->key;
}
slp_sold($any, $holder, array('ord_status' => Order::STATUS_UNPAID), array('odi_status' => OrderItem::STATUS_UNPAID));
slp_sold($any, $buyer, array('ord_status' => Order::STATUS_UNPAID));
$ids = function ($orders): array {
	$out = array();
	foreach ($orders as $o) { $out[] = (int)$o->key; }
	return $out;
};
$lists = array(
	'the Orders page' => $ids(harness_call_logic('plugins/store/logic/orders_profile_logic.php', 'orders_profile_logic', array(), 'GET')->data['orders']),
	'the apps\' list' => array_column(harness_call_logic('plugins/store/logic/order_list_logic.php', 'order_list_logic', array())->data['orders'], 'order_id'),
	'the Subscriptions page' => $ids(harness_call_logic('plugins/store/logic/subscriptions_logic.php', 'subscriptions_logic', array(), 'GET')->data['orders']),
	'the payment history' => array_map(function ($i) { return (int)str_replace('Order #', '', $i['description']); },
		harness_call_logic('plugins/store/logic/billing_logic.php', 'billing_logic', array(), 'GET')->data['invoices']),
);
foreach ($lists as $where => $shown) {
	check($shown === array_reverse($paid_item), $where . ' has every order of theirs with a paid item, and no other', json_encode(array($shown, $paid_item)));
}

$given_back = slp_sold($any, $holder, array('ord_total_cost' => 31, 'ord_refund_amount' => 12.5, 'ord_refund_time' => '2026-03-04 12:00:00'));
ob_start();
$_SERVER['REQUEST_URI'] = '/profile/orders';
(function () { $params = array(); require PathHelper::getIncludePath('plugins/store/views/profile/orders.php'); })();
$shown = preg_replace('/\s+/', ' ', strip_tags((string)ob_get_clean()));
check(preg_match('/Order #' . $given_back->key . ' \S*31\.00 \S*12\.50 refunded Mar 4, 2026/', $shown) === 1 && substr_count($shown, ' refunded') === 1,
	'the Orders page says what was given back, on that order alone', substr($shown, (int)strpos($shown, 'Order History'), 300));

// ---------------------------------------------------------------------------
section('An item\'s admin page reads columns an item has');

// From the source: the items plugin is switched off on most sites, and its
// classes and table with it.
require_once(PathHelper::getIncludePath('plugins/items/data/items_class.php'));
$source = (string)file_get_contents(PathHelper::getIncludePath('plugins/items/admin/admin_item.php'));
preg_match_all('/get(?:_local)?\(\'(itm_\w+)\'/', $source, $m);
$unknown = array_diff(array_unique($m[1]), array_keys(Item::$field_specifications));
check(count($m[1]) > 4 && !$unknown, 'every one it reads is a column, so Published and the description show', implode(', ', $unknown));

harness_finish();
