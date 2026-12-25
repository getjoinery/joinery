<?php
/** @joinery-test
 * name: error_log_parser
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/ErrorLogParser.php, public_html/adm/admin_errors.php, public_html/adm/logic/admin_errors_logic.php]
 */
/**
 * Admin, Errors reads what PHP said from the web server's log, however PHP
 * runs: PHP-FPM's lines (several messages to a line), PHP inside Apache, and
 * PHP's own log file.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('logic/validate_server_file_logic.php'));
$dir = harness_scratch_dir('error_log_parser');
$log = $dir . '/error-' . getmypid() . '.log';
$fpm = '[Tue Dec 22 03:03:51.040277 2026] [proxy_fcgi:error] [pid 1502096:tid 1502109] [remote 2600:4040:772b:9b00:ea6a:64ff:feab:92c7:0] AH01071: Got error \'';
$read = function (array $lines) use ($log) {
	file_put_contents($log, implode("\n", $lines) . "\n");
	$parser = new ErrorLogParser($log);
	$parser->clearCache();
	return $parser->getRecentErrors(200);
};

section('PHP-FPM');
$got = $read(array($fpm . 'PHP message: PHP Warning:  getifaddrs() failed 97: Address family not supported by protocol in /srv/site/public_html/a/Endpoint.php on line 981\', referer: https://example.com/admin'));
check(count($got) === 1, 'one message is one error', (string)count($got));
$e = $got[0] ?? array();
check(($e['type'] ?? '') === 'PHP Warning' && ($e['level'] ?? '') === 'WARNING', 'a warning is a warning');
check(($e['message'] ?? '') === 'getifaddrs() failed 97: Address family not supported by protocol', 'with its own words', $e['message'] ?? '');
check(($e['file'] ?? '') === '/srv/site/public_html/a/Endpoint.php' && ($e['line'] ?? 0) === 981, 'its file and its line');
check(($e['unix_time'] ?? 0) === strtotime('2026-12-22 03:03:51'), 'and its time');
check(($e['ip_address'] ?? '') === '2600:4040:772b:9b00:ea6a:64ff:feab:92c7', 'an IPv6 visitor is named whole', $e['ip_address'] ?? '');

$got = $read(array($fpm . 'PHP message: [DEBUG] something of ours; PHP message: PHP Deprecated:  Using null as an array offset is deprecated in /srv/b.php on line 7; PHP message: PHP Warning:  Undefined variable $x in /srv/c.php on line 8\''));
check(count($got) === 2 && $got[0]['file'] === '/srv/b.php' && $got[0]['level'] === 'INFO' && $got[1]['file'] === '/srv/c.php',
	'several messages on a line are several errors, and our own notes are none', json_encode(array_column($got, 'file')));

$got = $read(array($fpm . 'PHP message: PHP Fatal error:  Uncaught Error: Class "ByteRange" not found in /srv/includes/RouteHelper.php:273\nStack trace:\n#0 /srv/includes/RouteHelper.php(256): RouteHelper::sendFileBody()\n#1 {main}\n  thrown in /srv/includes/RouteHelper.php on line 273\''));
$e = $got[0] ?? array();
check(count($got) === 1 && $e['type'] === 'PHP Fatal error' && $e['level'] === 'ERROR', 'an uncaught exception is one fatal error');
check(($e['message'] ?? '') === 'Uncaught Error: Class "ByteRange" not found' && $e['file'] === '/srv/includes/RouteHelper.php' && $e['line'] === 273,
	'without its trace, at the line that threw it', json_encode($e));
$got = $read(array($fpm . 'PHP message: PHP Warning:  include(): Failed opening \'/srv/x.php\' for inclusion in /srv/d.php on line 3\''));
check(count($got) === 1 && $got[0]['message'] === "include(): Failed opening '/srv/x.php' for inclusion", 'a quote in the message does not end it', $got[0]['message'] ?? '');

$got = $read(array($fpm . 'PHP message: PHP Fatal error:  Uncaught Error: a very long message that the server cut sh'));
check(count($got) === 1 && $got[0]['type'] === 'PHP Fatal error' && $got[0]['file'] === '' && strpos($got[0]['message'] ?? '', 'cut sh') !== false, 'a message cut short is kept as it is', json_encode($got));

section('What our own handler writes');
$entry = json_encode(array('timestamp' => '2026-12-22T07:29:12+00:00', 'unix_time' => 1797924552, 'level' => 'ERROR', 'type' => 'App\\Trouble', 'message' => 'Node "a" is gone: é',
	'file' => '/srv/JobCommandBuilder.php', 'line' => 5999, 'user_id' => 12, 'request_uri' => '/api/v1/x', 'request_method' => 'POST', 'ip_address' => '2600:4040::9', 'user_agent' => 'Mozilla "5"',
	'hash' => 'abc', 'error_id' => 7, 'trace' => array(array('file' => '/srv/other.php', 'line' => 1, 'function' => 'f', 'class' => null))), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$as_logged = addcslashes($entry, "\\\n\x80..\xff"); // as Apache writes it
$cut = addcslashes(substr($entry, 0, strpos($entry, '/srv/other') + 6), "\\\n\x80..\xff") . '...';
$early = addcslashes(substr($entry, 0, strpos($entry, '"hash"') - 4), "\\\n\x80..\xff") . '...';
foreach (array('a whole entry' => $as_logged, 'one cut in its trace' => $cut, 'one cut before its hash' => $early) as $what => $text) {
	$got = $read(array($fpm . 'PHP message: [DEBUG] a note first; PHP message: ' . $text . '\', referer: https://example.com/'));
	$e = $got[0] ?? array();
	check(count($got) === 1 && $e['type'] === 'App\\Trouble' && $e['message'] === 'Node "a" is gone: é' && $e['file'] === '/srv/JobCommandBuilder.php'
		&& $e['line'] === 5999 && $e['unix_time'] === 1797924552 && $e['user_id'] === 12 && $e['request_uri'] === '/api/v1/x' && $e['ip_address'] === '2600:4040::9',
		"$what, after a note on the same line, is read whole", json_encode($e));
}
$read(array($fpm . 'PHP message: ' . $as_logged . '\'', $fpm . 'PHP message: ' . $cut . '\'', $fpm . 'PHP message: ' . $early . '\''));
$parser = new ErrorLogParser($log);
$parser->clearCache();
$groups = $parser->getGroupedErrors();
check(count($groups) === 1 && reset($groups)['count'] === 3, 'the same error, whole and cut, is one group', count($groups) . ' groups');

section('PHP inside Apache, and PHP\'s own log');
$got = $read(array('[Wed Aug 20 11:30:39.792566 2025] [php:error] [pid 77] [client 203.0.113.9:5123] PHP Fatal error:  Allowed memory size exhausted in /srv/e.php on line 5'));
check(count($got) === 1 && $got[0]['level'] === 'ERROR' && $got[0]['ip_address'] === '203.0.113.9' && $got[0]['line'] === 5, 'a line of PHP inside Apache is read', json_encode($got));
$got = $read(array('[22-Dec-2026 08:00:00 UTC] PHP Warning:  Undefined array key "x" in /srv/f.php on line 6'));
check(count($got) === 1 && $got[0]['file'] === '/srv/f.php' && $got[0]['unix_time'] === strtotime('2026-12-22 08:00:00 UTC'), 'a line of PHP\'s own log is read', json_encode($got));

section('What is not PHP\'s');
$got = $read(array('[Tue Dec 22 08:26:36.184128 2026] [rewrite:error] [pid 1:tid 2] [remote 203.0.113.9:0] AH10411: Rewritten query string contains control characters or spaces',
	$fpm . 'PHP message: ROUTING ERROR: .php extension in URL - returning 404: .env.php (should be: .env)\'', '[22-Dec-2026 08:00:00 UTC] our own note: PHP is fine in /srv/h.php on line 1', 'garbage', ''));
check($got === array(), 'the server\'s own lines are not errors of PHP', json_encode($got));

section('Newest first, the end of a long log');
$lines = array();
for ($i = 1; $i <= 30; $i++) {
	$lines[] = sprintf('[Tue Dec 22 03:%02d:00.000000 2026] [proxy_fcgi:error] [pid 1:tid 2] [remote 203.0.113.9:0] AH01071: Got error \'PHP message: PHP Warning:  number in /srv/g.php on line %d; PHP message: %s\'', $i, $i, str_repeat('x', 5000));
}
$got = $read($lines);
check(count($got) === 30 && $got[0]['line'] === 30 && $got[29]['line'] === 1, 'every one is read, the newest first', count($got) . ' read');
$short = new ErrorLogParser($log, strlen(implode("\n", array_slice($lines, -5))) + 20);   // five lines and a part of the sixth
$short->clearCache();
$got = $short->getRecentErrors(200);
check(array_column($got, 'line') === array(30, 29, 28, 27, 26), 'a long log is read from its end, by whole lines', json_encode(array_column($got, 'line')));
$short->clearCache();
$groups = $short->getGroupedErrors();
check(count($groups) === 5, 'each place in the code is a group of its own', (string)count($groups));
check($short->readFrom() === strtotime('2026-12-22 03:26:00'), 'and it says how far back it looked', gmdate('c', (int)$short->readFrom()));
check($read(array()) === array(), 'an empty log has no errors');
$empty = new ErrorLogParser($log);
$empty->clearCache();
$empty->getRecentErrors();
check($empty->readFrom() === null, 'and no time');

section('Where the log is, and saying so when it is not there');
$_ = harness_set_setting_mem('apache_error_log', ' '); // '' would be read from the database instead
check(ErrorLogParser::logPath() === PathHelper::getSiteRoot() . '/logs/error.log', 'an empty setting means the site\'s own log', ErrorLogParser::logPath());
$_ = harness_set_setting_mem('apache_error_log', '/var/log/apache2/error.log');
check(ErrorLogParser::logPath() === '/var/log/apache2/error.log', 'a set one is used');
check((new ErrorLogParser($log))->problem() === null, 'a log that can be read is no problem');
check((new ErrorLogParser($dir . '/none.log'))->problem() === 'There is no error log at ' . $dir . '/none.log.', 'one that is missing is named');
chmod($log, 0000);
check(posix_geteuid() === 0 || (new ErrorLogParser($log))->problem() === 'The error log at ' . $log . ' cannot be read by the website.', 'one that cannot be read is said to be so');
chmod($log, 0600);
check(strpos((string)file_get_contents(PathHelper::getIncludePath('adm/admin_errors.php')), "\$page_vars['log_problem']") !== false, 'and the page says it');

section('The setting names an error log, and no other file');
// The pages print what the file holds.
$site = PathHelper::getSiteRoot();
$logs = $site . '/logs';
$mark = 'harness-' . getmypid();
$planted = array(
	$logs . '/' . $mark . '-error.log' => $site . '/config/Globalvars_site.php',
	$logs . '/' . $mark . '-error2.log' => $logs . '/' . $mark . '-access.log',
);
file_put_contents($logs . '/' . $mark . '-access.log', "GET /password-reset-2?act_code=made-up\n");
file_put_contents($logs . '/' . $mark . '-own-error.log', "[Tue Dec 22 03:03:51.040277 2026] [php:warn] [pid 1] PHP Warning:  ours in /srv/a.php on line 1\n");
foreach ($planted as $link => $to) { symlink($to, $link); }
harness_defer(function () use ($planted, $logs, $mark) {
	foreach (array_merge(array_keys($planted), array($logs . '/' . $mark . '-access.log', $logs . '/' . $mark . '-own-error.log')) as $f) { @unlink($f); }
});
$refused = 'The error log setting has to name an error log in the site\'s logs folder or under /var/log.';
$with = function (string $path) {
	$_ = harness_set_setting_mem('apache_error_log', $path);
	$parser = new ErrorLogParser();
	$parser->clearCache();
	return array($parser->problem(), count($parser->getRecentErrors()),
		(bool)validate_server_file_logic(array('field' => 'apache_error_log', 'value' => $path))->data['valid']);
};
foreach (array_merge(array($site . '/config/Globalvars_site.php', $site . '/config/backup_site_key', $logs . '/../config/Globalvars_site.php',
		$logs . '/' . $mark . '-access.log', $logs . 'x/error.log', '/srv/error.log', '/etc/passwd'), array_keys($planted)) as $path) {
	$got = $with($path);
	check($got === array($refused, 0, false), str_replace($site, '{site}', $path) . ' is refused, and the settings page says nothing of it', json_encode($got));
}
$got = $with($logs . '/' . $mark . '-own-error.log');
check($got === array(null, 1, true), 'an error log in the site\'s logs folder is read', json_encode($got));
check(ErrorLogParser::isErrorLog('/var/log/apache2/error.log') && ErrorLogParser::isErrorLog($logs . '/error.log'), 'and so are the web server\'s own and the usual one');

@unlink($log);
harness_finish();
