<?php
/** @joinery-test
 * name: core_audit_1207_fixes
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Fixes from the 12-07 core audit that can be checked without a database:
 * a time field's selects carry the field's state, a display name with a comma
 * stays one recipient, child processes start the CLI php, and the error log's
 * time format is a date() format.
 *
 * Run: php tests/unit/core_audit_1207_fixes_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A time field\'s three selects carry the field\'s state');

$fw = new FormWriterV2HTML5('t1');
ob_start();
$fw->timeinput('start_time', 'Start', array('required' => true, 'disabled' => true));
$html = ob_get_clean();
check(preg_match_all('/<select[^>]*\bdisabled\b[^>]*\brequired\b/', $html) === 3, 'all three selects are disabled and required', substr($html, 0, 400));
$fw2 = new FormWriterV2HTML5('t2');
ob_start();
$fw2->timeinput('end_time', 'End', array());
$plain = ob_get_clean();
check(strpos($plain, ' required') === false && strpos($plain, ' disabled') === false, 'a plain time field adds neither');

section('A display name with a comma or quote is one recipient');

$fmt = new ReflectionMethod('MailgunProvider', 'formatAddress');
$mg = (new ReflectionClass('MailgunProvider'))->newInstanceWithoutConstructor();
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => 'Jo Smith')) === 'Jo Smith <a@b.c>', 'a plain name is left as it is');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => 'Smith, Jo')) === '"Smith, Jo" <a@b.c>', 'a name with a comma is quoted');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => 'A "B" \\ C')) === '"A \\"B\\" \\\\ C" <a@b.c>', 'quotes and backslashes inside are escaped');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => "Jo\r\nBcc: x@y.z")) === '"Jo  Bcc: x@y.z" <a@b.c>', 'a line break in a name cannot start a header');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => '')) === 'a@b.c', 'no name is the bare address');

section('Child processes start the CLI php');

$php = PhpCli::path();
check(strpos(basename($php), 'fpm') === false, 'PhpCli::path() is not php-fpm', $php);
check($php === 'php' || is_executable($php), 'and it is a program that runs', $php);

section('The error log shows a real time');

$t = LibraryFunctions::convert_time('2026-12-20 10:11:12', 'UTC', 'UTC', 'D, d M Y H:i:s');
check($t === 'Sun, 20 Dec 2026 10:11:12', 'the error log\'s format reads as a date', (string)$t);
foreach (array('data/general_errors_class.php', 'data/log_form_errors_class.php') as $f) {
	check(strpos((string)file_get_contents(PathHelper::getIncludePath($f)), '%a, %d') === false, basename($f) . ' uses no strftime format');
}

harness_finish();
