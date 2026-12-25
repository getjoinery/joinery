<?php
/**
 * @joinery-test
 * name: same_site_fetch
 * tier: safe
 * env: any
 * needs: none
 * timeout: 60
 *
 * A probe of a managed node's site follows a redirect only while it stays on
 * the site that was asked (specs/php_service_sandbox.md B7): the site's owner
 * cannot send this server's request on to another address.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('Which redirects stay on the site');

$same = array(
	array('https://shop.example/', 'https://shop.example/home'),
	array('https://shop.example/', 'https://www.shop.example/'),
	array('https://www.shop.example/', 'https://shop.example/x?y=1'),
	array('http://shop.example/sm-ssl-probe.txt', 'https://shop.example/sm-ssl-probe.txt'),
	array('http://shop.example/a', 'http://shop.example/b'),
	array('https://SHOP.example/', 'https://shop.EXAMPLE./'),
	array('https://shop.example:8443/', 'https://shop.example:8443/x'),
	array('https://shop.example/', 'https://shop.example:443/x'),
);
$wrong = array();
foreach ($same as $c) {
	if (!SameSiteFetch::sameSite($c[0], $c[1])) { $wrong[] = $c[0] . ' -> ' . $c[1]; }
}
check($wrong === array(), 'the same host is followed: a path, www coming or going, http to https, capitals, its own port', implode('; ', $wrong));

$other = array(
	array('https://shop.example/', 'http://169.254.169.254/latest/meta-data/'),
	array('https://shop.example/', 'http://127.0.0.1/'),
	array('https://shop.example/', 'https://localdev.internal/'),
	array('https://shop.example/', 'http://shop.example/'),
	array('https://shop.example/', 'https://shop.example.evil.test/'),
	array('https://shop.example/', 'https://evil.test/?shop.example'),
	array('https://shop.example/', 'https://shop.example@evil.test/'),
	array('https://shop.example/', 'https://user:pw@shop.example/'),
	array('https://shop.example/', 'https://shop.example:6379/'),
	array('http://shop.example/', 'http://shop.example:8080/'),
	array('https://shop.example/', 'ftp://shop.example/'),
	array('https://shop.example/', 'gopher://shop.example/'),
	array('https://shop.example/', '//evil.test/'),
	array('https://shop.example/', '/relative'),
	array('https://shop.example/', ''),
	array('https://www.shop.example/', 'https://www2.shop.example/'),
);
$wrong = array();
foreach ($other as $c) {
	if (SameSiteFetch::sameSite($c[0], $c[1])) { $wrong[] = $c[0] . ' -> ' . $c[1]; }
}
check($wrong === array(), 'another host, an inside address, https down to http, another port, a name or password, another scheme: not followed', implode('; ', $wrong));

check(SameSiteFetch::followable('https://shop.example/', 'HTTPS://WWW.Shop.Example:443/a b?x=1#frag') === 'https://www.shop.example:443/a b?x=1'
	&& SameSiteFetch::followable('https://shop.example/', 'https://shop.example') === 'https://shop.example/'
	&& SameSiteFetch::followable('https://shop.example/', 'https://evil.test/') === null,
	'the address asked next is built from the parts that were judged, not the text the answer gave');

section('Against a real server');

// A small server of the test's own on loopback: /hop answers a redirect to
// wherever ?to= says, /end answers a body.
$dir = harness_scratch_dir('same_site_fetch');
file_put_contents($dir . '/router.php', '<?php
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
file_put_contents(__DIR__ . "/hits.log", $_SERVER["HTTP_HOST"] . " " . $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND);
if ($path === "/hop") { header("Location: " . $_GET["to"], true, 302); echo "moved"; return; }
if ($path === "/end") { echo "arrived"; return; }
if ($path === "/long") { for ($i = 0; $i < 90; $i++) { echo str_repeat("x", 100000); } return; }
http_response_code(404); echo "none";
');
$port = 0;
$sock = stream_socket_server('tcp://127.0.0.1:0');
if ($sock) { $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock); }
$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'), array(array('pipe', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')), $pipes, $dir);
harness_defer(function () use (&$server) { if (is_resource($server)) { proc_terminate($server); proc_close($server); } });
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
	$c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
	if ($c) { fclose($c); $up = true; } else { usleep(100000); }
}
check($up, 'the test server is up');

$base = 'http://127.0.0.1:' . $port;
$hits = function () use ($dir) { return is_file($dir . '/hits.log') ? file($dir . '/hits.log', FILE_IGNORE_NEW_LINES) : array(); };
$get = function (string $url, int $max = 5) {
	$ch = curl_init($url);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true));
	$body = SameSiteFetch::exec($ch, $max);
	return array($body, (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
};

list($body, $status) = $get($base . '/hop?to=' . rawurlencode($base . '/end'));
check($body === 'arrived' && $status === 200, 'a redirect to the same host and port is followed to its end', $status . ' ' . var_export($body, true));

@unlink($dir . '/hits.log');
list($body, $status) = $get($base . '/hop?to=' . rawurlencode('http://localhost:' . $port . '/end'));
check($status === 302 && $body === 'moved' && count($hits()) === 1,
	'a redirect to another name for the same machine is not followed: the caller gets the redirect answer, and no second request is made',
	$status . ' ' . var_export($body, true) . ' ' . implode(' | ', $hits()));

@unlink($dir . '/hits.log');
$chain = $base . '/end';
for ($i = 0; $i < 4; $i++) { $chain = $base . '/hop?to=' . rawurlencode($chain); }
list($body, $status) = $get($chain, 2);
check($status === 302 && count($hits()) === 3, 'no more redirects are followed than the caller allows', $status . ' ' . count($hits()));

$ch = curl_init($base . '/hop?to=' . rawurlencode($base . '/long'));
curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_MAXFILESIZE_LARGE => SameSiteFetch::MAX_BYTES));
$body = SameSiteFetch::exec($ch, 5);
check($body === false && curl_errno($ch) === CURLE_FILESIZE_EXCEEDED, 'an answer longer than the limit is not read into memory, also after a redirect',
	curl_errno($ch) . ' ' . (is_string($body) ? strlen($body) : 'false'));

section('The node probes use it');

$probes = array(
	'plugins/server_manager/includes/NodeHealthProbe.php', 'plugins/server_manager/logic/refresh_node_status_logic.php',
	'plugins/server_manager/includes/JobCommandBuilder.php', 'plugins/server_manager/includes/provisioning/ProvisionPendingSsl.php',
	'includes/ReleaseProvenance.php',
);
$missing = array(); $free = array();
foreach ($probes as $file) {
	$src = (string)file_get_contents(PathHelper::getIncludePath($file));
	if (strpos($src, 'SameSiteFetch::exec(') === false) { $missing[] = $file; }
	if (preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*true|follow_location\W+=>\s*1/', $src)) { $free[] = $file; }
}
check($missing === array(), 'each of the five node probes that follows a redirect follows it through SameSiteFetch', implode(', ', $missing));
check($free === array(), 'and none of them lets curl follow redirects by itself', implode(', ', $free));

harness_finish();
