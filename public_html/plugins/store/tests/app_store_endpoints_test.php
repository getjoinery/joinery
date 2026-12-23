<?php
/** @joinery-test
 * name: app_store_endpoints
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/store/ajax/app_store_webhook.php, plugins/store/ajax/play_rtdn_webhook.php, plugins/store/includes/MobileBilling.php, data/webhook_logs_class.php]
 */
/**
 * The two app store webhook endpoints answer a notification whose handling
 * failed with 500, so the store sends it again, and its second try acts (B227).
 * One that a newer notification has overtaken, by Apple's own time for each, is
 * left alone (B442). One about a purchase Google no longer knows is answered
 * 200: no later delivery could find it either (B440).
 *
 * The endpoints run in a web process of this test's own on a loopback port,
 * which trusts this test's root certificate and signing key in place of Apple's
 * and Google's. Nothing is asked of either store: with no service account set,
 * fetching a Play purchase fails here, which is the failure under test.
 * mobile_billing covers the verification and what each event does.
 *
 * Run: php plugins/store/tests/app_store_endpoints_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();

$run = substr(md5(uniqid('ase', true)), 0, 8);
$b64 = function (string $raw): string { return AppStoreHelper::b64url_encode($raw); };

// A root and a leaf it signs, as Apple's chain is.
$cnf = array('digest_alg' => 'sha256', 'x509_extensions' => 'v3_ca');
$root_key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
$root = openssl_csr_sign(openssl_csr_new(array('commonName' => 'ASE root ' . $run), $root_key, $cnf), null, $root_key, 30, $cnf);
$leaf_key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
$leaf = openssl_csr_sign(openssl_csr_new(array('commonName' => 'ASE leaf ' . $run), $leaf_key, array('digest_alg' => 'sha256')), $root, $root_key, 30, array('digest_alg' => 'sha256'));
openssl_x509_export($root, $root_pem);
openssl_x509_export($leaf, $leaf_pem);
$der = function (string $pem): string { return preg_replace('/-----[^-]+-----|\s+/', '', $pem); };
$jws = function (array $payload) use ($b64, $der, $leaf_key, $leaf_pem, $root_pem): string {
	$input = $b64(json_encode(array('alg' => 'ES256', 'x5c' => array($der($leaf_pem), $der($root_pem))))) . '.' . $b64(json_encode($payload));
	openssl_sign($input, $signature, $leaf_key, OPENSSL_ALGO_SHA256);
	return $input . '.' . $b64(AppStoreHelper::es256DerToRaw($signature));
};
$rsa = openssl_pkey_new(array('digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048));
$rsa_public = openssl_pkey_get_details($rsa)['rsa'];

// ── The web process ─────────────────────────────────────────────────────────
$dir = harness_scratch_dir('app_store_endpoints');
@mkdir($dir . '/sessions', 0700, true);
file_put_contents($dir . '/trust.json', json_encode(array('root' => $root_pem, 'jwks' => array('keys' => array(array(
	'kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'ase', 'n' => $b64($rsa_public['n']), 'e' => $b64($rsa_public['e'])))))));
file_put_contents($dir . '/router.php', '<?php
$root = getenv("ASE_ROOT");
chdir($root);
require_once($root . "/includes/PathHelper.php");
$trust = json_decode(file_get_contents(__DIR__ . "/trust.json"), true);
AppStoreHelper::$root_ca_pem_override = $trust["root"];
GooglePlayHelper::$jwks_override = $trust["jwks"];
if (is_file(__DIR__ . "/google.json")) { // what Google answers, given by the test
	$token = new ReflectionProperty("GooglePlayHelper", "cached_access_token");
	$token->setValue(null, "ase");
	$token = new ReflectionProperty("GooglePlayHelper", "cached_access_token_expires");
	$token->setValue(null, time() + 3600);
	GooglePlayHelper::$http_override = function ($method, $url) { return json_decode(file_get_contents(__DIR__ . "/google.json"), true); };
}
$settings = Globalvars::get_instance();
$settings->get_setting("debug");
$held = new ReflectionProperty("Globalvars", "settings");
$held->setValue($settings, array(
	"store_app_store_bundle_ids" => "test.ase", "store_play_package_names" => "test.ase",
	"store_play_rtdn_audience" => "https://ase.invalid/play", "store_play_service_account_json" => "",
) + (array)$held->getValue($settings));
require($root . "/serve.php");
');
$socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = 0;
if ($socket) {
	$name = (string)stream_socket_get_name($socket, false);
	fclose($socket);
	$port = (int)substr($name, strrpos($name, ':') + 1);
}
$web = $port ? proc_open(array('php', '-d', 'session.save_path=' . $dir . '/sessions', '-S', '127.0.0.1:' . $port, $dir . '/router.php'),
	array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes, null,
	array_merge(getenv(), array('ASE_ROOT' => rtrim(PathHelper::getIncludePath(''), '/')))) : null;
harness_defer(function () use (&$web) { if (is_resource($web)) { proc_terminate($web); proc_close($web); } });
$up = false;
for ($i = 0; $i < 100 && is_resource($web) && !$up; $i++) {
	$s = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
	if ($s) { fclose($s); $up = true; } else { usleep(50000); }
}
if (!$up) {
	harness_skip('the app store endpoints', 'no local web process could start');
	harness_finish();
	return;
}
harness_http_configure('http://127.0.0.1:' . $port);

harness_defer(function () use ($run) {
	$ids = array('ase-one-', 'ase-two-', 'ase-three-', 'ase-late-', 'ase-again-', 'ase-old-', 'rtdn:ase-one-', 'rtdn:ase-two-');
	foreach (array('gone', 'unknown', 'app', 'page', 'down', 'refused') as $name) { $ids[] = 'rtdn:ase-' . $name . '-'; }
	foreach ($ids as $id) {
		foreach (new MultiWebhookLog(array('wbh_event_id' => $id . $run)) as $row) { $row->permanent_delete(); }
	}
});
$logged = function (string $id) {
	$rows = array();
	foreach (new MultiWebhookLog(array('wbh_event_id' => $id)) as $row) { $rows[] = (bool)$row->get('wbh_processed'); }
	return $rows;
};
$post = function (string $path, array $body, array $headers = array()): int {
	return (int)harness_request('POST', $path, array('accept' => null, 'headers' => array_merge(array('Content-Type: application/json'), $headers),
		'body' => json_encode($body), 'encode' => 'raw'))['status'];
};

// ---------------------------------------------------------------------------
section('An App Store notification whose handling failed comes again');

$user = make_user('AppStoreEndpoints');
$product = new Product(NULL);
$product->set('pro_name', harness_fixture_name('ASE plan'));
$product->set('pro_link', 'ase-plan-' . $run);
$product->set('pro_is_active', false);
$product->save();
harness_register_row('pro_products', 'pro_product_id', $product->key);
$order = new Order(NULL);
$order->set('ord_usr_user_id', $user->key);
$order->set('ord_status', Order::STATUS_PAID);
$order->set('ord_total_cost', 5);
$order->save();
harness_register_row('ord_orders', 'ord_order_id', $order->key);
$line = new OrderItem(NULL);
foreach (array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $user->key, 'odi_pro_product_id' => $product->key, 'odi_price' => 5,
	'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => true, 'odi_payment_source' => 'app_store',
	'odi_app_store_original_transaction_id' => 'ase-' . $run, 'odi_subscription_status' => 'grace_period') as $k => $v) {
	$line->set($k, $v);
}
$line->save();
harness_register_row('odi_order_items', 'odi_order_item_id', $line->key);
$state = function () use ($line) { return (string)(new OrderItem((int)$line->key, TRUE))->get('odi_subscription_status'); };

/**
 * Apple's notification, signed $ago seconds before now and delivered now. Sent
 * again, it carries the time it was first signed: signed anew, a second later
 * it would be newer than what came in between.
 */
