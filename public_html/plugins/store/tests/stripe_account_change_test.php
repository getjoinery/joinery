<?php
/** @joinery-test
 * name: stripe_account_change
 * tier: db
 * env: dev-only
 * needs: []
 */

/**
 * A site given another Stripe account's keys keeps selling.
 *
 * The ids checkout uses (product, price, customer, billing portal) are known
 * only to the account that made them. Covered (StripeAccountIds):
 *   - the first key read records its account and changes nothing;
 *   - a rolled key of the same account changes nothing;
 *   - another account's key sets this mode's ids aside, the other mode's
 *     untouched, and a checkout makes the new account's own, though the
 *     product was loaded before the change;
 *   - the first account's key again brings its ids back;
 *   - rows loaded before ANOTHER request made the exchange are charged with
 *     the ids in use now;
 *   - while Stripe does not say whose key it is nothing is made there, so no
 *     id is filed under the wrong account, and a kept id is still used;
 *   - a key that may not read its account changes nothing;
 *   - ids already kept under the account being set aside do not stop it;
 *   - ids in use with no account on record are set aside when the key's account
 *     knows none of them, and stay when it knows one, or Stripe may not or does
 *     not say; the account that made them has them back when its key comes.
 *
 * Every write is made inside one transaction that is rolled back: the exchange
 * is of every product, version and customer on the site. StripeHelper runs as
 * written on a double of the client; nothing reaches Stripe.
 *
 * Run: php plugins/store/tests/stripe_account_change_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php'); // harness_page_view()
harness_boot();
harness_test_mode();

$run_id = substr(md5(uniqid('sac', true)), 0, 8);

/** A Stripe account: knows only the products it made, as Stripe does. */
class SacAccount {
	public $id, $made = array(), $asked = 0, $refuse = null, $customers = array(), $looks = array(), $refuse_look = null;
	public function __construct($id) { $this->id = $id; }
	/** A look at one id, answered as Stripe does: an id it did not make is missing. */
	public function look($id) {
		$this->looks[] = $id;
		if ($this->refuse_look) throw $this->refuse_look;
		$own = array_merge($this->made, array('cus_' . $this->id, 'bpc_' . $this->id));
		foreach ($this->made as $product) $own[] = 'price_of_' . $product;
		if (!in_array($id, $own, true)) {
			throw \Stripe\Exception\InvalidRequestException::factory('No such object: ' . $id, 404, null, null, null, 'resource_missing');
		}
		return (object)array('id' => $id);
	}
}

class SacService {
	private $calls;
	public function __construct(array $calls) { $this->calls = $calls; }
	public function __call($method, $args) { return call_user_func_array($this->calls[$method], $args); }
}

class SacClient {
	public $accounts, $products, $prices, $customers, $billingPortal;
	public function __construct(SacAccount $a) {
		$this->accounts = new SacService(array('retrieve' => function () use ($a) {
			$a->asked++;
			if ($a->refuse) throw $a->refuse;
			return (object)array('id' => $a->id);
		}));
		$look = function ($id) use ($a) { return $a->look($id); };
		$this->products = new SacService(array('retrieve' => $look, 'create' => function ($p) use ($a) {
			return array('id' => $a->made[] = 'prod_' . $a->id . '_' . count($a->made));
		}));
		$this->prices = new SacService(array(
			'retrieve' => $look,
			'all' => function ($p) use ($a) {
				if (!in_array($p['product'], $a->made, true)) {
					throw new \Stripe\Exception\InvalidRequestException('No such product: ' . $p['product']);
				}
				return new class { public function autoPagingIterator() { return array(); } };
			},
			'create' => function ($p) { return (object)array('id' => 'price_of_' . $p['product']); },
		));
		$this->customers = new SacService(array(
			'retrieve' => $look,
			'all' => function ($p) use ($a) { return array('data' => $a->customers); },
			'create' => function ($p) use ($a) { return array('id' => 'cus_' . $a->id); },
		));
		$this->billingPortal = (object)array('configurations' => new SacService(array(
			'retrieve' => $look,
			'all' => function ($p) { return (object)array('data' => array()); },
			'create' => function ($p) use ($a) { return (object)array('id' => 'bpc_' . $a->id); },
		)));
	}
}

/** StripeHelper as written, in one request, with $account's key $secret. */
class SacStripe extends StripeHelper {
	public function __construct(SacAccount $account, $secret, $test_mode = true) {
		StripeAccountIds::forget();
		$this->test_mode = $test_mode;
		(new ReflectionProperty('StripeHelper', 'stripe'))->setValue($this, new SacClient($account));
		(new ReflectionProperty('StripeHelper', 'api_secret_key'))->setValue($this, $secret);
	}
}

