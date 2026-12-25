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
 *  - nor does that line carry what was typed into the address, or what a
 *    database error quotes; the grouping hash is of the masked message
 *  - SystemBase::set() with a name the model lacks logs the name, the type and
 *    the line, never the value or a caller's arguments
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
class ErrorReportValuesProbe extends SystemBase {
	public static $prefix = 'erv';
	public static $tablename = 'erv_none';
	public static $pkey_column = 'erv_id';
	public static $field_specifications = array('erv_id' => array('type' => 'int4'));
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

section('The address and the message in that line');
$log = tempnam(sys_get_temp_dir(), 'erv');
$was = ini_set('error_log', $log);
$quoted = new RuntimeException('DETAIL:  Failing row contains (5, Jane Q. Doe, jane.doe@example.org, 555-0100).');
(new FileErrorLogger())->log($quoted, new ErrorContext(array('request_uri' => '/password-reset-2?act_code=a1b2c3d4e5f6&page=2&q=Jane%20Q.%20Doe')));
(new ErrorReportValuesProbe(NULL))->set("erv_nosuch\nfield", $secret_values[0]);
$wrong_name_line = __LINE__ - 1;
ini_set('error_log', (string)$was);
$lines = (string)file_get_contents($log);
@unlink($log);
check(strpos($lines, '"request_uri":"/password-reset-2?act_code=…&page=2&q=…"') !== false, 'the address keeps its names and plain numbers, and none of what was typed', substr($lines, 0, 400));
check($leaks($lines) === array() && strpos($lines, 'Failing row contains') !== false, 'the message keeps what failed, and not the row', implode(', ', $leaks($lines)));
check(ErrorReference::hash($quoted) === ErrorReference::hashFor(0, LogRedactor::text($quoted->getMessage()), $quoted->getFile(), $quoted->getLine()), 'the hash of the error is the hash of its record');
check(strpos($lines, 'non-defined field erv_nosuchfield of ') !== false && strpos($lines, '(string) at ' . __FILE__ . ':' . $wrong_name_line) !== false,
	'a field the model lacks is logged by name, type and the line that set it', substr($lines, -400));

section('What the handler says when it fails itself, and an address of any bytes');
$log = tempnam(sys_get_temp_dir(), 'erv');
$was = ini_set('error_log', $log);
ob_start();
(new ReflectionMethod('ErrorManager', 'handleFallback'))->invoke(ErrorManager::getInstance(), new RuntimeException('no page'), $quoted);
ob_end_clean();
$fell_back = (string)file_get_contents($log);
file_put_contents($log, '');
(new FileErrorLogger())->log(new RuntimeException("kept \xff"), new ErrorContext(array('request_uri' => '/x?%ff=1')));
ini_set('error_log', (string)$was);
$odd_line = (string)file_get_contents($log);
@unlink($log);
check(strpos($fell_back, 'Failing row contains') !== false && $leaks($fell_back) === array(), 'the original error it prints is masked too', implode(', ', $leaks($fell_back)));
check(strpos($odd_line, '"message":"kept ') !== false, 'a byte that is no text does not lose the line', json_encode($odd_line, JSON_INVALID_UTF8_SUBSTITUTE));

section('A very long message');
// A bad date quotes everything that was sent as one. Names of credentials are
// the slowest thing to look through: twice as many take four times as long.
$long = new RuntimeException('DateTime::__construct(): Failed to parse time string (' . str_repeat('token', 60000) . ' = ) at position 0');
$log = tempnam(sys_get_temp_dir(), 'erv');
$was = ini_set('error_log', $log);
$took = microtime(true);
(new FileErrorLogger())->log($long, new ErrorContext(array('request_uri' => '/x')));
$took = microtime(true) - $took;
ini_set('error_log', (string)$was);
$long_line = (string)file_get_contents($log);
@unlink($log);
check($took < 1.0 && strpos($long_line, 'Failed to parse time string') !== false && strlen($long_line) < 60000, 'one of 300,000 characters is logged in under a second, as its start', round($took, 2) . ' s, ' . strlen($long_line));
$cut_through = array();
foreach (array('Zq7Jane.doe.longname@example.org said', 'https://bob:Zq7Janepassword@host/x', "password='one Zq7Jane two three' next") as $typed) {
	for ($seen = 1; $seen < strlen($typed); $seen++) {
		$message = str_repeat('-', LogRedactor::ERROR_MESSAGE_BYTES - $seen - 1) . ' ' . $typed;
		if (strpos(LogRedactor::errorMessage($message), 'Zq7') !== false) { $cut_through[] = substr($typed, 0, $seen); }
	}
}
check($cut_through === array(), 'an address or a password the cut goes through is not left half shown', implode(' | ', array_slice($cut_through, 0, 4)));
check(LogRedactor::errorMessage("kept \0this\0") === 'kept this', 'a NUL, which the database takes in no text, is left out', json_encode(LogRedactor::errorMessage("kept \0this\0")));
$odd = LogRedactor::errorMessage(str_repeat("\xff", 30000));
check(mb_check_encoding($odd, 'UTF-8') && strlen($odd) <= LogRedactor::ERROR_MESSAGE_BYTES, 'and one of bytes that are no text at all is cut to its size', strlen($odd));
check(LogRedactor::errorMessage('Failing row contains (' . str_repeat('x', 30000) . ').') === 'Failing row contains (<row>)', 'and one the mask made short keeps what it says');
foreach (array("'", '"') as $quote) {
	check(LogRedactor::text("before password: $quote" . str_repeat('a b', 20000) . "$quote after") === 'before password: ******** after', "a very long value in $quote is masked, and the text around it is kept");
}
$grows = new RuntimeException(str_repeat('a@b.co ', 2850));
check(ErrorReference::hash($grows) === ErrorReference::hashFor($grows->getCode(), LogRedactor::errorMessage($grows->getMessage()), $grows->getFile(), $grows->getLine()), 'one the mask makes longer than the cut has one hash too');
$long_row = new GeneralError(NULL);
foreach (array('err_code' => $long->getCode(), 'err_message' => LogRedactor::errorMessage($long->getMessage()), 'err_file' => $long->getFile(), 'err_line' => $long->getLine()) as $column => $value) { $long_row->set($column, $value); }
check(ErrorReference::hash($long) === ErrorReference::hashForRow($long_row), 'and the error and its record have one hash');

section('The address in a log');
foreach (array('/a' => '/a', '/a?' => '/a', '/s/Ab3xY7qxY7qxY7qxY7qxY7qxY7q?p=secret' => '/s/…?p=…', '/x?id=42&n=4&flag' => '/x?id=42&n=4&flag=…', '///x?q=1' => '///x?q=1') as $uri => $shown) {
	check(GuardedPdo::addressShown($uri) === $shown, "$uri is logged as $shown", GuardedPdo::addressShown($uri));
}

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
check(preg_match('/^psql\(\) \{ PGOPTIONS="\$PG_PINS" command psql -X -P pager=off -v VERBOSITY=terse "\$@"; \}$/m', $script) === 1, 'every psql in the script is run tersely');
check(preg_match('/command psql(?! -X -P pager=off -v VERBOSITY=terse)/', $script) === 0 && preg_match('#/usr/bin/psql|\\\\psql#', $script) === 0,
	'no psql call goes round it');

harness_finish();
