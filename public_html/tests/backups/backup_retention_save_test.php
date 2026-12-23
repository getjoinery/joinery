<?php
/** @joinery-test
 * name: backup_retention_save
 * tier: test-db
 * env: any
 * needs: [test-db]
 * covers: [public_html/adm/logic/admin_backups_logic.php, public_html/includes/BackupRunner.php, public_html/settings.json]
 */
/**
 * How long backups are kept, as the Backups page saves it: a blank box is the
 * shipped window, a typed whole number is that number, and anything else is
 * refused and saves nothing. A window nobody typed deletes backups. The days
 * before a fresh full and between verifications follow the same rule.
 *
 * @version 1.2 - a stored "-1" or ".5" reads as the shipped number of days, never as never
 * @version 1.1 - the full interval and the verify interval
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
harness_test_mode();

$admin = make_user('BkRetention', 10);
if (session_status() === PHP_SESSION_NONE) { @session_start(); }
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 10;
$session = SessionControl::get_instance();
foreach (array('backup_retention_days', 'backup_local_retention_days', 'backup_full_interval_days', 'backup_verify_every_days') as $name) {
	$was = (string)get_setting_raw($name);
	harness_defer(function () use ($name, $was) { Setting::put($name, $was); });
}

$stored = function (string $name): string {
	return (string)get_setting_raw($name);
};
/** Post one action of the page; what it told the admin. */
$save = function (string $action, array $boxes) use ($session): string {
	$session->mark_shown($session->get_messages('/admin/admin_backups'));
	$session->clear_clearable_messages();
	$result = harness_call_logic('adm/logic/admin_backups_logic.php', 'admin_backups_logic',
		array('action' => $action) + $boxes, 'POST');
	$words = array();
	foreach ($session->get_messages('/admin/admin_backups') as $m) { $words[] = $m->message; }
	return (string)$result->redirect . ' ' . implode(' | ', $words);
};

foreach (array('save_schedule' => 'a site that takes its own backups', 'save_retention' => 'a managed site') as $action => $who) {
	section('Days of backups kept offsite, saved by ' . $who);
	Setting::put('backup_retention_days', '28');
	$save($action, array('backup_retention_days' => ''));
	check($stored('backup_retention_days') === '', 'a cleared box is stored blank', $stored('backup_retention_days'));
	check(BackupRunner::keep_days() === 28, 'and keeps the shipped 28 days, never one', (string)BackupRunner::keep_days());
	$save($action, array('backup_retention_days' => ' 90 '));
	check($stored('backup_retention_days') === '90' && BackupRunner::keep_days() === 90, 'a whole number is kept as typed');
	foreach (array('four weeks', '0', '-5', '1.5', '30 days') as $bad) {
		$said = $save($action, array('backup_retention_days' => $bad));
		check($stored('backup_retention_days') === '90', '"' . $bad . '" saves nothing', $stored('backup_retention_days'));
		check(strpos($said, 'Nothing was saved. Days of backups to keep offsite: ') !== false, '  and the page says so, naming the box', $said);
	}
	check(strpos($save($action, array('backup_retention_days' => '1')), 'aved') !== false
		&& BackupRunner::keep_days() === 1, 'one day is still there for who types it');
}

section('What clean-ups have not finished, given to the page');
BackupCleanup::$base_for_tests = harness_scratch_dir('retention_save');
foreach (array(4, 0) as $days_ago) { BackupCleanup::note(BackupCleanup::$base_for_tests, array('old backups' => 'HTTP 403'), time() - $days_ago * 86400); }
$given = harness_call_logic('adm/logic/admin_backups_logic.php', 'admin_backups_logic', array(), 'GET')->data['cleanup'] ?? null;
check(is_array($given) && array_keys($given) === array('site') && ($given['site']['old backups']['why'] ?? '') === 'HTTP 403',
	'the part and why, for the profile whose clean-up it is and no other', json_encode($given));
BackupCleanup::$base_for_tests = null;

section('Days kept on this machine');
$save('save_schedule', array('backup_local_retention_days' => ''));
check($stored('backup_local_retention_days') === '', 'a cleared box is stored blank', $stored('backup_local_retention_days'));
check(BackupRunner::keep_local_days() === 7, 'and reads as the shipped 7 days, not as never');
$save('save_schedule', array('backup_local_retention_days' => '0'));
check($stored('backup_local_retention_days') === '0' && BackupRunner::keep_local_days() === 0, 'a typed 0 still means never delete');
$save('save_schedule', array('backup_local_retention_days' => '14'));
$said = $save('save_schedule', array('backup_local_retention_days' => 'a week', 'backup_retention_days' => '60'));
check($stored('backup_local_retention_days') === '14' && BackupRunner::keep_days() === 1,
	'one refused box saves none of the form', $stored('backup_local_retention_days') . '/' . BackupRunner::keep_days());
