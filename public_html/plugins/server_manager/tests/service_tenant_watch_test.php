<?php
/** @joinery-test
 * name: service_tenant_watch
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * The services reconcile (specs/services_phase2_platform.md §5, §7 — build
 * item 3): the ladder against the date, the meters, the ledger against a
 * listing, and retention.
 *
 *   - The ladder: a passed date lapses, grace holds, past grace suspends
 *     (mail's subaccount closed; backup storage refused) and starts the retention
 *     clock; a new date reactivates at every stage before the prune.
 *   - Mail's figure is the provider's own month-to-date count, read hourly;
 *     the allowance setting re-sets the subaccount limit when it changes.
 *   - The ledger reconciles against a listing: an object backup storage does not
 *     have is dropped, one the ledger does not have is adopted at its listed
 *     size, and an abandoned run is aborted (its multipart cancelled).
 *   - Retention: a backup stays 28 days after it arrived here, and the newest
 *     few however old, per profile; chains are pruned whole, a chain with an open run untouched; a stopped tenant's whole
 *     prefix pruned once its day comes, and the row says so.
 *   - What retention counts as a backup: a verified standalone archive
 *     protects like a chain, leftovers of interrupted runs take no kept
 *     place, and each old space is let go by what it holds.
 *   - An act the provider refused is retried on the next pass.
 *
 * The mail provider is a Guzzle MockHandler; backup storage is the local S3
 * fixture. Rows go to the test database and are deleted.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/service_tenant_watch_test.php
 *
 * @version 1.10 - a backup's days and place follow its arrival, not the date in its name
 * @version 1.9 - its chains carry a manifest, without which none is a backup; verified standalone archives, two old
 *                spaces and leftover key files
 * @version 1.8 - a service that comes back is no longer marked pruned, and is pruned again after a later stop
 * @version 1.7 - the objects pass waits while a run of the tenant is open in the space (WP4 re-review R2)
 * @version 1.6 - a site's standalone archives are points of their own and its offloaded-file store takes no keep slot (WP4 review H2)
 * @version 1.5 - the provider's fake domain answers name the host itself (B165)
 * @version 1.4 - the provider's send count is the subaccount listing's plan_used (B162)
 * @version 1.3 - a lapse prune that finds objects object lock still holds is not finished until they are gone
 * @version 1.2 - retention waits a day before deleting a surplus chain, and keeps the newest verified chain and
 *                everything newer (specs/storage_targets.md F1, F3)
 * @version 1.1 - its timeline runs in 2036-2037: a grant is judged against the real clock, so a paid-through date
 *                in 2026 failed the suite once that day had passed
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('tests/lib/s3_fixtures.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/Smtp2GoClient.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ServiceTenantWatch.php'));

$db = DbConnector::get_instance()->get_db_link();
foreach (array('svt_service_tenants', 'svr_shelf_runs', 'svo_shelf_objects') as $table) {
	if (!$db->query("SELECT to_regclass('public." . $table . "') IS NOT NULL")->fetchColumn()) {
		section('schema');
		harness_skip($table . ' is not in the test database yet — sync the server_manager plugin, then copy live to test');
		harness_finish();
		exit;
	}
}
if (!$db->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'svt_service_tenants' AND column_name = 'svt_reconciled_time'")->fetchColumn()) {
	section('schema');
	harness_skip('svt_service_tenants lacks svt_reconciled_time — sync the server_manager plugin, then copy live to test');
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

// ── Mail provider, mocked ───────────────────────────────────────────────────
$history = array();
$mock = new \GuzzleHttp\Handler\MockHandler(array());
$stack = \GuzzleHttp\HandlerStack::create($mock);
$stack->push(\GuzzleHttp\Middleware::history($history));
$client = new Smtp2GoClient('harness-master-key', new \GuzzleHttp\Client(array('handler' => $stack)));
$reply = function (array $bodies) use ($mock) {
	foreach ($bodies as $body) {
		$mock->append(new \GuzzleHttp\Psr7\Response(200, array(), json_encode(array('data' => $body))));
	}
};
$drain = function () use (&$history) {
	$calls = array();
	foreach ($history as $entry) {
		$calls[] = array('path' => ltrim($entry['request']->getUri()->getPath(), '/'),
			'body' => json_decode((string)$entry['request']->getBody(), true) ?: array());
	}
	$history = array();
	return $calls;
};
$paths = function (array $calls) { return array_map(function ($c) { return $c['path']; }, $calls); };

// ── Shelf fixture ───────────────────────────────────────────────────────────
$fx = s3fx_start(array('FIXTURE_LOCK' => 1));
if ($fx === null) {
	section('fixture');
	harness_skip('no loopback S3 fixture could start');
	harness_finish();
	exit;
}
harness_defer(function () use ($fx) { s3fx_stop($fx); });
$fx_creds = s3fx_creds($fx);
$target = new BackupTarget(NULL);
$target->set('bkt_name', 'harnesstest tenant watch target');
$target->set('bkt_provider', 's3');
$target->set('bkt_bucket', 'shelf');
$target->set('bkt_path_prefix', 'hb');
$target->set('bkt_credentials', json_encode($fx_creds));
$target->save();
$cleanup[] = array('bkt_backup_targets', 'bkt_backup_target_id', (int)$target->key);
harness_set_setting_mem('server_manager_backup_target_id', (string)$target->key);
harness_set_setting_mem('server_manager_hosted_shelf_allowance_gb', '1');
harness_set_setting_mem('server_manager_hosted_send_allowance', '1000');
section('a term that is no whole number reads as the shipped one, never as its first digit');
foreach (array('server_manager_services_grace_days', 'server_manager_services_notice_days',
		'server_manager_services_shelf_keep_chains', 'server_manager_hosted_trial_days') as $name) {
	harness_set_setting_mem($name, '2 weeks');
}
$read = array(JoineryServices::graceDays(), JoineryServices::noticeDays(), ServiceTenantWatch::keep_chains(), HostedTrialWatch::trial_days());
check($read === array(14, 21, 4, 0), 'grace, notice, kept chains and trial', json_encode($read));
harness_set_setting_mem('server_manager_services_notice_days', '21');
harness_set_setting_mem('server_manager_hosted_trial_days', '0');
harness_set_setting_mem('server_manager_services_grace_days', '14');
harness_set_setting_mem('server_manager_services_shelf_keep_chains', '2');

/** Put bytes straight into the fixture at a key. */
$put_raw = function (string $key, string $bytes) use ($fx_creds) {
	S3Signer::put_file($fx_creds, 'shelf', '/' . $key, tempnam_with($bytes));
};
function tempnam_with(string $bytes): string {
	$f = tempnam(sys_get_temp_dir(), 'svtw');
	file_put_contents($f, $bytes);
	register_shutdown_function(function () use ($f) { @unlink($f); });
	return $f;
}

$owner = make_user('WatchOwner');
harness_defer($tenant_cleanup);
$key = make_machine_key($owner->key, 'Joinery services', 3);
$key_id = (int)$key['api_key']->key;
$host = 'watch-' . substr(md5(uniqid('', true)), 0, 6) . '.example.com';

