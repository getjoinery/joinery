<?php
/** @joinery-test
 * name: stripe_sync_pages
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/store/utils/stripe_charges_synchronize.php, plugins/store/utils/admin_stripe_invoices_synchronize.php, plugins/store/admin/admin_orders.php]
 */
/**
 * The Orders page's two Sync buttons work for whoever is offered them.
 *
 * Both runs write personal rows (orders, addresses, invoices), so both ask for
 * that level, and the Orders page greys the buttons below it. Stripe is stood
 * in for: nothing is asked of it.
 *
 * Run: php tests/run.php db --filter=stripe_sync_pages
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

require_once(PathHelper::getComposerAutoloadPath());

$run = substr(md5(uniqid('ssp', true)), 0, 8);
$staff = make_user('SspStaff' . $run, 8);
$buyer = make_user('SspBuyer' . $run);

/** Stripe, answering with one paid charge and one paid invoice of $buyer. */
class SspStripe implements \Stripe\HttpClient\ClientInterface {
	public static $run = '';
	public static $email = '';
	public static $asked = 0;
	public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1') {
		self::$asked++;
		$path = (string)parse_url($absUrl, PHP_URL_PATH);
		$rows = array();
		if ($path === '/v1/charges') {
			$rows[] = array('id' => 'ch_ssp' . self::$run, 'object' => 'charge', 'paid' => true, 'created' => time() - 60, 'amount' => 1500, 'currency' => 'usd',
				'amount_refunded' => 0, 'disputed' => false, 'metadata' => array('ord_order_id' => null, 'customer_email' => self::$email),
				'payment_intent' => 'pi_ssp' . self::$run, 'customer' => null, 'invoice' => null,
				'billing_details' => array('name' => 'Ssp Buyer', 'email' => self::$email,
					'address' => array('line1' => '1 Test Way', 'line2' => '', 'city' => 'Testville', 'state' => 'NY', 'postal_code' => '10001', 'country' => 'US')));
		} elseif ($path === '/v1/invoices') {
			$rows[] = array('id' => 'in_ssp' . self::$run, 'object' => 'invoice', 'status' => 'paid', 'created' => time() - 60, 'currency' => 'usd', 'amount_paid' => 1500,
				'total' => 1500, 'subscription' => null, 'description' => 'One month', 'charge' => null, 'payment_intent' => null, 'customer_email' => self::$email);
		}
		return array(json_encode(array('object' => 'list', 'url' => $path, 'has_more' => false, 'data' => $rows)), 200, array());
	}
}
SspStripe::$run = $run;
SspStripe::$email = (string)$buyer->get('usr_email');
\Stripe\ApiRequestor::setHttpClient(new SspStripe());
harness_defer(function () { \Stripe\ApiRequestor::setHttpClient(null); });
// Stand-in keys, not real ones; the prefix is what the helper reads.
harness_set_setting_mem('stripe_api_key_test', 'pk_test_' . 'standin');
harness_set_setting_mem('stripe_api_pkey_test', 'sk_test_' . 'standin');

/** A page as the site runs it for a signed-in person at $level: its text, or its refusal. */
$open = function (string $path, string $method, int $level, array $input = array()) use ($staff): array {
	$was = array($_GET, $_POST, $_REQUEST, $_SESSION, $_SERVER, Access::$sapi);
	$_GET = $method === 'GET' ? $input : array();
	$_POST = $method === 'POST' ? $input : array();
	$_REQUEST = $input;
	$_SESSION = array('usr_user_id' => (int)$staff->key, 'loggedin' => true, 'permission' => $level, 'test_mode' => true, 'send_emails' => false);
	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['REQUEST_URI'] = '/' . substr($path, 0, -4);
	Access::$sapi = 'fpm-fcgi';
	$refused = '';
	$depth = ob_get_level();
	ob_start();
	try { (function () use ($path) { require(PathHelper::getIncludePath($path)); })(); }
	catch (Throwable $e) { $refused = $e->getMessage(); }
	finally {
		$html = '';
		while (ob_get_level() > $depth) { $html = (string)ob_get_clean() . $html; }
		list($_GET, $_POST, $_REQUEST, $_SESSION, $_SERVER, Access::$sapi) = $was;
	}
	return array($html, $refused);
};
$db = DbConnector::get_instance()->get_db_link();
$last_log = (int)$db->query('SELECT COALESCE(MAX(evl_event_log_id), 0) FROM evl_event_logs')->fetchColumn();
/** The log rows this test's runs left, by event. */
$log_rows = function () use ($last_log): array {
	$rows = array();
	foreach (array('stripe_charges_synchronize', 'stripe_invoice_synchronize') as $event) {
		foreach (new MultiEventLog(array('event' => $event, 'created_since' => gmdate('Y-m-d H:i:s', time() - 600))) as $row) {
			if ((int)$row->key > $last_log) { $rows[$event][] = $row; }
		}
	}
	return $rows;
};
harness_defer(function () use ($log_rows) {
	foreach ($log_rows() as $rows) { foreach ($rows as $row) { $row->permanent_delete(); } }
});