check(strpos($said, 'Days to keep backups on this machine: Enter a whole number of days') !== false, '  and names the box', $said);

$intervals = array(
	'backup_full_interval_days' => array('BackupRunner::full_interval_days', 'Days before a fresh full backup'),
	'backup_verify_every_days'  => array('BackupRunner::verify_every_days', 'Days between backup verifications (0 = never)'),
);
foreach ($intervals as $name => list($read, $label)) {
	section($label);
	$save('save_schedule', array($name => ''));
	check($stored($name) === '' && call_user_func($read) === 7, 'a cleared box is stored blank and reads as the shipped 7 days', $stored($name) . '/' . call_user_func($read));
	$save('save_schedule', array($name => '0'));
	check($stored($name) === '0' && call_user_func($read) === 0, 'a typed 0 still means never', $stored($name) . '/' . call_user_func($read));
	$save('save_schedule', array($name => '14'));
	check($stored($name) === '14' && call_user_func($read) === 14, 'a whole number is kept as typed', $stored($name) . '/' . call_user_func($read));
	foreach (array('weekly', '-1', '1.5', '7 days') as $bad) {
		$said = $save('save_schedule', array($name => $bad));
		check($stored($name) === '14', '"' . $bad . '" saves nothing', $stored($name));
		check(strpos($said, 'Nothing was saved. ' . $label . ': Enter a whole number of days') !== false, '  and the page says so, naming the box', $said);
	}
	foreach (array('weekly', '-1', '.5', '1e1') as $bad) {
		Setting::put($name, $bad);
		check(call_user_func($read) === 7, '"' . $bad . '" already stored reads as the shipped 7 days', (string)call_user_func($read));
	}
}
// What runs by them: the lock that must outlast a chain, and the verification task.
check(BackupTarget::suggested_lock_days() === 1 + 7, 'the suggested lock covers the full interval a run goes by', (string)BackupTarget::suggested_lock_days());
require_once(PathHelper::getIncludePath('tasks/BackupVerify.php'));
$said = (new BackupVerify())->dryRun(array());
check(strpos($said['message'], 'switched off') === false, 'and the verification task does not take words for never', $said['message']);

section('A window already stored that is not a number');
Setting::put('backup_retention_days', 'four weeks');
Setting::put('backup_local_retention_days', 'a week');
check(BackupRunner::keep_days() === 28 && BackupRunner::keep_local_days() === 7, 'reads as the shipped windows');
foreach (array('-1', '.5') as $bad) {
	Setting::put('backup_retention_days', $bad);
	Setting::put('backup_local_retention_days', $bad);
	check(BackupRunner::keep_days() === 28 && BackupRunner::keep_local_days() === 7, '"' . $bad . '" too: not one day, and not never',
		BackupRunner::keep_days() . '/' . BackupRunner::keep_local_days());
}
Setting::put('backup_retention_days', '');
Setting::put('backup_full_interval_days', '7');
Globalvars::get_instance()->forget_setting('backup_full_interval_days');
check(BackupTarget::suggested_lock_days() === 35, 'the suggested lock covers the window a blank means', (string)BackupTarget::suggested_lock_days());
$declared = json_decode((string)file_get_contents(PathHelper::getIncludePath('settings.json')), true);
$defaults = array_column($declared['settings'] ?? $declared, 'default', 'name');
check(($defaults['backup_retention_days'] ?? '') === (string)BackupRunner::DEFAULT_KEEP_DAYS
	&& ($defaults['backup_local_retention_days'] ?? '') === (string)BackupRunner::DEFAULT_KEEP_LOCAL_DAYS,
	'both shipped windows are the ones settings.json declares');
check(($defaults['backup_full_interval_days'] ?? '') === (string)BackupRunner::DEFAULT_FULL_INTERVAL_DAYS
	&& ($defaults['backup_verify_every_days'] ?? '') === (string)BackupSafety::DEFAULT_VERIFY_EVERY_DAYS,
	'and so are both shipped intervals');
harness_finish();