$watch = new ServiceTenantWatch();
$watch->client = $client;

// ── Mail: build a tenant, then walk the ladder ──────────────────────────────
section('mail: the ladder against the date');
JoineryServices::enrol($owner->key, $key_id, 'mail', $host, $client);
$mail = ServiceTenant::forKey($key_id, 'mail');
$cleanup[] = array('svt_service_tenants', 'svt_service_tenant_id', (int)$mail->key);
JoineryServices::grant($mail, '2036-10-01', $client);
$reply(array(array('id' => 'sub-w'), array(),
	array('domains' => array(array('domain' => array('fulldomain' => $host, 'dkim_selector' => 's', 'dkim_expected' => 'v',
		'rpath_selector' => 'r', 'rpath_expected' => 'w', 'dkim_verified' => true, 'rpath_verified' => true)))),
	array('username' => 'x'),
	array('domains' => array(array('domain' => array('fulldomain' => $host, 'dkim_verified' => true, 'rpath_verified' => true))))));
JoineryServices::enrol($owner->key, $key_id, 'mail', $host, $client);
$drain();
$mail = ServiceTenant::forKey($key_id, 'mail');
check((string)$mail->get('svt_state') === 'active', 'the mail tenant is active');

// The provider's count is plan_used on the subaccount's own listing
// (subaccounts/search): stats/email_summary refuses a master key acting for a
// subaccount (live 2026-10-27).
$listing = function (int $used, string $id = 'sub-w') {
	return array('subaccounts' => array(array('id' => $id, 'plan_used' => $used, 'plan_size' => 2000, 'state' => 'Active')));
};

// Entitled: checked, and the provider's count read.
$reply(array($listing(42)));
$acted = $watch->watch($mail, '2036-09-20 12:00:00');
$mail = ServiceTenant::forKey($key_id, 'mail');
check($paths($drain()) === array('subaccounts/search') && (int)$mail->get('svt_figure') === 42
	&& substr((string)$mail->get('svt_figure_time'), 0, 19) === '2036-09-20 12:00:00',
	'an entitled pass reads the provider\'s month-to-date count');
check(substr((string)$mail->get('svt_checked_time'), 0, 19) === '2036-09-20 12:00:00', 'the check time is stamped (Q1)');
$watch->watch($mail, '2036-09-20 12:30:00');
check(count($drain()) === 0, 'the count is not re-read inside the hour');
$reply(array($listing(43)));
$watch->watch($mail, '2036-09-20 13:00:01');
check($paths($drain()) === array('subaccounts/search'), 'and is re-read after it');

// The date passes: lapse, grace, suspend.
$reply(array($listing(43)));
$watch->watch($mail, '2036-10-02 00:00:00');
$drain();
$mail = ServiceTenant::forKey($key_id, 'mail');
check(substr((string)$mail->get('svt_lapse_time'), 0, 19) === '2036-10-02 00:00:00' && (string)$mail->get('svt_state') === 'active',
	'the day after the date: lapsed, still active');
$reply(array($listing(43)));
$watch->watch($mail, '2036-10-10 00:00:00');
$mail = ServiceTenant::forKey($key_id, 'mail');
check((string)$mail->get('svt_state') === 'active' && !in_array('subaccount/close', $paths($drain()), true), 'inside the grace window nothing closes');
$reply(array(array(), $listing(43)));   // subaccount/close, then the figure
$watch->watch($mail, '2036-10-16 00:00:01');
$calls = $paths($drain());
$mail = ServiceTenant::forKey($key_id, 'mail');
check(in_array('subaccount/close', $calls, true) && (string)$mail->get('svt_state') === 'suspended'
	&& $mail->get('svt_revoked_time') !== null && strpos((string)$mail->get('svt_notice'), 'paid-through date has passed') !== false,
	'past the grace window the subaccount is closed and the row says why', json_encode($calls));

// A new date: reactivated by the reconcile.
$mail->set('svt_paid_until', '2037-01-01 00:00:00');
$mail->save();
$reply(array(array(), $listing(0)));      // subaccount/reopen, then the figure
$watch->watch($mail, '2036-11-01 00:00:00');
$calls = $paths($drain());
$mail = ServiceTenant::forKey($key_id, 'mail');
check(in_array('subaccount/reopen', $calls, true) && (string)$mail->get('svt_state') === 'active'
	&& $mail->get('svt_lapse_time') === null && $mail->get('svt_revoked_time') === null && $mail->get('svt_notice') === null,
	'a new date reactivates in place and reopens the subaccount');

section('mail: the allowance re-sets the limit; a refused act is retried');
harness_set_setting_mem('server_manager_hosted_send_allowance', '2500');
$reply(array(array()));                          // subaccount/edit
$watch->watch($mail, '2036-11-01 00:30:00');
$calls = $drain();
check(($calls[0]['path'] ?? '') === 'subaccount/edit' && ($calls[0]['body']['limit'] ?? 0) === 5000
	&& ($calls[0]['body']['id'] ?? '') !== ''
	&& (int)ServiceTenant::forKey($key_id, 'mail')->get('svt_allowance') === 2500,
	'a changed allowance re-sets the subaccount limit, to the smallest provider size covering it');
$watch->watch($mail, '2036-11-01 00:31:00');
check(count($drain()) === 0, 'an unchanged allowance touches nothing');

// The provider refuses the close: the row is suspended, the act retried next pass.
$mail->set('svt_paid_until', '2036-01-01 00:00:00');
$mail->set('svt_lapse_time', '2036-01-02 00:00:00');
$mail->save();
$mock->append(new \GuzzleHttp\Psr7\Response(500, array(), json_encode(array('data' => array('error' => 'provider down')))));
try {
	$watch->watch($mail, '2036-02-01 00:00:00');
	check(false, 'the refused close surfaces');
} catch (\Throwable $e) {
	check(strpos($e->getMessage(), 'provider down') !== false, 'the refused close surfaces as the pass\'s error');
}
$drain();
$mail = ServiceTenant::forKey($key_id, 'mail');
check((string)$mail->get('svt_state') === 'suspended' && $mail->get('svt_revoked_time') === null,
	'the row is on the suspended rung with no revoked time: the act did not land');
$reply(array(array(), $listing(0)));
$watch->watch($mail, '2036-02-01 00:15:00');
$calls = $paths($drain());
$mail = ServiceTenant::forKey($key_id, 'mail');
check(in_array('subaccount/close', $calls, true) && $mail->get('svt_revoked_time') !== null, 'the next pass retries the close until it lands');

section('mail: a release the provider refused is tried again hourly');
$as_was = array('svt_state' => $mail->get('svt_state'), 'svt_provider_domain' => $mail->get('svt_provider_domain'),
	'svt_provider_user_id' => $mail->get('svt_provider_user_id'), 'svt_mail_probed_time' => $mail->get('svt_mail_probed_time'),
	'svt_figure_time' => $mail->get('svt_figure_time'));
