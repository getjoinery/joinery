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
 * Run as a dry pass, so nothing is dispatched. Rows go to the test database,
 * which carries no nodes of its own, and are deleted.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/fleet_backup_run_pass_test.php
 *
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

harness_finish();
