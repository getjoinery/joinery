<?php
/** @joinery-test
 * name: store_checkout_sign_in
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/store/views/checkout.php, public_html/plugins/store/logic/checkout_logic.php, public_html/logic/login_logic.php, public_html/includes/Login2fa.php]
 */
/**
 * The checkout page's own sign-in box: it posts a form the sign-in page takes,
 * and the buyer comes back to the checkout with the cart as it was, with a
 * second factor or without one.
 *
 * How the box opens and closes is the script's: checkout_page_gate.sh.
 *
 * Run: php plugins/store/tests/checkout_sign_in_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
if (session_id() === '') @session_start();

$run = bin2hex(random_bytes(3));
foreach (array('products_active' => '1', 'checkout_type' => 'none', 'use_paypal_checkout' => '0', 'activation_required_login' => '0') as $name => $value) {
	harness_set_setting_mem($name, $value);
}
$_SERVER['REMOTE_ADDR'] = '192.0.2.77';
harness_defer(function () {
	DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')->execute(array('192.0.2.77'));
});

$product = new Product(NULL);
$product->set('pro_name', harness_fixture_name('Checkout sign-in'));
$product->set('pro_link', 'harnesstest-csi-' . $run);
$product->set('pro_is_active', true);
$product->save();
$product->load();
harness_register_row('pro_products', 'pro_product_id', $product->key);
$version = new ProductVersion(NULL);
foreach (array('prv_pro_product_id' => $product->key, 'prv_version_name' => 'One', 'prv_version_price' => '10.00', 'prv_status' => 1, 'prv_price_type' => 'single') as $k => $v) { $version->set($k, $v); }
$version->save();
$version->load();
harness_register_row('prv_product_versions', 'prv_product_version_id', $version->key);

/** The checkout page as a guest with one thing in the cart is given it. */
$checkout = function () use ($product, $version): string {
	$_SESSION = array('send_emails' => false);
	ShoppingCart::current()->clear_cart();
	ShoppingCart::current()->add_item($product, array('product_version' => $version->key));
	$was = array($_SERVER['REQUEST_URI'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null);
	$_SERVER['REQUEST_URI'] = StoreAddress::get('cart', 'checkout');
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$is_valid_page = true;
	ob_start();
	try { require(PathHelper::getIncludePath('plugins/store/views/checkout.php')); }
	finally {
		$html = (string)ob_get_clean();
		list($_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']) = $was;
	}
	return $html;
};
/** What the box's form sends, as a browser reads it off the page: [where, field => value]. */
$form = function (string $html): array {
	$doc = new DOMDocument();
	@$doc->loadHTML($html);
	$xpath = new DOMXPath($doc);
	$found = $xpath->query('//*[@id="login-modal"]//form')->item(0);
	$fields = array();
	foreach ($found ? $xpath->query('.//input', $found) : array() as $input) { $fields[$input->getAttribute('name')] = $input->getAttribute('value'); }
	return array($found ? strtoupper($found->getAttribute('method')) . ' ' . $found->getAttribute('action') : 'no form', $fields);
};
$back = StoreAddress::get('cart', 'checkout');

section('The box');
$html = $checkout();
list($to, $fields) = $form($html);
check($to === 'POST /login', 'it is a form that posts to the sign-in page', $to);
check(array_key_exists('email', $fields) && array_key_exists('password', $fields) && $fields['password'] === '', 'it asks for the email or username and the password', implode(', ', array_keys($fields)));
check(SessionControl::form_token_issued($fields['_csrf_token'] ?? ''), 'it carries a token this session issued');
$box = substr($html, (int)strpos($html, 'id="login-modal"'));
check(strpos($box, 'href="/password-reset-1"') !== false && strpos($html, '/forgot_password') === false, 'the forgotten password link opens the page that resets one');
check(stripos($html, 'continue as guest') === false, 'an address with an account is not told it may go on as a guest');

section('Signing in from it');
$buyer = make_user('CsiBuyer' . $run);
$result = harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $buyer->get('usr_email'), 'password' => 'TestPassword_CsiBuyer' . $run) + $fields);
check($result->redirect === $back && (int)SessionControl::get_instance()->get_user_id() === (int)$buyer->key, 'the buyer is signed in and back at the checkout', $result->redirect . ' ' . $result->error);
check(count(ShoppingCart::current()->items) === 1, 'with the cart as it was', (string)count(ShoppingCart::current()->items));

$careful = make_user('CsiCareful' . $run);
$careful->enable_totp('JBSWY3DPEHPK3PXP');
$careful->save();
list(, $fields) = $form($checkout());
$result = harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $careful->get('usr_email'), 'password' => 'TestPassword_CsiCareful' . $run) + $fields);
check($result->redirect === '/verify-totp' && !SessionControl::get_instance()->get_user_id(), 'an account with a second factor is asked for it first', $result->redirect . ' ' . $result->error);
check(Login2fa::completePendingLogin(new User((int)$careful->key, TRUE)) === $back, 'and is back at the checkout once it is given');

list(, $fields) = $form($checkout());
$wrong = harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $buyer->get('usr_email'), 'password' => 'not it') + $fields);
$again = harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $buyer->get('usr_email'), 'password' => 'TestPassword_CsiBuyer' . $run) + $fields);
check(strpos((string)$wrong->redirect, '/login?retry=1') === 0 && $again->redirect === $back, 'a wrong password goes to the sign-in page, and the right one there still comes back', $wrong->redirect . ' ' . $again->redirect);

$_SESSION = array();
harness_finish();