foreach (array('svt_state' => 'released', 'svt_provider_domain' => 'left.example', 'svt_provider_user_id' => null, 'svt_mail_probed_time' => null) as $k => $v) { $mail->set($k, $v); }
$mail->save();
$tried = function (string $now) use ($watch, $mail, $drain, $paths, $reply, $mock): int {
	$mock->reset();
	$reply(array(array(), array('error' => 'Temporary failure'), array(), array(), array()));   // reopen, domain/remove, close
	$mail->set('svt_figure_time', $now);   // the hourly count of what it sent is not what this asks
	$watch->watch($mail, $now);
	return count(array_keys($paths($drain()), 'domain/remove', true));
};
check($tried('2036-02-01 01:00:00') === 1, 'the first run after it tries');
check($tried('2036-02-01 01:15:00') === 0 && $tried('2036-02-01 01:59:00') === 0, 'the runs of the next hour do not reopen the account again');
check($tried('2036-02-01 02:00:00') === 1 && (string)$mail->get('svt_provider_domain') === 'left.example', 'the hour after does');
$mock->reset();
foreach ($as_was as $k => $v) { $mail->set($k, $v); }
$mail->save();

// ── Shelf: ledger, listing, retention ───────────────────────────────────────
section('shelf: the ladder starts the retention clock; prune when its day comes');
JoineryServices::enrol($owner->key, $key_id, 'shelf', $host, $client);
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$cleanup[] = array('svt_service_tenants', 'svt_service_tenant_id', (int)$shelf->key);
JoineryServices::grant($shelf, '2036-10-01', $client);
JoineryServices::enrol($owner->key, $key_id, 'shelf', $host, $client);
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$shelf_space = StorageSpace::active_for(StorageSpace::OWNER_TENANT, (int)$shelf->key);
$cleanup[] = array('sps_storage_spaces', 'sps_storage_space_id', $shelf_space ? (int)$shelf_space->key : 0);
$slug = (string)$shelf->get('svt_slug');
$base = 'hb/' . $slug . '/';

// Three chains in backup storage through the broker, oldest first.
$run_ids = array();
// Each a real manifest: retention reads the newest verified one before it lets others go.
$manifest = function (string $chain): string {
	return json_encode(array('version' => 1, 'chain_id' => $chain, 'envelope' => array('v' => 1),
		'runs' => array(array('seq' => 0, 'artifacts' => array(array('name' => 'db', 'bytes' => 10))))));
};
$m = strlen($manifest('chain-20260901_010000'));
foreach (array('chain-20260901_010000', 'chain-20260910_010000', 'chain-20260920_010000') as $chain) {
	$b = ShelfBroker::beginRun($shelf, 'site', $chain, array(array('name' => $chain . '/db', 'bytes' => 10), array('name' => $chain . '/manifest-0000.json', 'bytes' => $m, 'sha256' => str_repeat('a', 64))));
	$run_ids[] = (int)$b['run_id'];
	$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$b['run_id']);
	foreach (array('db' => 10, 'manifest-0000.json' => $m) as $name => $bytes) {
		ShelfBroker::sign($shelf, (int)$b['run_id'], $chain . '/' . $name, 'put', array('bytes' => $bytes));
		$put_raw($base . 'site/' . $chain . '/' . $name, $name === 'db' ? str_repeat('x', $bytes) : $manifest($chain));
	}
	ShelfBroker::finishRun($shelf, (int)$b['run_id'], array(array('name' => $chain . '/db', 'bytes' => 10, 'sha256' => str_repeat('a', 64)), array('name' => $chain . '/manifest-0000.json', 'bytes' => $m, 'sha256' => str_repeat('a', 64))));
}
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check((int)$shelf->get('svt_figure') === 3 * (10 + $m), 'three chains: their bytes on the ledger');

section('shelf: retention keeps the newest chains per profile, whole');
$oldest_db = 'shelf/' . $base . 'site/chain-20260901_010000/db';
$watch->watch($shelf, '2036-09-21 00:00:00');
check(in_array($oldest_db, s3fx_keys($fx), true), 'the first pass that finds the oldest chain surplus deletes nothing');
$listed_now = (new StorageSpace((int)$shelf_space->key, TRUE))->surplus_listed();
check(isset($listed_now['site/chain-20260901_010000']), 'its space records it as found surplus', json_encode($listed_now));
// The site reports the oldest chain verified: it and everything newer stay, however many.
ShelfBroker::verifiedRun($shelf, $run_ids[0]);
$watch->watch($shelf, '2036-09-21 21:00:00');
check(in_array($oldest_db, s3fx_keys($fx), true), 'a day on, the oldest chain stays: it is the newest one verified');
// A newer chain verified: the oldest is surplus again, found so now, and goes a day later.
ShelfBroker::verifiedRun($shelf, $run_ids[1]);
$watch->watch($shelf, '2036-09-21 21:05:00');
check(in_array($oldest_db, s3fx_keys($fx), true), 'once a newer chain is verified, the oldest is surplus again and waits a day');
$watch->watch($shelf, '2036-09-22 18:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$keys = s3fx_keys($fx);
check(!in_array('shelf/' . $base . 'site/chain-20260901_010000/db', $keys, true)
	&& !in_array('shelf/' . $base . 'site/chain-20260901_010000/manifest-0000.json', $keys, true),
	'the oldest chain is gone from backup storage, both objects');
check(in_array('shelf/' . $base . 'site/chain-20260910_010000/db', $keys, true)
	&& in_array('shelf/' . $base . 'site/chain-20260920_010000/manifest-0000.json', $keys, true), 'the newest two stay');
check((int)$shelf->get('svt_figure') === 2 * (10 + $m) && ShelfObject::completedBytes((int)$shelf->key) === 2 * (10 + $m), 'the figure follows');
check(substr((string)$shelf->get('svt_reconciled_time'), 0, 19) === '2036-09-22 18:00:00',
	'the reconcile ran against the listing once a day: last on the pass a day and more after the first');

// A chain with an open run is never touched, and a manager chain is its own family.
$open = ShelfBroker::beginRun($shelf, 'site', 'chain-20260830_010000', array(array('name' => 'chain-20260830_010000/db', 'bytes' => 1, 'sha256' => str_repeat('a', 64))));
$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$open['run_id']);
ShelfBroker::sign($shelf, (int)$open['run_id'], 'chain-20260830_010000/db', 'put', array('bytes' => 1));
$put_raw($base . 'site/chain-20260830_010000/db', 'x');
$mgr_run = ShelfBroker::beginRun($shelf, 'manager', 'chain-20260801_010000', array(array('name' => 'chain-20260801_010000/db', 'bytes' => 5, 'sha256' => str_repeat('a', 64))));
$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$mgr_run['run_id']);
ShelfBroker::sign($shelf, (int)$mgr_run['run_id'], 'chain-20260801_010000/db', 'put', array('bytes' => 5));
$put_raw($base . 'manager/chain-20260801_010000/db', 'xxxxx');
ShelfBroker::finishRun($shelf, (int)$mgr_run['run_id'], array(array('name' => 'chain-20260801_010000/db', 'bytes' => 5, 'sha256' => str_repeat('a', 64))));
$watch->watch($shelf, '2036-09-22 18:10:00');
$keys = s3fx_keys($fx);
check(in_array('shelf/' . $base . 'site/chain-20260830_010000/db', $keys, true), 'an older chain with an open run is left alone');
check(in_array('shelf/' . $base . 'manager/chain-20260801_010000/db', $keys, true), 'the manager family is aged on its own');
check((string)(new ShelfRun((int)$open['run_id'], TRUE))->get('svr_state') === 'open', 'a young open run is not aborted');

