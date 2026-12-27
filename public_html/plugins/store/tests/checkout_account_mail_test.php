<?php
/** @joinery-test
 * name: checkout_account_mail
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/store/logic/cart_charge_logic.php, public_html/includes/Activation.php, public_html/plugins/event_manager/tests/support/event_buyer.php]
 */
/**
 * The accounts a checkout makes are mailed once their order has gone through,
 * and not before: anyone can type anyone's address into a checkout.
 *
 *  - A guest who sends no card, or one that is declined, or who is stopped by
 *    their bank, has nobody mailed: not the billing address, and not the person
 *    a line is for.
 *  - The try that goes through mails the buyer the welcome and the link that
 *    proves their address, and the other person the link, once each, although an
 *    earlier try made the accounts.
 *  - So does an order completed for nothing. A second order while the link is
 *    good, or by an account whose address is proven, brings neither; an older
 *    member who never proved their address gets the link and no welcome.
 *  - Free orders from one network reach twenty people in fifteen minutes. A
 *    signed-in buyer whose address is proven is none of them, so a member
 *    ordering for themselves is never held up; an address a guest typed and is
 *    signed in as counts each time. An order over it makes no account and mails
 *    nobody; one that is paid for is not counted.
 *  - They go out once the order's lines are written, and also when writing
 *    them failed: the account is made and paid for all the same.
 *
 * Stripe is stood in for and every mail is kept here; nothing is sent.
 *
 * Run: php plugins/store/tests/checkout_account_mail_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../event_manager/tests/support/event_buyer.php');
harness_boot();
harness_test_mode();
if (!PluginHelper::isPluginActive('event_manager') || !PluginHelper::isPluginActive('store')) {
	section('What a checkout mails');
	harness_skip('event_manager and store active', 'a plugin is inactive on this deployment');
	harness_finish();
	return;
}
if (session_id() === '') { @session_start(); }
eb_settings();
harness_set_setting_mem('email_dry_run', '0');
harness_set_setting_mem('activation_required_login', '0');
$mails = array();
/** The order lines each mail found written, in turn. */
$lines_then = array();
EmailSender::$capture = function ($template, $to, $vars) use (&$mails, &$lines_then) {
	$mails[] = array((string)$template, (string)$to, (array)$vars);
	$lines_then[] = (int)DbConnector::get_instance()->get_db_link()->query('SELECT COALESCE(MAX(odi_order_item_id), 0) FROM odi_order_items')->fetchColumn();
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });
$run = bin2hex(random_bytes(3));

