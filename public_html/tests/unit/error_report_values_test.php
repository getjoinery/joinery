<?php
/** @joinery-test
 * name: error_report_values
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/ErrorClasses.php, public_html/includes/ErrorHandler.php, maintenance_scripts/sysadmin_tools/restore_database.sh]
 */
/**
 * An error report that a program reads carries no bound value.
 *
 *  - BaseException::getContextNames() gives a query's parameter names and the
 *    type of anything else, never a value
 *  - the error log's JSON line (FileErrorLogger) carries those names
 *  - CliErrorHandler off a terminal prints the names and a stack without
 *    arguments; this test runs off a terminal, as an agent job and cron do
 *  - restore_database.sh runs every psql tersely, so a failed load prints no
 *    DETAIL or CONTEXT line (the row it stopped on)
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('includes/ErrorClasses.php'));

$secret_values = array('jane.doe@example.org', '$2y$10$abcdefghijklmnopqrstuv', 'Jane Q. Doe', '555-0100');

function erv_exception(array $values): DatabaseException {
	$e = new DatabaseException('SQLSTATE[23505]: Unique violation');
	$e->setContext(array(
		'query_params' => array(':usr_email' => $values[0], ':usr_password' => $values[1], 2 => $values[2], "bad\nname<script>" => $values[3]),
		'note' => $values[2],
	));
	return $e;
}
function erv_raise(string $address, string $hash): void {
	throw erv_exception(array($address, $hash, 'Jane Q. Doe', '555-0100'));
}
$leaks = function (string $text) use ($secret_values): array {
	return array_values(array_filter($secret_values, function ($v) use ($text) { return strpos($text, $v) !== false; }));
};

section('getContextNames');
$e = erv_exception($secret_values);
$names = $e->getContextNames();
check(($names['query_params'] ?? null) === array(':usr_email', ':usr_password', '2', 'badnamescript'),
	'a list of bound values becomes the names they were bound under, cleaned', json_encode($names));
check(($names['note'] ?? null) === 'string', 'anything else becomes the word for its type', json_encode($names));
check($leaks(json_encode($names)) === array(), 'no value is in the names');
check(in_array($secret_values[0], $e->getContext()['query_params'], true), 'getContext() still holds the values, for the code that handles the error');
$many = new DatabaseException('x');
$many->setContext(array('query_params' => array_fill(0, 500, 'v')));
check(count($many->getContextNames()['query_params']) === 50, 'at most 50 names are kept');

section('The error log line');
$log = tempnam(sys_get_temp_dir(), 'erv');
$was = ini_get('error_log');
ini_set('error_log', $log);
try {
	erv_raise($secret_values[0], $secret_values[1]);
} catch (DatabaseException $thrown) {
	(new FileErrorLogger())->log($thrown, new ErrorContext(array("is_cli" => true)));
}
ini_set('error_log', (string)$was);
$line = (string)file_get_contents($log);
@unlink($log);
check(strpos($line, '"context"') !== false && strpos($line, ':usr_email') !== false, 'the log line names the parameters', substr($line, 0, 300));
check($leaks($line) === array(), 'the log line carries no bound value', implode(', ', $leaks($line)));

section('The command line report, off a terminal');
$stderr_is_terminal = function_exists('posix_isatty') && @posix_isatty(STDERR);
if ($stderr_is_terminal) {
	check(CliErrorHandler::atTerminal() === true, 'run by hand at a terminal: a person is reading');
} else {
	check(CliErrorHandler::atTerminal() === false, 'off a terminal, as an agent job and cron run, nobody is reading');
}
$handler = new CliErrorHandler();
$text = $handler->report($thrown, false);
check(strpos($text, 'ERROR: SQLSTATE[23505]') === 0 && strpos($text, ':usr_email') !== false, 'it has the message and the parameter names', substr($text, 0, 200));
check($leaks($text) === array(), 'it carries no bound value and no call argument', implode(', ', $leaks($text)));
check(strpos($text, 'erv_raise()') !== false && strpos($text, '{main}') !== false, 'the stack names each function, with no arguments', $text);
check(count($leaks($handler->report($thrown, true))) >= 3, 'a person at a terminal still gets the values');
check($handler->report($thrown) === $handler->report($thrown, $stderr_is_terminal), 'left to itself, the report follows whether stderr is a terminal');

section('restore_database.sh');
$script = (string)file_get_contents(dirname(PathHelper::getIncludePath('serve.php'), 2) . '/maintenance_scripts/sysadmin_tools/restore_database.sh');
check(preg_match('/^psql\(\) \{ command psql -v VERBOSITY=terse "\$@"; \}$/m', $script) === 1, 'every psql in the script is run tersely');
check(preg_match('/command psql(?! -v VERBOSITY=terse)/', $script) === 0 && preg_match('#/usr/bin/psql|\\\\psql#', $script) === 0,
	'no psql call goes round it');

harness_finish();
