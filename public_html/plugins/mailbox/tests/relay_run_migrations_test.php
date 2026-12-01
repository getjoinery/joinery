<?php
/** @joinery-test
 * name: relay_run_migrations
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * The relay run table's three migrations (rcl_001, rcl_002, rcl_003) on every
 * site they can meet, now that the runs' own class is gone and no schema pass
 * makes or grows that table:
 *
 *  - a fresh install, with no run table at all: each is done, nothing moves;
 *  - a site from before rcl_001 (rcp_ table, early columns only): renamed,
 *    then its runs move to sro_server_rollouts with what they have;
 *  - a site from before rcl_002 (rcl_ table without the identity columns):
 *    nothing to name, and its runs move.
 *
 * Each case runs inside a transaction on the test database that is rolled
 * back, so the test database is left as it was.
 *
 * Run: php tests/run.php test-db --filter=relay_run_migrations
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$migrations = array();
foreach (require(PathHelper::getIncludePath('plugins/mailbox/migrations/migrations.php')) as $m) {
	$migrations[$m['id']] = $m;
}
$dbc = DbConnector::get_instance();
$db = $dbc->get_db_link();

$run_three = function () use ($migrations, $dbc) {
	$out = array();
	foreach (array('rcl_001_relay_cloud_provision_prefix', 'rcl_002_run_names_its_identity', 'rcl_003_runs_move_to_server_rollouts') as $id) {
		ob_start();
		try {
			$out[$id] = ($migrations[$id]['up'])($dbc) === true ? 'done' : 'not applied';
		} catch (\Throwable $e) {
			$out[$id] = 'threw: ' . $e->getMessage();
		}
		ob_end_clean();
	}
	return $out;
};
$table = function ($name) use ($db) {
	return $db->query("SELECT to_regclass('public." . $name . "')")->fetchColumn() !== null;
};
$moved = function ($id) use ($db) {
	$q = $db->prepare('SELECT sro_payload, sro_status, sro_kind, sro_subject, sro_run_token_spent FROM sro_server_rollouts WHERE sro_server_rollout_id = ?');
	$q->execute(array($id));
	return $q->fetch(PDO::FETCH_ASSOC) ?: array();
};
$all_done = function ($out) {
	return $out === array('rcl_001_relay_cloud_provision_prefix' => 'done', 'rcl_002_run_names_its_identity' => 'done',
		'rcl_003_runs_move_to_server_rollouts' => 'done');
};

section('a fresh install has no run table: each migration is done, nothing moves');
$db->beginTransaction();
try {
	check(!$table('rcp_relay_cloud_provisions') && !$table('rcl_relay_cloud_provisions'), 'the test database has no run table');
	$out = $run_three();
	check($all_done($out), 'all three are done', json_encode($out));
} finally {
	$db->rollBack();
}

section('a site from before rcl_001: the old table is renamed, then its runs move');
$db->beginTransaction();
try {
	$db->exec("CREATE TABLE rcp_relay_cloud_provisions (rcp_relay_cloud_provision_id serial PRIMARY KEY,
		rcp_status varchar(20), rcp_kind varchar(10), rcp_mail_hostname varchar(255), rcp_provider varchar(20),
		rcp_create_time timestamp DEFAULT now(), rcp_update_time timestamp)");
	$db->exec("INSERT INTO rcp_relay_cloud_provisions VALUES (990001, 'done', 'provision', 'mx.old-site.example', 'linode', now(), now())");
	$out = $run_three();
	check($all_done($out), 'all three are done', json_encode($out));
	$row = $moved(990001);
	check(($row['sro_payload'] ?? '') === 'relay' && ($row['sro_status'] ?? '') === 'done'
		&& ($row['sro_subject'] ?? '') === 'mx.old-site.example' && ($row['sro_kind'] ?? '') === 'provision',
		'its run moved with what it had', json_encode($row));
	check(!$table('rcp_relay_cloud_provisions') && !$table('rcl_relay_cloud_provisions'), 'neither old table is left');
} finally {
	$db->rollBack();
}

section('a site from before rcl_002: nothing to name, and its runs move');
$db->beginTransaction();
try {
	$db->exec("CREATE TABLE rcl_relay_cloud_provisions (rcl_relay_cloud_provision_id serial PRIMARY KEY,
		rcl_status varchar(20), rcl_kind varchar(10), rcl_mail_hostname varchar(255), rcl_provider varchar(20),
		rcl_instance_id varchar(64), rcl_mrl_mailbox_relay_id int4, rcl_create_time timestamp DEFAULT now(),
		rcl_update_time timestamp)");
	$db->exec("INSERT INTO rcl_relay_cloud_provisions VALUES (990002, 'booting', NULL, 'mx.mid-site.example', 'linode', '4242', NULL, now(), now())");
	$out = $run_three();
	check($all_done($out), 'all three are done', json_encode($out));
	$row = $moved(990002);
	check(($row['sro_status'] ?? '') === 'failed' && ($row['sro_kind'] ?? '') === 'provision',
		'a run in flight moved as failed, with a kind', json_encode($row));
	check(!$table('rcl_relay_cloud_provisions'), 'the old table is gone');
} finally {
	$db->rollBack();
}

harness_finish();
