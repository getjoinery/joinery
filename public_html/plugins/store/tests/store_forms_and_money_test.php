<?php
/** @joinery-test
 * name: store_forms_and_money
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/CurrencyHelper.php, public_html/plugins/store/**, public_html/plugins/event_manager/**, public_html/plugins/dns_filtering/**, public_html/plugins/store/admin/admin_store_product_mapping_edit.php, public_html/plugins/store/admin/logic/admin_store_product_mapping_edit_logic.php, public_html/plugins/store/admin/admin_coupon_code_edit.php, public_html/plugins/store/admin/admin_ownerships.php, public_html/plugins/store/admin/admin_stripe_orders.php, public_html/plugins/store/admin/logic/admin_settings_payments_logic.php, public_html/plugins/store/views/cart.php, public_html/plugins/store/views/profile/subscriptions.php, public_html/plugins/store/views/profile/orders.php, public_html/plugins/store/includes/requirements/QuestionRequirement.php, public_html/plugins/store/logic/product_logic.php]
 */
/**
 * What the store's forms keep when nothing in them is changed, what a cart line
 * holds of the buyer's answers, and the money its pages print.
 *
 *  - **An app-store mapping's plan is always in its list**, sold or not: left
 *    out, the first plan is saved in its place and renewals move subscribers.
 *  - **A coupon's affiliate and the Ownership filter's owner** are the ones
 *    their forms open with.
 *  - **Editing a cart line shows the buyer's own answers**; the cart and the
 *    order show the readable ones.
 *  - **A line is edited only through its own product's page**, whose questions it
 *    answers.
 *  - **A donation typed while editing a line** is added once.
 *  - **Money is in the site's currency**, a Stripe charge in its own.
 *  - **Payment Settings keeps a refused save's reasons** on its own page.
 *  - **The Subscriptions page offers a new one** only to a member with none.
 *  - **An order that is gone has no lines**, to list or to delete.
 *
 * Stripe is a stand-in; no payment provider is asked anything.
 *
 * Run: php plugins/store/tests/store_forms_and_money_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/tree_walk.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_test_mode();

$run = bin2hex(random_bytes(4));
foreach (array('products_active' => '1', 'subscriptions_active' => '1', 'coupons_active' => '1', 'checkout_type' => 'none',
	'use_paypal_checkout' => '0', 'cart_intermediate_page' => '0', 'email_validation_mx_check' => '0', 'site_currency' => 'eur') as $name => $value) {
	harness_set_setting_mem($name, $value);
}
EmailSender::$capture = function () { return true; };
harness_defer(function () { EmailSender::$capture = null; });

$admin = make_user('SfmAdmin' . $run, 10);
$buyer = make_user('SfmBuyer' . $run);
$as = function ($user, int $level) {
	$_SESSION['loggedin'] = 1;
	$_SESSION['usr_user_id'] = (int)$user->key;
	$_SESSION['permission'] = $level;
	$_SESSION['test_mode'] = true;
	$_SESSION['send_emails'] = false;
};
$as($admin, 10);

/** A row of $class, saved and removed at the end. */
$row = function (string $class, array $fields) {
	$r = new $class(NULL);
	foreach ($fields as $k => $v) { $r->set($k, $v); }
	$r->save();
	$r->load();
	harness_register_row($class::$tablename, $class::$pkey_column, $r->key);
	return $r;
};
$product = function (string $name, array $fields = array()) use ($row, $run): Product {
	return $row('Product', $fields + array('pro_name' => 'SFM ' . $name . ' ' . $run, 'pro_link' => 'sfm-' . $name . '-' . $run, 'pro_is_active' => true));
};
$version = function (Product $p, string $type, string $price = '10.00', int $status = 1) use ($row): ProductVersion {
	return $row('ProductVersion', array('prv_pro_product_id' => $p->key, 'prv_version_name' => 'SFM ' . $type, 'prv_version_price' => $price,
		'prv_status' => $status, 'prv_price_type' => $type));
};
/** A page as it is drawn for a GET. */
$page = function (string $path, array $get = array()) {
	$was = array($_GET, $_REQUEST, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null);
	$_GET = $get;
	$_REQUEST = $get;
	$_SERVER['REQUEST_URI'] = '/' . substr($path, 0, -4);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	ob_start();
	try { (function () use ($path) { $is_valid_page = true; $params = array(); require(PathHelper::getIncludePath($path)); })(); }
	finally {
		$html = (string)ob_get_clean();
		list($_GET, $_REQUEST, $uri, $method) = $was;
		if ($uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $uri; }
		if ($method === null) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD'] = $method; }
	}
	return $html;
};
/** The value a select opens with in $html, or null when no option is marked. */
$chosen = function (string $html, string $field) {
	if (!preg_match('~<select[^>]*name="' . preg_quote($field, '~') . '".*?</select>~s', $html, $select)) { return 'no such field'; }
	return preg_match('~<option value="([^"]*)"[^>]*\bselected\b~', $select[0], $m) ? html_entity_decode($m[1]) : null;
};

