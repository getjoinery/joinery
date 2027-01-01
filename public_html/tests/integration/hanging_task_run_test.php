<?php
/** @joinery-test
 * name: hanging_task_run
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A scheduled task's run that hangs is found and ended; no other is.
 *
 * A program of this test holds a task's lock the way a run does and then works
 * without an end, or waits for the database. HangingTaskRun::end() ends the first
 * after its quiet time, and leaves the second, one that says it is at work, and one
 * that is not quiet yet. No program is ended that is no PHP program. That
 * the runner asks, and what it writes down, is in scheduled_task_crash_containment.
 *
 * Run: php tests/run.php db --filter=hanging_task_run
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();

// The child of this test: hold the lock of one task, then do as told.
if (($argv[1] ?? '') === 'child') {
	if ($argv[3] !== 'unsigned') { HangingTaskRun::sign(); }
	if ($argv[3] === 'stranger') {
		$db->prepare("SELECT set_config('application_name', ?, false)")->execute(array(HangingTaskRun::SIGNATURE . $argv[4]));
	}
	$db->prepare('SELECT pg_advisory_lock(hashtext(?))')->execute(array($argv[2]));
	echo "held\n";
	flush();
	pcntl_signal(SIGTERM, $argv[3] === 'deaf' ? SIG_IGN : SIG_DFL); // the harness has one of its own
	if ($argv[3] === 'asks') { $db->query('SELECT pg_sleep(20)'); }
	// The two that hand one message to many servers. Nothing leaves this machine: nobody answers the first, and a
	// stand-in answers the second. Each SES setting holds something: a blank one is looked up in the database again.
	$smtp = new SmtpConfig();
	$smtp->host = '127.0.0.1';
	$smtp->port = 1;
	foreach (array('ses_access_key_id' => 'x', 'ses_secret_access_key' => 'x', 'ses_configuration_set' => 'x', 'ses_region' => 'eu-west-2') as $name => $value) {
		harness_set_setting_mem($name, $value);
	}
	ProviderHttp::useTestHandler(GuzzleHttp\HandlerStack::create(function () {
		return GuzzleHttp\Promise\Create::promiseFor(new GuzzleHttp\Psr7\Response(200, array(), '{"MessageId":"x"}'));
	}));
	$relay = array('smtp' => new SmtpProvider($smtp), 'ses' => new SesProvider())[$argv[3]] ?? null;
	for ($end = microtime(true) + 20; microtime(true) < $end;) { // not for ever, should the test fail
		if ($relay) { $relay->relayRawMessage("Subject: x\r\n\r\nx", 'a@b.example', array('c@d.example')); usleep(100000); }
		if (in_array($argv[3], array('at work', 'unsigned'), true)) { HangingTaskRun::atWork(); usleep(100000); }
	}
	exit(0);
}

/** A run of its own: [the task's name, its process, its output]. */
$hold = function (string $how, string $of = ''): array {
	$name = 'harness hang ' . $how . ' ' . getmypid();
	$process = proc_open(array(PHP_BINARY, __FILE__, 'child', $name, $how, $of), array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	harness_defer(function () use ($process) { if (is_resource($process)) { @proc_terminate($process, 9); @proc_close($process); } });
	check(trim((string)fgets($pipes[1])) === 'held', "a run ($how) holds its task's lock");
	return array($name, $process, $pipes[1]);
};
$runs = function ($process): bool { return (bool)proc_get_status($process)['running']; };
$lock_free = function (string $name) use ($db): bool {
	$q = $db->prepare('SELECT pg_try_advisory_lock(hashtext(?))');
	for ($i = 0; $i < 100; $i++, usleep(20000)) {
		$q->execute(array($name));
		if ($q->fetchColumn()) { $db->prepare('SELECT pg_advisory_unlock(hashtext(?))')->execute(array($name)); return true; }
	}
	return false;
};

$works = $hold('works');
$deaf = $hold('deaf');
$asks = $hold('asks');
$unsigned = $hold('unsigned');
$at_work = $hold('at work');
$hands_over = array('smtp' => $hold('smtp'), 'ses' => $hold('ses'));
$other = proc_open(array('sleep', '30'), array(), $no_pipes);
harness_defer(function () use ($other) { if (is_resource($other)) { @proc_terminate($other, 9); @proc_close($other); } });
$stranger = $hold('stranger', (string)proc_get_status($other)['pid']);
usleep(1200000);

section('Which run hangs');
check(HangingTaskRun::end('harness hang nobody ' . getmypid(), 1) === null, 'a task nobody runs has none to end');
check(HangingTaskRun::end($works[0], 600) === null && $runs($works[1]), 'a run that is quiet for a second is left alone when it may be quiet for ten minutes');
check(HangingTaskRun::end($asks[0], 1) === null && $runs($asks[1]), 'so is one whose question the database is still working on');
check(HangingTaskRun::end($at_work[0], 1) === null && $runs($at_work[1]), 'and one that says it is at work');
foreach ($hands_over as $way => $run) {
	check(HangingTaskRun::end($run[0], 1) === null && $runs($run[1]), "as one does that hands a message from server to server ($way)");
}

section('It is ended');
$quiet = HangingTaskRun::end($works[0], 1);
check($quiet !== null && $quiet >= 1 && $quiet < 60, 'after its quiet time, and how long it was quiet is told', var_export($quiet, true));
check(!$runs($works[1]) && $lock_free($works[0]), 'the program is gone and the lock is free');
HangingTaskRun::end($deaf[0], 1);
check(!$runs($deaf[1]) && $lock_free($deaf[0]), 'also one that does not listen when it is asked to end');
check($runs($asks[1]), 'and nobody else\'s');
check(HangingTaskRun::end($unsigned[0], 1) !== null && $lock_free($unsigned[0]), 'of a run that did not say who it is, the lock at least is freed');
check(HangingTaskRun::end($stranger[0], 1) !== null && $lock_free($stranger[0]) && $runs($other), 'and where the number belongs to another program by now, that one is left alone');

harness_finish();
