<?php
/** @joinery-test
 * name: optional_donation_pricing
 * tier: db
 * env: dev-only
 * needs: []
 */

/**
 * Optional-donation product identification is setting-driven, never a
 * hardcoded product ID. Regression for the getjoinery cart fatal: the store
 * once keyed the donation branches on product ID 4, so any site whose product
 * 4 was NOT a donation product priced it as an empty string and the cart view
 * crashed in number_format().
 *
 * Section order matters: Globalvars caches non-blank setting values on first
 * read, so all blank-setting checks run before the setting is pointed at the
 * fixture product.
 *
 * @version 1.3 - a refused product, or a refused donation, leaves the cart as it was
 * @version 1.2 - buying the donation product with an amount typed adds one line
 * @version 1.1 - buyer_amount(): malformed amounts are refused, not guessed at
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/product_versions_class.php'));
require_once(PathHelper::getIncludePath('data/settings_class.php'));

section('A buyer-typed amount is a well-formed amount or nothing');
foreach (array('25' => '25.00', '25,5' => '25.50', '$12,34' => '12.34', ' 7 ' => '7.00') as $in => $want) {
	check(Product::buyer_amount($in) === $want, "'$in' reads as $want", var_export(Product::buyer_amount($in), true));
}
foreach (array('1.2.3', '1,234.56', '12.345', 'abc', '') as $bad) {
	check(Product::buyer_amount($bad) === null, "'$bad' is not an amount");
}

const ODP_SETTING = 'store_optional_donation_product_id';

function odp_read_setting_row(): ?Setting {
	$rows = new MultiSetting(array('setting_name' => ODP_SETTING));
	$rows->load();
	foreach ($rows as $row) {
		return $row;
	}
	return null;
}

function odp_write_setting(string $value): void {
	$row = odp_read_setting_row();
	if ($row !== null) {
		$row->set('stg_value', $value);
		$row->save();
		return;
	}
	$setting = new Setting(NULL);
	$setting->set('stg_name', ODP_SETTING);
	$setting->set('stg_value', $value);
	$setting->save();
}

// Snapshot the setting and restore it whatever happens.
$odp_prior_row = odp_read_setting_row();
$odp_prior_value = $odp_prior_row !== null ? (string)$odp_prior_row->get('stg_value') : null;
harness_defer(function () use ($odp_prior_value) {
	if ($odp_prior_value === null) {
		$row = odp_read_setting_row();
		if ($row !== null) {
			$row->permanent_delete();
		}
	} else {
		odp_write_setting($odp_prior_value);
	}
});
odp_write_setting('');

// ---------------------------------------------------------------------------
// Fixture: an ordinary priced product
// ---------------------------------------------------------------------------

$product = new Product(NULL);
$product->set('pro_name', 'ODP fixture product');
$product->set('pro_description', 'optional_donation_pricing fixture');
$product->set('pro_short_description', 'optional_donation_pricing fixture');
$product->set('pro_is_active', 1);
$product->set('pro_link', 'odp-fixture-product-' . substr(md5(uniqid('', true)), 0, 8));
$product->save();
$product->load();
$product_id = (int)$product->key;
harness_defer(function () use ($product_id) {
	try {
		$p = new Product($product_id, TRUE);
		if ($p->key) $p->permanent_delete();
	} catch (\Throwable $e) {
		echo "  WARNING: could not delete product $product_id: " . $e->getMessage() . "\n";
	}
});

$version = new ProductVersion(NULL);
$version->set('prv_pro_product_id', $product_id);
$version->set('prv_version_name', 'ODP fixture version');
$version->set('prv_version_price', '5.00');
$version->set('prv_status', 1);
$version->set('prv_price_type', 'single');
$version->save();
$version->load();

// ---------------------------------------------------------------------------
section('Setting blank: every product prices normally');
// ---------------------------------------------------------------------------

check($product->is_optional_donation() === false,
	'no product is the donation product while the setting is blank');

$price = $product->get_price($version, array());
check(is_numeric($price) && abs((float)$price - 5.00) < 0.001,
	'get_price returns the version price with no checkout data',
	"got '" . var_export($price, true) . "'");

// The original bug: buyer data without a user_price key must not divert an
// ordinary product into the donation branch (which returned '').
$price = $product->get_price($version, array('email' => 'buyer@example.com'));
check(is_numeric($price) && abs((float)$price - 5.00) < 0.001,
	'get_price ignores the donation branch for ordinary checkout data',
	"got '" . var_export($price, true) . "'");

$readable = $product->get_readable_price();
check(is_string($readable) && strpos($readable, '5.00') !== false,
	'get_readable_price shows the version price',
	"got '" . var_export($readable, true) . "'");

// ---------------------------------------------------------------------------
section('Setting pointed at the fixture: donation branches activate');
// ---------------------------------------------------------------------------

odp_write_setting((string)$product_id);

check($product->is_optional_donation() === true,
	'the configured product identifies as the donation product');

$price = $product->get_price($version, array('user_price' => '$12,34'));
check($price === '12.34',
	'get_price uses the sanitized buyer-entered amount',
	"got '" . var_export($price, true) . "'");

$price = $product->get_price($version, array('user_price' => '1.2.3'));
check(is_numeric($price) && abs((float)$price - 5.00) < 0.001,
	'a malformed donation is not guessed into a price: the version price stands',
	"got '" . var_export($price, true) . "'");

$price = $product->get_price($version, array());
check(is_numeric($price) && abs((float)$price - 5.00) < 0.001,
	'without a buyer amount the donation product falls back to its version price',
	"got '" . var_export($price, true) . "'");

check($product->get_readable_price() === false,
	'the donation product displays no fixed price');

$other = new Product(NULL);
$other->set('pro_name', 'ODP other product');
$other->set('pro_description', 'optional_donation_pricing fixture');
$other->set('pro_short_description', 'optional_donation_pricing fixture');
$other->set('pro_is_active', 1);
$other->set('pro_link', 'odp-other-product-' . substr(md5(uniqid('', true)), 0, 8));
$other->save();
$other->load();
$other_id = (int)$other->key;
harness_defer(function () use ($other_id) {
	try {
		$p = new Product($other_id, TRUE);
		if ($p->key) $p->permanent_delete();
	} catch (\Throwable $e) {
		echo "  WARNING: could not delete product $other_id: " . $e->getMessage() . "\n";
	}
});

check($other->is_optional_donation() === false,
	'a different product is unaffected by the configured donation id');

// ---------------------------------------------------------------------------
section('A donation is one line, whichever page it was typed on');
// ---------------------------------------------------------------------------

require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_set_setting_mem('products_active', '1');
harness_set_setting_mem(ODP_SETTING, (string)$product_id);
$other_version = new ProductVersion(NULL);
$other_version->set('prv_pro_product_id', $other_id);
$other_version->set('prv_version_name', 'ODP other version');
$other_version->set('prv_version_price', '8.00');
$other_version->set('prv_status', 1);
$other_version->set('prv_price_type', 'single');
$other_version->save();
$other_version->load();

$cart = ShoppingCart::current();
$bought = function ($id, $version_id, $amount) use ($cart) {
	$cart->clear_cart();
	$result = harness_call_logic('plugins/store/logic/product_logic.php', 'product_logic', array(
		'product_id' => $id, 'product_version' => $version_id, 'user_price' => $amount,
	), 'POST');
	$lines = array();
	foreach ($cart->items as $line) { $lines[] = array((int)$line[1]->key, number_format((float)$line[3], 2, '.', '')); }
	$cart->clear_cart();
	return array((string)$result->error . (string)($result->data['form_error'] ?? ''), $lines);
};
$got = $bought($product_id, $version->key, '30');
check($got === array('', array(array($product_id, '30.00'))), 'the donation product bought with an amount is one line at that amount', json_encode($got));
$got = $bought($product_id, $version->key, '');
check($got === array('', array(array($product_id, '5.00'))), 'and one line at its own price with none', json_encode($got));
$got = $bought($other_id, $other_version->key, '30');
check($got === array('', array(array($product_id, '30.00'), array($other_id, '8.00'))), 'an amount typed beside another product is a line of its own', json_encode($got));
$got = $bought($other_id, $other_version->key, '0.00');
check($got === array('', array(array($other_id, '8.00'))), 'and 0.00 beside it is no donation', json_encode($got));

// ---------------------------------------------------------------------------
section('A refusal leaves the cart as the buyer had it');
// ---------------------------------------------------------------------------

/** A requirement that adds the donation product as its own line: once, or twice when the answer is "two". */
class OdpCompanionRequirement extends AbstractProductRequirement {
	public static $line = array();
	public function extra_cart_lines($form_data, $product) {
		return array_fill(0, ($form_data['odp_note'] ?? '') === 'two' ? 2 : 1, self::$line);
	}
	public function process($post_data, $product, $order_detail, $user) {
		return array(array('odp_note' => (string)($post_data['odp_note'] ?? '')), array());
	}
}