// ---------------------------------------------------------------------------
section('An app-store mapping keeps the plan it sells');

$tier = new SubscriptionTier(NULL);
foreach (array('sbt_name' => 'sfm_' . $run, 'sbt_display_name' => 'SFM tier', 'sbt_tier_level' => 9200, 'sbt_is_active' => true) as $k => $v) { $tier->set($k, $v); }
$tier->save();
$tier->load();
// The tier makes its own group. It goes after the tier, so it is registered first.
if ($tier->get('sbt_grp_group_id')) { harness_register_row('grp_groups', 'grp_group_id', $tier->get('sbt_grp_group_id')); }
harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', $tier->key);
$tiered = array('pro_sbt_subscription_tier_id' => $tier->key);
$off = $product('off', array('pro_is_active' => false) + $tiered);
$retired = $product('retired', $tiered);
$retired_old = $version($retired, 'month', '5.00', 0);
$version($retired, 'year', '50.00');
$grown = $product('grown', $tiered);
$version($grown, 'month');
$plain = $product('plain', $tiered);
$mapping_logic = array('plugins/store/admin/logic/admin_store_product_mapping_edit_logic.php', 'admin_store_product_mapping_edit_logic');
foreach (array(
	'a product no longer sold'                  => array($off, null, '(not active)'),
	'a billing period no longer sold'           => array($retired, $retired_old, '(not active)'),
	'a product that has gained billing periods' => array($grown, null, '(no billing period chosen)'),
	'one still sold'                            => array($plain, null, 'SFM tier tier'),
) as $what => $case) {
	list($p, $v, $label) = $case;
	$mapping = $row('MobileStoreProduct', array('msp_store' => 'app_store', 'msp_store_product_id' => 'sfm.' . $p->key . '.' . $run,
		'msp_pro_product_id' => $p->key, 'msp_prv_product_version_id' => $v ? $v->key : null, 'msp_is_active' => true));
	$sold = $v ? 'V:' . $p->key . ':' . $v->key : 'P:' . $p->key;
	$shown = harness_call_logic($mapping_logic[0], $mapping_logic[1], array('msp_mobile_store_product_id' => (string)$mapping->key), 'GET')->data;
	$offered = (string)($shown['plan_options'][$sold] ?? '');
	check($shown['plan_value'] === $sold && $offered !== '' && substr($offered, -strlen($label)) === $label, "$what is in the list, chosen", $shown['plan_value'] . ' ' . $offered);
	// The first option is what a browser sends for a select that holds no chosen one.
	$sent = $offered !== '' ? $sold : (string)array_key_first($shown['plan_options']);
	harness_call_logic($mapping_logic[0], $mapping_logic[1], array('edit_primary_key_value' => (string)$mapping->key, 'msp_store' => 'app_store',
		'msp_store_product_id' => $mapping->get('msp_store_product_id'), 'msp_is_active' => '1', 'plan' => $sent));
	$now = new MobileStoreProduct((int)$mapping->key, TRUE);
	check((int)$now->get('msp_pro_product_id') === (int)$p->key && (int)$now->get('msp_prv_product_version_id') === ($v ? (int)$v->key : 0),
		'and saving the form as it opened keeps it', $now->get('msp_pro_product_id') . '/' . $now->get('msp_prv_product_version_id'));
}
$html = $page('plugins/store/admin/admin_store_product_mapping_edit.php', array('msp_mobile_store_product_id' => (string)$mapping->key));
check($chosen($html, 'plan') === 'P:' . $plain->key, 'the form opens with it', (string)$chosen($html, 'plan'));

