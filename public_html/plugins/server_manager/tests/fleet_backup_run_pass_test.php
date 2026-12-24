<?php
/** @joinery-test
 * name: fleet_backup_run_pass
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * A whole backup pass over two sites that share one machine, when one of them
 * is due a verification.
 *
 * A verification takes its machine's turn the way a backup does. The pass
 * keeps one map of busy machines for its whole length; a verify that is due
 * must add to that map, never replace it, or the rest of the pass loses track
 * of every machine and the next sibling's backup starts beside the verify.
 *
 * Run as a dry pass, so nothing is dispatched, but for the last section: which
 * backup a verify opens, and what becomes of a node too old for it, is decided
 * as it is sent, so that pass is a real one over the loopback S3 fixture. Rows
 * go to the test database, which carries no nodes of its own, and are deleted.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/fleet_backup_run_pass_test.php
 *
 * @version 1.4 - a real pass: a node too old to verify a standalone backup is named and backed up, and the next node verified
 * @version 1.3 - the fleet's days are saved as whole numbers only, and a blank or a word already stored is the shipped number
 * @version 1.2 - a node whose machine was busy waits, is named, and is sent its backup again
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/FleetBackupRun.php'));

$suffix = getmypid() . '-' . random_int(1000, 9999);

$host = new ManagedHost(NULL);
$host->set('mgh_slug', 'fbrp-host-' . $suffix);
$host->set('mgh_name', 'fbrp-host-' . $suffix);
$host->set('mgh_host', '198.51.100.60');
$host->save();
$host->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $host->key);

/** A container site on the fixture host, past install, holding a proven recovery key. */
function fbrp_node(string $slug, int $host_id, array $extra) {
	$node = new ManagedNode(NULL);
	$node->set('mgn_name', harness_fixture_name($slug));
	$node->set('mgn_slug', $slug);
	$node->set('mgn_host', '198.51.100.60');
	$node->set('mgn_ssh_user', 'root');
	$node->set('mgn_container_name', $slug);
	$node->set('mgn_enabled', true);
	$node->set('mgn_web_root', '/var/www/html/' . $slug . '/public_html');
	$node->set('mgn_mgh_managed_host_id', $host_id);
	$node->set('mgn_last_status_data', array('backup_recovery_state' => 'proven'));
	$node->set('mgn_backup_recovery_fpr', str_repeat('c', 64));
	// A window opening at midnight UTC: the slot has always passed by the time the pass runs.
	$node->set('mgn_backup_policy', array('window_start' => '00:00', 'window_minutes' => 1));
	foreach ($extra as $field => $value) { $node->set($field, $value); }
	$node->prepare();
	$node->save();
	$node->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
	return $node;
}

// Passed in name order: the verify comes first, the sibling's backup after it.
$verifying = fbrp_node('fbrp-a-' . $suffix, (int)$host->key, array(
	'mgn_last_backup_outcome' => 'success',
	'mgn_last_backup_time'    => gmdate('Y-m-d H:i:s', time() - 86400),
));
$sibling = fbrp_node('fbrp-b-' . $suffix, (int)$host->key, array());

section('A verify that is due holds its machine for the rest of the pass');

$result = null;
$error = '';
try {
	$result = (new FleetBackupRun())->dryRun(array());
} catch (Throwable $e) {
	$error = get_class($e) . ': ' . $e->getMessage();
}
$message = is_array($result) ? (string)$result['message'] : '';

check($error === '', 'the pass completes when a verification is due', $error);
check(strpos($message, 'would verify 1 node') !== false && strpos($message, $verifying->get('mgn_slug')) !== false,
	'the site due a verification is verified', $message);
check(strpos($message, $sibling->get('mgn_slug') . ' (waiting for ' . $verifying->get('mgn_slug')
		. '\'s verification on the same machine)') !== false,
	'its sibling on the same machine waits for the verification instead of backing up beside it', $message);
check(strpos($message, 'none are due') !== false,
	'nothing else is backed up', $message);