$signed = array();
$apple = function (string $id, string $type, array $transaction, int $ago = 0) use ($jws, $post, $run, &$signed): int {
	$signed[$id] = $signed[$id] ?? time() - $ago;
	return $post('/ajax/app_store_webhook', array('signedPayload' => $jws(array('notificationType' => $type, 'notificationUUID' => 'ase-' . $id . '-' . $run,
		'signedDate' => $signed[$id] * 1000,
		'data' => array('bundleId' => 'test.ase', 'environment' => 'Production',
			'signedTransactionInfo' => $jws($transaction + array('originalTransactionId' => 'ase-' . $run, 'transactionId' => 'ase')))))));
};
$good = array('expiresDate' => (time() + 30 * 86400) * 1000);
$bad = array('expiresDate' => array('not' => 'a time'));

$status = $apple('one', 'DID_RENEW', $bad);
check($status === 500 && $logged('ase-one-' . $run) === array(false) && $state() === 'grace_period', 'it is answered 500 and logged as not handled', $status . ' ' . $state());
$status = $apple('one', 'DID_RENEW', $good);
check($status === 200 && $logged('ase-one-' . $run) === array(true) && $state() === 'active', 'and its second try is handled', $status . ' ' . $state());
$status = $apple('two', 'DID_RENEW', $bad);
$ended = $apple('three', 'EXPIRED', $good);
$over = $state();
check($status === 500 && $ended === 200 && $over !== 'active', 'another fails, and the subscription ends meanwhile', $status . ' ' . $ended . ' ' . $over);
$status = $apple('two', 'DID_RENEW', $good);
check($status === 200 && $state() === $over && $logged('ase-two-' . $run) === array(true), 'sent again after that, it does not bring it back', $status . ' ' . $state());

