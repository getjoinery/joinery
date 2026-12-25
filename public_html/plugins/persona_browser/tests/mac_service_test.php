<?php
/** @joinery-test
 * name: persona_browser_mac_service
 * tier: safe
 * env: any
 * needs: [node]
 * covers: [plugins/persona_browser/mac/server.js]
 */
/**
 * The small service on the Mac that reads a feed (mac/server.js), run here on
 * the loopback with its browser stubbed out: what it says to a caller without
 * the token, and that no request stops it.
 *
 * Run: php tests/run.php safe --filter=persona_browser_mac_service
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$token = bin2hex(random_bytes(32));
$dir = sys_get_temp_dir() . '/persona_mac_' . bin2hex(random_bytes(4));
mkdir($dir . '/node_modules/playwright', 0777, true);
mkdir($dir . '/media');
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
copy(PathHelper::getIncludePath('plugins/persona_browser/mac/server.js'), $dir . '/server.js');
file_put_contents($dir . '/node_modules/playwright/index.js', 'module.exports = { firefox: {} };');
file_put_contents($dir . '/config.json', json_encode(array('bind' => '127.0.0.1', 'port' => $port, 'token' => $token,
	'profilesDir' => $dir . '/profiles', 'personas' => array('facebook' => array('url' => 'https://example.com')))));
file_put_contents($dir . '/media/a.png', 'picture');
$process = proc_open(array('node', $dir . '/server.js'), array(1 => array('file', $dir . '/log', 'a'), 2 => array('file', $dir . '/log', 'a')), $pipes, $dir);
harness_defer(function () use (&$process, $dir) {
	if (is_resource($process)) { proc_terminate($process); proc_close($process); }
	PathHelper::deleteTree($dir);
});
for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $port)); $i++) usleep(50000);
if (!$up) { check(false, 'the service starts', (string)@file_get_contents($dir . '/log')); harness_finish(); }
fclose($up);

/** One request, the path sent as given: [status, body], status 0 when nothing answered. */
$ask = function (string $path, ?string $bearer = null) use ($port): array {
	$line = @fsockopen('127.0.0.1', $port, $no, $why, 2);
	if (!$line) return array(0, $why);
	stream_set_timeout($line, 3);
	fwrite($line, "GET $path HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n" . ($bearer === null ? '' : "Authorization: Bearer $bearer\r\n") . "\r\n");
	$answer = (string)stream_get_contents($line);
	fclose($line);
	return array(preg_match('#^HTTP/1\.1 (\d+)#', $answer, $m) ? (int)$m[1] : 0, substr((string)strstr($answer, "\r\n\r\n"), 4));
};

section('Without the token');
list($status, $body) = $ask('/health');
check($status === 200 && json_decode($body, true) === array('ok' => true), 'it says only that it answers', $body);
foreach (array('a wrong token of the same length' => str_repeat('0', 64), 'a short one' => 'abc', 'the word undefined' => 'undefined') as $what => $bearer) {
	check($ask('/media/a.png', $bearer)[0] === 401, "$what is refused");
}
list($status) = $ask('//');
check($status === 400, 'an address that does not parse is answered', (string)$status);
check($ask('/health')[0] === 200, 'and the service goes on');

section('With it');
if ($ask('/health')[0] !== 200) { check(false, 'the service still runs'); harness_finish(); }
$state = json_decode($ask('/health', $token)[1], true);
check(($state['personas'] ?? null) === array('facebook' => array('profileExists' => false)), 'the state of each saved login', json_encode($state));
check($ask('/media/a.png', $token) === array(200, 'picture'), 'a cached picture');
foreach (array('/media/%' => 400, '/media/.' => 404, '/media/..%2Fconfig.json' => 404) as $path => $expected) {
	list($status) = $ask($path, $token);
	check($status === $expected && $ask('/health')[0] === 200, "$path is refused and the service goes on", (string)$status);
}
harness_finish();
