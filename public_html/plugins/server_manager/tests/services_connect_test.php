<?php
/** @joinery-test
 * name: services_connect
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * The Connect flow on the plane and the Connected sites page
 * (specs/services_phase2_platform.md §4, E6, D2 — build item 4):
 *
 *   - The authorise page: a signed-out visitor is sent to sign in and back;
 *     a link that names no site, a return off the site's host or not https,
 *     or a missing state is refused; approval is a POST that redirects to the
 *     return with a one-time code and the state; Cancel redirects with an
 *     error and mints nothing.
 *   - The code gets the key once, for the site it was issued to, with the
 *     proof, while it is young, the account is in good standing and its
 *     password unchanged, and no Disconnect came between. A site that sends no proof hash gets the pair.
 *   - One active key per site per account: a second connect deactivates the
 *     first key and moves the site's rows to the new one; both services get
 *     an unpaid row on first contact.
 *   - The key's scope is every action a site calls with it, and nothing else;
 *     the migration gives it to the keys made without one.
 *   - Disconnect releases every service the site holds and deactivates the key.
 *   - It first cancels the subscription that pays for them: refused, nothing is
 *     stopped; one that also pays for something the buyer keeps is not
 *     cancelled, and both the question and the message say so.
 *   - The Connected sites page lists the account's sites with their services.
 *
 * Rows go to the test database and are deleted.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/services_connect_test.php
 *
 * @version 1.4 - the one-time code
 * @version 1.3 - the key's scope
 * @version 1.2 - Disconnect cancels the paying subscription, first
 * @version 1.1 - Disconnect cuts the key first
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
// A live session before any \$_SESSION write: FormWriter and OAuth2State start
// one when none is active, which would replace what the test put there.
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
require_once(PathHelper::getIncludePath('tests/lib/logic.php'));

$db = DbConnector::get_instance()->get_db_link();
if (!$db->query("SELECT to_regclass('public.svt_service_tenants') IS NOT NULL")->fetchColumn()) {
	section('schema');
	harness_skip('svt_service_tenants is not in the test database yet — sync the server_manager plugin, then copy live to test');
	harness_finish();
	exit;
}
$cleanup = array();
// Registered after the fixture users (below): teardown runs last-first, and an
// account is never removed while its tenants hold anything at a provider.
$tenant_cleanup = function () use (&$cleanup, $db) {
	foreach (array_reverse($cleanup) as $row) {
		$db->exec("DELETE FROM {$row[0]} WHERE {$row[1]} = " . (int)$row[2]);
	}
};
$track_rows = function (int $user_id) use (&$cleanup) {
	$rows = new MultiServiceTenant(array('user_id' => $user_id, 'deleted' => false));
	foreach ($rows as $row) {
		$id = (int)$row->key;
		$found = false;
		foreach ($cleanup as $c) { if ($c[0] === 'svt_service_tenants' && $c[2] === $id) { $found = true; } }
		if (!$found) { $cleanup[] = array('svt_service_tenants', 'svt_service_tenant_id', $id); }
	}
};
$keys_of = function (int $user_id): array {
	$out = array();
	$keys = new MultiApiKey(array('user_id' => $user_id));
	foreach ($keys as $k) {
		if ((string)$k->get('apk_name') === ServicesConnect::KEY_NAME) {
			$out[(int)$k->key] = (bool)$k->get('apk_is_active');
		}
	}
	return $out;
};
harness_set_setting_mem('webDir', 'plane.example.com');

$owner = make_user('ConnOwner');
harness_defer($tenant_cleanup);
$host = 'conn-' . substr(md5(uniqid('', true)), 0, 6) . '.example.com';

// ── cleanReturn ─────────────────────────────────────────────────────────────
section('the return address must be the site\'s own, over https');
check(ServicesConnect::cleanReturn('https://' . $host . '/services_connected', $host) === 'https://' . $host . '/services_connected', 'the site\'s own https return is accepted');
check(ServicesConnect::cleanReturn('https://evil.example/services_connected', $host) === '', 'another host is refused');
check(ServicesConnect::cleanReturn('http://' . $host . '/services_connected', $host) === '', 'plain http on a public host is refused');
check(ServicesConnect::cleanReturn('http://localhost/services_connected', 'localhost') === 'http://localhost/services_connected', 'http is fine on a developer\'s own box');
check(ServicesConnect::cleanReturn('https://user:pw@' . $host . '/x', $host) === '', 'credentials in the URL are refused');
check(ServicesConnect::cleanReturn('https://' . $host . '/x#frag', $host) === '', 'a fragment is refused');
check(ServicesConnect::returnUrl('https://' . $host . '/services_connected?step=mail', array('code' => 'a', 'state' => 'st'))
	=== 'https://' . $host . '/services_connected?step=mail&code=a&state=st', 'the answer goes on the return address');

// ── mintKey ─────────────────────────────────────────────────────────────────
section('mintKey: one active key per site per account, rows on first contact');
$first = ServicesConnect::mintKey($owner->key, $host);
harness_register_key_id($first['key_id']);
$track_rows($owner->key);
check(preg_match('/^public_[a-z0-9]{16}$/i', $first['public_key']) && preg_match('/^secret_[a-z0-9]{16}$/i', $first['secret_key']), 'a key pair in the platform\'s shape');
$k = new ApiKey($first['key_id'], TRUE);
check((int)$k->get('apk_permission') === 3 && (string)$k->get('apk_type') === ApiKey::TYPE_MACHINE && (bool)$k->get('apk_is_active')
	&& (string)$k->get('apk_name') === 'Joinery services', 'read + write, no delete; machine; active; named for the service');
$rows = ServiceTenant::forHost($owner->key, $host);
check(count($rows) === 2, 'both services get a row on first contact');
foreach ($rows as $row) {
	check((string)$row->get('svt_state') === 'unpaid' && (int)$row->get('svt_apk_api_key_id') === $first['key_id'],
		$row->get('svt_service') . ' row is unpaid and keyed by the new key');
}

$called = array();
foreach (array('server_manager' => '/^(services_(enroll|release|status)|shelf_\w+)_logic\.php$/', 'support_desk' => '/^desk_\w+_logic\.php$/') as $plugin => $pattern) {
	foreach (scandir(PathHelper::getIncludePath("plugins/$plugin/logic")) as $file) {
		if (preg_match($pattern, $file)) $called[] = $plugin . '/' . substr($file, 0, -strlen('_logic.php'));
	}
}
$scope = $k->scope();
sort($scope); sort($called);
check($scope === $called && count($called) === 16, 'its scope is every action a site calls', json_encode(array_merge(array_diff($scope, $called), array_diff($called, $scope))));
check($k->is_scoped() && !$k->scope_allows_action('boards/card_edit') && !$k->scope_allows_record('User', 'read'), 'and no other action or record of the account');

$q = $db->prepare('UPDATE apk_api_keys SET apk_scope = NULL WHERE apk_api_key_id = ?');
$q->execute(array($first['key_id']));
$own = new ApiKey(NULL);
foreach (array('apk_usr_user_id' => $owner->key, 'apk_name' => 'Joinery services', 'apk_public_key' => 'public_' . bin2hex(random_bytes(8)),
	'apk_secret_key' => ApiKey::GenerateKey('secret_x'), 'apk_type' => ApiKey::TYPE_MACHINE, 'apk_permission' => 3, 'apk_is_active' => TRUE) as $field => $value) $own->set($field, $value);
$own->save();
harness_register_key_id((int)$own->key);
// In a transaction rolled back: the migration writes every connected site's key.
$db->beginTransaction();
$migrations = include PathHelper::getIncludePath('plugins/server_manager/migrations/migrations.php');
$scoping = array_values(array_filter($migrations, function ($m) { return $m['id'] === 'sm_049_scope_connected_site_keys'; }))[0]['up'] ?? function () {};
ob_start(); $scoping(DbConnector::get_instance()); ob_end_clean();
$given = (new ApiKey($first['key_id'], TRUE))->scope();
$own_scoped = (new ApiKey((int)$own->key, TRUE))->is_scoped();
$db->rollBack();
check($given === ($k->scope() ?: array('none')), 'the migration gives the scope to a connected site\'s key made without one');
check(!$own_scoped, 'and leaves a key of the same name that no site is connected with');
$own->permanent_delete();

$second = ServicesConnect::mintKey($owner->key, $host);
harness_register_key_id($second['key_id']);
$keys = $keys_of($owner->key);
check($keys[$first['key_id']] === false && $keys[$second['key_id']] === true, 'a re-connect deactivates the earlier key');
$rows = ServiceTenant::forHost($owner->key, $host);
check(count($rows) === 2 && (int)$rows[0]->get('svt_apk_api_key_id') === $second['key_id'] && (int)$rows[1]->get('svt_apk_api_key_id') === $second['key_id'],
	'the site\'s rows move to the new key; no third row');
check(ServiceTenant::forKey($first['key_id'], 'mail') === null, 'the old key names no row');

try {
	ServicesConnect::mintKey($owner->key, 'not a host');
	check(false, 'a bad host is refused');
} catch (ServicesConnectException $e) {
	check(true, 'a bad host is refused');
}

// ── sitesFor / disconnect ───────────────────────────────────────────────────
section('the account\'s connected sites, and Disconnect');
$sites = ServicesConnect::sitesFor($owner->key);
check(count($sites) === 1 && $sites[0]['host'] === $host && $sites[0]['active'] === true && $sites[0]['key_id'] === $second['key_id']
	&& isset($sites[0]['services']['mail'], $sites[0]['services']['shelf']), 'one site, active, with both services', json_encode($sites));
JoineryServices::grant(ServiceTenant::forKey($second['key_id'], 'shelf'), '2030-01-01');
$released = ServicesConnect::disconnect($owner->key, $host);
check($released['released'] === 2 && $released['bundle_words'] === '', 'disconnect releases both rows');
$keys = $keys_of($owner->key);
check($keys[$second['key_id']] === false, 'and deactivates the key');
$rows = ServiceTenant::forHost($owner->key, $host);
check((string)$rows[0]->get('svt_state') === 'released' && (string)$rows[1]->get('svt_state') === 'released', 'both rows are released');
$sites = ServicesConnect::sitesFor($owner->key);
check($sites[0]['active'] === false, 'the site shows as inactive');
try {
	ServicesConnect::disconnect($owner->key, 'nobody-' . $host);
	check(false, 'disconnecting an unknown host refuses');
} catch (ServicesConnectException $e) {
	check(true, 'disconnecting an unknown host refuses');
}

section('Disconnect cuts the key before it releases; a provider refusal never leaves it live');
$host_b = 'cut-' . substr(md5(uniqid('', true)), 0, 6) . '.example.com';
$third = ServicesConnect::mintKey($owner->key, $host_b);
harness_register_key_id($third['key_id']);
$track_rows($owner->key);
$mail_b = ServiceTenant::forKey($third['key_id'], 'mail');
$mail_b->set('svt_state', 'active');
$mail_b->set('svt_paid_until', '2030-01-01 23:59:59');
$mail_b->set('svt_provider_subaccount_id', 'sub-harness-refuses');
$mail_b->save();
JoineryServices::grant(ServiceTenant::forKey($third['key_id'], 'shelf'), '2030-01-01');
$mock = new \GuzzleHttp\Handler\MockHandler(array(new \GuzzleHttp\Psr7\Response(500, array(), json_encode(array('data' => array('error' => 'harness: provider down'))))));
$refusing = new Smtp2GoClient('harness-master-key', new \GuzzleHttp\Client(array('handler' => \GuzzleHttp\HandlerStack::create($mock))));
try {
	ServicesConnect::disconnect($owner->key, $host_b, $refusing);
	check(false, 'the provider refusal is surfaced');
} catch (\Throwable $e) {
	check(strpos($e->getMessage(), 'provider down') !== false, 'the provider refusal is surfaced', $e->getMessage());
}
$keys = $keys_of($owner->key);
check($keys[$third['key_id']] === false, 'the key is deactivated although the mail close failed');
check((string)ServiceTenant::forKey($third['key_id'], 'shelf')->get('svt_state') === 'released', 'backup storage row is released although mail came first and failed');
check((string)ServiceTenant::forKey($third['key_id'], 'mail')->get('svt_state') === 'active', 'the mail row keeps its state for the next attempt');

section('Disconnect cancels the subscription that pays for the services, before anything is stopped');
$line_for = function (array $fields = array()) use (&$cleanup, $owner): OrderItem {
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $owner->key);
	$order->save();
	$cleanup[] = array('ord_orders', 'ord_order_id', (int)$order->key);
	$line = new OrderItem(NULL);
	foreach ($fields + array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $owner->key, 'odi_pro_product_id' => 999999004,
		'odi_price' => '4.99', 'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => true,
		'odi_subscription_status' => 'active') as $k => $v) { $line->set($k, $v); }
	$line->save();
	$cleanup[] = array('odi_order_items', 'odi_order_item_id', (int)$line->key);
	return $line;
};
// A connected site whose two services one line pays for.
$paid_site = function (string $name, OrderItem $line) use ($owner, $track_rows): array {
	$name .= '-' . substr(md5(uniqid('', true)), 0, 6) . '.example.com';
	$minted = ServicesConnect::mintKey($owner->key, $name);
	harness_register_key_id($minted['key_id']);
	$track_rows($owner->key);
	foreach (ServiceTenant::forHost($owner->key, $name) as $row) {
		$row->set('svt_state', 'active');
		$row->set('svt_paid_until', '2030-01-01 23:59:59');
		$row->set('svt_odi_order_item_id', (int)$line->key);
		$row->save();
	}
	return array($name, $minted['key_id']);
};
$states = function (string $name) use ($owner): string {
	$states = array_map(function ($r) { return (string)$r->get('svt_state'); }, ServiceTenant::forHost($owner->key, $name));
	return implode(',', $states);
};
$cancelled = array();
// The provider's stand-in: the subscription ends with its paid period.
$cancel = function (OrderItem $line) use (&$cancelled) {
	$cancelled[] = (int)$line->key;
	$line->set('odi_subscription_cancel_at_period_end', true);
	$line->save();
};

$line = $line_for();
list($paid, $paid_key) = $paid_site('paid', $line);
$why = '';
try {
	ServicesConnect::disconnect($owner->key, $paid, null, function () { throw new RuntimeException('harness: payment provider down'); });
} catch (\Throwable $e) { $why = $e->getMessage(); }
check(strpos($why, 'nothing was stopped') !== false && strpos($why, 'payment provider down') !== false, 'a refused cancel says so', $why);
check($keys_of($owner->key)[$paid_key] === true && $states($paid) === 'active,active', 'and stops nothing: the key works, both services run', $states($paid));
$words = ServicesConnect::bundleWords($owner->key, $paid);
check(strpos($words, 'is cancelled and runs to the end of the period you have paid for') !== false, 'the question says it is cancelled', $words);
$key_then = null;
$done = ServicesConnect::disconnect($owner->key, $paid, null, function (OrderItem $l) use ($cancel, $keys_of, $owner, $paid_key, &$key_then) {
	$key_then = $keys_of($owner->key)[$paid_key];
	$cancel($l);
});
check($cancelled === array((int)$line->key) && $key_then === true, 'the line is cancelled, once, while the key still works', json_encode($cancelled));
check($done['released'] === 2 && $done['bundle_words'] === $words && $keys_of($owner->key)[$paid_key] === false
	&& $states($paid) === 'released,released', 'then the site is cut off, and the message says what the question said', json_encode($done));
$cancelled = array();
$ending = $line_for(array('odi_subscription_cancel_at_period_end' => true));
list($ends) = $paid_site('ends', $ending);
$done = ServicesConnect::disconnect($owner->key, $ends, null, $cancel);
check($cancelled === array() && $done['bundle_words'] === '' && $states($ends) === 'released,released', 'one already ending is left as it is');

section('A subscription that pays for something the buyer keeps is not cancelled');
$sub = 'sub_harness_' . substr(md5(uniqid('', true)), 0, 10);
list($one, $one_key) = $paid_site('one', $line_for(array('odi_stripe_subscription_id' => $sub)));
list($two) = $paid_site('two', $line_for(array('odi_stripe_subscription_id' => $sub)));
$done = ServicesConnect::disconnect($owner->key, $one, null, $cancel);
check($cancelled === array() && $keys_of($owner->key)[$one_key] === false && $states($one) === 'released,released'
	&& $states($two) === 'active,active', 'two sites on one subscription: the first is cut off, the second keeps its services', $states($two));
check(strpos($done['bundle_words'], 'email and backups for ' . $two) !== false && strpos($done['bundle_words'], 'is not cancelled') !== false,
	'and the message names the site it goes on paying for', $done['bundle_words']);
$done = ServicesConnect::disconnect($owner->key, $two, null, $cancel);
check(count($cancelled) === 1 && strpos($done['bundle_words'], 'is cancelled') !== false, 'the last of them cancels it', $done['bundle_words']);
$cancelled = array();
$sub .= 'b';
list($beside) = $paid_site('beside', $line_for(array('odi_stripe_subscription_id' => $sub)));
$hosting = $line_for(array('odi_stripe_subscription_id' => $sub));   // a hosted site bought in the same checkout
ServicesConnect::disconnect($owner->key, $beside, null, $cancel);
check($cancelled === array(), 'nor one that pays for a hosted site');
list($again) = $paid_site('again', $line_for(array('odi_stripe_subscription_id' => $sub . 'c')));
$ended = $line_for(array('odi_stripe_subscription_id' => $sub . 'c', 'odi_subscription_cancelled_time' => '2026-01-01 00:00:00',
	'odi_subscription_status' => 'canceled'));
$once = $line_for(array('odi_stripe_subscription_id' => $sub . 'c', 'odi_is_subscription' => false));
ServicesConnect::disconnect($owner->key, $again, null, $cancel);
check(count($cancelled) === 1, 'an ended line or a one-time purchase beside it does not keep it going');

// ── The authorise page ──────────────────────────────────────────────────────
section('the authorise page');
$saved_session = $_SESSION ?? array();
$_SESSION = array();
$host2 = 'auth-' . substr(md5(uniqid('', true)), 0, 6) . '.example.com';
$return = 'https://' . $host2 . '/services_connected';
$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => $host2, 'return' => $return, 'state' => 'abc123'), 'GET');
check(strpos((string)$res->redirect, '/login?return=') === 0 && strpos(urldecode((string)$res->redirect), '/services/authorize?site=' . $host2) !== false,
	'signed out: sent to sign in with this page as the return', (string)$res->redirect);
check(strpos((string)SessionControl::get_instance()->get_return(), '/services/authorize?') === 0, 'the session return slot points back here');

$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$owner->key, 'permission' => 0);
$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => $host2, 'return' => $return, 'state' => 'abc123'), 'GET');
check($res->redirect === null && $res->data['problem'] === '' && $res->data['host'] === $host2 && $res->data['account'] === (string)$owner->get('usr_email'),
	'signed in: the page names the site and the account', json_encode($res->data['problem'] ?? null));
$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => $host2, 'return' => 'https://elsewhere.example/x', 'state' => 'abc123'), 'GET');
check(strpos((string)$res->data['problem'], 'return address') !== false, 'a return off the site is refused');
$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => '', 'return' => $return, 'state' => 'abc123'), 'GET');
check(strpos((string)$res->data['problem'], 'does not name a site') !== false, 'no site is refused');
$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => $host2, 'return' => $return, 'state' => ''), 'GET');
check(strpos((string)$res->data['problem'], 'expired or is incomplete') !== false, 'no state is refused');

// Approve: a POST with the form's token (minted afresh by every render).
$token = function (): array {
	$fw = new FormWriterV2HTML5('services_authorize');
	ob_start(); $fw->begin_form(); $fw->end_form(); $form_html = ob_get_clean();
	preg_match('/name="([^"]*csrf[^"]*)" value="([^"]+)"/i', $form_html, $m);
	return array($m[1] ?? 'csrf_token' => $m[2] ?? '');
};

// A site on this release sends the hash of its proof, and gets a code.
$authorize = function (array $input, string $method) {
	return harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic', $input, $method);
};
$_SERVER['REMOTE_ADDR'] = '198.18.' . random_int(0, 255) . '.' . random_int(1, 254);   // its own network: the attempt limit counts this run only
harness_defer(function () use ($db) {
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')->execute(array($_SERVER['REMOTE_ADDR']));
});
$redeem = function (string $code, string $proof, string $at): array {
	$res = harness_call_logic('plugins/server_manager/logic/services_redeem_logic.php', 'services_redeem_logic',
		array('code' => $code, 'proof' => $proof, 'host' => $at), 'POST');
	return $res->error === null ? (array)$res->data : array('error' => $res->error);
};
$host3 = 'code-' . substr(md5(uniqid('', true)), 0, 6) . '.example.com';
$proof = bin2hex(random_bytes(32));
$ask = array('site' => $host3, 'return' => 'https://' . $host3 . '/services_connected', 'state' => 'abc125', 'challenge' => hash('sha256', $proof));
$approve = function (array $over = array()) use ($authorize, $ask, $token): string {
	parse_str((string)parse_url((string)$authorize($over + $ask + array('decision' => 'approve') + $token(), 'POST')->redirect, PHP_URL_QUERY), $got);
	return (string)($got['code'] ?? '');
};
check($authorize(array('challenge' => 'nope') + $ask, 'GET')->data['problem'] !== '', 'a proof hash of another shape is refused');
$page = $authorize($ask, 'GET')->data;
check($page['problem'] === '' && $page['challenge'] === $ask['challenge'], 'the page keeps the proof hash for the form');
$_SESSION = array();
check(strpos(urldecode(urldecode((string)$authorize($ask, 'GET')->redirect)), 'challenge=' . $ask['challenge']) !== false, 'and through a sign-in');
$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$owner->key, 'permission' => 0);

$before = $keys_of($owner->key);
$to = (string)$authorize($ask + array('decision' => 'approve') + $token(), 'POST')->redirect;
parse_str((string)parse_url($to, PHP_URL_QUERY), $back);
check(strpos($to, $ask['return'] . '?') === 0 && array_keys($back) === array('code', 'state') && $back['state'] === 'abc125'
	&& strpos($to, 'secret_') === false, 'approval sends back a code and the state, no key', preg_replace('/code=\w+/', 'code=…', $to));
check($keys_of($owner->key) === $before && !ServiceTenant::forHost($owner->key, $host3), 'and mints nothing yet');
$q = $db->prepare('SELECT count(*) FROM act_activation_codes WHERE act_usr_user_id = ? AND act_code = ?');
$q->execute(array($owner->key, $back['code']));
check((int)$q->fetchColumn() === 0, 'the code is not kept as it is');

$_SESSION = array();   // the site's own server asks, nobody is signed in
$code = $back['code'];
$no = $redeem($code, bin2hex(random_bytes(32)), $host3);
check(isset($no['error']), 'the code from the log, without the proof, gets nothing', json_encode($no));
check($redeem($code, $proof, 'other-' . $host3) === $no, 'nor for another site, in the same words');
check($redeem($code, $ask['challenge'], $host3) === $no, 'nor with the hash, which was in the address');
$pair = $redeem($code, $proof, $host3);
$track_rows($owner->key);
$got = ServiceTenant::forHost($owner->key, $host3);
$got_id = $got ? (int)$got[0]->get('svt_apk_api_key_id') : 0;
harness_register_key_id($got_id);
check(array_keys($pair) === array('public_key', 'secret_key') && count($got) === 2
	&& (string)(new ApiKey($got_id, TRUE))->get('apk_public_key') === $pair['public_key'], 'with it, the site gets the key its rows hold');
check($redeem($code, $proof, $host3) === $no && $keys_of($owner->key)[$got_id] === true, 'the code is good once, and the key stays');

$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$owner->key, 'permission' => 0);
$old = $approve();
$db->prepare("UPDATE act_activation_codes SET act_expires_time = now() - interval '1 second' WHERE act_usr_user_id = ? AND act_purpose = ? AND act_delete_time IS NULL")
	->execute(array($owner->key, Activation::SITE_CONNECT));
check($old !== '' && $redeem($old, $proof, $host3) === $no, 'a code past its time gets nothing');
$ended = $approve();
$changed = new User($owner->key, TRUE);
$changed->set('usr_password', User::GeneratePassword('Connect_Passw0rd'));
$changed->save();
check($ended !== '' && $redeem($ended, $proof, $host3) === $no, 'nor one from before a new password');
$shut = $approve();
$db->prepare('UPDATE usr_users SET usr_is_disabled = true WHERE usr_user_id = ?')->execute(array($owner->key));
$refused = $redeem($shut, $proof, $host3);
$db->prepare('UPDATE usr_users SET usr_is_disabled = false WHERE usr_user_id = ?')->execute(array($owner->key));
check($shut !== '' && $refused === $no, 'nor one of an account that was shut');
check($keys_of($owner->key)[$got_id] === true, 'none of these touched the site\'s key');
$held = $approve();
ServicesConnect::disconnect($owner->key, $host3);
check($held !== '' && $redeem($held, $proof, $host3) === $no && $keys_of($owner->key)[$got_id] === false,
	'Disconnect ends a code still waiting: the site does not connect itself again');
$db->prepare('DELETE FROM act_activation_codes WHERE act_usr_user_id = ?')->execute(array($owner->key));

// A site from before the code sends no hash, and reads the pair.
$csrf = $token();
$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => $host2, 'return' => $return, 'state' => 'abc123', 'decision' => 'approve') + $csrf, 'POST');
check($res->redirect !== null && strpos((string)$res->redirect, $return . '?') === 0, 'an older site: approval redirects to the return');
parse_str((string)parse_url((string)$res->redirect, PHP_URL_QUERY), $back);
check(preg_match('/^public_/', (string)($back['public_key'] ?? '')) && preg_match('/^secret_/', (string)($back['secret_key'] ?? ''))
	&& ($back['state'] ?? '') === 'abc123', 'the redirect carries the pair and the state');
$track_rows($owner->key);
$minted = ServiceTenant::forHost($owner->key, $host2);
check(count($minted) === 2, 'the site\'s rows exist');
$new_key_id = (int)$minted[0]->get('svt_apk_api_key_id');
harness_register_key_id($new_key_id);
$kk = new ApiKey($new_key_id, TRUE);
check((string)$kk->get('apk_public_key') === (string)$back['public_key'], 'the key in the redirect is the key on the rows');

$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => $host2, 'return' => $return, 'state' => 'zzz', 'decision' => 'decline') + $token(), 'POST');
check((string)$res->redirect === $return . '?state=zzz&error=declined', 'Cancel redirects with an error', (string)$res->redirect);
$keys_after = $keys_of($owner->key);
check(count(array_filter($keys_after)) === 1, 'Cancel minted nothing: one active key on the account');

$res = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
	array('site' => $host2, 'return' => $return, 'state' => 'abc124', 'decision' => 'approve'), 'POST');
check(strpos((string)($res->data['problem'] ?? ''), 'token') !== false, 'a POST without the form token is refused');

// ── The profile page ────────────────────────────────────────────────────────
section('the Connected sites page');
$res = harness_call_logic('plugins/server_manager/logic/profile_services_logic.php', 'profile_services_logic', array(), 'GET');
$hosts = array_map(function ($s) { return $s['host']; }, $res->data['sites']);
check(count(array_intersect($hosts, array($host2, $host, $host_b))) === 3, 'the sites are listed', json_encode($hosts));
list($kept) = $paid_site('kept', $line_for(array('odi_subscription_cancel_at_period_end' => true)));
list($asked) = $paid_site('asked', $line_for());
$res = harness_call_logic('plugins/server_manager/logic/profile_services_logic.php', 'profile_services_logic', array(), 'GET');
$words = array_column($res->data['sites'], 'bundle_words', 'host');
check(($words[$kept] ?? null) === '' && strpos($words[$asked] ?? '', 'is cancelled') !== false,
	'each says what Disconnect does to its subscription', json_encode($words));
// Its backups are in a storage space, which has no owner for the model check to
// read: a member's own Disconnect must still finish.
$target = new BackupTarget(NULL);
foreach (array('bkt_name' => 'harnesstest connect target', 'bkt_provider' => 's3', 'bkt_bucket' => 'harness', 'bkt_enabled' => true) as $k => $v) { $target->set($k, $v); }
$target->save();
$cleanup[] = array('bkt_backup_targets', 'bkt_backup_target_id', (int)$target->key);
$space = new StorageSpace(NULL);
foreach (array('sps_bkt_backup_target_id' => (int)$target->key, 'sps_base_key' => 'harness-connect/' . $kept . '/', 'sps_state' => 'active',
	'sps_svt_service_tenant_id' => (int)array_values(array_filter(ServiceTenant::forHost($owner->key, $kept),
		function ($r) { return (string)$r->get('svt_service') === 'shelf'; }))[0]->key) as $k => $v) { $space->set($k, $v); }
$space->save();
$cleanup[] = array('sps_storage_spaces', 'sps_storage_space_id', (int)$space->key);
harness_call_logic('plugins/server_manager/logic/profile_services_logic.php', 'profile_services_logic',
	array('action' => 'disconnect', 'host' => $kept), 'POST');
$space = new StorageSpace((int)$space->key, TRUE);
check($states($kept) === 'released,released' && !$space->is_active(), 'a member\'s Disconnect releases a site with stored backups whole',
	$states($kept) . ' / ' . $space->get('sps_state'));
$res = harness_call_logic('plugins/server_manager/logic/profile_services_logic.php', 'profile_services_logic',
	array('action' => 'disconnect', 'host' => $host2), 'POST');
check($res->redirect === '/profile/server_manager/services', 'Disconnect is a POST that redirects back');
check($keys_of($owner->key)[$new_key_id] === false && (string)ServiceTenant::forKey($new_key_id, 'mail')->get('svt_state') === 'released',
	'the page\'s Disconnect cut the site off');
$_SESSION = array();
$res = harness_call_logic('plugins/server_manager/logic/profile_services_logic.php', 'profile_services_logic', array(), 'GET');
check(strpos((string)$res->redirect, '/login?return=') === 0, 'signed out, the page asks for sign-in');

$_SESSION = $saved_session;
harness_finish();