section('A node whose machine was busy with its own backup is sent again in the same slot');

// The slot opened at the top of this hour, so it is today's whatever the time.
$waiting = fbrp_node('fbrp-c-' . $suffix, (int)$host->key, array(
	'mgn_mgh_managed_host_id' => null,
	'mgn_host' => '198.51.100.61',
	'mgn_backup_policy' => array('window_start' => gmdate('H') . ':00', 'window_minutes' => 1, 'verify_every_days' => 0)));
$slot_at = strtotime(gmdate('Y-m-d H:00:00') . ' UTC');
$run_at = function (int $created, array $result, string $status = 'completed') use ($waiting) {
	$job = new ManagementJob(NULL);
	$job->set('mjb_mgn_managed_node_id', $waiting->key);
	$job->set('mjb_job_type', 'backup_run');
	$job->set('mjb_status', $status);
	$job->set('mjb_commands', array());
	$job->set('mjb_result', json_encode($result));
	$job->set('mjb_create_time', gmdate('Y-m-d H:i:s', $created));
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s', $created));
	$job->save();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	return $job;
};
$pass = function () { return (string)(new FleetBackupRun())->dryRun(array())['message']; };
$busy = array('backup_status' => 'skipped', 'busy' => true);
$mine = $waiting->get('mgn_slug');

$job = $run_at(time(), $busy);
$said = $pass();
check(preg_match('/' . preg_quote($mine, '/') . ' \\(another backup or a verification was running on its machine; tried again at \\d\\d:\\d\\d UTC\\)/', $said) === 1
	&& strpos($said, $mine . ' at ') === false, 'just after, the pass says it waits and when it is tried again', $said);
$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - 1801));
$job->save();
$said = $pass();
check(strpos($said, $mine . ' at ') !== false, 'half an hour later it is due again', $said);
$job->set('mjb_result', json_encode(array('backup_status' => 'skipped')));
$job->save();
$said = $pass();
check(strpos($said, $mine) === false, 'one skipped for another reason waits for the next slot, and is not named', $said);

section('The fleet\'s days of backups are whole numbers, or the shipped ones');

require_once(__DIR__ . '/../../../tests/lib/logic.php');
$admin = make_user('FleetDays', 10);
if (session_status() === PHP_SESSION_NONE) { @session_start(); }
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 10;
$session = SessionControl::get_instance();
/** Post one box of the plugin's settings page; what it told the admin. */
$save = function (string $name, string $typed) use ($session): string {
	$session->mark_shown($session->get_messages('/admin/admin_settings_plugins'));
	$session->clear_clearable_messages();
	harness_call_logic('adm/logic/admin_settings_plugins_logic.php', 'admin_settings_plugins_logic',
		array('plugin_settings_target' => 'server_manager', $name => $typed), 'POST');
	$words = array();
	foreach ($session->get_messages('/admin/admin_settings_plugins') as $m) { $words[] = $m->message; }
	return implode(' | ', $words);
};
$short = new ManagedNode(NULL);
$short->set('mgn_backup_keep_days', 2);
foreach (array(
	'keep_days'          => array('Fewest days of backups kept per node', '1', array('0')),
	'full_interval_days' => array('Days before a chain starts a fresh full', '0', array()),
	'verify_every_days'  => array('Days between backup verifications (0 = never)', '0', array()),
) as $field => list($label, $least, $too_few)) {
	$name = 'server_manager_fleet_backup_' . $field;
	$was = (string)get_setting_raw($name);
	harness_defer(function () use ($name, $was) { Setting::put($name, $was); });
	$save($name, '14');
	check((string)get_setting_raw($name) === '14' && FleetBackupPolicy::fleet_defaults()[$field] === 14, $label . ': a whole number is kept as typed');
	foreach (array_merge(array('weekly', '-1', '1.5', '7 days'), $too_few) as $bad) {
		$said = $save($name, $bad);
		check((string)get_setting_raw($name) === '14' && strpos($said, $label . ': ') !== false, '  "' . $bad . '" saves nothing, and the page names the box',
			get_setting_raw($name) . ' ' . $said);
	}
	$save($name, $least);
	check((string)get_setting_raw($name) === $least && FleetBackupPolicy::fleet_defaults()[$field] === (int)$least, '  ' . $least . ' is there for who types it');
	$save($name, '');
	check((string)get_setting_raw($name) === '' && FleetBackupPolicy::fleet_defaults()[$field] === 7, '  a cleared box is the shipped 7');
	Setting::put($name, 'weekly');
	check(FleetBackupPolicy::fleet_defaults()[$field] === 7, '  and so is a word already stored', (string)FleetBackupPolicy::fleet_defaults()[$field]);
}
check(FleetBackupPolicy::retention_days(FleetBackupPolicy::fleet_defaults(), $short) === 7,
	'so a site that asks for 2 days is still kept for 7 when the floor is a word');