// ---------------------------------------------------------------------------
section('A person chosen in a form is still chosen when it opens');

$coupon = $row('CouponCode', array('ccd_code' => 'sfm' . $run, 'ccd_is_active' => true, 'ccd_max_num_uses' => 0, 'ccd_is_stackable' => false,
	'ccd_applies_to' => 0, 'ccd_percent_discount' => 10, 'ccd_usr_user_id_affiliate' => $buyer->key));
$html = $page('plugins/store/admin/admin_coupon_code_edit.php', array('ccd_coupon_code_id' => (string)$coupon->key));
check($chosen($html, 'ccd_usr_user_id_affiliate') === (string)$buyer->key, 'a coupon\'s affiliate', (string)$chosen($html, 'ccd_usr_user_id_affiliate'));
$html = $page('plugins/store/admin/admin_ownerships.php', array('u' => (string)$buyer->key));
check($chosen($html, 'u') === (string)$buyer->key, 'the owner the Ownership list is filtered to', (string)$chosen($html, 'u'));

// ---------------------------------------------------------------------------
section('A cart line keeps the buyer\'s own answers');

$as($buyer, 0);
$shirt = $product('shirt');
$shirt_version = $version($shirt, 'single');
$questions = array();
foreach (array(
	'colour' => array(Question::TYPE_DROPDOWN, array('r' => 'Red', 'b' => 'Blue')),
	'days'   => array(Question::TYPE_CHECKBOX_LIST, array('fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday')),
	'agree'  => array(Question::TYPE_CONFIRMATION, array()),
) as $name => $spec) {
	$questions[$name] = $q = $row('Question', array('qst_question' => 'SFM ' . $name, 'qst_type' => $spec[0]));
	foreach ($spec[1] as $value => $label) {
		$row('QuestionOption', array('qop_qst_question_id' => $q->key, 'qop_question_option_label' => $label, 'qop_question_option_value' => $value));
	}
	$row('ProductRequirementInstance', array('pri_pro_product_id' => $shirt->key, 'pri_class_name' => 'QuestionRequirement', 'pri_config' => json_encode(array('question_id' => (int)$q->key))));
}
$field = function (string $name) use ($questions): string { return 'question_' . $questions[$name]->key; };
$post = array('product_id' => (string)$shirt->key, 'product_version' => (string)$shirt_version->key, 'cart' => '1', $field('colour') => 'b', $field('days') => array('fri', 'sun'), $field('agree') => '1');
$product_page = function (array $post) {
	try { return harness_call_logic('plugins/store/logic/product_logic.php', 'product_logic', $post); }
	catch (Throwable $e) { return LogicResult::error(get_class($e) . ': ' . $e->getMessage()); }
};
ShoppingCart::current()->clear_cart();
$said = $product_page($post);
$line = ShoppingCart::current()->get_item(0);
check($line !== null && ($line[2][$field('colour')]['answer'] ?? '') === 'Blue(b)' && ($line[2][$field('days')]['answer'] ?? '') === 'Friday(fri), Sunday(sun)',
	'the line holds the readable answers', (string)$said->error . json_encode($line[2] ?? null));
/** The product form as it opens for editing a line that holds $data. */
$edit_form = function (array $data) use ($shirt): string {
	ob_start();
	(new Product((int)$shirt->key, TRUE))->output_product_form(new FormWriterV2HTML5('product_form'), null, null, null, $data);
	return (string)ob_get_clean();
};
$html = $edit_form((array)$line[2]);
$ticked = preg_match_all('~<input[^>]*name="' . $field('days') . '\[\]"[^>]*\bchecked~', $html);
check($chosen($html, $field('colour')) === 'b', 'editing it, the choice made is chosen', (string)$chosen($html, $field('colour')));
check($ticked === 2, 'the boxes ticked are ticked', (string)$ticked);
check(preg_match('~<input[^>]*name="' . $field('agree') . '"[^>]*\bchecked~', $html) === 1, 'and the box agreed to is ticked');
$older = (array)$line[2];
foreach ($questions as $name => $q) { unset($older[$field($name)]['raw']); }
$html = $edit_form($older);
check(strpos($html, 'name="' . $field('colour') . '"') !== false && $chosen($html, $field('colour')) !== 'b', 'a line that holds only the readable answer opens with nothing chosen', (string)$chosen($html, $field('colour')));