/** Send the product form without emptying the cart; returns array(what was refused, the cart's lines, the lines kept in the session). */
$send = function (array $form) use ($cart, $other_id, $other_version) {
	$result = harness_call_logic('plugins/store/logic/product_logic.php', 'product_logic',
		$form + array('product_id' => $other_id, 'product_version' => $other_version->key), 'POST');
	$lines = array();
	foreach ($cart->items as $line) { $lines[] = array((int)$line[1]->key, number_format((float)$line[3], 2, '.', '')); }
	$kept = array();
	foreach ($_SESSION[ShoppingCart::SESSION_KEY]['items'] ?? array() as $line) { $kept[] = array((int)$line['product_id'], number_format((float)$line['price'], 2, '.', '')); }
	return array((string)$result->error . (string)($result->data['form_error'] ?? ''), $lines, $kept);
};
$cart->clear_cart();
$other->set('pro_max_purchase_count', 1);
$other->save();
$one_of_each = array(array($product_id, '30.00'), array($other_id, '8.00'));
$got = $send(array('user_price' => '30'));
check($got === array('', $one_of_each, $one_of_each), 'the last one left goes in with its donation', json_encode($got));
$held = $_SESSION[ShoppingCart::SESSION_KEY];
foreach (array('a second try', 'a third') as $try) {
	$got = $send(array('user_price' => '30'));
	check(strpos($got[0], 'left, already in your cart') !== false && $got[1] === $one_of_each && $_SESSION[ShoppingCart::SESSION_KEY] === $held,
		"$try is refused, and adds no second donation", json_encode($got));
}
$cart->clear_cart();
$other->set('pro_max_purchase_count', 0);
$other->save();
$product->set('pro_max_cart_count', 1);
$product->save();
$send(array('user_price' => '30'));
$at = array_key_last($cart->items);
$held = $_SESSION[ShoppingCart::SESSION_KEY];
$got = $send(array('user_price' => '40', 'edit_item_index' => $at, 'odp_note' => 'edited'));
check(strpos($got[0], 'more than 1 time') !== false && $got[1] === $one_of_each && $_SESSION[ShoppingCart::SESSION_KEY] === $held
	&& ($cart->items[$at][2]['user_price'] ?? null) === '30', 'an edit whose donation is refused leaves the line as it was', json_encode(array($got, $cart->items[$at][2] ?? null)));