section('The Orders page offers the buttons to those who may press them');

/** Whether $label is a live button on the page. */
$live = function (string $html, string $address): bool { return strpos($html, 'action="' . $address . '"') !== false; };
foreach (array(6 => false, 7 => false, 8 => true) as $level => $wanted) {
	list($html) = $open('plugins/store/admin/admin_orders.php', 'GET', $level);
	check(strpos($html, 'Sync Orders') !== false && $live($html, '/utils/stripe_charges_synchronize') === $wanted
		&& $live($html, '/utils/admin_stripe_invoices_synchronize') === $wanted,
		'at level ' . $level . ' both buttons are ' . ($wanted ? 'live' : 'greyed'));
}

section('Below that level neither run starts');

foreach (array('plugins/store/utils/stripe_charges_synchronize.php', 'plugins/store/utils/admin_stripe_invoices_synchronize.php') as $path) {
	foreach (array(5, 7) as $level) {
		SspStripe::$asked = 0;
		list(, $refused) = $open($path, 'POST', $level);
		check($refused !== '' && SspStripe::$asked === 0, basename($path, '.php') . ' at level ' . $level . ' is refused before Stripe is asked', $refused);
	}
}

section('At that level both runs finish');

list($html, $refused) = $open('plugins/store/utils/stripe_charges_synchronize.php', 'POST', 8);
check($refused === '' && strpos($html, 'Stripe charges synchronized.') !== false, 'Sync Orders runs to its end', $refused);
$order = Order::GetByStripeCharge('ch_ssp' . $run);
check($order && (int)$order->get('ord_usr_user_id') === (int)$buyer->key && (float)$order->get('ord_total_cost') === 15.0, 'and the payment is an order of its buyer');
if ($order && $order->key) {
	foreach (new MultiOrderItem(array('odi_ord_order_id' => (int)$order->key)) as $item) { harness_register_row('odi_order_items', 'odi_order_item_id', (int)$item->key); }
	harness_register_row('ord_orders', 'ord_order_id', (int)$order->key);
}
foreach (new MultiAddress(array('user_id' => (int)$buyer->key)) as $address) { harness_register_row('usa_users_addrs', 'usa_users_addr_id', (int)$address->key); }
list($html, $refused) = $open('plugins/store/utils/admin_stripe_invoices_synchronize.php', 'POST', 8);
check($refused === '' && strpos($html, 'Invoices updated.') !== false, 'Sync Invoices runs to its end', $refused);
$invoice = (new MultiStripeInvoice(array('stripe_foreign_invoice_id' => 'in_ssp' . $run)))->first();
check($invoice && (int)$invoice->get('siv_usr_user_id') === (int)$buyer->key, 'and the invoice is its buyer\'s');
if ($invoice) { harness_register_row('siv_stripe_invoices', 'siv_stripe_invoice_id', (int)$invoice->key); }

$logged = array_map(function ($rows) { return array_map(function ($row) { return (bool)$row->get('evl_was_success'); }, $rows); }, $log_rows());
check($logged === array('stripe_charges_synchronize' => array(true), 'stripe_invoice_synchronize' => array(true)), 'each run left one log row, marked done', json_encode($logged));

harness_finish();