section('shelf: a site\'s standalone archives are points; its offloaded files are not');
// A self-hosted site's runs (WP4): database-only runs write standalone
// archives straight under site/, and offloaded files go under site/objects/.
// The archives are restore points like chains, ordered by the stamp in their
// names; objects/ is no point and takes no keep slot.
$standalone = array();
foreach (array('20260701', '20260702') as $day) {
	$name = 'jy-' . $day . '_010000.sql.gz.enc';
	$r = ShelfBroker::beginRun($shelf, 'site', '', array(array('name' => $name, 'bytes' => 3)));
	$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$r['run_id']);
	ShelfBroker::sign($shelf, (int)$r['run_id'], $name, 'put', array('bytes' => 3));
	$put_raw($base . 'site/' . $name, 'abc');
	ShelfBroker::finishRun($shelf, (int)$r['run_id'], array(array('name' => $name, 'bytes' => 3, 'sha256' => str_repeat('b', 64))));
	$standalone[] = 'shelf/' . $base . 'site/' . $name;
}
$r = ShelfBroker::beginRun($shelf, 'site', '', array(array('name' => 'objects/e1/obj1', 'bytes' => 2)));
$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$r['run_id']);
ShelfBroker::sign($shelf, (int)$r['run_id'], 'objects/e1/obj1', 'put', array('bytes' => 2));
$put_raw($base . 'site/objects/e1/obj1', 'zz');
ShelfBroker::finishRun($shelf, (int)$r['run_id'], array(array('name' => 'objects/e1/obj1', 'bytes' => 2, 'sha256' => str_repeat('c', 64))));
$watch->watch($shelf, '2036-09-23 18:00:00');
$watch->watch($shelf, '2036-09-24 19:00:00');
$keys = s3fx_keys($fx);
check(!in_array($standalone[0], $keys, true) && !in_array($standalone[1], $keys, true),
	'standalone archives older than the newest verified chain are pruned, each a point of its own', json_encode($keys));
check(in_array('shelf/' . $base . 'site/chain-20260910_010000/db', $keys, true)
	&& in_array('shelf/' . $base . 'site/chain-20260920_010000/manifest-0000.json', $keys, true),
	'the offloaded-file store takes no keep slot: the newest two chains stay');
check(in_array('shelf/' . $base . 'site/objects/e1/obj1', $keys, true),
	'and it is not pruned as a point: no kept index can be read to judge it, so nothing goes');

section('shelf: an abandoned run is aborted; the listing corrects the ledger');
$db->exec("UPDATE svr_shelf_runs SET svr_create_time = now() - interval '48 hours' WHERE svr_shelf_run_id = " . (int)$open['run_id']);
$shelf->set('svt_reconciled_time', null);
$shelf->save();
// Something in backup storage the ledger never saw, and a ledger row for something gone.
$put_raw($base . 'site/chain-20260920_010000/stray', str_repeat('s', 7));
// And an object whose run recorded its size and hash, replaced with other bytes.
$put_raw($base . 'site/chain-20260920_010000/manifest-0000.json', str_repeat('z', 25));
$db->exec("UPDATE svo_shelf_objects SET svo_key = '" . $base . "site/chain-20260920_010000/vanished' WHERE svo_key = '" . $base . "site/chain-20260910_010000/db'");
$watch->watch($shelf, '2036-09-23 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check((string)(new ShelfRun((int)$open['run_id'], TRUE))->get('svr_state') === 'aborted', 'a run open 48 hours is aborted');
$space = StorageSpace::active_for(StorageSpace::OWNER_TENANT, (int)$shelf->key);
check(ShelfObject::forKey((int)$space->key, $base . 'site/chain-20260920_010000/vanished') === null, 'a ledger row backup storage does not have leaves the live count');
$gone = new MultiShelfObject(array('space_id' => (int)$space->key, 'key' => $base . 'site/chain-20260920_010000/vanished', 'pruned' => true));
check(count($gone) === 1 && (string)$gone->get(0)->get('svo_pruned_cause') === 'reconcile', 'and is kept, marked pruned by the reconcile');
$stray = ShelfObject::forKey((int)$space->key, $base . 'site/chain-20260920_010000/stray');
check($stray !== null && (int)$stray->get('svo_bytes') === 7 && $stray->get('svo_completed_time') !== null
	&& (string)$stray->get('svo_chain') === 'chain-20260920_010000', 'an object the ledger did not have is adopted at its listed size');
$replaced = ShelfObject::forKey((int)$space->key, $base . 'site/chain-20260920_010000/manifest-0000.json');
check($replaced !== null && (int)$replaced->get('svo_bytes') === $m && $replaced->get('svo_sha256') === str_repeat('a', 64),
	'a size that differs under a row recorded with its hash is said, never adopted');
$ledger_keys = preg_grep('#^shelf/' . preg_quote($base, '#') . 'ledger/\d+\.json$#', s3fx_keys($fx));
$ledger_rows = $db->query("SELECT count(*) FROM svo_shelf_objects WHERE svo_key LIKE '" . $base . "ledger/%'")->fetchColumn();
check(count($ledger_keys) >= 4 && (int)$ledger_rows === 0, 'the run ledger files are in the space and the reconcile neither counts nor adopts them',
	count($ledger_keys) . ' files, ' . $ledger_rows . ' rows');
// db of 0910 was renamed away in the ledger and is in backup storage → adopted back (10); the aborted run's db (1) adopted too.
check((int)$shelf->get('svt_figure') === ShelfObject::completedBytes((int)$shelf->key), 'the figure is the reconciled ledger');

section('shelf: an offloaded file no kept index names goes, but never while a run is open');
// The newest chain's index (written after the file landed) names nothing, so
// the file is pruned by the rule a node's storage is. While a run of the
// tenant is open in the space, whose index is not up yet, it waits.
$finish_one = function (string $chain, string $name, string $bytes) use ($shelf, &$cleanup, $put_raw, $base) {
	$r = ShelfBroker::beginRun($shelf, 'site', $chain, array(array('name' => $name, 'bytes' => strlen($bytes))));
	$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$r['run_id']);
	ShelfBroker::sign($shelf, (int)$r['run_id'], $name, 'put', array('bytes' => strlen($bytes)));
	$put_raw($base . 'site/' . $name, $bytes);
	ShelfBroker::finishRun($shelf, (int)$r['run_id'], array(array('name' => $name, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes))), $chain);
};
$finish_one('', 'objects/epoch-1/blobA.enc', 'aa');
$index = gzencode(json_encode(array('version' => BackupObjects::INDEX_VERSION, 'created' => '2036-09-25T00:00:00Z', 'objects' => array())));
$finish_one('chain-20260920_010000', 'chain-20260920_010000/objects-0000.json.gz', $index);
$blob = 'shelf/' . $base . 'site/objects/epoch-1/blobA.enc';
$open_r2 = ShelfBroker::beginRun($shelf, 'site', '', array(array('name' => 'chain-20261001_010000/db', 'bytes' => 1)));
$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$open_r2['run_id']);
$watch->watch($shelf, '2036-09-25 18:00:00');
check(in_array($blob, s3fx_keys($fx), true), 'while a run is open in the space, the offloaded files are left alone');
ShelfBroker::finishRun($shelf, (int)$open_r2['run_id'], array());
$watch->watch($shelf, '2036-09-25 18:30:00');
check(!in_array($blob, s3fx_keys($fx), true), 'once it closes, a file no kept index names is pruned (so the check above means something)');

