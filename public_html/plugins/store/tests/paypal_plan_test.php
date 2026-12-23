<?php
/** @joinery-test
 * name: paypal_plan
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The PayPal plan a subscription is billed on (B604).
 *
 * PayPal bills by a plan, and a plan is found again by its name. The name
 * says everything that makes the plan what it is (product, amount, currency,
 * how often, free trial), so a changed price never bills on an old plan. The
 * free trial a product promises is in the plan: PayPal charges nothing until
 * it is over. A plan made once is found again however many PayPal lists before
 * it, unless it was switched off there.
 *
 * PaypalHelper runs as written; what it asks PayPal is answered here. Nothing
 * reaches PayPal.
 *
 * Run: php plugins/store/tests/paypal_plan_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/**
 * PayPal: keeps the plans it is asked to make, and lists them as it does (seen
 * in its sandbox): the oldest first, whatever their status, ten to a page
 * unless asked, a page size over twenty refused, a link to the next page while
 * there is one.
 */
class PpFakePaypal extends PaypalHelper {
	public $plans = array();
	public $products = array();
	public $answers = true;
	public $refuses = false;
	public function __construct() {}
	protected function get(string $path): array {
		if (!$this->answers) { return array(0, '', 'timed out'); }
		parse_str((string)parse_url($path, PHP_URL_QUERY), $asked);
		$size = (int)($asked['page_size'] ?? 10);
		$page = (int)($asked['page'] ?? 1);
		if ($size > 20) { return array(400, '{"name":"INVALID_REQUEST"}', ''); }
		$what = parse_url($path, PHP_URL_PATH) === '/v1/billing/plans' ? 'plans' : 'products';
		$all = array_values(array_filter($this->$what, function ($row) use ($asked) { return !isset($asked['product_id']) || $row['product_id'] === $asked['product_id']; }));
		$links = array(array('rel' => 'self', 'href' => $path));
		if ($page * $size < count($all)) { $links[] = array('rel' => 'next', 'href' => $path); }
		return array(200, json_encode(array($what => array_slice($all, ($page - 1) * $size, $size), 'links' => $links)), '');
	}
	public function createProduct($product) {
		if ($this->refuses) { return array('name' => 'INVALID_REQUEST', 'message' => 'not made'); }
		return $this->products[] = array('id' => 'PROD-' . (count($this->products) + 1), 'name' => $product->get('pro_name'));
	}
	public function createPlan($paypal_product_id, $product_version, $amount) {
		if ($this->refuses) { return array('name' => 'UNPROCESSABLE_ENTITY', 'message' => 'not made', 'details' => array(array('issue' => 'PLAN_STATUS_INVALID'))); }
		$plan = array('id' => 'P-' . (count($this->plans) + 1), 'status' => 'ACTIVE') + $this->plan_body($paypal_product_id, $product_version, $amount);
		$this->plans[] = $plan;
		return $plan;
	}
}

$admin = make_user('PpAdmin', 10);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;

$product_named = function (string $name): Product {
	$product = new Product(NULL);
	$product->set('pro_name', $name);
	$product->set('pro_link', 'pp-' . substr(md5(uniqid('', true)), 0, 12));
	$product->set('pro_is_active', false);
	$product->save();
	$product->load();
	harness_register_row('pro_products', 'pro_product_id', $product->key);
	return $product;
};
$version_of = function (Product $product, string $type, ?int $trial = null): ProductVersion {
	$version = new ProductVersion(NULL);
	foreach (array('prv_pro_product_id' => $product->key, 'prv_version_name' => 'PP', 'prv_version_price' => '9.99', 'prv_price_type' => $type,
		'prv_trial_period_days' => $trial, 'prv_status' => 1) as $k => $v) { $version->set($k, $v); }
	$version->save();
	$version->load();
	harness_register_row('prv_product_versions', 'prv_product_version_id', $version->key);
	return $version;
};
$name = harness_fixture_name('Paper');
$product = $product_named($name);
$monthly = $version_of($product, 'month');
$paypal = new PpFakePaypal();
/** The plan a buyer of $version at $price, less $discount, is billed on. */
$plan_for = function (ProductVersion $version, float $price = 9.99, float $discount = 0.0, ?Product $of = null) use ($paypal, $product): array {
	$cart = (object)array('items' => array(array(1, $of ?? $product, array(), $price, $discount, $version)));
	$id = $paypal->plan_for_cart($cart);
	return current(array_filter($paypal->plans, function ($p) use ($id) { return $p['id'] === $id; }));
};

section('One plan for one set of terms');
$first = $plan_for($monthly, 29.98, 19.99);   // 9.990000000000002 to PHP; PayPal takes whole cents
$regular = $first['billing_cycles'][0];
check(count($first['billing_cycles']) === 1 && $regular['tenure_type'] === 'REGULAR' && $regular['total_cycles'] === 0
	&& $regular['frequency'] === array('interval_unit' => 'MONTH', 'interval_count' => 1)
	&& $regular['pricing_scheme'] === array('fixed_price' => array('value' => 9.99, 'currency_code' => 'USD')),
	'a monthly plan charges its price each month, without an end', json_encode($first['billing_cycles']));