section('A node too old to verify a standalone backup is named, backed up, and holds nobody else up');

require_once(PathHelper::getIncludePath('tests/lib/s3_fixtures.php'));
$fx = s3fx_start();
if ($fx === null) {
	harness_skip('a real pass', 'could not start a local PHP HTTP server on 127.0.0.1');
	harness_finish();
}
harness_defer(function () use ($fx) { s3fx_stop($fx); });
foreach (array($verifying, $sibling, $waiting) as $done) { $done->set('mgn_enabled', false); $done->save(); }
$target = new BackupTarget(NULL);
$target->set('bkt_name', harness_fixture_name('fbrp ' . $suffix));
$target->set('bkt_provider', 's3');
$target->set('bkt_bucket', 'fbrp');
$target->set('bkt_path_prefix', 'fbrp');
$target->set('bkt_credentials', s3fx_creds($fx));
$target->set('bkt_enabled', true);
$target->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $target->key);
$words = array();
foreach (get_class_methods('JobCommandBuilder') as $m) {
	if (preg_match('/^build_([a-z0-9_]+)_primitive$/', $m, $mm)) { $words[] = $mm[1]; }
}
$archive = 'fbrp-' . gmdate('Ymd_His', time() - 86400) . '.tar.gz.enc';
$passed = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
/** A node with one standalone backup in backup storage, verified a month ago. */
$standalone = function (string $slug, string $agent, string $address) use ($target, $words, $fx, $archive, $passed) {
	$node = fbrp_node($slug, 0, array(
		'mgn_mgh_managed_host_id' => null,
		'mgn_host' => $address,
		'mgn_agent_public_key' => base64_encode(random_bytes(32)),
		'mgn_agent_version' => $agent,
		'mgn_agent_primitives' => implode(',', $words),
		'mgn_agent_last_poll' => gmdate('Y-m-d H:i:s'),
		'mgn_joinery_version' => JobCommandBuilder::VERIFY_FILENAME_MIN_CORE_VERSION,
		'mgn_last_backup_outcome' => 'success',
		'mgn_last_backup_time' => gmdate('Y-m-d H:i:s', time() - 86400),
		'mgn_backup_verify_outcome' => 'pass',
		'mgn_backup_verify_time' => $passed,
		'mgn_backup_verify_message' => 'Opened and read the backup of a month ago.'));
	$space = StorageSpace::open(new BackupTarget($target->key, TRUE), StorageSpace::OWNER_NODE, (int)$node->key, $slug);
	harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $space->key);
	$key_file = json_encode(array('version' => BackupEnvelope::READABLE_VERSIONS[0], 'recipients' => array(array('kind' => 'recovery'))));
	foreach (array($archive => 'x', $archive . '.keys.json' => $key_file) as $name => $bytes) {
		$f = tempnam(sys_get_temp_dir(), 'fbrp');
		file_put_contents($f, $bytes);
		S3Signer::put_file(s3fx_creds($fx), 'fbrp', '/' . $space->base() . 'manager/' . $name, $f);
		@unlink($f);
	}
	return array($node, $space);
};
list($behind) = $standalone('fbrp-d-' . $suffix, '1.156.2', '198.51.100.62');
list($ready, $ready_space) = $standalone('fbrp-e-' . $suffix, JobCommandBuilder::VERIFY_FILENAME_MIN_AGENT_VERSION, '198.51.100.63');
$said = (string)(new FleetBackupRun())->run(array())['message'];
$jobs_of = function ($node, string $type): array {
	$out = array();
	foreach (new MultiManagementJob(array('node_id' => $node->key, 'job_type' => $type)) as $job) {
		harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
		$out[] = (array)json_decode((string)$job->get('mjb_parameters'), true);
	}
	return $out;
};
$behind_verifies = $jobs_of($behind, 'verify_backup');
$behind_backups = $jobs_of($behind, 'backup_run');
$ready_verifies = $jobs_of($ready, 'verify_backup');
$ready_backups = $jobs_of($ready, 'backup_run');
$sentence = "Node '" . $behind->get('mgn_slug') . "' runs agent 1.156.2, which cannot verify a standalone backup. Update its agent to "
	. JobCommandBuilder::VERIFY_FILENAME_MIN_AGENT_VERSION . ' or newer.';