$product = function (string $price) use ($run): Product {
	$slug = bin2hex(random_bytes(4));
	$p = new Product(NULL);
	foreach (array('pro_name' => harness_fixture_name('Mail ' . $slug), 'pro_link' => 'harnesstest-mail-' . $slug, 'pro_is_active' => true) as $k => $v) { $p->set($k, $v); }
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
$fill = function (Product $p, string $email, string $for = ''): void {
	(new ReflectionProperty('ShoppingCart', 'active'))->setValue(null, null);
	$cart = ShoppingCart::current();
	$cart->clear_cart();
	$cart->add_item($p, array('product_version' => $p->get_product_versions(TRUE)->get(0)->key)
		+ ($for === '' ? array() : array('email' => $for, 'full_name_first' => 'For', 'full_name_last' => 'Them')));
	$cart->determine_billing_user(array('billing_first_name' => 'Typed', 'billing_last_name' => 'Name', 'billing_email' => $email), true);
};
/** A visitor with no account and $p in the cart, a line for $for. */
$guest = function (Product $p, string $email, string $for = '') use ($fill): void {
	$_SESSION = array('test_mode' => true, 'send_emails' => false);
	$fill($p, $email, $for);
};
/** The charge page posted to: [paid?, what the buyer is told, the mails it sent to each address in turn]. */
$pays = function (string $email, $stripe, array $post = array('stripePaymentMethod' => 'pm_eb')) use (&$mails): array {
	static $known = array();
	_cart_charge_gateway('StripeHelper', $stripe);
	harness_set_setting_mem('checkout_type', 'stripe_regular');
	unset($_SESSION['saved_messages']);
	$mails = array();
	$result = harness_call_logic('plugins/store/logic/cart_charge_logic.php', 'cart_charge_logic', $post);
	harness_set_setting_mem('checkout_type', 'none');
	$told = array();
	foreach ((array)($_SESSION['saved_messages'] ?? array()) as $m) { $told[] = is_object($m) ? (string)($m->message_text ?? $m->message ?? '') : (string)$m; }
	$user = User::GetByEmail($email);
	$last = null;
	foreach ($user ? new MultiOrder(array('ord_usr_user_id' => $user->key), array('ord_order_id' => 'ASC')) : array() as $last) {
		if (!isset($known[$last->key])) { harness_register_row('ord_orders', 'ord_order_id', $last->key); }
		$known[$last->key] = true;
		foreach (new MultiOrderItem(array('order_id' => $last->key)) as $item) {
			if (!isset($known['i' . $item->key])) { harness_register_row('odi_order_items', 'odi_order_item_id', $item->key); }
			$known['i' . $item->key] = true;
		}
	}
	$sent = array();
	foreach ($mails as list($template, $to)) { $sent[$to][] = $template; }
	return array($last && (int)$last->get('ord_status') === Order::STATUS_PAID, trim($result->error . ' ' . implode(' ', $told)), $sent);
};
$text = function ($answer): string { return (string)json_encode($answer); };
/** An address, whose account is taken away at the end if one was made. */
$address = function (string $name) use ($run): string {
	$email = harness_fixture_email($name . $run);
	harness_defer(function () use ($email) {
		$user = User::GetByEmail($email);
		if ($user) { $user->permanent_delete(); }
	});
	return $email;
};
$shirt = $product('20.00');
$pin = $product('0.00');
$both = array('new_account_content', 'activation_content', 'purchase_receipt_default');

section('Before anything is paid');
$stranger = $address('stranger');
$guest($shirt, $stranger);
$said = $pays($stranger, eb_stripe(), array());
check(!$said[0] && $said[1] !== '' && $said[2] === array(), 'a charge posted with no card mails the address typed nothing', $text($said));

$buyer = $address('buyer');
$friend = $address('friend');
$guest($shirt, $buyer, $friend);
$said = $pays($buyer, eb_stripe(array('authorize' => function () { throw new SystemDisplayablePermanentError('Your card was declined.'); })));
check(!$said[0] && strpos($said[1], 'declined') !== false && $said[2] === array(), 'nor does a declined card, or the person the line is for', $text($said));
check(User::GetByEmail($buyer) && User::GetByEmail($friend), 'though both accounts are there by now');

section('Once it goes through');
$lines_then = array();
$lines_before = (int)DbConnector::get_instance()->get_db_link()->query('SELECT COALESCE(MAX(odi_order_item_id), 0) FROM odi_order_items')->fetchColumn();
$said = $pays($buyer, eb_stripe());
check($lines_then && min($lines_then) > $lines_before, 'the order\'s line is written before the first mail goes: a mail server that hangs does not hold it up', $text(array($lines_before, $lines_then)));
check($said[0] && ($said[2][$buyer] ?? null) === $both, 'the next card pays: the buyer gets the welcome, the link that proves the address and the receipt', $text($said));
check(($said[2][$friend] ?? array()) === array('activation_content'), 'and the person the line is for gets their link', $text($said[2]));
$vars = array();
foreach ($mails as list($template, $to, $values)) { $vars[$template . ' ' . $to] = $values; }
check(!empty($vars['activation_content ' . $buyer]['act_code']) && Activation::codeRowId($vars['activation_content ' . $buyer]['act_code'], Activation::EMAIL_VERIFY) !== null, 'the link in it is good');
check(($vars['new_account_content ' . $buyer]['password_temporary'] ?? null) === true, 'the welcome says how to choose a password');

$fill($shirt, $buyer, $friend);
$said = $pays($buyer, eb_stripe());
check($said[0] && $said[2] === array($buyer => array('purchase_receipt_default')), 'their next order, while the link is good, mails the receipt alone', $text($said));

$banked = $address('banked');
$with = $address('with');
$guest($shirt, $banked, $with);
$stripe = eb_stripe(array(), 'requires_action', 'pi_cam' . $run);
harness_defer(function () use ($run) {
	$record = GatewayPaymentRecord::GetByRef('pi_cam' . $run);
	if ($record) { $record->permanent_delete(); }
});
$said = $pays($banked, $stripe);
check(!$said[0] && $said[2] === array(), 'a buyer sent to their bank is mailed nothing yet', $text($said));
$said = $pays($banked, $stripe, array('card_payment_confirm' => '1'));
check($said[0] && ($said[2][$banked] ?? null) === $both && ($said[2][$with] ?? null) === array('activation_content'), 'and all of it when they come back', $text($said));

section('An order for nothing');
$taker = $address('taker');
$guest($pin, $taker);
$said = $pays($taker, eb_stripe(), array('complete_order' => '1'));
check($said[0] && ($said[2][$taker] ?? null) === $both, 'once it is complete, it mails the same', $text($said));

section('Free orders reach only so many people from one network');
$networks = array('203.0.113.51', '203.0.113.52');
$forget = function () use ($networks) {
	DbConnector::get_instance()->get_db_link()->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'free_order' AND rql_ip_network IN (?, ?)")->execute($networks);
};
$forget();
harness_defer($forget);
$from = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = $networks[0];
$so_far = function (): int { return RequestLogger::attempt_limit_state('free_order', 20, 900)['count']; };
$free = array('complete_order' => '1');
$one = $address('onefree');
$mate = $address('freemate');
$guest($pin, $one, $mate);
$said = $pays($one, eb_stripe(), $free);
check($said[0] && isset($said[2][$one], $said[2][$mate]) && $so_far() === 2, 'an order for a buyer and a friend counts two', $so_far() . ' ' . $text($said));
$signed_in_as = function (): int { return (int)($_SESSION['usr_user_id'] ?? 0); };
$fill($pin, $one);
$said = $pays($one, eb_stripe(), $free);
check($signed_in_as() === (int)User::GetByEmail($one)->key && $said[0] && $so_far() === 3, 'that order signed the guest in as the address they typed: another to it counts again', $so_far() . ' ' . $text($said));
$proven = User::GetByEmail($one);
$proven->set('usr_email_is_verified', true);
$proven->save();
$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$proven->key, 'permission' => 0, 'test_mode' => true, 'send_emails' => false);
$fill($pin, $one);
$said = $pays($one, eb_stripe(), $free);
check($said[0] && $so_far() === 3, 'once the address is proven, one for themselves counts nobody', $so_far() . ' ' . $text($said));
for ($i = 0; $i < 16; $i++) { RequestLogger::log('free_order', 'person'); }
$two = $address('twofree');
$other = $address('otherfree');
$guest($pin, $two, $other);
$said = $pays($two, eb_stripe(), $free);
check(!$said[0] && strpos($said[1], 'for 20 people in 15 minutes') !== false && $said[2] === array(), 'at nineteen, one for two more is refused and says why', $text($said));
check(!User::GetByEmail($two) && !User::GetByEmail($other) && $so_far() === 19, 'it makes no account and counts for nothing');
$guest($pin, $two);
$said = $pays($two, eb_stripe(), $free);
check($said[0] && $so_far() === 20, 'one for a single person is the twentieth', $so_far() . ' ' . $text($said));
$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)User::GetByEmail($one)->key, 'permission' => 0, 'test_mode' => true, 'send_emails' => false);
$fill($pin, $one, $mate);
$said = $pays($one, eb_stripe(), $free);
check(strpos($said[1], '20 people') !== false && $said[2] === array(), 'then a member cannot order for a friend, whose account is already there', $text($said));
$fill($pin, $one);
$said = $pays($one, eb_stripe(), $free);
check($said[0] && $said[1] === '', 'but still for themselves', $text($said));
$typed = $address('typed');
$guest($shirt, $typed);
$said = $pays($typed, eb_stripe(), array());
check($signed_in_as() === (int)User::GetByEmail($typed)->key && $said[2] === array(), 'a charge posted with no card signs in as the address typed, and mails it nothing', $text($said));
$fill($pin, $typed);
$said = $pays($typed, eb_stripe(), $free);
check(!$said[0] && $said[2] === array(), 'a free order after it is refused too: it is still a stranger\'s address', $text($said));
$payer = $address('payer');
$guest($shirt, $payer);
$said = $pays($payer, eb_stripe());
check($said[0] && $so_far() === 20, 'and one that is paid for goes through', $text($said));
$_SERVER['REMOTE_ADDR'] = $networks[1];
$guest($pin, $other);
$said = $pays($other, eb_stripe(), $free);
check($said[0], 'another network is not held up', $text($said));
$guest($pin, 'harness-many-0@example.com');
for ($i = 1; $i < 21; $i++) {
	ShoppingCart::current()->items[] = array_replace(array_values(ShoppingCart::current()->items)[0], array(2 => array('email' => 'harness-many-' . $i . '@example.com')));
}
check(ShoppingCart::current()->free_order_refusal('') !== null && $so_far() === 1, 'nor does one order reach twenty-one at once');
if ($from === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $from; }