$admin = make_user('SacAdmin' . $run_id, 10);
$buyer = make_user('SacBuyer' . $run_id, 0);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
harness_set_setting_mem('site_currency', 'usd');

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
harness_defer(function () use ($db) {
	if ($db->inTransaction()) $db->rollBack();
	foreach (array('live', 'test') as $mode) {
		Globalvars::get_instance()->forget_setting('store_stripe_portal_configuration_' . $mode);
	}
});
Setting::put('store_stripe_account_test', '');
Setting::put('store_stripe_portal_configuration_test', '');

$product = new Product(NULL);
$product->set('pro_name', 'SAC Hosting ' . $run_id);
$product->set('pro_link', 'sac-hosting-' . $run_id);
$product->set('pro_is_active', TRUE);
$product->set('pro_stripe_product_id', 'prod_live_kept');
$product->prepare();
$product->save();
$product_id = (int)$product->key;
$version = new ProductVersion(NULL);
$version->set('prv_pro_product_id', $product_id);
$version->set('prv_version_name', 'Hosting');
$version->set('prv_version_price', '12.99');
$version->set('prv_price_type', 'month');
$version->set('prv_status', 1);
$version->save();
$version_id = (int)$version->key;

$ids = function () use ($product_id, $version_id, $buyer) {
	return array(
		(string)(new Product($product_id, TRUE))->get('pro_stripe_product_id_test'),
		(string)(new ProductVersion($version_id, TRUE))->get('prv_stripe_price_id_test'),
		(string)StripeCustomer::GetForUser($buyer->key)->get('stc_customer_id_test'),
		trim((string)Globalvars::get_instance()->get_setting('store_stripe_portal_configuration_test', false, true)),
	);
};
$recorded = function () use ($db) {
	return strtok((string)$db->query("SELECT stg_value FROM stg_settings WHERE stg_name = 'store_stripe_account_test'")->fetchColumn(), ' ');
};
$checkout = function (StripeHelper $stripe) use ($version_id, $buyer) {
	$stripe->get_or_create_price(new ProductVersion($version_id, TRUE));
	$stripe->get_or_create_stripe_customer($buyer);
	$stripe->portal_configuration_id();
};

$one = new SacAccount('acct_one' . $run_id);
$two = new SacAccount('acct_two' . $run_id);

section('The first key');
$checkout(new SacStripe($one, 'sk_test_one'));
$ones = $ids();
check($ones === array('prod_' . $one->id . '_0', 'price_of_prod_' . $one->id . '_0', 'cus_' . $one->id, 'bpc_' . $one->id),
	'a checkout stores the first account\'s ids', json_encode($ones));
check($recorded() === $one->id, 'and the account they belong to', $recorded());
check($one->asked === 1, 'Stripe was asked once whose key it is', (string)$one->asked);
$checkout(new SacStripe($one, 'sk_test_one'));
check($one->asked === 1, 'and not again for the same key', (string)$one->asked);

section('A rolled key of the same account');
$checkout(new SacStripe($one, 'sk_test_one_rolled'));
check($one->asked === 2 && $ids() === $ones, 'it is asked about once, and every id stays', json_encode($ids()));

section('Another account\'s key');
$loaded_before = new ProductVersion($version_id, TRUE);
$product_before = new Product($product_id, TRUE);
$stripe = new SacStripe($two, 'sk_test_two');
$error = '';
try {
	$minted = $stripe->ensure_stripe_product($product_before);
	$product_before->save();
	$stripe->get_or_create_price($loaded_before);
	$stripe->get_or_create_stripe_customer($buyer);
	$stripe->portal_configuration_id();
} catch (\Throwable $e) { $error = get_class($e) . ': ' . $e->getMessage(); }
check($error === '', 'the checkout goes through, on rows loaded before the change', $error);
$twos = $ids();
check($twos === array('prod_' . $two->id . '_0', 'price_of_prod_' . $two->id . '_0', 'cus_' . $two->id, 'bpc_' . $two->id),
	'with ids the second account made', json_encode($twos));
check($recorded() === $two->id, 'and the second account recorded', $recorded());
check((string)(new Product($product_id, TRUE))->get('pro_stripe_product_id') === 'prod_live_kept', 'the live mode\'s id is untouched');
$kept = new MultiStripeKeptId(array('ski_account_id' => $one->id, 'ski_row_key' => $product_id, 'ski_kind' => 'product'));
check(count($kept) === 1, 'the first account\'s product id is set aside under it', (string)count($kept));

