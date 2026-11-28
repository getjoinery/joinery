<?php
/** @joinery-test
 * name: setup_progress_report
 * tier: test-db
 * env: any
 * needs: []
 * covers: [includes/SetupProgressReport.php, includes/SetupSteps.php, tasks/PluginHealthReport.php]
 */
/**
 * The setup wizard's progress, recorded for the site's management node
 * (specs/wizard_help_from_getjoinery.md, section 3): each step done, partly,
 * skipped or open for the site's owner; a step whose active predicate says no
 * is left out; a request-bound step keeps its last state outside a request;
 * install lines carry their outcome word and nothing else; the record is
 * bounded, and rewritten only when something in it changed.
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$stored = function () use ($db) {
	$q = $db->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
	$q->execute(array(SetupProgressReport::SETTING));
	$v = $q->fetchColumn();
	return $v === false ? null : (string)$v;
};
$before = $stored();
harness_defer(function () use ($before) {
	Setting::put(SetupProgressReport::SETTING, $before ?? '');
	DbConnector::get_instance()->get_db_link()->prepare("DELETE FROM sud_setup_decisions WHERE sud_step_key LIKE 'sprt_%'")->execute();
});

$owner = make_user('SetupProgressOwner', 10);
$green = function () { return SetupSteps::STATUS_GREEN; };
$amber = function () { return SetupSteps::STATUS_AMBER; };
$none  = function () { return SetupSteps::STATUS_NONE; };

// ======================================================================
section('Each step in the report\'s words');
// ======================================================================
check(SetupProgressReport::stateOf(array('key' => 'sprt_a', 'status' => $green), $owner) === 'done', 'green is done');
check(SetupProgressReport::stateOf(array('key' => 'sprt_b', 'status' => $amber), $owner) === 'partly', 'amber is partly');
check(SetupProgressReport::stateOf(array('key' => 'sprt_c', 'status' => $none), $owner) === 'open', 'none is open');
SetupSteps::recordDecision('sprt_d', NULL);
check(SetupProgressReport::stateOf(array('key' => 'sprt_d', 'status' => $none, 'decision' => 'site'), $owner) === 'skipped',
	'a "not now" answer is skipped');
SetupSteps::recordDecision('sprt_e', (int)$owner->key);
check(SetupProgressReport::stateOf(array('key' => 'sprt_e', 'status' => $green, 'decision' => 'user', 'real_status' => $none), $owner) === 'skipped',
	'green only because it was declined is skipped, read for the owner');
check(SetupProgressReport::stateOf(array('key' => 'sprt_f', 'status' => function () { throw new RuntimeException('x'); }), $owner) === 'open',
	'a status that throws reads as open, never a fatal');

// ======================================================================
section('The whole report');
// ======================================================================
SetupSteps::register('sprt_inactive', array('title' => 'Hidden', 'scope' => 'site', 'order' => 990,
	'status' => $green, 'active' => function () { return false; }));
SetupSteps::register('sprt_request', array('title' => 'By request', 'scope' => 'site', 'order' => 991,
	'status' => $green, 'report_from_request' => true));
SetupSteps::register('sprt_open', array('title' => 'Open one', 'scope' => 'site', 'order' => 992, 'status' => $none));
$report = SetupProgressReport::build($owner, null);
$keys = array_column($report['steps'], 'state', 'key');
check(isset($keys['welcome']) && isset($keys['beta_permissions']), 'the core steps are in it');
check(!isset($keys['sprt_inactive']), 'a step whose active predicate says no is left out');
check(!isset($keys['sprt_request']), 'outside a request, a request-bound step with no earlier state is left out');
check(($keys['sprt_open'] ?? '') === 'open', 'an open step is open');
$report = SetupProgressReport::build($owner, array('steps' => array(array('key' => 'sprt_request', 'state' => 'done'))));
check((array_column($report['steps'], 'state', 'key')['sprt_request'] ?? '') === 'done', 'and with one, it keeps it');
check(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $report['checked']) === 1, 'the report says when, in UTC');
$shape_ok = true;
foreach ($report['install'] as $line) {
	if (array_keys($line) !== array('key', 'outcome') || !in_array($line['outcome'], SetupProgressReport::OUTCOMES, true)) {
		$shape_ok = false;
	}
}
check($shape_ok, 'an install line is its key and outcome word, never its text');
foreach ($report['steps'] as $row) {
	if (array_keys($row) !== array('key', 'state') || !in_array($row['state'], SetupProgressReport::STATES, true)) {
		$shape_ok = false;
	}
}
check($shape_ok, 'a step is its key and state word, nothing else');

for ($i = 0; $i < 45; $i++) {
	SetupSteps::register('sprt_many_' . $i, array('title' => 'Many', 'scope' => 'site', 'order' => 1000 + $i, 'status' => $none));
}
check(count(SetupProgressReport::build($owner, null)['steps']) === SetupProgressReport::STEPS_MAX, 'at most 40 steps');

// ======================================================================
section('Recorded only when it changed');
// ======================================================================
Setting::put(SetupProgressReport::SETTING, '');
SetupProgressReport::record();
$first = $stored();
check($first !== null && $first !== '' && is_array(json_decode($first, true)), 'record() stores the report');
sleep(1);
SetupProgressReport::record();
check($stored() === $first, 'a second record with nothing changed leaves it as it was, time and all');
check(SetupProgressReport::stored() !== null, 'and stored() reads it back');
$task_src = (string)file_get_contents(PathHelper::getIncludePath('tasks/PluginHealthReport.php'));
check(strpos($task_src, 'SetupProgressReport::record()') !== false, 'the hourly task records it too');

harness_finish();