// ---------------------------------------------------------------------------
section('An App Store notification that comes late undoes nothing newer');

$status = $apple('late', 'DID_RENEW', $good, 3600);
check($status === 200 && $state() === $over && $logged('ase-late-' . $run) === array(true), 'a renewal signed before the expiry and delivered after it brings nothing back', $status . ' ' . $state());
sleep(1); // Apple's times are compared in seconds
$status = $apple('again', 'DID_RENEW', $good);
check($status === 200 && $state() === 'active', 'one signed after it does: the member subscribed again', $status . ' ' . $state());
$status = $apple('old', 'EXPIRED', $good, 60);
check($status === 200 && $state() === 'active', 'and an expiry signed before that renewal ends nothing', $status . ' ' . $state());

// ---------------------------------------------------------------------------
section('So does a Google Play one');

$claims = $b64(json_encode(array('alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'ase'))) . '.' . $b64(json_encode(array('iss' => 'https://accounts.google.com',
	'aud' => 'https://ase.invalid/play', 'exp' => time() + 300, 'email' => 'ase@example.com')));
openssl_sign($claims, $signature, $rsa, OPENSSL_ALGO_SHA256);
$play = function (string $id, array $notification) use ($post, $claims, $signature, $b64, $run): int {
	return $post('/ajax/play_rtdn_webhook', array('message' => array('messageId' => 'ase-' . $id . '-' . $run,
		'data' => base64_encode(json_encode($notification + array('packageName' => 'test.ase'))))), array('Authorization: Bearer ' . $claims . '.' . $b64($signature)));
};
$renewed = array('subscriptionNotification' => array('notificationType' => 2, 'purchaseToken' => 'ase-none-' . $run));
$status = $play('one', $renewed);
check($status === 500 && $logged('rtdn:ase-one-' . $run) === array(false), 'one whose purchase could not be fetched is answered 500', (string)$status);
$status = $play('one', $renewed);
check($status === 500 && $logged('rtdn:ase-one-' . $run) === array(false), 'and tried again when it comes again, on the same row', $status . ' ' . json_encode($logged('rtdn:ase-one-' . $run)));
$status = $play('two', array('testNotification' => array('version' => '1.0')));
check($status === 200 && $logged('rtdn:ase-two-' . $run) === array(true), 'one that is handled is answered 200', (string)$status);

// ---------------------------------------------------------------------------
section('A purchase Google no longer knows is not asked for again');

$refusal = function (string $reason) { return json_encode(array('error' => array('errors' => array(array('reason' => $reason)), 'message' => $reason))); };
foreach (array(
	'gone'    => array(410, $refusal('subscriptionPurchaseNoLongerAvailable'), 200, 'one over for too long to be asked about'),
	'unknown' => array(404, $refusal('notFound'), 200, 'one Google does not know'),
	'app'     => array(404, $refusal('applicationNotFound'), 500, 'an app Google does not know, which is a setting to put right,'),
	'page'    => array(404, '<html></html>', 500, 'a 404 that is not Google\'s own'),
	'down'    => array(503, '', 500, 'an error of Google\'s'),
	'refused' => array(401, $refusal('authError'), 500, 'refused credentials'),
) as $id => list($code, $body, $want, $what)) {
	file_put_contents($dir . '/google.json', json_encode(array($code, $body)));
	$status = $play($id, $renewed);
	$why = '';
	foreach (new MultiWebhookLog(array('wbh_event_id' => 'rtdn:ase-' . $id . '-' . $run)) as $row) { $why = (string)$row->get('wbh_error_message'); }
	check($status === $want && $logged('rtdn:ase-' . $id . '-' . $run) === array(false) && strpos($why, 'HTTP ' . $code) !== false,
		"$what is answered $want and logged with the reason", $status . ' ' . $why);
}

harness_finish();