section('Back to the first account');
$stripe = new SacStripe($one, 'sk_test_one');
$stripe->settle_account();
check($ids() === $ones, 'its own ids are in use again', json_encode($ids()));
$checkout($stripe);
check(count($one->made) === 1 && $ids() === $ones, 'and a checkout makes nothing new there', count($one->made) . ' products');
check(count(new MultiStripeKeptId(array('ski_account_id' => $one->id))) === 0
	&& count(new MultiStripeKeptId(array('ski_account_id' => $two->id, 'ski_row_key' => $product_id, 'ski_kind' => 'product'))) === 1,
	'the second account\'s are the ones set aside');

section('Exchanged by another request');
$version_before = new ProductVersion($version_id, TRUE);
$product_before = new Product($product_id, TRUE);
$other_request = new SacStripe($two, 'sk_test_two');
$other_request->settle_account();
$stripe = new SacStripe($two, 'sk_test_two');
check($stripe->ensure_stripe_product($product_before) === $twos[0], 'a product loaded before it is charged with the id in use now',
	(string)$product_before->get('pro_stripe_product_id_test'));
check(!in_array('pro_stripe_product_id_test', $product_before->changed_columns(), true), 'and is not marked changed by the look');
$error = '';
try { $stripe->get_or_create_price($version_before); } catch (\Throwable $e) { $error = $e->getMessage(); }
check($error === '' && $ids()[1] === $twos[1], 'and a version too', $error . ' ' . $ids()[1]);

section('Stripe does not say whose key it is');
$one->refuse = new \Stripe\Exception\ApiConnectionException('unreachable');
$fresh = new Product(NULL);
$fresh->set('pro_name', 'SAC New ' . $run_id);
$fresh->set('pro_link', 'sac-new-' . $run_id);
$fresh->set('pro_is_active', TRUE);
$fresh->prepare();
$fresh->save();
$stripe = new SacStripe($one, 'sk_test_one');
$made = count($one->made); $asked = $one->asked; $error = '';
try { $stripe->ensure_stripe_product($fresh); } catch (SystemDisplayablePermanentError $e) { $error = $e->getMessage(); }
check(strpos($error, 'unreachable') !== false && count($one->made) === $made && (string)$fresh->get('pro_stripe_product_id_test') === '',
	'a product with no id is refused one, with Stripe\'s reason', $error);
$error = '';
try { $stripe->create_customer_at_stripe($admin, 'id'); } catch (\Stripe\Exception\ApiConnectionException $e) { $error = $e->getMessage(); }
check($error === 'unreachable' && !StripeCustomer::GetForUser($admin->key)->get('stc_customer_id_test'), 'and so is a customer', $error);
check($stripe->read_customer_id($buyer) === $twos[2] && $stripe->ensure_stripe_product(new Product($product_id, TRUE)) === $twos[0],
	'a kept id is still the one used');
check($ids() === $twos && $recorded() === $two->id, 'and nothing is exchanged or recorded', $recorded());
check($one->asked === $asked + 1, 'Stripe is asked once in a request, not for every id', (string)($one->asked - $asked));
$one->refuse = null;
$stripe = new SacStripe($one, 'sk_test_one');
$stripe->settle_account();
check($ids() === $ones, 'the next request asks again, and finds the first account\'s ids');

section('A key that may not read its account');
$two->refuse = new \Stripe\Exception\PermissionException('may not read the account');
$asked = $two->asked;
(new SacStripe($two, 'rk_test_restricted'))->settle_account();
(new SacStripe($two, 'rk_test_restricted'))->settle_account();
check($ids() === $ones && $recorded() === $one->id, 'changes nothing, and the known account stays', $recorded());
check($two->asked === $asked + 1, 'and is asked once', (string)($two->asked - $asked));
$two->refuse = null;

section('Ids already kept under the account being set aside');
// As a hand edit of the account's setting leaves it.
foreach (array(array('product', $product_id), array('portal', 0)) as $row) {
	$db->prepare("INSERT INTO ski_stripe_kept_ids (ski_account_id, ski_is_test, ski_kind, ski_row_key, ski_stripe_id) VALUES (?, TRUE, ?, ?, 'stale')")
		->execute(array($one->id, $row[0], $row[1]));
}
$error = '';
try { (new SacStripe($two, 'sk_test_two'))->settle_account(); } catch (\Throwable $e) { $error = $e->getMessage(); }
check($error === '' && $ids() === $twos, 'the exchange goes through', $error);
(new SacStripe($one, 'sk_test_one'))->settle_account();
check($ids() === $ones, 'and the ids that were in use are the ones kept', json_encode($ids()));