check($plan_for($monthly)['id'] === $first['id'] && count($paypal->plans) === 1, 'the next buyer at that amount is billed on the same plan, with a coupon or without', json_encode(array_column($paypal->plans, 'name')));
$yearly = $plan_for($version_of($product, 'year'));
check($yearly['id'] !== $first['id'] && $yearly['billing_cycles'][0]['frequency']['interval_unit'] === 'YEAR',
	'the same amount charged once a year is another plan', json_encode($yearly));
$paypal->currency = 'EUR';
$euros = $plan_for($monthly);
check($euros['id'] !== $first['id'] && $euros['billing_cycles'][0]['pricing_scheme']['fixed_price']['currency_code'] === 'EUR',
	'and so is the same amount in another currency', json_encode($euros));
$paypal->currency = 'USD';

section('A free trial');
$trial = $plan_for($version_of($product, 'month', 14));
check($trial['id'] !== $first['id'], 'is another plan than the one without', $trial['name']);
check(count($trial['billing_cycles']) === 2 && $trial['billing_cycles'][0] === array('frequency' => array('interval_unit' => 'DAY', 'interval_count' => 14),
	'tenure_type' => 'TRIAL', 'sequence' => 1, 'total_cycles' => 1), 'PayPal charges nothing for its 14 days', json_encode($trial['billing_cycles']));
check($trial['billing_cycles'][1] === array('sequence' => 2) + $regular || $trial['billing_cycles'][1] == array_merge($regular, array('sequence' => 2)),
	'and its price from then on', json_encode($trial['billing_cycles'][1]));
check($plan_for($version_of($product, 'month', 7))['id'] !== $trial['id'], 'a shorter trial is another plan again');
$long = $plan_for($version_of($product, 'year', 400));
check($long['billing_cycles'][0]['frequency']['interval_count'] === 1 && $long['billing_cycles'][0]['total_cycles'] === 400,
	'one longer than PayPal lets a cycle be is counted in days', json_encode($long['billing_cycles'][0]));

section('A site with a long history at PayPal');
$paypal->plans = $paypal->products = array();
for ($i = 1; $i <= 45; $i++) { $paypal->products[] = array('id' => 'OLD-' . $i, 'name' => 'Older ' . $i); }
$first = $plan_for($monthly);
$mine = $first['product_id'];
check($plan_for($monthly)['id'] === $first['id'] && count($paypal->products) === 46, 'its product is found again behind 45 older ones', (string)count($paypal->products));
$paypal->plans = array();
for ($i = 1; $i <= 45; $i++) { $paypal->plans[] = array('id' => 'OLD-' . $i, 'name' => 'Older ' . $i, 'status' => 'ACTIVE', 'product_id' => $mine); }
$ids = array();
for ($i = 0; $i < 4; $i++) { $ids[] = $plan_for($monthly)['id']; }
check(count(array_unique($ids)) === 1 && count($paypal->plans) === 46, 'and its plan behind 45 older ones: four presses of the button, one plan', implode(' ', $ids));
$paypal->plans[45]['status'] = 'INACTIVE';
$again = $plan_for($monthly);
check($again['id'] !== $ids[0] && $plan_for($monthly)['id'] === $again['id'], 'a plan switched off at PayPal is passed over, for one new one', $again['id']);
$paypal->answers = false;
$had = count($paypal->plans);
$said = '';
try { $plan_for($monthly); } catch (PaypalHelperException $e) { $said = $e->getMessage(); }
check($said !== '' && count($paypal->plans) === $had && count($paypal->products) === 46, 'a list that cannot be read makes nothing', $said);
$paypal->answers = true;

section('PayPal refuses to make it');
$paypal->refuses = true;
$told = array();
foreach (array('plan' => $product, 'product' => $product_named(harness_fixture_name('Refused'))) as $what => $of) {
	try { $plan_for($version_of($of, 'year', 21), 9.99, 0.0, $of); } catch (PaypalHelperException $e) { $told[$what] = $e->getMessage(); }
}
check(strpos($told['plan'] ?? '', 'made no plan: UNPROCESSABLE_ENTITY PLAN_STATUS_INVALID') !== false && strpos($told['product'] ?? '', 'made no product') !== false,
	'is not taken for a plan: a payment would be recorded with none', json_encode($told));
$paypal->refuses = false;

section('A long product name');
$wordy = $product_named(str_repeat('é', 126));
$a = $plan_for($version_of($wordy, 'month'), 9.99, 0.0, $wordy);
$b = $plan_for($version_of($wordy, 'month', 30), 9.99, 0.0, $wordy);
check(mb_strlen($a['name']) === 127 && mb_strlen($b['name']) === 127 && $a['id'] !== $b['id'], 'is cut to what PayPal takes; the terms are not', $b['name']);

harness_finish();