check(strpos($said, 'verification skipped ' . $behind->get('mgn_slug') . ' (' . $sentence . ')') !== false && strpos($said, 'problems:') === false,
	'the pass says which node, why and what to do, and does not call it a problem', $said);
check($behind_verifies === array(), 'the node is sent no verify');
$behind->load();
check((string)$behind->get('mgn_backup_verify_message') === 'Could not start a verification: ' . $sentence
	&& (string)$behind->get('mgn_backup_verify_outcome') === 'pass' && strpos((string)$behind->get('mgn_backup_verify_time'), $passed) === 0,
	'its card says so beside the last real result, which stands: no failed verify is recorded',
	$behind->get('mgn_backup_verify_outcome') . ' ' . $behind->get('mgn_backup_verify_time') . ' ' . $behind->get('mgn_backup_verify_message'));
check(count($behind_backups) === 1, 'and it is backed up in the same pass', $said);
check(count($ready_verifies) === 1 && ($ready_verifies[0]['filename'] ?? '') === $archive && ($ready_verifies[0]['level'] ?? 0) === 2
	&& ($ready_verifies[0]['space_id'] ?? 0) === (int)$ready_space->key && ($ready_verifies[0]['profile'] ?? '') === 'manager' && !isset($ready_verifies[0]['chain_id']),
	'the next node is sent a verify of its archive, with the names retention reads', json_encode($ready_verifies));
check($ready_backups === array() && strpos($said, 'verifying 1 node') !== false, 'and its backup waits for it', $said);

// A node whose policy is a full backup every time is asked its versions first:
// it is due at every tick until it is updated. Its storage cannot be read here,
// so a pass that listed it would say that instead.
$behind->set('mgn_backup_policy', array('window_start' => '00:00', 'window_minutes' => 1, 'mode' => 'full'));
$behind->save();
s3fx_stop($fx);
$dispatch = new ReflectionMethod('FleetBackupRun', 'dispatch_verify');
$why = null;
try {
	$dispatch->invoke(null, $behind, FleetBackupPolicy::for_node($behind));
} catch (Throwable $e) { $why = $e; }
check($why instanceof StandaloneVerifyRefused && $why->getMessage() === $sentence,
	'one that takes a full backup every time is refused before its storage is listed', $why ? get_class($why) . ': ' . $why->getMessage() : 'nothing thrown');
$why = null;
try {
	$dispatch->invoke(null, $ready, FleetBackupPolicy::for_node($ready));
} catch (Throwable $e) { $why = $e; }
check($why !== null && !($why instanceof StandaloneVerifyRefused) && strpos($why->getMessage(), 'could not be listed') !== false,
	'where one that can verify has its storage listed', $why ? get_class($why) . ': ' . $why->getMessage() : 'nothing thrown');

harness_finish();
