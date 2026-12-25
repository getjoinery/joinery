<?php
/** @joinery-test
 * name: harness_crash_report
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/tests/lib/harness.php]
 */
/**
 * A test that dies of an uncaught throwable says which one.
 *
 * The platform's handler takes an uncaught throwable, records it and exits,
 * so error_get_last() is empty when the harness's shutdown report runs; the
 * report read 'no error captured', and a suite that crashed once under the
 * gate left nothing to read. What this pins: the failing check names the
 * throwable's class, message and place, and the line of the test that led
 * to it, and the run still ends as a failure.
 *
 * Run: php tests/unit/harness_crash_report_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('An uncaught throwable is named in the crash report');
$dir = harness_scratch_dir('harness_crash_report');
$child = $dir . '/crash_child_test.php';
file_put_contents($child, "<?php\nrequire " . var_export(PathHelper::getSiteRoot() . '/public_html/tests/lib/harness.php', true) . ";\n"
	. "harness_boot(array('name' => 'crash_child', 'tier' => 'safe', 'env' => 'any', 'needs' => array()));\n"
	. "section('one');\ncheck(true, 'before the throw');\n"
	. "function crash_child_inner() { throw new RuntimeException('the fixture went wrong'); }\n"
	. "crash_child_inner();\nharness_finish();\n");
$out = array();
exec('php ' . escapeshellarg($child) . ' 2>&1', $out, $rc);
$text = implode("\n", $out);
check($rc !== 0, 'the run ends as a failure', 'exit ' . $rc);
check(strpos($text, 'test crashed before harness_finish()') !== false, 'the crash is a failing check');
check(strpos($text, 'RuntimeException: the fixture went wrong at ' . $child . ':6') !== false,
	'it names the class, the message and where it was thrown', substr($text, -600));
check(strpos($text, ', from ' . $child . ':7') !== false, 'and the line of the test that led there', substr($text, -600));
check(strpos($text, 'no error captured') === false, 'never no error captured');

section('With no other handler installed, PHP\'s own fatal follows, once');
// The platform's handler is cleared after boot: the harness's handler notes
// the throwable and throws it again, which must reach PHP and not itself.
$bare = $dir . '/crash_bare_test.php';
file_put_contents($bare, "<?php\nrequire " . var_export(PathHelper::getSiteRoot() . '/public_html/tests/lib/harness.php', true) . ";\n"
	. "set_exception_handler(null);\n"
	. "harness_boot(array('name' => 'crash_bare', 'tier' => 'safe', 'env' => 'any', 'needs' => array()));\n"
	. "section('one');\ncheck(true, 'before the throw');\n"
	. "throw new RuntimeException(str_repeat('long message ', 100));\n");
$out = array();
exec('php ' . escapeshellarg($bare) . ' 2>&1', $out, $rc);
$text = implode("\n", $out);
check($rc !== 0 && strpos($text, 'Maximum call stack') === false, 'the run fails without the handler calling itself', 'exit ' . $rc . ' ' . substr($text, 0, 200));
check(strpos($text, 'test crashed before harness_finish()') !== false && strpos($text, 'RuntimeException: long message') !== false,
	'and the crash report still names the throwable', substr($text, -400));
check(preg_match('/RuntimeException: (long message ){20,}[^\n]{0,20}\.\.\.$/m', $text) === 1
	&& strpos($text, str_repeat('long message ', 40) . 'at ') === false, 'a long message is cut short in the report');

section('What was to run at the end of the process still runs after a crash');
// The report ends the process, and an exit() in a shutdown function stops the
// ones registered after it: here the suite's own, and one that registers another.
foreach (array('a throw' => "throw new RuntimeException('late');", 'an early exit(0)' => 'exit(0);') as $how => $end) {
	$late = $dir . '/crash_late_test.php';
	file_put_contents($late, "<?php\nrequire " . var_export(PathHelper::getSiteRoot() . '/public_html/tests/lib/harness.php', true) . ";\n"
		. "harness_boot(array('name' => 'crash_late', 'tier' => 'safe', 'env' => 'any', 'needs' => array()));\n"
		. "harness_defer(function () { echo \"TEARDOWN\\n\"; });\n"
		. "register_shutdown_function(function () { echo \"OWN\\n\"; register_shutdown_function(function () { echo \"NESTED\\n\"; }); });\n"
		. "check(true, 'before the end');\n" . $end . "\n");
	$out = array();
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($late) . ' 2>&1', $out, $rc);
	$text = implode("\n", $out);
	check(array_values(array_intersect($out, array('TEARDOWN', 'OWN', 'NESTED'))) === array('TEARDOWN', 'OWN', 'NESTED'),
		"after $how: the teardown, then the suite's own, then what that one registered", substr($text, -400));
	check($rc === 1 && preg_match_all('/^PASSED: \d+   FAILED: 1 /m', $text) === 1, "after $how: it is a failure, reported once", 'exit ' . $rc . ' ' . substr($text, -300));
}

section('Half a character in a detail does not lose the result');
$half = $dir . '/half_character_test.php';
file_put_contents($half, "<?php\nrequire " . var_export(PathHelper::getSiteRoot() . '/public_html/tests/lib/harness.php', true) . ";\n"
	. "harness_boot(array('name' => 'half_character', 'tier' => 'safe', 'env' => 'any', 'needs' => array()));\n"
	. "section('one');\ncheck(false, 'a failing check', substr('caf\xC3\xA9', 0, 4));\nharness_finish();\n");
$out = array();
exec('php ' . escapeshellarg($half) . ' --json 2>&1', $out, $rc);
$at = strpos(implode("\n", $out), JOINERY_RESULT_SENTINEL);
$result = $at === false ? null : json_decode(substr(implode("\n", $out), $at + strlen(JOINERY_RESULT_SENTINEL)), true);
check(is_array($result) && ($result['stats']['failed'] ?? null) === 1, 'the runner still reads which check failed', substr(implode(' ', $out), -200));

harness_finish();
