<?php
/** @joinery-test
 * name: reboot_when_quiet_withdraw
 * tier: test-db
 * env: any
 * needs: []
 * covers: [plugins/server_manager/includes/RebootWhenQuietRunner.php]
 */
/**
 * What Reboot When Quiet queued and no agent took is withdrawn
 * (RebootWhenQuietRunner::withdraw_untaken()): a waiting reboot runs at whatever
 * moment its machine comes back, and holds every other machine until then.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/reboot_when_quiet_withdraw_test.php
 *
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$now = time();
$suffix = getmypid() . '-' . random_int(1000, 9999);
$node = function (string $tag, int $heard) use ($suffix) {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name("withdraw $suffix $tag"));
	$n->set('mgn_slug', "harnesstest-rwq-$suffix-$tag");
	$n->set('mgn_host', '127.0.0.1');
	$n->set('mgn_enabled', true);
	$n->set('mgn_uptime_enabled', false);
	$n->set('mgn_agent_public_key', "k-$suffix-$tag");
	$n->set('mgn_agent_version', AgentVocabulary::FLOOR);
	$n->set('mgn_agent_last_poll', gmdate('Y-m-d H:i:s', $heard));
	$n->save();
	$n->load();
	harness_register_model('ManagedNode', $n->key);
	return $n;
};
$job = function ($n, string $type, int $asked, ?string $by = 'reboot_when_quiet', string $status = 'pending') {
	$j = new ManagementJob(NULL);
	$j->set('mjb_mgn_managed_node_id', $n->key);
	$j->set('mjb_job_type', $type);
	$j->set('mjb_status', $status);
	$j->set('mjb_commands', json_encode(array('primitive' => $type, 'params' => new stdClass())));
	if ($by !== null) { $j->set('mjb_parameters', json_encode(array('automatic' => $by))); }
	$j->set('mjb_create_time', gmdate('Y-m-d H:i:s', $asked));
	$j->save();
	harness_register_model('ManagementJob', $j->key);
	return (int)$j->key;
};
$status = function (int $id) { return (string)(new ManagementJob($id, TRUE))->get('mjb_status'); };

section('What is withdrawn, and what stays');
$gone = $node('silent', $now - 3 * 86400);
$here = $node('heard', $now - 20);
$silent_reboot = $job($gone, 'reboot_machine', $now - 600);
$silent_ask    = $job($gone, 'quiet_check', $now - 600);
$pressed       = $job($gone, 'reboot_machine', $now - 700, null);
$running       = $job($gone, 'reboot_machine', $now - 800, 'reboot_when_quiet', 'running');
$old           = $job($here, 'reboot_machine', $now - 25 * 3600);
$fresh         = $job($here, 'quiet_check', $now - 600);

check(RebootWhenQuietRunner::withdraw_untaken(array((int)$gone->key), $now) >= 3, 'the untaken ones are cancelled');
check($status($silent_reboot) === 'cancelled' && $status($silent_ask) === 'cancelled', 'a reboot and an ask waiting on a silent agent');
$why = (string)(new ManagementJob($silent_reboot, TRUE))->get('mjb_error_message');
check(strpos($why, 'did not take this') !== false, 'the job says why', $why);
check($status($old) === 'cancelled', 'one a day old, though its agent is checking in');
check($status($fresh) === 'pending', 'ten minutes old with its agent checking in: it stays');
check($status($pressed) === 'pending', 'a reboot a person pressed stays');
check($status($running) === 'running', 'one the agent has taken stays');
check(RebootWhenQuietRunner::withdraw_untaken(array(), $now) === 0, 'with no silent node and nothing old, nothing is cancelled');

section('The other machines');
$q = $node('queued', $now - 3 * 86400);
$job($q, 'reboot_machine', $now - 600);
check(JobResultProcessor::last_reboot($q)['status'] === 'pending', 'a waiting reboot counts as one under way');
RebootWhenQuietRunner::withdraw_untaken(array((int)$q->key), $now);
check(!in_array(JobResultProcessor::last_reboot($q)['status'], array('pending', 'queued', 'running'), true)
		&& !JobResultProcessor::reboot_awaited($q), 'withdrawn, it no longer holds the rest');
$src = file_get_contents(__DIR__ . '/../includes/RebootWhenQuietRunner.php');
check(strpos($src, 'self::withdraw_untaken($silent, $now);') < strpos($src, 'JobResultProcessor::reboot_awaited($n)')
		&& strpos($src, 'self::withdraw_untaken($silent, $now);') !== false, 'a pass withdraws before it asks whether a reboot is under way');

harness_finish();
