<?php
/** @joinery-test
 * name: js_api_transport
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * Core page scripts call an API action through joineryApi, never by hand.
 *
 * assets/js/joinery-api.js is the one sender: it reads the session's current
 * token, retries once when a page left open holds a stale one, and tells a
 * visitor who has been signed out how to get back in. A script that writes
 * its own fetch() to /api/v1/action/ has none of that: after an idle hour its
 * first click fails, or it polls forever in silence.
 *
 * Two things are read in every core file that can put script on a page: an
 * action address held by a file that also sends requests itself (fetch or
 * XMLHttpRequest), wherever in the file the address is written, and the token
 * header set by hand. Each is allowed only where the list below says why.
 *
 * Core only: plugin scripts are not read here.
 *
 * Runs offline, no DB: it reads files and never includes them.
 * Run: php tests/unit/js_api_transport_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** file => array(action addresses beside its own sender, hand-set token headers, why). */
$allowed = array(
	'assets/js/joinery-api.js' => array(2, 1, 'the sender itself'),
	'assets/js/passkeys.js'    => array(1, 1,
		'passkey_client_report is sent as the page leaves (keepalive) and must never raise or retry'),
	'assets/js/drive-upload.js' => array(0, 1,
		'raw bytes to /api/v1/drive_upload/{token}, not an action; the token is read with joineryApi.csrf()'),
	'assets/js/profile-security.js' => array(0, 1,
		'one GET of the passkey list; the token is read with joineryApi.csrf()'),
	'plugins/boards/assets/js/boards.js' => array(0, 1,
		'raw bytes to /api/v1/drive_upload/{token}, not an action; the token is read with joineryApi.csrf()'),
	'plugins/sign/assets/js/sign-admin.js' => array(0, 1,
		'raw bytes to /api/v1/drive_upload/{token}, not an action; the token is read with joineryApi.csrf()'),
	'plugins/mailbox/assets/mail_import_panel.js' => array(0, 1,
		'raw bytes to /api/v1/drive_upload/{token}, not an action'),
	'plugins/mailbox/assets/mailbox_fortress.js' => array(1, 0,
		'its action goes through joineryApi.postForm; its own fetch reads attachments, not actions'),
	'plugins/mailbox/assets/admin_domains.js' => array(1, 1,
		'passkey_client_report is sent as the page leaves (keepalive) and must never raise or retry'),
);

/** Count action addresses a self-sending file holds, and hand-set token headers. */
function transport_reads(string $src): array {
	// Its own sender: fetch( or window.fetch(, never ->fetch( or .fetch(.
	$sends = preg_match('#(?<![\w$>.])(?:window\.)?fetch\(|\bXMLHttpRequest\b#', $src);
	$addresses = $sends ? preg_match_all('#[\'"`]/api/v1/action/#', $src) : 0;
	$headers = preg_match_all('#[\'"]X-Joinery-Csrf[\'"]\s*\]?\s*[:=]#', $src)
		+ preg_match_all('#\.(?:set|append)\(\s*[\'"]X-Joinery-Csrf[\'"]#', $src);
	return array((int)$addresses, (int)$headers);
}

/** Every core script and page a browser runs, by path under the web root. */
function transport_sources(string $root): array {
	$out = array();
	$tops = array('assets/js', 'views', 'adm', 'includes', 'logic', 'theme');
	// Plugins' scripts and pages too: a browser runs them the same way.
	foreach (glob($root . 'plugins/*', GLOB_ONLYDIR) ?: array() as $plugin_dir) {
		foreach (array('assets', 'views', 'admin', 'includes', 'logic') as $sub) {
			$tops[] = 'plugins/' . basename($plugin_dir) . '/' . $sub;
		}
	}
	foreach ($tops as $top) {
		if (!is_dir($root . $top)) continue;
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $top, FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			$path = $file->getPathname();
			if (!preg_match('/\.(js|php)$/', $path) || preg_match('/\.min\.js$/', $path) || strpos($path, '/vendor/') !== false) {
				continue;
			}
			$out[] = substr($path, strlen($root));
		}
	}
	sort($out);
	return $out;
}

section('No script sends an API action by hand');

$root = PathHelper::getIncludePath('');
$sources = transport_sources($root);
check(count($sources) > 150, 'scripts and pages were found', count($sources) . ' files');

$over = array();
$under = array();
foreach ($sources as $rel) {
	list($fetches, $headers) = transport_reads((string)file_get_contents($root . $rel));
	$may = $allowed[$rel] ?? array(0, 0, '');
	if ($fetches > $may[0]) $over[] = "$rel: $fetches action address(es) beside its own sender, allowed {$may[0]}";
	if ($headers > $may[1]) $over[] = "$rel: sets the token header $headers time(s), allowed {$may[1]}";
	if (isset($allowed[$rel]) && ($fetches < $may[0] || $headers < $may[1])) {
		$under[] = "$rel: listed for {$may[0]}/{$may[1]}, has $fetches/$headers";
	}
}
check(!$over, 'every action call goes through joineryApi', implode('; ', $over));
check(!$under, 'the list allows no more than each file uses', implode('; ', $under));
check(!array_diff(array_keys($allowed), $sources), 'every listed file exists',
	implode(', ', array_diff(array_keys($allowed), $sources)));

section('The reader sees a hand-written call');

check(transport_reads("fetch('/api/v1/action/thing', { method: 'POST' })") === array(1, 0), 'a literal address');
check(transport_reads("fetch('/api/v1/action/' + config.action, {\n headers: { 'X-Joinery-Csrf': csrf() } })") === array(1, 1),
	'a built address, with the header');
check(transport_reads("function api(url, o) { return fetch(url, o); }\napi('/api/v1/action/a'); api('/api/v1/action/b');") === array(2, 0),
	'a private sender handed its addresses');
check(transport_reads("headers['X-Joinery-Csrf'] = token;") === array(0, 1), 'the header set by assignment');
check(transport_reads("h.set('X-Joinery-Csrf', t); h.append(\"X-Joinery-Csrf\", t);") === array(0, 2), 'the header set by method');
check(transport_reads("joineryApi.post('thing', {}); fetch('/static/x.json');") === array(0, 0),
	'the shared sender and an unrelated fetch are not counted');
check(transport_reads("\$r = \$q->fetch(PDO::FETCH_ASSOC); \$u = '/api/v1/action/image_list';") === array(0, 0),
	'a database fetch beside an address is not a sender');

harness_finish();