section('Somebody known already');
$member = make_user('CamMember' . $run);
$member->set('usr_email_is_verified', true);
$member->save();
$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$member->key, 'permission' => 0, 'test_mode' => true, 'send_emails' => false);
$fill($shirt, $member->get('usr_email'));
$said = $pays($member->get('usr_email'), eb_stripe());
check($said[0] && $said[2] === array($member->get('usr_email') => array('purchase_receipt_default')), 'a member whose address is proven gets the receipt alone', $text($said));
$db = DbConnector::get_instance()->get_db_link();
$older = make_user('CamOlder' . $run);
$older->set('usr_email_is_verified', false);
$older->set('usr_signup_date', '2021-03-04');
$older->save();
$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$older->key, 'permission' => 0, 'test_mode' => true, 'send_emails' => false);
$fill($shirt, $older->get('usr_email'));
$said = $pays($older->get('usr_email'), eb_stripe());
check($said[0] && $said[2] === array($older->get('usr_email') => array('activation_content', 'purchase_receipt_default')), 'one of years ago who never proved theirs gets the link, and is not welcomed as new', $text($said));
$db->prepare("UPDATE act_activation_codes SET act_expires_time = now() - interval '1 day' WHERE act_usr_user_id = ?")->execute(array(User::GetByEmail($buyer)->key));
$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)User::GetByEmail($buyer)->key, 'permission' => 0, 'test_mode' => true, 'send_emails' => false);
$fill($shirt, $buyer);
$said = $pays($buyer, eb_stripe());
check($said[0] && $said[2] === array($buyer => array('activation_content', 'purchase_receipt_default')), 'one whose link ended unused gets another, and no second welcome', $text($said));

$_SESSION = array();
harness_finish();