section('shelf: the ladder suspends, the day comes, the prefix is pruned once');
$watch->watch($shelf, '2036-10-02 00:00:00');
$watch->watch($shelf, '2036-10-17 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check((string)$shelf->get('svt_state') === 'suspended' && ShelfBroker::refusal($shelf) !== ''
	&& substr((string)$shelf->get('svt_prune_after_time'), 0, 10) === '2037-01-15', 'suspended past grace; prune-after is 90 days out');
$before = count(s3fx_keys($fx));
$watch->watch($shelf, '2036-12-01 00:00:00');
check(count(s3fx_keys($fx)) === $before && ServiceTenant::forKey($key_id, 'shelf')->get('svt_pruned_time') === null, 'before its day nothing is pruned');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$shelf->set('svt_paid_until', '2037-06-01 00:00:00');
$shelf->save();
$watch->watch($shelf, '2036-12-02 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check((string)$shelf->get('svt_state') === 'active' && $shelf->get('svt_prune_after_time') === null && ShelfBroker::refusal($shelf) === '',
	'a new date before the prune reactivates in place, clock cleared');
$shelf->set('svt_paid_until', '2036-01-01 00:00:00');
$shelf->set('svt_lapse_time', '2036-01-02 00:00:00');
$shelf->save();
$watch->watch($shelf, '2036-02-01 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$watch->watch($shelf, (string)$shelf->get('svt_prune_after_time'));
$watch->watch($shelf, LibraryFunctions::time_shift((string)$shelf->get('svt_prune_after_time'), '1 second', 'Y-m-d H:i:s'));
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$left = array_filter(s3fx_keys($fx), function ($k) use ($base) { return strpos($k, 'shelf/' . $base) === 0; });
check($left === array(), 'on its day the whole prefix is gone', json_encode(array_values($left)));
check($shelf->get('svt_pruned_time') !== null && (int)$shelf->get('svt_figure') === 0
	&& ShelfObject::completedBytes((int)$shelf->key) === 0 && strpos((string)$shelf->get('svt_notice'), 'pruned on') !== false,
	'the row says it was pruned, the ledger is empty, the figure is 0');
$watch->watch($shelf, '2037-06-01 00:00:00');
check(ServiceTenant::forKey($key_id, 'shelf')->get('svt_pruned_time') !== null, 'pruning happens once');

section('shelf: a lapse prune that meets a locked object finishes only once it is gone');
$shelf->set('svt_pruned_time', null);
$shelf->save();
$locked_keys = array($base . 'site/chain-20370101_000000/db', $base . 'site/chain-20370101_000000/manifest-0000.json');
foreach ($locked_keys as $k) {
	S3Signer::put_file(S3Signer::with_lock($fx_creds, 1), 'shelf', '/' . $k, tempnam_with('locked ' . $k));
}
$watch->watch(ServiceTenant::forKey($key_id, 'shelf'), '2037-06-02 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check($shelf->get('svt_pruned_time') === null && s3fx_object($fx, 'shelf', '/' . $locked_keys[0]) !== null,
	'objects the lock still holds stay, and the prune is not marked done', (string)$shelf->get('svt_pruned_time'));
foreach ($locked_keys as $k) {
	file_put_contents(s3fx_object_file($fx['dir'], 'shelf', '/' . $k) . '.lock', gmdate('Y-m-d\TH:i:s\Z', time() - 60));
}
$watch->watch($shelf, '2037-06-03 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check($shelf->get('svt_pruned_time') !== null && s3fx_object($fx, 'shelf', '/' . $locked_keys[0]) === null
	&& s3fx_object($fx, 'shelf', '/' . $locked_keys[1]) === null, 'once the lock has passed, the next pass deletes them and finishes the prune');

section('shelf: a service that comes back stores copies that can be read, and that go again after a later stop');
$object = 'shelf/' . $base . 'site/chain-20370701_010000/db';
JoineryServices::grant($shelf, '2037-08-01', $client);
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check((string)$shelf->get('svt_state') === 'active' && $shelf->get('svt_pruned_time') === null, 'back in service, the row is not pruned',
	$shelf->get('svt_state') . ' / ' . $shelf->get('svt_pruned_time'));
// A row that came back while the mark was left on, put right by the watch.
$shelf->set('svt_pruned_time', '2036-06-01 00:00:00');
$shelf->save();
$watch->watch($shelf, '2037-07-01 00:00:00');
check(ServiceTenant::forKey($key_id, 'shelf')->get('svt_pruned_time') === null, 'an active row still marked pruned loses the mark on the next pass');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$r_new = ShelfBroker::beginRun($shelf, 'site', 'chain-20370701_010000', array(array('name' => 'chain-20370701_010000/db', 'bytes' => 10)));
$cleanup[] = array('svr_shelf_runs', 'svr_shelf_run_id', (int)$r_new['run_id']);
ShelfBroker::sign($shelf, (int)$r_new['run_id'], 'chain-20370701_010000/db', 'put', array('bytes' => 10));
$put_raw($base . 'site/chain-20370701_010000/db', 'new copies');
ShelfBroker::finishRun($shelf, (int)$r_new['run_id'], array(array('name' => 'chain-20370701_010000/db', 'bytes' => 10,
	'sha256' => hash('sha256', 'new copies'))), 'chain-20370701_010000');
// And one that stopped again with the mark still on: its copies are due too.
$shelf->set('svt_paid_until', '2037-08-01 00:00:00');
$shelf->set('svt_state', 'suspended');
$shelf->set('svt_revoked_time', '2037-08-20 00:00:00');
$shelf->set('svt_prune_after_time', '2037-11-18 00:00:00');
$shelf->set('svt_pruned_time', '2036-06-01 00:00:00');
$shelf->save();
$watch->watch($shelf, '2037-11-17 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
$readable = null;
try { $readable = in_array('site/chain-20370701_010000/db', array_column(ShelfBroker::listPrefix($shelf)['objects'], 'key'), true); } catch (\Throwable $e) { $readable = $e->getMessage(); }
check($shelf->get('svt_pruned_time') === null && $readable === true && in_array($object, s3fx_keys($fx), true),
	'a stopped row holding copies newer than its prune can be read until their day', json_encode($readable));
$watch->watch($shelf, '2037-11-19 00:00:00');
$shelf = ServiceTenant::forKey($key_id, 'shelf');
check(substr((string)$shelf->get('svt_pruned_time'), 0, 10) === '2037-11-19' && !in_array($object, s3fx_keys($fx), true),
	'on their day they are pruned as the first ones were', (string)$shelf->get('svt_pruned_time'));
$watch->watch($shelf, '2037-12-01 00:00:00');
check(substr((string)ServiceTenant::forKey($key_id, 'shelf')->get('svt_pruned_time'), 0, 10) === '2037-11-19', 'and only once');

section('the phase runs inside the provisioning task');
$reply(array($listing(1), $listing(1), $listing(1)));
$out = $watch->run(array());
check(in_array($out['status'], array('success', 'error'), true) && strpos($out['message'], 'Service tenants:') === 0,
	'run() reports the rows it walked', $out['message']);
$src = file_get_contents(PathHelper::getIncludePath('plugins/server_manager/tasks/ServerManagerAdvanceProvisioning.php'));
check(strpos($src, "'Services'") !== false && strpos($src, 'ServiceTenantWatch') !== false, 'ServerManagerAdvanceProvisioning names the phase, last');
require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/ServerManagerAdvanceProvisioning.php'));
check(ServerManagerAdvanceProvisioning::result(array('SSL: 2 done'), array('Hosted mail: broke')) === array('status' => 'error', 'message' => 'Hosted mail: broke'),
	'a run with a failed phase names that phase alone');
check(ServerManagerAdvanceProvisioning::result(array('SSL: 2 done', 'Services: 1'), array()) === array('status' => 'success', 'message' => 'SSL: 2 done; Services: 1')
	&& ServerManagerAdvanceProvisioning::result(array(), array())['status'] === 'skipped', 'a clean run names every phase that acted; none is skipped');

// ── What retention counts as a backup ───────────────────────────────────────
// Each case is a customer of its own, its runs taken through the broker.
$own = array();
harness_defer(function () use (&$own, $db) {   // before $tenant_cleanup: last registered runs first
	foreach ($own as $id) {
		$db->exec("DELETE FROM svo_shelf_objects WHERE svo_svt_service_tenant_id = " . (int)$id);
		$db->exec("DELETE FROM svr_shelf_runs WHERE svr_svt_service_tenant_id = " . (int)$id);
	}
});
$more_target = function (string $bucket) use ($fx_creds, &$cleanup) {
	$t = new BackupTarget(NULL);
	$t->set('bkt_name', 'harnesstest tenant watch ' . $bucket);
	$t->set('bkt_provider', 's3');
	$t->set('bkt_bucket', $bucket);
	$t->set('bkt_path_prefix', 'hb');
	$t->set('bkt_credentials', json_encode($fx_creds));
	$t->set('bkt_enabled', true);
	$t->save();
	$cleanup[] = array('bkt_backup_targets', 'bkt_backup_target_id', (int)$t->key);
	return new BackupTarget((int)$t->key, TRUE);
};
$customer = function (string $label) use ($owner, &$own, &$cleanup) {
	$t = new ServiceTenant(NULL);
	$t->set('svt_usr_user_id', (int)$owner->key);
	$t->set('svt_service', ServiceTenant::SERVICE_SHELF);
	$t->set('svt_state', ServiceTenant::STATE_ACTIVE);
	$t->set('svt_paid_until', '2038-01-01 00:00:00');
	$t->set('svt_slug', 'hw' . $label . bin2hex(random_bytes(4)));
	$t->set('svt_host', $label . '-' . bin2hex(random_bytes(4)) . '.example.com');
	$t->save();
	$cleanup[] = array('svt_service_tenants', 'svt_service_tenant_id', (int)$t->key);
	$own[] = (int)$t->key;
	return new ServiceTenant((int)$t->key, TRUE);
};
$stores_on = function (ServiceTenant $t, BackupTarget $on) use (&$cleanup) {
	$space = StorageSpace::active_for(StorageSpace::OWNER_TENANT, (int)$t->key) === null
		? StorageSpace::open($on, StorageSpace::OWNER_TENANT, (int)$t->key, (string)$t->get('svt_slug'))
		: StorageSpace::move(StorageSpace::OWNER_TENANT, (int)$t->key, $on);
	$cleanup[] = array('sps_storage_spaces', 'sps_storage_space_id', (int)$space->key);
	return $space;
};
/** Everything of this customer arrived at $when, or at the time its name says. */
$arrived = function (ServiceTenant $t, ?string $when = null, string $like = '%') use ($db) {
	$q = $db->prepare("UPDATE svo_shelf_objects SET svo_completed_time = COALESCE(CAST(? AS timestamp),
			to_timestamp(substring(svo_key from '[0-9]{8}_[0-9]{6}'), 'YYYYMMDD_HH24MISS')::timestamp)
		WHERE svo_svt_service_tenant_id = ? AND svo_key ~ '[0-9]{8}_[0-9]{6}' AND svo_key LIKE ?");
	$q->execute(array($when, (int)$t->key, $like));
};
/** A finished standalone run of the site, arrived when its name says: the archive, its key file and its index. */
$take = function (ServiceTenant $t, StorageSpace $space, string $archive, bool $verified = false) use ($fx_creds, $arrived) {
	$bucket = (string)(new BackupTarget((int)$space->get('sps_bkt_backup_target_id'), TRUE))->get('bkt_bucket');
	$t = new ServiceTenant((int)$t->key, TRUE);
	$names = array($archive . '.keys.json', $archive, BackupNaming::index_for_archive($archive));
	$run = (int)ShelfBroker::beginRun($t, 'site', '', array_map(function ($n) { return array('name' => $n, 'bytes' => strlen($n)); }, $names))['run_id'];
	foreach ($names as $n) {
		ShelfBroker::sign($t, $run, $n, 'put', array('bytes' => strlen($n)));
		S3Signer::put_file($fx_creds, $bucket, '/' . $space->base() . 'site/' . $n, tempnam_with($n));
	}
	ShelfBroker::finishRun($t, $run, array_map(function ($n) { return array('name' => $n, 'bytes' => strlen($n), 'sha256' => hash('sha256', $n)); }, $names));
	if ($verified) { ShelfBroker::verifiedRun($t, $run); }
	$arrived($t, null, '%' . $archive . '%');
	$arrived($t, null, '%' . BackupNaming::index_for_archive($archive));
};
$look = function (ServiceTenant $t, string $now) use ($watch) { $watch->watch(new ServiceTenant((int)$t->key, TRUE), $now); };
/** What a space records as found surplus: what the next pass may delete. */
$surplus_of = function (StorageSpace $space) {
	$names = array_keys((new StorageSpace((int)$space->key, TRUE))->surplus_listed());
	sort($names);
	return $names;
};
/** How many files of the backup $archive the space's bucket holds. */
$files_of = function (StorageSpace $space, string $archive) use ($fx) {
	$bucket = (string)(new BackupTarget((int)$space->get('sps_bkt_backup_target_id'), TRUE))->get('bkt_bucket');
	$stem = substr($archive, 0, strpos($archive, '.'));
	return count(preg_grep('#^' . preg_quote($bucket . '/' . $space->base() . 'site/' . $stem, '#') . '#', s3fx_keys($fx)));
};
$whole = function (string $day) { return 'jy-2036' . $day . '_010000.tar.gz.enc'; };
$dump = function (string $day) { return 'jy-2036' . $day . '_010000.sql.gz.enc'; };

section('shelf: a verified standalone backup protects itself and everything newer');
$t = $customer('full');
$sp = $stores_on($t, $target);
foreach (array('0601', '0602', '0603', '0604', '0605', '0606') as $day) { $take($t, $sp, $whole($day), $day === '0602'); }
$look($t, '2036-07-01 00:00:00');
check($surplus_of($sp) === array('site/' . $whole('0601')), 'with two kept, only the one before the verified one is found surplus', json_encode($surplus_of($sp)));
$look($t, '2036-07-01 21:00:00');
check($files_of($sp, $whole('0601')) === 0, 'and goes a day later, with its key file and index');
check($files_of($sp, $whole('0602')) === 3 && $files_of($sp, $whole('0603')) === 3 && $files_of($sp, $whole('0606')) === 3, 'the verified one and all newer stay');
foreach (array('', '.keys.json') as $end) { S3Signer::delete($fx_creds, 'shelf', '/' . $sp->base() . 'site/' . $whole('0602') . $end); }
$look($t, '2036-07-03 00:00:00');
$look($t, '2036-07-04 00:00:00');
check($surplus_of($sp) === array(), 'with its files gone, everything newer than it still stays', json_encode($surplus_of($sp)));
check($files_of($sp, $whole('0603')) === 3 && $files_of($sp, $whole('0604')) === 3, 'none of it was deleted');

section('shelf: a verified backup whose files are gone lets no other go');
$t = $customer('gone');
$sp = $stores_on($t, $target);
foreach (array('0601', '0602', '0603', '0604', '0605', '0606', '0607') as $day) { $take($t, $sp, $whole($day), in_array($day, array('0602', '0604'), true)); }
foreach (array('', '.keys.json') as $end) { S3Signer::delete($fx_creds, 'shelf', '/' . $sp->base() . 'site/' . $whole('0604') . $end); }
$look($t, '2036-07-01 00:00:00');
$look($t, '2036-07-02 00:00:00');
$look($t, '2036-07-03 00:00:00');
check($files_of($sp, $whole('0602')) === 3 && $files_of($sp, $whole('0603')) === 3 && $files_of($sp, $whole('0601')) === 0,
	'the one verified before it stays, with what is newer; what is older goes', json_encode($surplus_of($sp)));

$t = $customer('gutted');
$sp = $stores_on($t, $target);
foreach (array('0601', '0602', '0603', '0604', '0605', '0606') as $day) {
	$chain = 'chain-2036' . $day . '_010000';
	$row = new ServiceTenant((int)$t->key, TRUE);
	$files = array('db' => str_repeat('x', 10), 'manifest-0000.json' => $manifest($chain));
	// 0604's archive never arrived whole: the manifest names 10 bytes.
	if ($day === '0604') { $files['db'] = 'xxx'; }
	$named = function (bool $hash) use ($files, $chain) {
		$out = array();
		foreach ($files as $n => $body) { $out[] = array('name' => $chain . '/' . $n, 'bytes' => strlen($body)) + ($hash || $n !== 'db' ? array('sha256' => hash('sha256', $body)) : array()); }
		return $out;
	};
	$run = (int)ShelfBroker::beginRun($row, 'site', $chain, $named(false))['run_id'];
	foreach ($files as $n => $body) {
		ShelfBroker::sign($row, $run, $chain . '/' . $n, 'put', array('bytes' => strlen($body)));
		S3Signer::put_file($fx_creds, 'shelf', '/' . $sp->base() . 'site/' . $chain . '/' . $n, tempnam_with($body));
	}
	ShelfBroker::finishRun($row, $run, $named(true));
	if ($day === '0602' || $day === '0604') { ShelfBroker::verifiedRun($row, $run); }
}
$arrived($t);
$look($t, '2036-07-01 00:00:00');
check($surplus_of($sp) === array('site/chain-20360601_010000'), 'nor does a chain that does not hold what its manifest names', json_encode($surplus_of($sp)));
check(ServiceTenantWatch::holds_verified_run(new StorageSpace((int)$sp->key, TRUE)) === 'project', 'the space still answers for an old one, by the chain that does');

section('shelf: each old storage space is let go by what it holds');
$t = $customer('moved');
$old_w = $stores_on($t, $target);
foreach (array('0501', '0502') as $day) { $take($t, $old_w, $whole($day)); }
$old_d = $stores_on($t, $more_target('shelfb'));
foreach (array('0511', '0512') as $day) { $take($t, $old_d, $dump($day)); }
$sp = $stores_on($t, $more_target('shelfc'));
foreach (array('0521', '0522', '0523') as $day) { $take($t, $sp, $dump($day), $day === '0523'); }
check(ServiceTenantWatch::holds_verified_run(new StorageSpace((int)$sp->key, TRUE)) === 'database', 'a verified database-only run says it was a database');
$look($t, '2036-07-01 00:00:00');
check($surplus_of($old_d) === array('site/' . $dump('0511'), 'site/' . $dump('0512')) && $surplus_of($old_w) === array('site/' . $whole('0501')),
	'the older databases are found surplus; the newest whole site is not', json_encode(array($surplus_of($old_d), $surplus_of($old_w))));
$look($t, '2036-07-01 21:00:00');
check($files_of($old_d, $dump('0511')) + $files_of($old_d, $dump('0512')) === 0 && (new StorageSpace((int)$old_d->key, TRUE))->is_retired(),
	'the old space of databases is emptied and retired');
check($files_of($old_w, $whole('0501')) === 3 && $files_of($old_w, $whole('0502')) === 3 && (new StorageSpace((int)$old_w->key, TRUE))->is_draining(),
	'the one holding whole sites loses nothing');
$take($t, $sp, $whole('0524'), true);
$look($t, '2036-07-01 22:00:00');
$look($t, '2036-07-02 19:00:00');
check($files_of($old_w, $whole('0501')) + $files_of($old_w, $whole('0502')) === 0 && (new StorageSpace((int)$old_w->key, TRUE))->is_retired(),
	'once a whole site is verified in the new space, it goes too');
check($files_of($sp, $whole('0524')) === 3 && $files_of($sp, $dump('0523')) === 3, 'and the newest backups stay');

section('shelf: what interrupted runs left behind takes no kept place');
harness_set_setting_mem('server_manager_services_shelf_keep_chains', '4');
$t = $customer('left');
$sp = $stores_on($t, $target);
foreach (array('0601', '0602', '0603', '0604') as $day) { $take($t, $sp, $whole($day)); }
foreach (array('0520', '0605', '0606', '0607', '0608') as $day) { $put_raw($sp->base() . 'site/' . $whole($day) . '.keys.json', '{}'); }
$look($t, '2036-06-30 00:00:00');   // adopted from the listing
$arrived($t);
$look($t, '2036-07-01 00:00:00');
check($surplus_of($sp) === array('site/' . $whole('0520')), 'four key files newer than the four whole backups make none of those surplus', json_encode($surplus_of($sp)));
$look($t, '2036-07-01 21:00:00');
$left = array();
foreach (array('0601', '0602', '0603', '0604') as $day) { $left[] = $files_of($sp, $whole($day)); }
check($left === array(3, 3, 3, 3) && $files_of($sp, $whole('0520')) === 0, 'all four stay a day on, and an older leftover is deleted', json_encode($left));

section('shelf: a backup stays its days by our clock, whatever its name says');
// Four good weekly backups; then, in one hour, four tiny ones whose names run
// years ahead, each reported verified.
$t = $customer('dated');
$sp = $stores_on($t, $target);
$good = array('0601', '0608', '0615', '0622');
foreach ($good as $day) { $take($t, $sp, $whole($day), true); }
$ahead = array();
foreach (array('20990101', '20990102', '20990103', '20990104') as $day) { $ahead[] = 'jy-' . $day . '_010000.tar.gz.enc'; }
foreach ($ahead as $name) { $take($t, $sp, $name, true); $arrived($t, '2036-06-23 12:00:00', '%' . substr($name, 0, 18) . '%'); }
$count = function (array $days) use ($files_of, $sp, $whole) { return array_map(function ($d) use ($files_of, $sp, $whole) { return $files_of($sp, $whole($d)); }, $days); };
$look($t, '2036-06-23 13:00:00');
check($surplus_of($sp) === array(), 'no good backup of the last weeks is found surplus', json_encode($surplus_of($sp)));
$look($t, '2036-06-24 13:00:00');
$look($t, '2036-06-25 13:00:00');
check($count($good) === array(3, 3, 3, 3), 'and none is gone two days on', json_encode($count($good)));
// The site is put in order and goes on. Its new backups are newer than the four.
foreach (array('0629', '0706', '0713', '0720') as $day) { $take($t, $sp, $whole($day), true); }
$look($t, '2036-08-25 00:00:00');
$look($t, '2036-08-26 00:00:00');
check($count(array('0629', '0706', '0713', '0720')) === array(3, 3, 3, 3), 'two months later the newest four are the real ones', json_encode($count(array('0629', '0706', '0713', '0720'))));
$dated_left = array_sum(array_map(function ($n) use ($files_of, $sp) { return $files_of($sp, $n); }, $ahead));
check($dated_left === 0 && $count($good) === array(0, 0, 0, 0), 'and the made-up ones went with the old', $dated_left . ' ' . json_encode($count($good)));

section('shelf: a full backup every night is kept as many nights as the page says');
$t = $customer('nightly');
$sp = $stores_on($t, $target);
$nights = array('0528', '0529', '0530', '0531');
for ($d = 1; $d <= 30; $d++) { $nights[] = sprintf('06%02d', $d); }
foreach ($nights as $day) { $take($t, $sp, $whole($day), $day === '0630'); }
$look($t, '2036-06-30 02:00:00');
$look($t, '2036-07-01 00:00:00');
$stand = array();
foreach ($nights as $day) { if ($files_of($sp, $whole($day))) { $stand[] = $day; } }
check($stand === array_slice($nights, array_search('0603', $nights, true)), 'every night of the last 28 days is there, and no older one', json_encode($stand));
// Backups that stop are not aged away.
$look($t, '2036-12-01 00:00:00');
$look($t, '2036-12-02 00:00:00');
$stand = array();
foreach ($nights as $day) { if ($files_of($sp, $whole($day))) { $stand[] = $day; } }
check($stand === array('0627', '0628', '0629', '0630'), 'months after the last one the newest four still stand', json_encode($stand));

section('shelf: an offloaded file stays its days too');
// One good backup names old.jpg; three files are offloaded after it, in no
// backup's index yet. Then a backup comes whose index names nothing at all.
$t = $customer('files');
$sp = $stores_on($t, $target);
$epoch = 'epoch-20360601_000000';
$store = function (array $files, string $when) use ($t, $sp, $fx_creds, $db) {
	$row = new ServiceTenant((int)$t->key, TRUE);
	$run = (int)ShelfBroker::beginRun($row, 'site', '', array())['run_id'];
	$done = array();
	foreach ($files as $n => $body) {
		ShelfBroker::sign($row, $run, $n, 'put', array('bytes' => strlen($body)));
		S3Signer::put_file($fx_creds, 'shelf', '/' . $sp->base() . 'site/' . $n, tempnam_with($body));
		$done[] = array('name' => $n, 'bytes' => strlen($body), 'sha256' => hash('sha256', $body));
	}
	ShelfBroker::finishRun($row, $run, $done);
	$db->prepare('UPDATE svo_shelf_objects SET svo_completed_time = ? WHERE svo_svr_shelf_run_id = ?')->execute(array($when, $run));
	return $run;
};
$index_of = function (string $created, array $names) use ($epoch) {
	$objects = array();
	foreach ($names as $n) { $objects[] = array('name' => $n, 'epoch' => $epoch, 'stored' => true, 'object_bytes' => 4, 'object_sha256' => str_repeat('a', 64)); }
	return gzencode(json_encode(array('version' => BackupObjects::INDEX_VERSION, 'profile' => 'site', 'run' => 'r', 'created' => $created, 'epochs' => array($epoch), 'objects' => $objects)));
};
$files_left = function () use ($fx, $sp, $epoch) {
	return array_values(array_map('basename', preg_grep('#' . preg_quote($sp->base() . 'site/objects/' . $epoch, '#') . '/.*\.enc$#', s3fx_keys($fx))));
};
$store(array("objects/$epoch/envelope.json" => '{}', "objects/$epoch/old.jpg.enc" => 'old.'), '2036-06-01 00:50:00');
ShelfBroker::verifiedRun(new ServiceTenant((int)$t->key, TRUE), $store(array($whole('0601') . '.keys.json' => 'k', $whole('0601') => 'a',
	BackupNaming::index_for_archive($whole('0601')) => $index_of('2036-06-01T01:00:00Z', array('old.jpg'))), '2036-06-01 01:10:00'));
foreach (array('02', '03', '04') as $d) { $store(array("objects/$epoch/new$d.jpg.enc" => 'new.'), '2036-06-' . $d . ' 12:00:00'); }
$store(array($dump('0605') => 'x', BackupNaming::index_for_archive($dump('0605')) => $index_of('2036-06-05T01:00:00Z', array())), '2036-06-05 01:00:00');
$look($t, '2036-06-05 13:00:00');
$look($t, '2036-06-06 13:00:00');
check(count($files_left()) === 4, 'files no index names yet stand, whatever a newer backup leaves out', json_encode($files_left()));
$look($t, '2036-07-10 00:00:00');
check($files_left() === array('old.jpg.enc'), 'after their 28 days those no kept backup names go, and the named one stays', json_encode($files_left()));

$db->exec("DELETE FROM svo_shelf_objects WHERE svo_svt_service_tenant_id = " . (int)$shelf->key);
harness_finish();