$html = $page('plugins/store/views/cart.php');
check(strpos($html, '>Blue(b)<') !== false && strpos($html, '>Friday(fri), Sunday(sun)<') !== false && strpos($html, '>Yes<') !== false, 'the cart shows the readable answers');
$order = $row('Order', array('ord_usr_user_id' => $buyer->key, 'ord_status' => Order::STATUS_PAID, 'ord_total_cost' => '1234.50'));
$bought = $row('OrderItem', array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $buyer->key, 'odi_pro_product_id' => $shirt->key, 'odi_price' => 10,
	'odi_status' => OrderItem::STATUS_PAID, 'odi_product_info' => base64_encode(serialize($line[2]))));
check($bought->buyer_notes() === array('SFM colour: Blue(b)', 'SFM days: Friday(fri), Sunday(sun)', 'SFM agree: Yes'), 'so do the order lists', json_encode($bought->buyer_notes()));
$bought->save_cart_data(array_intersect_key($line[2], array_flip(array($field('colour'), $field('days')))));
$kept = array();
foreach (new MultiOrderItemRequirement(array('order_item_id' => $bought->key), array('oir_order_item_requirement_id' => 'ASC')) as $r) {
	$kept[] = $r->get('oir_answer');
	harness_register_row(OrderItemRequirement::$tablename, OrderItemRequirement::$pkey_column, $r->key);
}
check($kept === array('Blue(b)', 'Friday(fri), Sunday(sun)'), 'and the order\'s own record of them', json_encode($kept));
$typed = $row('OrderItemRequirement', array('oir_odi_order_item_id' => $bought->key, 'oir_qst_question_id' => $questions['colour']->key, 'oir_label' => 'SFM colour', 'oir_answer' => "before\0after"));
check($typed->get('oir_answer') === 'beforeafter', 'an answer with a NUL in it is kept whole, less the NUL', json_encode($typed->get('oir_answer')));

$survey = new SurveyRequirement(array('survey_id' => 0));
$asked = new ReflectionProperty('SurveyRequirement', 'survey_questions');
$asked->setValue($survey, array($questions['days']));
check($survey->validate((array)$line[2], $shirt) === array(), 'a survey asking the same question reads it as given', json_encode($survey->validate((array)$line[2], $shirt)));
list($also) = $survey->process((array)$line[2], $shirt, null, null);
check(!isset($also[$field('days')]) && ($also['survey_q_' . $questions['days']->key]['answer'] ?? '') === 'Friday(fri), Sunday(sun)',
	'and leaves the line\'s own record of it as it is', json_encode($also));

// ---------------------------------------------------------------------------
section('A line is edited only through its own product\'s page');

$mug = $product('mug');
$mug_version = $version($mug, 'single', '4.00');
$held = function (): array {
	$lines = array();
	foreach (ShoppingCart::current()->items as $i) { $lines[] = array((int)$i[1]->key, $i[2]); }
	return $lines;
};
$opened = function (Product $p): array {
	return harness_call_logic('plugins/store/logic/product_logic.php', 'product_logic', array('product_id' => (string)$p->key, 'edit_item' => '0'), 'GET')->data;
};
ShoppingCart::current()->clear_cart();
$product_page($post);
$agreed = ShoppingCart::current()->get_item(0)[2];
check(($agreed[$field('agree')] ?? null) !== null && $opened($shirt)['prefill_data'] === $agreed, 'the line\'s own page opens with its answers', json_encode($agreed));
$shown = $opened($mug);
check(!isset($shown['prefill_data']) && !isset($shown['edit_item_index']), 'another product\'s page opens as it is, not as an edit of that line', json_encode($shown['prefill_data'] ?? null));