// The donation product may be in the cart once, and a requirement of the other adds it.
AbstractProductRequirement::register('OdpCompanionRequirement', __FILE__);
OdpCompanionRequirement::$line = array('product_id' => $product_id, 'form_data' => array('product_version' => $version->key));
$asks = new ProductRequirementInstance(NULL);
$asks->set('pri_pro_product_id', $other_id);
$asks->set('pri_class_name', 'OdpCompanionRequirement');
$asks->save();
harness_register_row('pri_product_requirement_instances', 'pri_product_requirement_instance_id', $asks->key);
$cart->clear_cart();
$cart->add_item($product, array('product_version' => $version->key));
$held = $_SESSION[ShoppingCart::SESSION_KEY];
$got = $send(array('odp_note' => 'one'));
check(strpos($got[0], 'more than 1 time') !== false && $got[1] === array(array($product_id, '5.00')) && $_SESSION[ShoppingCart::SESSION_KEY] === $held,
	'a product whose companion line is refused does not go in without it', json_encode($got));
$cart->clear_cart();
$got = $send(array('odp_note' => 'one'));
$both = array(array($other_id, '8.00'), array($product_id, '5.00'));
check($got === array('', $both, $both), 'it goes in with the line when there is room', json_encode($got));
$held = $_SESSION[ShoppingCart::SESSION_KEY];
$got = $send(array('odp_note' => 'two', 'edit_item_index' => array_key_first($cart->items)));
check(strpos($got[0], 'more than 1 time') !== false && $got[1] === $both && $_SESSION[ShoppingCart::SESSION_KEY] === $held,
	'an edit whose companion line is refused keeps the old answers, the old lines and their order', json_encode($got));

$cart->clear_cart();
$_SESSION[ShoppingCart::COUPON_PENDING_KEY] = 'ODPWAITING';
$why = '';
try {
	$cart->all_or_nothing(function () use ($cart, $product, $version) {
		$cart->add_item($product, array('product_version' => $version->key, 'user_price' => '5'));
		$cart->coupon_codes[] = 'ODPWAITING';
		unset($_SESSION[ShoppingCart::COUPON_PENDING_KEY]);
		throw new ShoppingCartException('refused');
	});
} catch (ShoppingCartException $e) { $why = $e->getMessage(); }
check($why === 'refused' && !$cart->items && !$cart->coupon_codes && $_SESSION[ShoppingCart::COUPON_PENDING_KEY] === 'ODPWAITING'
	&& !$_SESSION[ShoppingCart::SESSION_KEY]['items'], 'a coupon it used waits again, and the refusal goes on', $why);
unset($_SESSION[ShoppingCart::COUPON_PENDING_KEY]);
$cart->clear_cart();

harness_finish();