section('Ids in use and no account on record');
// As on a site whose keys were taken out before their account was recorded.
$unrecorded = function () { Setting::put('store_stripe_account_test', ''); };
$unrecorded();
$one->looks = array();
(new SacStripe($one, 'sk_test_one'))->settle_account();
check($ids() === $ones && $recorded() === $one->id, 'the account that made them keeps them, and is recorded', json_encode($ids()) . ' ' . $recorded());
check(count($one->looks) === 1, 'after a look at one id', implode(' ', $one->looks));

$unrecorded();
$two->refuse_look = new \Stripe\Exception\ApiConnectionException('unreachable');
$error = '';
try { (new SacStripe($two, 'sk_test_two'))->settle_account(); } catch (\Stripe\Exception\ApiConnectionException $e) { $error = $e->getMessage(); }
check($error === 'unreachable' && $ids() === $ones && !$recorded(), 'nothing is exchanged or recorded while Stripe does not answer', $error . ' ' . $recorded());
$two->refuse_look = new \Stripe\Exception\PermissionException('may not read it');
(new SacStripe($two, 'sk_test_two'))->settle_account();
check($ids() === $ones && $recorded() === $two->id, 'a key that may read none of them leaves them', json_encode($ids()));
$two->refuse_look = null;

$unrecorded();
$two->made[] = $ones[0];
(new SacStripe($two, 'sk_test_two'))->settle_account();
array_pop($two->made);
check($ids() === $ones && $recorded() === $two->id, 'an account that knows any of them keeps them all', json_encode($ids()));

$unrecorded();
$two->looks = array();
$error = '';
try { $checkout(new SacStripe($two, 'sk_test_two')); } catch (\Throwable $e) { $error = get_class($e) . ': ' . $e->getMessage(); }
check($error === '' && $ids() === $twos, 'another account\'s checkout goes through, with that account\'s ids', $error . ' ' . json_encode($ids()));
check(!array_diff($ones, $two->looks) && $recorded() === $two->id, 'after it knew none of them, and is recorded', implode(' ', $two->looks));
$set_aside = array();
foreach (new MultiStripeKeptId(array('ski_account_id' => StripeAccountIds::UNKNOWN_ACCOUNT)) as $row) {
	$set_aside[] = $row->get('ski_stripe_id');
}
check(!array_diff($ones, $set_aside), 'and the ids nobody claimed are kept, not lost', implode(' ', $set_aside));
$other = new SacAccount('acct_other' . $run_id);
(new SacStripe($other, 'sk_test_other'))->settle_account();
check($ids() === array('', '', '', '') && count(new MultiStripeKeptId(array('ski_account_id' => StripeAccountIds::UNKNOWN_ACCOUNT))) === count($set_aside),
	'an account that does not know them leaves them there', json_encode($ids()));
(new SacStripe($one, 'sk_test_one'))->settle_account();
check($ids() === $ones && !count(new MultiStripeKeptId(array('ski_account_id' => StripeAccountIds::UNKNOWN_ACCOUNT))),
	'and the account that made them has them back', json_encode($ids()));
(new SacStripe($two, 'sk_test_two'))->settle_account();
check($ids() === $twos, 'as the second account has its own', json_encode($ids()));

section('A page view that is the first to use another account\'s key');
$three = new SacAccount('acct_three');
$stripe = new SacStripe($three, 'sk_test_three');
$read = harness_page_view(function () use ($stripe, $buyer) {
	$stripe->read_customer_id($buyer);
	return $stripe->read_customer_id($buyer);
});
check($recorded() === $three->id && (string)$read === '', 'exchanges the ids and shows none of the account before', json_encode($read) . ' ' . $recorded());
check($three->asked === 1, 'and Stripe is asked once', (string)$three->asked);
$three->customers = array(array('id' => 'cus_held'));
$buyer->set('usr_email_is_verified', true);
harness_page_view(function () use ($stripe, $buyer) { return $stripe->get_customer($buyer); });
check($stripe->read_customer_id($buyer) === 'cus_held', 'a customer Stripe holds under the buyer\'s address is kept',
	json_encode($stripe->read_customer_id($buyer)));

harness_finish();