$mug_post = array('product_id' => (string)$mug->key, 'cart' => '1', 'edit_item_index' => '0');
$said = $product_page($mug_post + array('product_version' => (string)$shirt_version->key));
check(($held()[0] ?? null) === array((int)$shirt->key, $agreed), 'nor does posting that page change the line: what was agreed to stands', $said->error . json_encode($held()[0] ?? null));
ShoppingCart::current()->clear_cart();
$product_page($post);
$said = $product_page($mug_post + array('product_version' => (string)$mug_version->key));
$lines = $held();
check(count($lines) === 2 && $lines[0] === array((int)$shirt->key, $agreed) && $lines[1][0] === (int)$mug->key,
	'an old tab whose line number is another product\'s by now adds its own product', get_class($said) . $said->error . ($said->data['form_error'] ?? '') . json_encode(array_column($lines, 0)));
$said = $product_page(array($field('agree') => '', $field('colour') => 'r', 'edit_item_index' => '0') + $post);
check($held()[0] === array((int)$shirt->key, $agreed) && ($said->data['edit_item_index'] ?? null) === 0, 'an edit on its own page that leaves the box empty is refused, and the page stays an edit', json_encode($said->data['form_error'] ?? null));
$product_page(array($field('colour') => 'r', 'edit_item_index' => '0') + $post);
check(count($held()) === 2 && ($held()[0][1][$field('colour')]['answer'] ?? '') === 'Red(r)', 'and one that answers is taken', json_encode($held()[0][1]));
ShoppingCart::current()->clear_cart();

// ---------------------------------------------------------------------------
section('The cart shows the phone number and the birth date asked for');

$member = $product('member');
$member_version = $version($member, 'single');
foreach (array('PhoneNumberRequirement', 'DOBRequirement') as $class) {
	$row('ProductRequirementInstance', array('pri_pro_product_id' => $member->key, 'pri_class_name' => $class));
}
$uk = (int)DbConnector::get_instance()->get_db_link()->query("SELECT cco_country_code_id FROM cco_country_codes WHERE cco_code = '44' ORDER BY cco_country_code_id LIMIT 1")->fetchColumn();
ShoppingCart::current()->clear_cart();
$said = $product_page(array('product_id' => (string)$member->key, 'product_version' => (string)$member_version->key, 'cart' => '1',
	'phn_phone_number' => '555 010 7788', 'phn_cco_country_code_id' => (string)$uk, 'dob_month' => '02', 'dob_day' => '9', 'dob_year' => '1984'));
$html = $page('plugins/store/views/cart.php');
check(strpos($html, '>+44 555 010 7788<') !== false, 'the phone number, after the country code chosen for it', (string)$said->error);
check(strpos($html, '>2/9/1984<') !== false, 'the birth date');
$line = ShoppingCart::current()->items[0];
ob_start();
foreach ($member->get_product_requirements() as $requirement) {
	$requirement->render_fields(new FormWriterV2HTML5('phone_and_date'), $member, (array)$line[2]);
}
$form = (string)ob_get_clean();
check(strpos($form, 'value="555 010 7788"') !== false && preg_match('/value="' . $uk . '"\s+selected/', $form) === 1, 'editing the line fills the number and its country in again');
check(substr_count($form, ' selected') === 4 && strpos($form, '<option value="02" selected>') !== false && strpos($form, '<option value="9" selected>') !== false
	&& strpos($form, '<option value="1984" selected>') !== false, 'and the birth date', (string)substr_count($form, ' selected'));
check(PhoneNumberRequirement::readable(array('phn_phone_number' => '+49 170 1234567', 'phn_cco_country_code_id' => $uk)) === '+49 170 1234567',
	'a number typed with its own country code stands as typed');

// ---------------------------------------------------------------------------
section('A donation typed while a line is edited');

