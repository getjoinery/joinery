<?php
/** @joinery-test
 * name: tests_run_result
 * tier: db
 * env: any
 * needs: []
 * covers: [public_html/logic/tests_run_logic.php, public_html/logic/tests_run_result_logic.php, public_html/tests/index.php]
 */
/**
 * The dashboard starts a run in the background and asks for its outcome, so no
 * request is held open past a proxy's timeout. tests_run_result names a run
 * only by the id tests_run makes, answers not done while the run goes on, and
 * returns the runner's contract once it has finished.
 *
 * Run: php tests/functional/tests_run_result_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('logic/tests_run_logic.php'));
require_once(PathHelper::getIncludePath('logic/tests_run_result_logic.php'));

$admin = make_user('tests_run_result', 10);
$session = SessionControl::get_instance();
$session->store_session_variables($admin);
harness_defer(function () { $_SESSION = array(); });

$dir = tests_run_dir(rtrim(PathHelper::getIncludePath(''), '/'));
check($dir !== null && is_writable($dir), 'the runs folder exists and the group can write it', (string)$dir);
if ($dir === null || !is_writable($dir)) { harness_finish(); }

$id = bin2hex(random_bytes(8));
$base = $dir . '/' . $id;
harness_defer(function () use ($base) {
	foreach (array('.part', '.json', '.err', '.exit', '.pid') as $ext) { @unlink($base . $ext); }
});

section('Only an id tests_run makes names a run');
foreach (array('', '../../config/Globalvars_site', 'ABCDEF0123456789', str_repeat('a', 17)) as $bad) {
	$r = tests_run_result_logic(array('run_id' => $bad));
	check($r->error !== null, 'refuses run_id ' . json_encode($bad));
}
$r = tests_run_result_logic(array('run_id' => bin2hex(random_bytes(8))));
check($r->error !== null && strpos($r->error, 'Unknown test run') === 0, 'a run never started here is unknown');

section('A run still going answers not done');
file_put_contents($base . '.part', '');
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error === null && ($r->data['done'] ?? null) === false, 'not done while only the .part file exists');

file_put_contents($base . '.pid', getmypid() . "\n");
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error === null && ($r->data['done'] ?? null) === false, 'not done while its process is alive');

section('A run whose process is gone is reported as stopped');
// A process id no process holds: one past the kernel's ceiling.
$gone = (int)trim((string)@file_get_contents('/proc/sys/kernel/pid_max')) + 1;
file_put_contents($base . '.pid', $gone . "\n");
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error !== null && strpos($r->error, 'stopped without a result') !== false, 'says the run stopped', (string)$r->error);

@unlink($base . '.pid');
touch($base . '.part', time() - 120);
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error !== null && strpos($r->error, 'stopped without a result') !== false, 'a launch with no id after a minute is stopped too', (string)$r->error);
touch($base . '.part');
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error === null && ($r->data['done'] ?? null) === false, 'a launch with no id yet, just started, is still starting');

section('A finished run returns the runner\'s contract');
$contract = array('status' => 'pass', 'results' => array(array('path' => 'tests/x_test.php', 'status' => 'pass')));
file_put_contents($base . '.json', json_encode($contract));
file_put_contents($base . '.exit', "0\n");
@unlink($base . '.part');
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error === null && ($r->data['done'] ?? null) === true, 'done once the .json file is there');
check(($r->data['run'] ?? null) === $contract, 'the contract comes back as the runner wrote it');
check(($r->data['exit'] ?? null) === 0, 'with the runner\'s exit code');

section('Output that is not a contract is an error, with the runner\'s stderr');
file_put_contents($base . '.json', 'Fatal error: boom');
file_put_contents($base . '.err', 'PHP Fatal error: boom in run.php');
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error !== null && strpos($r->error, 'boom in run.php') !== false, 'names the runner\'s stderr', (string)$r->error);

section('Someone below superadmin is refused');
$member = make_user('tests_run_result_member', 0);
$session->store_session_variables($member);
$r = tests_run_result_logic(array('run_id' => $id));
check($r->error !== null, 'a member cannot read a run');

section('The page polls instead of holding a request open');
$page = (string)file_get_contents(PathHelper::getIncludePath('tests/index.php'));
check(strpos($page, "callAction('tests_run_result'") !== false, 'the page asks tests_run_result for the outcome');
check(strpos($page, '$cli_only') === false, 'no suite is held back to the terminal for its length');

harness_finish();
