<?php
/** @joinery-test
 * name: paypal_unreachable
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The PayPal button on a subscription while PayPal cannot be reached: the buyer
 * is told so, and no payment is recorded. One recorded without its plan had the
 * page ask PayPal to subscribe on nothing.
 *
 * Nothing leaves this machine: PayPal's address is asked for through a proxy
 * nothing listens on.
 *
 * Run: php plugins/store/tests/paypal_unreachable_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_test_mode();
putenv('https_proxy=http://127.0.0.1:9');
putenv('HTTPS_PROXY=http://127.0.0.1:9');

require_once(PathHelper::getIncludePath('plugins/store/logic/product_logic.php'));

$run = substr(md5(uniqid('ppu', true)), 0, 8);
$admin = make_user('PpuAdmin' . $run, 10);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
$_SESSION['test_mode'] = true;
$_SESSION['send_emails'] = false;
harness_set_setting_mem('checkout_type', 'none');
harness_set_setting_mem('products_active', '1');

$edit = 'plugins/store/admin/logic/admin_product_edit_logic.php';
$made = harness_call_logic_ok($edit, 'admin_product_edit_logic', array('action' => 'add', 'json_confirm' => '1',
	'pro_name' => harness_fixture_name('Unreachable'), 'pro_description' => 'fixture', 'pro_short_description' => 'fixture',
	'pro_is_active' => '1', 'pro_max_purchase_count' => '0', 'pro_max_cart_count' => '0', 'pro_expires' => '0',
	'pro_link' => 'ppu-' . $run, 'system_requirements' => array('FullNameRequirement', 'EmailRequirement')));
preg_match('/pro_product_id=(\d+)/', (string)$made->redirect, $m);
$product_id = (int)($m[1] ?? 0);
harness_defer(function () use ($product_id) {
	$product = new Product($product_id, TRUE);
	if ($product->key) { $product->permanent_delete(); }
});
harness_call_logic_ok($edit, 'admin_product_edit_logic', array('action' => 'new_version', 'p' => $product_id, 'version_name' => 'Monthly',
	'version_price' => '9.99', 'prv_price_type' => 'month', 'prv_trial_period_days' => '14'), 'POST');
$version = (new Product($product_id, TRUE))->get_product_versions(TRUE)->get(0);

// A guest's cart with the subscription in it.
GatewayPaymentRecord::$session_id_stand_in = 'ppusess' . $run;
unset($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION[ShoppingCart::SESSION_KEY]);
ShoppingCart::current()->clear_cart();
$post = array('product_id' => $product_id, 'product_version' => $version->key, 'cart' => '1',
	'full_name_first' => 'Un', 'full_name_last' => 'Reachable', 'email' => harness_fixture_email('ppu_' . $run));
$_POST = $_REQUEST = $post;
product_logic($post);
$_POST = $_REQUEST = array();
$cart = ShoppingCart::current();
$cart->billing_user_prefill_from_items();
harness_set_setting_mem('use_paypal_checkout', '1');
harness_set_setting_mem('paypal_api_key_test', 'ppu_fake_key');
harness_set_setting_mem('paypal_api_secret_test', 'ppu_fake_secret');

section('The PayPal button while PayPal cannot be reached');
/** The payments this run's browser session recorded: another suite can be recording its own on the same database. */
$records = function (): int {
	return (int)(new MultiGatewayPaymentRecord(array('gpr_session_hash' => GatewayPaymentRecord::current_session_hash())))->count_all();
};
$before = $records();
$hash = $cart->get_hash();
check($version->is_subscription() === 'month' && count($cart->items) === 1, 'the cart holds a subscription', json_encode($version->is_subscription()) . ' ' . count($cart->items));
$answer = harness_call_logic('plugins/store/logic/checkout_record_paypal_logic.php', 'checkout_record_paypal_logic', array('cart_cs' => $hash), 'POST');
check(strpos((string)$answer->error, 'Nothing was charged') !== false, 'the buyer is told so, and that nothing was charged', (string)$answer->error . ' ' . json_encode($answer->data));
check($records() === $before, 'no payment is recorded', $before . ' -> ' . $records());
check(ShoppingCart::current()->get_hash() === $hash, 'and the cart is as it was');

harness_finish();