$donation = $product('donation');
$version($donation, 'user', '0.00');
harness_set_setting_mem('store_optional_donation_product_id', (string)$donation->key);
$given = function () use ($donation): array {
	$amounts = array();
	foreach (ShoppingCart::current()->items as $i) { if ((int)$i[1]->key === (int)$donation->key) { $amounts[] = (float)$i[3]; } }
	return $amounts;
};
ShoppingCart::current()->clear_cart();
$product_page($post);
$edit = $post + array('edit_item_index' => '0');
$product_page($edit + array('user_price' => ''));
check($given() === array() && count(ShoppingCart::current()->items) === 1, 'left empty, it adds nothing', json_encode($given()));
$said = $product_page($edit + array('user_price' => '15'));
check($given() === array(15.0) && count(ShoppingCart::current()->items) === 2, 'an amount is a donation line, as on a new line', (string)$said->error . json_encode($given()));
$product_page($edit + array('user_price' => '15.00'));
check($given() === array(15.0), 'the same amount again is not a second one', json_encode($given()));
$product_page($edit + array('user_price' => ''));
check($given() === array(15.0), 'and a later edit leaves it in the cart', json_encode($given()));
ShoppingCart::current()->clear_cart();

// ---------------------------------------------------------------------------
section('An amount and its currency');

foreach (array(
	array('25.5', 'usd', '$25.50'), array('1234.5', 'EUR', '&euro;1,234.50'), array(2500, 'jpy', 'JPY 2,500'), array('9', 'gbp', 'GBP 9.00'),
	array(null, '', '$0.00'),
) as $case) {
	check(CurrencyHelper::money($case[0], $case[1]) === $case[2], $case[2], CurrencyHelper::money($case[0], $case[1]));
}
check(CurrencyHelper::money_text('9', 'eur') === '€9.00' && CurrencyHelper::symbol_text('eur') === '€', 'as plain text, with the sign itself', CurrencyHelper::money_text('9', 'eur'));
check(CurrencyHelper::from_minor(2550, 'usd') === 25.5 && CurrencyHelper::from_minor(2550, 'JPY') === 2550.0, 'Stripe\'s 2550 is 25.50 dollars and 2,550 yen');

// ---------------------------------------------------------------------------
section('A site that sells in euro prints no dollars');

$html = $page('plugins/store/views/profile/orders.php');
check(strpos($html, '&euro;1,234.50') !== false && strpos($html, '$1') === false, 'on My Orders');
$html = $page('plugins/store/views/profile/subscriptions.php');
check(strpos($html, '&euro;1,234.50') !== false && strpos($html, '$1') === false, 'on My Subscriptions');
$_SESSION['userid'] = $buyer->key;
ShoppingCart::current()->last_receipt = array(array('pname' => 'SFM', 'name' => 'x', 'price' => 10), array('pname' => 'SFM', 'name' => 'x', 'price' => 5.5));
$html = $page('plugins/store/views/cart_confirm.php');
check(substr_count($html, '&euro;') === 3 && strpos($html, '&euro;15.50') !== false, 'on the receipt', (string)substr_count($html, '&euro;'));
ShoppingCart::current()->last_receipt = null;
$bought->set('odi_is_subscription', true);
check($bought->subscription_price_label() === '€10.00', 'in a subscription\'s price, as text a page may escape', $bought->subscription_price_label());
$facts = StoreUserFacts::recentOrders((int)$buyer->key, 'staff', array());
check(($facts['rows'][0]['detail'] ?? '') === '€1,234.50', 'beside a person\'s name for staff', json_encode($facts));
$history = array();
foreach (harness_call_logic('plugins/store/logic/billing_logic.php', 'billing_logic', array(), 'GET')->data['invoices'] as $i) { $history[] = CurrencyHelper::money($i['amount'], $i['currency']); }
check($history === array('&euro;1,234.50'), 'and in the billing history', json_encode($history));
$as($admin, 10);
$html = (new OrdersPanel())->render($buyer, new AdminPage(), array());
check(strpos($html, '&euro;1,234.50') !== false && strpos($html, '(&euro;10.00)') !== false && strpos($html, '$') === false, 'and on the member\'s admin page');

