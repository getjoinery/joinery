<?php
/** @joinery-test
 * name: cached_page_no_database
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/theme/**includes/*.php, public_html/plugins/**includes/*.php]
 */
/**
 * A page served from the page cache never touches the database
 * (specs/request_path_speedups.md WP1).
 *
 * The command line starts no session, and the session is where a cached
 * request loads its first core classes, so this serves serve.php from a
 * local web process: a public page is requested once to store it, then
 * again, and the request the cache answers must have run no statement and
 * opened no database link. The page cache is pointed at a scratch
 * directory, so the site's own cache is neither read nor written.
 *
 * It also pins the rule that makes this possible: the class autoloader
 * takes a core class to the theme chain only when some theme or plugin
 * ships a file of that name, and a theme's PublicPage is still the one
 * that loads.
 *
 * It also checks the security headers survive the cache: the page the cache
 * answers carries the same Content-Security-Policy, X-Frame-Options,
 * nosniff and the rest as the page it was built from
 * (specs/strict_script_policy.md WP0), and an entry saved before headers
 * were recorded is built afresh rather than served bare.
 *
 * Run: php tests/run.php --only=tests/core/cached_page_no_database_test.php
 *
 * @version 1.10 - an address that names nothing leaves no file and no line in the index
 * @version 1.9 - a mark a person set outlives the second look and a flush from the web
 * @version 1.8 - the one request in a hundred that rebuilds a page saves what it built, and never while the cache is off
 * @version 1.7 - a __route of the request's own chooses nothing, and an oddly spelled address keeps its own copy
 * @version 1.6 - Strict-Transport-Security goes to a cached request that came over HTTPS, from a copy built over HTTP
 * @version 1.5 - the cache carries no nonce (WP10): the nonce swap checks are replaced by one that none is saved or served
 * @version 1.4 - the URL in the cached page's comment cannot close it
 * @version 1.3 - a page already holding the nonce placeholder is never cached
 * @version 1.2 - a page built with a CspNonce is saved with a placeholder and served with a fresh one
 * @version 1.1 - a cached page carries the security headers of the page it was built from
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// ── The autoloader's rule ───────────────────────────────────────────────────
section('Which core classes go to the theme chain');

$overridable = new ReflectionMethod('ClassAutoloader', 'overridable');
$names = $overridable->invoke(null);
check(is_array($names), 'the overridable names are an array');
check(!isset($names['PageProbe']) && !isset($names['SessionControl']) && !isset($names['StaticPageCache']),
	'a core class no theme or plugin ships is not taken to the theme chain');

$expected = array();
foreach (array('theme', 'plugins') as $kind) {
	foreach (glob(PathHelper::getIncludePath($kind) . '/*/includes/*.php') ?: array() as $file) {
		$name = basename($file, '.php');
		if (is_file(PathHelper::getIncludePath('includes/' . $name . '.php'))) {
			$expected[$name] = true;
		}
	}
}
ksort($expected);
$got = $names;
ksort($got);
check($got === $expected, 'the names are exactly the core includes/ files a theme or plugin also ships',
	'got ' . json_encode(array_keys($got)) . ', expected ' . json_encode(array_keys($expected)));

$theme_dir = PathHelper::getActiveThemeDirectory();
$theme_page = $theme_dir ? PathHelper::getIncludePath($theme_dir . '/includes/PublicPage.php') : '';
if ($theme_page !== '' && is_file($theme_page)) {
	check(isset($names['PublicPage']), 'PublicPage, which the active theme ships, is taken to the theme chain');
	if (!class_exists('PublicPage', false)) {
		class_exists('PublicPage');
	}
	$loaded = (new ReflectionClass('PublicPage'))->getFileName();
	check(realpath($loaded) === realpath($theme_page), "the active theme's PublicPage is the one loaded", (string)$loaded);
} else {
	harness_skip('the active theme ships no PublicPage of its own');
}

// ── An entry saved without its headers ──────────────────────────────────────
section('An entry with no recorded headers is built, never served bare');

$legacy_dir = harness_scratch_dir('cached_page_legacy');
StaticPageCache::setCacheDirForTests($legacy_dir);
StaticPageCache::createCache('/legacy-probe', array(), '<html><head></head><body>x</body></html>',
	array('headers' => array('X-Frame-Options: SAMEORIGIN'), 'https_redirect' => false));
$meta = StaticPageCache::getCacheMetadata('/legacy-probe', array());
check(is_array($meta) && $meta['headers'] === array('X-Frame-Options: SAMEORIGIN'),
	'createCache() records the transport headers it is handed in the index entry');
$index_file = rtrim($legacy_dir, '/') . '/index.json';
$index = json_decode((string)file_get_contents($index_file), true);
foreach ($index as $hash => $entry) {
	if (is_array($entry) && ($entry['url'] ?? '') === '/legacy-probe') {
		// The index names a page's header set; an entry saved before headers
		// were recorded names none and carries none.
		unset($index[$hash]['headers'], $index[$hash]['headers_id']);
	}
}
file_put_contents($index_file, json_encode($index));
StaticPageCache::setCacheDirForTests($legacy_dir); // forget the index read above
$file = StaticPageCache::checkCache('/legacy-probe', array());
check(is_string($file) && $file !== 'nostatic', 'the old-style entry is still found by checkCache()');
ob_start();
$served_legacy = is_string($file) ? StaticPageCache::serve($file, '/legacy-probe', array()) : true;
$printed = ob_get_clean();
check($served_legacy === false && $printed === '', 'serve() refuses it and prints nothing');
check(StaticPageCache::checkCache('/legacy-probe', array()) === false, 'and drops it, so the build that follows saves it again');

section('A cached page carries no nonce, saved or served');
// The strict script policy names no nonce (specs/strict_script_policy.md
// WP10), so nothing writes one: the page as saved and as served has none, and
// neither do the headers recorded with it.
$html = '<html><head></head><body><script src="/assets/js/x.js"></script></body></html>';
StaticPageCache::createCache('/cache-csp-probe', array(), $html, array(
	'headers' => array("Content-Security-Policy-Report-Only: script-src 'self'"),
	'https_redirect' => false,
));
$saved_meta = StaticPageCache::getCacheMetadata('/cache-csp-probe', array());
$saved_file = StaticPageCache::checkCache('/cache-csp-probe', array());
$saved_body = is_string($saved_file) ? (string)file_get_contents($saved_file) : '';
check($saved_body !== '' && stripos($saved_body, 'nonce') === false
	&& stripos(implode("\n", $saved_meta['headers'] ?? array()), 'nonce') === false,
	'the saved page and its recorded headers name no nonce');
ob_start();
$served = is_string($saved_file) && StaticPageCache::serve($saved_file, '/cache-csp-probe', array());
$printed = (string)ob_get_clean();
check($served && stripos($printed, 'nonce') === false, 'and the page goes out as it was saved, with none');
check(!class_exists('CspNonce'), 'the nonce class is gone');
$evil_path = '/x--><script>steal()</script><!--';
StaticPageCache::createCache($evil_path, array(), '<html><head></head><body>ok</body></html>',
	array('headers' => array(), 'https_redirect' => false));
$evil_file = StaticPageCache::checkCache($evil_path, array());
$evil_body = is_string($evil_file) ? (string)file_get_contents($evil_file) : '';
check($evil_body !== '' && strpos($evil_body, '<script') === false && substr_count($evil_body, '-->') === 1,
	'a path holding --> cannot close the cached page\'s comment');
StaticPageCache::setCacheDirForTests(null);
foreach (glob(rtrim($legacy_dir, '/') . '/*') ?: array() as $f) { @unlink($f); }
@rmdir($legacy_dir);

// ── A cached page over a real web session ───────────────────────────────────
section('A cached page runs no statement and opens no link');

$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = 0;
if ($sock) {
	$name = (string)stream_socket_get_name($sock, false);
	fclose($sock);
	$port = (int)substr($name, strrpos($name, ':') + 1);
}
$dir = harness_scratch_dir('cached_page');
@mkdir($dir . '/cache', 0700, true);
@mkdir($dir . '/sessions', 0700, true);
$log = $dir . '/requests.log';
$router = $dir . '/router.php';
file_put_contents($router, '<?php
$root = getenv("CPT_ROOT");
chdir($root);
require_once($root . "/includes/PathHelper.php");
require_once($root . "/includes/Globalvars.php");
StaticPageCache::setCacheDirForTests(getenv("CPT_CACHE"));
// The router rolls rand(1, 100) once for a page the cache knows: a test says what comes up.
if (isset($_SERVER["HTTP_X_CPT_SEED"])) { mt_srand((int)$_SERVER["HTTP_X_CPT_SEED"]); }
// A flush made by a web request, as a settings save makes one.
if (isset($_SERVER["HTTP_X_CPT_FLUSH"])) { StaticPageCache::clearAll(); }
register_shutdown_function(function () {
	$connected = class_exists("DbConnector", false)
		&& (new ReflectionProperty("DbConnector", "instance"))->getValue() !== null;
	$hit = false;
	foreach (headers_list() as $header) {
		if (stripos($header, "X-Cache: HIT") === 0) { $hit = true; }
	}
	file_put_contents(getenv("CPT_LOG"), json_encode(array(
		"uri" => $_SERVER["REQUEST_URI"],
		"hit" => $hit,
		"session" => session_status() === PHP_SESSION_ACTIVE || session_id() !== "",
		"connected" => $connected,
		"statements" => class_exists("GuardedPdo", false) ? GuardedPdo::$statements : 0,
	)) . "\n", FILE_APPEND);
});
require($root . "/serve.php");
');

$proc = null;
if ($port) {
	$env = array_merge(getenv(), array(
		'CPT_ROOT' => PathHelper::getIncludePath(''),
		'CPT_CACHE' => $dir . '/cache',
		'CPT_LOG' => $log,
	));
	$proc = proc_open(array('php', '-d', 'session.save_path=' . $dir . '/sessions', '-S', '127.0.0.1:' . $port, $router),
		array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes, null, $env);
	$up = false;
	for ($i = 0; $i < 100 && is_resource($proc); $i++) {
		$s = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
		if ($s) { fclose($s); $up = true; break; }
		usleep(50000);
	}
	if (!$up && is_resource($proc)) { proc_terminate($proc); proc_close($proc); $proc = null; }
}
harness_defer(function () use (&$proc, $dir) {
	if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
	foreach (array('cache', 'sessions', '') as $sub) {
		foreach (glob(rtrim($dir . '/' . $sub, '/') . '/{,.}*', GLOB_BRACE) ?: array() as $f) {
			if (is_file($f)) { @unlink($f); }
		}
		@rmdir(rtrim($dir . '/' . $sub, '/'));
	}
});

if (!is_resource($proc)) {
	harness_skip('no local web process could start');
	harness_finish();
	exit;
}

$jar = $dir . '/cookies.txt';
$get = function (string $path, array $send = array(), ?string $post = null) use ($port, $jar, $log) {
	$read_log = function () use ($log): array {
		return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : array();
	};
	$seen = count($read_log());
	$ch = curl_init('http://127.0.0.1:' . $port . $path);
	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER => true,
		CURLOPT_TIMEOUT => 60,
		CURLOPT_HTTPHEADER => $send,
		CURLOPT_COOKIEJAR => $jar,
		CURLOPT_COOKIEFILE => $jar,
		CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
	));
	if ($post !== null) {
		curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
	}
	$raw = (string)curl_exec($ch);
	$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$head = substr($raw, 0, (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE));
	$security = array();
	$hsts = null;
	foreach (preg_split('/\r?\n/', $head) as $line) {
		$name = strtolower(trim((string)strtok($line, ':')));
		if ($name === 'strict-transport-security') {
			$hsts = trim((string)substr($line, strlen($name) + 1));
		}
		if (in_array($name, StaticPageCache::TRANSPORT_HEADERS, true)) {
			$security[] = trim($line);
		}
	}
	sort($security);
	// The web process writes its line as the request ends, which can be after
	// the whole answer has arrived: wait for this request's own.
	$lines = $read_log();
	for ($i = 0; $i < 200 && count($lines) <= $seen; $i++) {
		usleep(10000);
		$lines = $read_log();
	}
	if (count($lines) <= $seen) $lines = array();
	$last = $lines ? json_decode((string)end($lines), true) : null;
	return array('status' => $status, 'log' => is_array($last) ? $last : array(), 'security' => $security, 'hsts' => $hsts,
		'title' => preg_match('#<title>(.*?)</title>#s', $raw, $m) ? trim($m[1]) : '', 'body' => $raw);
};

// The first public page the cache will hold. One in a hundred cached
// requests rebuilds the page instead of serving it, so each is asked for a
// few times and the first the cache answers is the one examined.
$served = null;
$tried = array();
foreach (array('/pricing', '/', '/blog', '/events', '/login') as $candidate) {
	$first = $get($candidate);
	if ($first['status'] !== 200) {
		$tried[] = $candidate . ' answered ' . $first['status'];
		continue;
	}
	for ($i = 0; $i < 4; $i++) {
		$again = $get($candidate);
		if (!empty($again['log']['hit'])) {
			$served = array('path' => $candidate, 'log' => $again['log'],
				'built' => $first['security'], 'cached' => $again['security'],
				'built_hsts' => $first['hsts'], 'cached_hsts' => $again['hsts']);
			break 2;
		}
	}
	$tried[] = $candidate . ' was never served from the cache';
}

if ($served === null) {
	harness_skip('this site has no public page the cache holds (' . implode('; ', $tried) . ')');
} else {
	$entry = $served['log'];
	check(!empty($entry['session']), $served['path'] . ': the cached request ran with a real session');
	check(($entry['statements'] ?? -1) === 0, $served['path'] . ': the cached request ran no statement',
		'statements: ' . json_encode($entry['statements'] ?? null));
	check(($entry['connected'] ?? true) === false, $served['path'] . ': the cached request opened no database link');

	section('A cached page carries the security headers of the page it was built from');
	check($served['built'] !== array(), $served['path'] . ': the built page sent security headers to compare against',
		'none of ' . implode(', ', StaticPageCache::TRANSPORT_HEADERS));
	check($served['cached'] === $served['built'], $served['path'] . ': the cached page sends exactly the same ones',
		'built: ' . json_encode($served['built']) . ' cached: ' . json_encode($served['cached']));

	section('Strict-Transport-Security goes to a request that came over HTTPS, built or cached');
	// The copy above was built over plain HTTP, so it was saved by a request
	// that got no such header. The local process is reached from loopback,
	// whose word that the visitor is on HTTPS is believed.
	$policy = LibraryFunctions::hsts_policy();
	check($served['built_hsts'] === null && $served['cached_hsts'] === null,
		$served['path'] . ': over plain HTTP neither the built page nor the cached one sends it',
		'built: ' . json_encode($served['built_hsts']) . ' cached: ' . json_encode($served['cached_hsts']));
	$built_secure = $get('/login', array('X-Forwarded-Proto: https'));
	check($built_secure['hsts'] === ($policy === '' ? null : $policy) && empty($built_secure['log']['hit']),
		'/login, built for a request over HTTPS, sends ' . ($policy === '' ? 'none, as this site is set' : 'the site\'s value'),
		'sent: ' . json_encode($built_secure['hsts']) . ' wanted: ' . json_encode($policy));
	$default = LibraryFunctions::hsts_value('auto', '1', '');
	check($default === 'max-age=31536000', 'by default that value is a year for this domain, with no includeSubDomains', $default);
	$secure_hit = null;
	for ($i = 0; $i < 4 && $secure_hit === null; $i++) {
		$again = $get($served['path'], array('X-Forwarded-Proto: https'));
		if (!empty($again['log']['hit'])) {
			$secure_hit = $again;
		}
	}
	if ($secure_hit === null) {
		harness_skip($served['path'] . ' was not served from the cache over HTTPS');
	} elseif ($policy === '') {
		check($secure_hit['hsts'] === null, 'this site sends none (HTTP only, or enable_hsts off), and the cached page sends none');
	} else {
		check($secure_hit['hsts'] === $policy, $served['path'] . ': the cached page sends the site\'s value over HTTPS',
			'sent: ' . json_encode($secure_hit['hsts']) . ' wanted: ' . $policy);
		check(($secure_hit['log']['connected'] ?? true) === false, 'and still opened no database link');
	}
}

section('The page is the one at the address asked for, whatever __route the request carries');
$login = $get('/login');
check($login['status'] === 200 && $login['title'] !== '', '/login answers with its page', $login['status'] . ' ' . $login['title']);
foreach (array('/zz-none?__route=login', '/zz-none?a=1&__route=login', '/zz-none?%5F_route=login', '/zz-none?__route[]=login',
		'/serve.php?__route=login', '/%73erve.php?__route=login', '//serve.php?__route=login', '/./serve.php?__route=login', '/serve%2ephp?__route=login') as $asked) {
	$r = $get($asked);
	check($r['status'] === 404 && $r['title'] !== $login['title'], "$asked answers 404", $r['status'] . ' ' . $r['title']);
}
$r = $get('/zz-none', array(), '__route=login');
check($r['status'] === 404 && $r['title'] !== $login['title'], 'a form field named __route chooses nothing either', $r['status'] . ' ' . $r['title']);
$r = $get('/login?__route=zz-none');
check($r['status'] === 200 && $r['title'] === $login['title'], '/login?__route=zz-none is still /login', $r['status'] . ' ' . $r['title']);

section('An address that names nothing leaves nothing behind');
// A line in the index for each would be one more that every page view reads,
// for as long as the index lives, and the addresses are a stranger's to make up.
$made_up = 'zz-nobody-made-' . bin2hex(random_bytes(3));
$index_now = function () use ($dir): string { return (string)@file_get_contents($dir . '/cache/index.json'); };
$files_now = function () use ($dir): int { return count(glob($dir . '/cache/*') ?: array()); };
foreach (array('/documentation/' . $made_up, '/book/' . $made_up, '/drive/zip/' . $made_up, '/blog/tag/' . $made_up, '/' . $made_up) as $asked) {
	$lines_before = $index_now();
	$files_before = $files_now();
	$r = $get($asked);
	check(in_array($r['status'], array(302, 404), true) && strpos($index_now(), $made_up) === false && $index_now() === $lines_before && $files_now() === $files_before,
		"$asked keeps no page and writes no line", $r['status'] . ', ' . $files_before . ' files then ' . $files_now());
}

if ($served !== null) {
	section('The one request in a hundred that rebuilds a page saves what it built');
	$seed_for = function (bool $one): string {
		for ($seed = 1; ; $seed++) {
			mt_srand($seed);
			if ((rand(1, 100) === 1) === $one) break;
		}
		mt_srand();
		return 'X-Cpt-Seed: ' . $seed;
	};
	$refresh = array($seed_for(true));
	$usual = array($seed_for(false));
	$page = $served['path'];
	// What the index the web process wrote says of the page.
	$state = function () use ($dir, $page): string {
		foreach ((array)json_decode((string)file_get_contents($dir . '/cache/index.json'), true) as $entry) {
			if (is_array($entry) && ($entry['url'] ?? null) === $page) return (string)($entry['status'] ?? '');
		}
		return 'none';
	};
	$saved_pages = function () use ($dir): int { return count(glob($dir . '/cache/*.html') ?: array()); };

	$get($page, $usual);
	check(!empty($get($page, $usual)['log']['hit']), "$page is served from the cache");
	$rebuilt = $get($page, $refresh);
	check($rebuilt['status'] === 200 && empty($rebuilt['log']['hit']), 'the refresh builds it again');
	check($state() === 'cached' && !empty($get($page, $usual)['log']['hit']), 'and saves it: the next visitor is served from the cache', $state());

	StaticPageCache::setCacheDirForTests($dir . '/cache');
	StaticPageCache::markAsNostatic($page, array());
	$get($page, $refresh);
	check($state() === 'nostatic' && empty($get($page, $usual)['log']['hit']), 'a page a person marked is built each time, the refresh too', $state());
	$get($page, array($usual[0], 'X-Cpt-Flush: 1'));
	check($state() === 'nostatic' && $saved_pages() === 0, 'and a flush of the whole cache, which drops every saved page', $state() . ', ' . $saved_pages());
	StaticPageCache::setCacheDirForTests($dir . '/cache');
	StaticPageCache::deleteEntry($page, array());
	$get($page, $usual);
	check($state() === 'cached' && !empty($get($page, $usual)['log']['hit']), 'until it is deleted: the page is saved and served again', $state());

	StaticPageCache::setCacheDirForTests($dir . '/cache');
	StaticPageCache::invalidateUrl($page, array());
	StaticPageCache::setEnabled(false);
	$before = $saved_pages();
	$off = $get($page, $refresh);
	check($off['status'] === 200 && $state() === 'none' && $saved_pages() === $before,
		'while the cache is switched off, neither look saves anything', $state() . ', ' . $before . ' then ' . $saved_pages());
	StaticPageCache::setCacheDirForTests($dir . '/cache');
	StaticPageCache::setEnabled(true);
	StaticPageCache::setCacheDirForTests(null);
}

if ($served !== null && $served['path'] !== '/') {
	section('A page asked for in an odd way is not the copy the next visitor gets');
	StaticPageCache::setCacheDirForTests($dir . '/cache');
	$page = $served['path'];
	$odd_path = '/%' . bin2hex($page[1]) . substr($page, 2);
	foreach (array("$page?__route=zz-marker" => 'zz-marker', $odd_path => $odd_path, "/.$page?x&__route[]=zz-marker" => 'zz-marker',
			"$page/" => "$page/\"", "$page%2F" => '%2F') as $odd => $mark) {
		array_map('unlink', array_filter(glob($dir . '/cache/{,.}*', GLOB_BRACE) ?: array(), 'is_file'));
		$first = $get($odd);
		check($first['status'] === 200, "$odd answers with the page", (string)$first['status']);
		$next = $get($page);
		check(strpos($next['body'], $mark) === false, "after $odd, $page carries only its own address");
		check((int)preg_match('#<link rel="canonical" href="[^"]*' . preg_quote($page, '#') . '">#', $next['body']) === 1, "and its canonical address is $page");
	}
}

harness_finish();
