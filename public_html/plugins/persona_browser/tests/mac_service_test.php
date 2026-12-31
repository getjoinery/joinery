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
 * the token, that no request stops it, and which pages it opens.
 *
 * Run: php tests/run.php safe --filter=persona_browser_mac_service
 *
 * @version 1.2 - a missing browser
 * @version 1.1 - POST /read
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
file_put_contents($dir . '/node_modules/playwright/index.js', <<<'JS'
// Chrome, as far as POST /read uses it: it answers with a page naming what it was opened with.
module.exports = { firefox: { executablePath: () => process.env.PLAYWRIGHT_BROWSERS_PATH + '/firefox' }, chromium: { launchPersistentContext: async (dir, options) => {
  let at = '';
  const page = {
    goto: async address => { at = address; if (/slow/.test(address)) throw new Error('Timeout 45000ms exceeded'); return {
      status: () => 200, text: async () => `<title>T</title><script>var Data = '{&quot;a&quot;:1}'; // ${options.channel} ${options.headless} ${require('path').basename(dir)}</script>` }; },
    url: () => at };
  return { pages: () => [page], close: async () => {} };
} } };
JS
);
file_put_contents($dir . '/config.json', json_encode(array('bind' => '127.0.0.1', 'port' => $port, 'token' => $token,
	'profilesDir' => $dir . '/profiles', 'pageHosts' => array('pages.example.com'), 'personas' => array('facebook' => array('url' => 'https://example.com')))));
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
check(($state['ok'] ?? null) === false && ($state['browserInstalled'] ?? null) === false, 'a missing Firefox is not ok', json_encode($state));
mkdir($dir . '/profiles/facebook', 0777, true);
$c = curl_init("http://127.0.0.1:$port/content");
curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_POSTFIELDS => '{"persona":"facebook"}', CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $token)));
$answer = (string)curl_exec($c);
check(curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 500 && strpos($answer, 'Firefox is missing') !== false, 'and a read says so', $answer);
mkdir($dir . '/browsers');
touch($dir . '/browsers/firefox');
$state = json_decode($ask('/health', $token)[1], true);
check(($state['ok'] ?? null) === true, 'with Firefox in its own folder it is ok', json_encode($state));
check($ask('/media/a.png', $token) === array(200, 'picture'), 'a cached picture');
foreach (array('/media/%' => 400, '/media/.' => 404, '/media/..%2Fconfig.json' => 404) as $path => $expected) {
	list($status) = $ask($path, $token);
	check($status === $expected && $ask('/health')[0] === 200, "$path is refused and the service goes on", (string)$status);
}

section('One page, signed out');
/** POST /read with a body: [status, decoded answer]. */
$page = function ($body, ?string $bearer) use ($port): array {
	$c = curl_init("http://127.0.0.1:$port/read");
	curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_POSTFIELDS => is_string($body) ? $body : json_encode($body),
		CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'Authorization: Bearer ' . $bearer)));
	$answer = curl_exec($c);
	return array(curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode((string)$answer, true));
};
$ok = 'https://pages.example.com/list?a=1';
check($page(array('url' => $ok), 'wrong')[0] === 401, 'not without the token');
list($status, $answer) = $page(array('url' => $ok, 'name' => 'Data'), $token);
check($status === 200 && $answer['status'] === 200 && $answer['url'] === $ok && $answer['value'] === '{&quot;a&quot;:1}',
	'the variable a page sets, as the page writes it', json_encode($answer));
check(strpos($answer['start'] ?? '', 'chrome true _signed_out') !== false, 'in Chrome, without a window, in the profile that is signed in to nothing');
check($page(array('url' => $ok, 'name' => 'Missing'), $token)[1]['value'] === null, 'a variable the page does not set is null');
check(strpos((string)$page(array('url' => $ok), $token)[1]['value'], '<title>T</title>') === 0, 'without a name, the whole reply');
foreach (array('http://pages.example.com/', 'https://pages.example.com:8443/', 'https://example.com/', 'https://pages.example.com.evil.test/',
		'https://pages.example.com@evil.test/', 'file:///etc/passwd', '', null) as $address) {
	check($page(array('url' => $address), $token)[0] === 403, 'not opened: ' . json_encode($address, JSON_UNESCAPED_SLASHES));
}
check($page(array('url' => $ok, 'name' => 'a.*'), $token)[0] === 400, 'a name that is not a name is refused');
check($page('{', $token)[0] === 400, 'so is a body that is not JSON');
list($status, $answer) = $page(array('url' => 'https://pages.example.com/slow'), $token);
check($status === 500 && strpos($answer['detail'] ?? '', 'Timeout') === 0, 'a page that does not load is said to have failed', json_encode($answer));
check($page(array('url' => $ok), $token)[0] === 200, 'and the next one is read');

harness_finish();