$dollars = array();
foreach (array('store', 'event_manager', 'dns_filtering') as $plugin) {
	foreach (tree_walk(PathHelper::getIncludePath('plugins/' . $plugin)) as $file) {
		if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/tests/') !== false) { continue; }
		// A sign written before an amount: $<?php echo …, '$' . …, '($%s)'.
		if (preg_match('~\$<\?(?:php|=)|[\'"( ]\$[\'"]\s*\.|\(\$%s~', php_strip_whitespace($file->getPathname()))) { $dollars[] = basename($file->getPathname()); }
	}
}
check($dollars === array(), 'no page of the store, the events or the DNS plugin writes a dollar sign before an amount', implode(', ', $dollars));

// ---------------------------------------------------------------------------
section('The Stripe orders page: each charge in its own currency');

/** Stripe, answering the list of charges, and a member's invoices with the disputes on them. */
class SfmStripe implements \Stripe\HttpClient\ClientInterface {
	public static $disputes_down = false;
	public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1') {
		$path = (string)parse_url($absUrl, PHP_URL_PATH);
		if ($path === '/v1/invoices') {
			$invoices = array();
			foreach (array('plain' => array(0, false), 'part refunded' => array(400, false), 'part lost' => array(400, true), 'all lost' => array(0, true)) as $what => $c) {
				$invoices[] = array('id' => 'in_sfm' . count($invoices), 'object' => 'invoice', 'created' => time() - count($invoices), 'currency' => 'eur', 'status' => 'paid',
					'amount_paid' => 1000, 'invoice_pdf' => null, 'lines' => array('object' => 'list', 'data' => array(array('id' => 'il', 'object' => 'line_item', 'description' => $what))),
					'charge' => array('id' => 'ch_' . str_replace(' ', '_', $what), 'object' => 'charge', 'amount' => 1000, 'amount_refunded' => $c[0], 'disputed' => $c[1]));
			}
			return array(json_encode(array('object' => 'list', 'url' => $path, 'has_more' => false, 'data' => $invoices)), 200, array());
		}
		if ($path === '/v1/disputes') {
			if (self::$disputes_down) { return array(json_encode(array('error' => array('type' => 'api_error', 'message' => 'down'))), 500, array()); }
			$lost = array('ch_part_lost' => 600, 'ch_all_lost' => 1000)[$params['charge'] ?? ''] ?? 0;
			return array(json_encode(array('object' => 'list', 'url' => $path, 'has_more' => false, 'data' => array(
				array('id' => 'dp_sfm', 'object' => 'dispute', 'amount' => $lost, 'status' => 'lost')))), 200, array());
		}
		if (strpos($path, '/v1/charges') !== 0) { return array(json_encode(array('object' => 'list', 'url' => $path, 'has_more' => false, 'data' => array())), 200, array()); }
		$none = array('line1' => '', 'line2' => '', 'city' => '', 'state' => '', 'postal_code' => '', 'country' => '');
		$charges = array();
		foreach (array(array(2550, 'usd', 0), array(1999, 'eur', 500), array(2500, 'jpy', 1000), array(1000, 'usd', 1000)) as $i => $c) {
			$charges[] = array('id' => 'ch_sfm' . $i, 'object' => 'charge', 'paid' => true, 'created' => time(), 'amount' => $c[0], 'currency' => $c[1], 'amount_refunded' => $c[2],
				'description' => 'Charge ' . $i, 'metadata' => array('ord_order_id' => null), 'payment_intent' => null,
				'billing_details' => array('name' => 'Sfm', 'email' => 'sfm@example.test', 'address' => $none));
		}
		return array(json_encode(array('object' => 'list', 'url' => '/v1/charges', 'has_more' => false, 'data' => $charges)), 200, array());
	}
}
\Stripe\ApiRequestor::setHttpClient(new SfmStripe());
harness_defer(function () { \Stripe\ApiRequestor::setHttpClient(null); });
// Stand-in keys, not real ones; the prefix is what the helper reads.
foreach (array('' => 'live', '_test' => 'test') as $end => $side) {
	harness_set_setting_mem('stripe_api_key' . $end, 'pk_' . $side . '_sfm');
	harness_set_setting_mem('stripe_api_pkey' . $end, 'sk_' . $side . '_sfm');
}
$html = $page('plugins/store/admin/admin_stripe_orders.php');
preg_match_all('~<td[^>]*>\s*((?:\$|&euro;|[A-Z]{3} )[^<]*)<~', $html, $m);
$amounts = array_map('trim', $m[1]);
check($amounts === array('$25.50', '&euro;19.99 (&euro;5.00 REFUNDED)', 'JPY 2,500 (JPY 1,000 REFUNDED)', '$10.00 ($10.00 REFUNDED)'), 'cents, a refund and yen', json_encode($amounts));

