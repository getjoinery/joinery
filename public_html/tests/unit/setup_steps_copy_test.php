<?php
/** @joinery-test
 * name: setup_steps_copy
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * SetupSteps::copyFor — a step's intro copy may be a plain string or a
 * callable evaluated against live state. These pin the contract: strings
 * pass through, callables run, and a callable that throws reads as ''
 * rather than a fatal, matching how statusFor treats its predicates.
 * The Finish later line (dismissLineFor) follows the same contract, and the
 * Email step's line says what is actually missing.
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/SetupSteps.php'));

section('String copy passes through');
check(SetupSteps::copyFor(array('key' => 't', 'copy' => 'plain intro'), null) === 'plain intro',
	'a string copy is returned as-is');
check(SetupSteps::copyFor(array('key' => 't'), null) === '',
	'a step with no copy reads as empty');

section('Callable copy is evaluated');
check(SetupSteps::copyFor(array('key' => 't', 'copy' => function (?User $viewer): string {
	return 'computed intro';
}), null) === 'computed intro', 'a callable copy returns its computed string');

section('A throwing callable never fatals the wizard');
check(SetupSteps::copyFor(array('key' => 't', 'copy' => function (?User $viewer): string {
	throw new RuntimeException('boom');
}), null) === '', 'it reads as empty copy instead');

section('The mail_send step uses a callable copy');
$step = SetupSteps::get('mail_send');
check(is_array($step) && is_callable($step['copy'] ?? null),
	'mail_send derives its intro from live state',
	'the step must not ask a configured site to pick a provider');

section('A step may take its place from live state');
SetupSteps::register('zz_order_probe', array('title' => 'Probe', 'scope' => 'user',
	'order' => function (): int { return -5; }, 'status' => function (?User $viewer): string { return 'none'; }));
$keys = array_column(SetupSteps::steps(), 'key');
check(($keys[0] ?? '') === 'zz_order_probe', 'a callable order is called and sorts the step by what it returns',
	implode(',', array_slice($keys, 0, 3)));
check(is_int(SetupSteps::steps()[0]['order']), 'and steps() hands back the resolved number, not the callable');

// A site its management node backs up runs no backup until the owner's key
// exists, so there the key step comes early: right after sign-in security,
// because saving the key needs an administrator with a second factor.
$backups = SetupSteps::get('backups');
check(is_callable($backups['order'] ?? null), 'the Backups step decides its place from whether the site is managed');
check(call_user_func($backups['order']) === (ManagementNodeStatus::backs_up_this_site() ? 11 : 80),
	'early (11, after sign-in security at 10) on a managed site, near the end (80) otherwise');
check(SetupSteps::get('signin_security')['order'] < 11 && SetupSteps::get('https')['order'] < 11,
	'the second factor saving the key needs, and the secure connection generating it needs, both come first');

section('A managed site is backed up by its management node only when that node keeps backups for it');
harness_set_setting_mem('agent_join_state', json_encode(array('status' => 'connected', 'manager_url' => 'https://plane.example')));
harness_set_setting_mem('hosted_plan_allowances', '');
harness_set_setting_mem('manager_backups', '');
check(ManagementNodeStatus::is_managed() && ManagementNodeStatus::backs_up_this_site(), 'a managed site, by default, is');
harness_set_setting_mem('manager_backups', 'none');
require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
if (BackupHistory::manager_coverage() === null) {
	check(!ManagementNodeStatus::backs_up_this_site(), 'one installed with manager_backups none is not: its owner chooses where backups go');
	harness_set_setting_mem('hosted_plan_allowances', json_encode(array(array('label' => 'Backups', 'used' => '1 GB', 'service' => 'shelf'))));
	check(ManagementNodeStatus::backs_up_this_site(), 'until it rents backup storage after all');
}
harness_set_setting_mem('agent_join_state', '');
check(!ManagementNodeStatus::backs_up_this_site(), 'a site no management node manages never is');

section('The Finish later line');
check(SetupSteps::dismissLineFor(array('key' => 't', 'title' => 'Thing', 'dismiss_line' => 'fixed line'), null) === 'fixed line',
	'a string line is returned as-is');
check(SetupSteps::dismissLineFor(array('key' => 't', 'title' => 'Thing'), null) === 'Thing is not set up.',
	'a step with no line reads as its title, not set up');
check(SetupSteps::dismissLineFor(array('key' => 't', 'title' => 'Thing', 'dismiss_line' => function (?User $viewer): string {
	throw new RuntimeException('boom');
}), null) === 'Thing is not set up.', 'a throwing line falls back to the generic one');

$mail = SetupSteps::get('mail_send');
check(is_callable($mail['dismiss_line'] ?? null), 'the Email step words its line from live state');
if (!HostedPlanNotice::includedMailPending()) {
	// A blank in-memory setting reads through to the table, so a sender that
	// cannot send is an invalid one, not an empty one.
	harness_set_setting_mem('defaultemail', 'not-an-address');
	check(SetupSteps::dismissLineFor($mail, null) === 'Email is not set up for this site yet.',
		'a site that cannot send is told email is not set up', SetupSteps::dismissLineFor($mail, null));
	harness_set_setting_mem('defaultemail', 'hello@example.org');
	if ((string)Globalvars::get_instance()->get_setting('email_test_send_last_success') === '') {
		check(SetupSteps::dismissLineFor($mail, null) === 'Email is set up; no test message has been sent yet.',
			'a site that sends but sent no test is told only that', SetupSteps::dismissLineFor($mail, null));
	} else {
		harness_skip('a site that sends but sent no test is told only that',
			'this box has sent a test, and a safe test cannot blank the setting');
	}
	harness_set_setting_mem('email_test_send_last_success', '2026-11-28 12:00:00');
	$waiting = null;
	foreach (SetupSteps::receivingMailboxes() as $row) {
		if (!$row['ok']) { $waiting = $row; break; }
	}
	$want = $waiting === null ? 'Email is not set up for this site yet.'
		: 'Email sends, but mail to ' . $waiting['address'] . ' cannot arrive yet (' . $waiting['note'] . ').';
	check(SetupSteps::dismissLineFor($mail, null) === $want,
		'after a test, a mailbox that cannot receive is named with why', SetupSteps::dismissLineFor($mail, null));
}

harness_finish();