// ---------------------------------------------------------------------------
section('The billing page: what went back on an invoice');

$row('StripeCustomer', array('stc_usr_user_id' => $buyer->key, 'stc_customer_id' => 'cus_sfm' . $run, 'stc_customer_id_test' => 'cus_sfm' . $run));
$as($buyer, 0);
$states = function (): array {
	return array_column(harness_call_logic('plugins/store/logic/billing_logic.php', 'billing_logic', array(), 'GET')->data['invoices'], 'status', 'description');
};
$got = $states();
check(array_intersect_key($got, array('plain' => 1, 'part refunded' => 1, 'part lost' => 1, 'all lost' => 1))
	=== array('plain' => 'paid', 'part refunded' => 'partly refunded', 'part lost' => 'refunded', 'all lost' => 'refunded'),
	'refunded and lost to a chargeback both count (B598)', json_encode($got));
SfmStripe::$disputes_down = true;
$got = $states();
SfmStripe::$disputes_down = false;
check(!isset($got['plain']) && count($got) > 0, 'when Stripe stops answering half way, the page shows this site\'s own orders, not half a list', json_encode($got));
$as($admin, 10);

// ---------------------------------------------------------------------------
section('Payment Settings: a refused save');

$save = function (array $post) {
	unset($_SESSION['saved_messages']);
	$to = harness_call_logic('plugins/store/admin/logic/admin_settings_payments_logic.php', 'admin_settings_payments_logic', $post)->redirect;
	$told = array();
	foreach (SessionControl::get_instance()->get_messages('/plugins/store/admin/admin_settings_payments') as $m) { $told[] = $m->message; }
	return array($to, implode(' ', $told));
};
list($to, $told) = $save(array('max_subscriptions_per_user' => '0'));
check($to === null && strpos($told, 'Must be 1 or more') !== false, 'is answered by the page itself, which says why', $to . ' ' . $told);
list($to, $told) = $save(array());
check($to === '/admin/admin_settings' && $told === '', 'an accepted one goes to Settings', $to . ' ' . $told);

// ---------------------------------------------------------------------------
section('Start a New Subscription');

$as($buyer, 0);
$recurring = Product::get_by_link('recurring-donation');
if (!$recurring) {
	$recurring = $product('recurring', array('pro_link' => 'recurring-donation'));
	$version($recurring, 'month');
}
if (!$recurring->get('pro_is_active') || !$recurring->get_url()) {
	harness_skip('the recurring donation is on sale here', 'this site has one that is not');
} else {
	$offers = function () use ($page): bool { return strpos($page('plugins/store/views/profile/subscriptions.php'), 'Start a New Subscription') !== false; };
	check($offers(), 'a member with none is offered one');
	$sub = $row('OrderItem', array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $buyer->key, 'odi_pro_product_id' => $shirt->key, 'odi_price' => 10,
		'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => true, 'odi_subscription_status' => 'active'));
	check(!$offers(), 'a member with one is not');
}

// ---------------------------------------------------------------------------
section('An order that is gone has no lines');

$row('OrderItem', array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $buyer->key, 'odi_pro_product_id' => $shirt->key, 'odi_price' => 10));
$lines = function (): int { return (int)DbConnector::get_instance()->get_db_link()->query('SELECT count(*) FROM odi_order_items')->fetchColumn(); };
$stored = $lines();
$gone = new Order(NULL);
check($stored > 0 && count($gone->get_order_items()) === 0, 'it lists nobody else\'s', (string)count($gone->get_order_items()));
// Rolled back: it leaves nothing behind, whatever it reaches.
$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
try {
	$gone->permanent_delete();
	check($lines() === $stored, 'and deleting it deletes nobody else\'s', $lines() . ' of ' . $stored);
} finally {
	$db->rollBack();
}

harness_finish();
