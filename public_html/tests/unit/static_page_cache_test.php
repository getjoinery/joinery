<?php
/** @joinery-test
 * name: static_page_cache
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/utils/upgrade.php, public_html/serve.php, public_html/plugins/mailbox/serve.php, public_html/plugins/email_lists/serve.php]
 */
/**
 * What the page cache must refuse to remember.
 *
 * The cache keys on the full URL, and it writes down a verdict even for URLs it
 * declines to cache. Both of those are fine for pages, which are requested over
 * and over under the same address. They are ruinous for a URL that is unique by
 * construction: a signed download link carries its own signature and expiry, so
 * no two requests for the same file share an address, nothing can ever hit, and
 * every request leaves an entry nothing will ever read again.
 *
 * The index is rewritten whole on each save. So the cost is not the wasted disk
 * -- it is that each download makes the next one slower, until `json_encode`
 * asks for 27 MB, exceeds the memory limit, and every request that touches the
 * cache answers 500. A soak rig found it as file downloads failing forever:
 * 59,977 cached signed URLs, a 1.6 GB cache directory, and a client retrying a
 * download that could not succeed again.
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/route.php');
harness_boot();

// A browser-ish agent: the User-Agent rules are not what is under test here,
// and an empty one would short-circuit every check below.
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64)';

section('a signed download link is never cached');

$signed = ['expires' => '1787078905', 'sig' => str_repeat('a', 64)];

check(
    StaticPageCache::shouldCache('/uploads/shot-004.psd', $signed, 'binary') === false,
    'a signed upload URL is not cacheable'
);
check(
    StaticPageCache::shouldCache('/uploads/notes.txt', $signed, 'plain text') === false,
    'nor is one whose name ends in a cacheable extension'
);
check(
    StaticPageCache::isExcludedPath('/uploads/anything.txt'),
    'the uploads path is excluded outright'
);
check(
    LibraryFunctions::hsts_value('auto', '1', '') === 'max-age=31536000'
        && LibraryFunctions::hsts_value('https_redirect', '1', '1') === 'max-age=31536000; includeSubDomains'
        && LibraryFunctions::hsts_value('http', '1', '1') === ''
        && LibraryFunctions::hsts_value('auto', '', '1') === ''
        && LibraryFunctions::hsts_value('auto', false, false) === '',
    'Strict-Transport-Security covers this domain, subdomains only when asked, and is not sent by an HTTP-only site or with the setting off'
);
check(
    StaticPageCache::isExcludedPath('/server_manager/admin/index')
        && StaticPageCache::isExcludedPath('/joinery_ai//admin/index')
        && StaticPageCache::isExcludedPath('/joinery_ai/./%61dmin')
        && StaticPageCache::isExcludedPath('/0/joinery_ai/admin/index')
        && !StaticPageCache::isExcludedPath('/blog/administration')
        && !StaticPageCache::isExcludedPath('/blog'),
    "a plugin's admin page at /{plugin}/admin/{page} is excluded, in any spelling"
);

check(
    StaticPageCache::shouldCache('/some/page', ['sig' => 'abc'], '<!DOCTYPE html><html><body>hi</body></html>') === false,
    'nor is a signed address anywhere else'
);

section('an ordinary page is still cacheable');

// The guard has to stay narrow: if this fails the cache has been turned off
// rather than corrected.
check(
    StaticPageCache::shouldCache('/about', [], '<!DOCTYPE html><html><body>hi</body></html>') === true,
    'a plain public page still caches'
);

section('the URL extension is not taken as proof of the body');

// A file the user uploaded and called .txt may hold anything. A NUL byte says
// plainly that this is not the text page its name claims.
check(
    StaticPageCache::shouldCache('/downloads/report.txt', [], "PK\x03\x04\x00binary") === false,
    'a body with NUL bytes is not cached however the URL is spelled'
);
check(
    StaticPageCache::shouldCache('/downloads/report.txt', [], "a genuinely textual page") === true,
    'a real text file still is'
);


// ---------------------------------------------------------------------------
// specs/post_release_fleet_defects.md B4.5: three defects in one class.
$dir = harness_scratch_dir('static_cache') . '/run-' . getmypid();   // this run's own: a concurrent run's cleanup would empty it
@mkdir($dir, 0775, true);
StaticPageCache::setCacheDirForTests($dir);
harness_defer(function () use ($dir) {
    StaticPageCache::setCacheDirForTests(null);
    array_map('unlink', array_merge(glob($dir . '/*') ?: array(), glob($dir . '/.index.lock') ?: array()));
    @rmdir($dir);
});
$html = '<!DOCTYPE html><html><head></head><body>page</body></html>';

section('a request with an array query parameter is neither cached nor served');

check(StaticPageCache::createCache('/list', ['a' => ['1']], $html) === false,
    'createCache refuses ?a[]=1');
check(glob($dir . '/list*') === array() || glob($dir . '/list*') === false, 'and writes no file');
check(StaticPageCache::markAsNostatic('/list', ['a' => ['1']]) === false,
    'nor can it be marked');
check(StaticPageCache::createCache('/list', ['a' => '1'], $html) !== false,
    'the same page with a scalar parameter caches');
check(is_string(StaticPageCache::checkCache('/list', ['a' => '1'])), 'and is served');
check(StaticPageCache::checkCache('/list', ['a' => ['1']]) === 'nostatic',
    'a request with an array parameter is never served from the cache, whatever is in it');
check(StaticPageCache::checkCache('/list', ['a' => ['2']]) === 'nostatic',
    'so ?a[]=1 and ?a[]=2 can never share a file');

section('the steps of a sign-in or a password reset are never cached or served');

// A visitor halfway through a sign-in is not signed in, so only the excluded
// list keeps these pages out. /verify-totp cached with one account's factor
// choices (passkey only) was served to every later sign-in, and an account
// that proves itself with an authenticator app was offered no way to finish.
foreach (array('/verify-totp', '/profile/verify-stepup', '/password-reset-1', '/password-reset-2', '/password-reset-2fa',
        '/password-reset-totp', '/password-set', '/recovery-verify') as $step) {
    check(StaticPageCache::shouldCache($step, [], $html) === false, "{$step} is not cached");
}
check(StaticPageCache::createCache('/verify-totp', [], $html) !== false, 'an entry made before the path was excluded');
check(StaticPageCache::checkCache('/verify-totp', []) === 'nostatic', 'is never served');
check(StaticPageCache::getCacheMetadata('/verify-totp', []) === null, 'and is dropped from the index');

section('a copy\'s key page is never cached or served');

// It shows the request this machine's agent has staged. Cached a moment before
// the agent asked, it said "not waiting" to every later visit, and a copy from
// backups waited an hour for a key nobody could give it (site copy C11, C11b).
check(StaticPageCache::shouldCache('/copy-key', [], $html) === false, '/copy-key is not cached');
check(StaticPageCache::createCache('/copy-key', [], $html) !== false, 'an entry made before the path was excluded');
check(StaticPageCache::checkCache('/copy-key', []) === 'nostatic', 'is never served');
check(StaticPageCache::getCacheMetadata('/copy-key', []) === null, 'and is dropped from the index');

section('/_config cannot reach the config entry');

check(StaticPageCache::CONFIG_KEY !== '_config' && strpos(StaticPageCache::CONFIG_KEY, '.') !== false,
    'the config lives under a key with a "." in it, which no URL can produce');
check(StaticPageCache::markAsNostatic('/_config', []) === true, 'the page /_config can be marked');
check(StaticPageCache::getCacheStats()['enabled'] === true, 'and the cache is still on');
check(StaticPageCache::createCache('/about', [], $html) !== false && is_string(StaticPageCache::checkCache('/about', [])),
    'pages still cache and serve afterwards');
check(StaticPageCache::checkCache('/_config', []) === 'nostatic', 'the /_config entry is an ordinary page entry');
StaticPageCache::setEnabled(false);
check(StaticPageCache::checkCache('/about', []) === 'nostatic', 'turning the cache off still works');
StaticPageCache::setEnabled(true);

// A legacy index keeps the config under _config; it moves on load, and a
// page entry that happens to sit under _config is left as a page entry.
file_put_contents($dir . '/index.json', json_encode(array(
    '_config' => array('enabled' => false),
    'about' => array('status' => 'cached', 'url' => '/about', 'time' => 1, 'extension' => '.html'),
)));
StaticPageCache::setCacheDirForTests($dir);
check(StaticPageCache::getCacheStats()['enabled'] === false, 'a legacy _config is read as the config (off stays off)');
$migrated = json_decode((string)file_get_contents($dir . '/index.json'), true);
StaticPageCache::setEnabled(false);
$migrated = json_decode((string)file_get_contents($dir . '/index.json'), true);
check(isset($migrated[StaticPageCache::CONFIG_KEY]) && !isset($migrated['_config']),
    'and the next save writes it under the new key', json_encode(array_keys($migrated)));
$config_page_key_of = new ReflectionMethod('StaticPageCache', 'generateCacheKey');
$config_page_key = $config_page_key_of->invoke(null, '/_config', array());
check($config_page_key !== StaticPageCache::LEGACY_CONFIG_KEY && $config_page_key !== StaticPageCache::CONFIG_KEY,
    'the page /_config has a key of its own, not the config\'s old one', $config_page_key);
file_put_contents($dir . '/index.json', json_encode(array(
    StaticPageCache::CONFIG_KEY => array('enabled' => true),
    $config_page_key => array('status' => 'nostatic', 'url' => '/_config', 'time' => 1, 'set_by' => 'admin'),
)));
StaticPageCache::setCacheDirForTests($dir);
check(StaticPageCache::getCacheStats()['enabled'] === true && StaticPageCache::checkCache('/_config', []) === 'nostatic',
    'the page /_config is a page entry, and the config is untouched');

section('an unreadable index turns the cache off for the request, once in the log');

if (function_exists('posix_getuid') && posix_getuid() === 0) {
    harness_skip('unreadable index', 'root can read anything');
} else {
    file_put_contents($dir . '/index.json', json_encode(array(StaticPageCache::CONFIG_KEY => array('enabled' => true))));
    chmod($dir . '/index.json', 0000);
    StaticPageCache::setCacheDirForTests($dir);
    $warnings = array();
    set_error_handler(function ($no, $str) use (&$warnings) { $warnings[] = $str; return true; });
    check(StaticPageCache::checkCache('/about', []) === 'nostatic', 'nothing is served');
    check(StaticPageCache::createCache('/about', [], $html) === false, 'nothing is cached');
    check(StaticPageCache::markAsNostatic('/about', []) === false, 'nothing is marked');
    restore_error_handler();
    check($warnings === array(), 'and no warning is raised', implode('; ', $warnings));
    chmod($dir . '/index.json', 0664);
    // The index the pool owns was not replaced with the "off" placeholder,
    // which would have turned the cache off for good.
    $kept = json_decode((string)file_get_contents($dir . '/index.json'), true);
    check(($kept[StaticPageCache::CONFIG_KEY]['enabled'] ?? null) === true, 'and the index on disk was not rewritten', json_encode($kept));
    StaticPageCache::setCacheDirForTests($dir);
}

section('saveIndex() leaves a file the web user can read');

StaticPageCache::createCache('/about', [], $html);
$mode = fileperms($dir . '/index.json') & 0777;
check(($mode & 0044) === 0044, 'the index is group- and world-readable', decoct($mode));
$page_mode = fileperms($dir . '/about.html') & 0777;
check(($page_mode & 0044) === 0044, 'and so is a cached page', decoct($page_mode));

section('an account the folder does not belong to deletes pages there and makes no file');

$theirs = $dir . '/theirs';
$someone = posix_geteuid() + 1000;
StaticPageCache::setCacheDirForTests($theirs);
foreach (array('/gone', '/stays') as $page) { StaticPageCache::createCache($page, [], $html); }
$index = json_decode((string)file_get_contents($theirs . '/index.json'), true);
$index['../outside'] = array('status' => 'cached', 'url' => '/outside', 'time' => time(), 'extension' => '.txt');
$theirs_index = json_encode($index);
file_put_contents($theirs . '/index.json', $theirs_index);
file_put_contents($dir . '/outside.txt', 'somebody\'s');
unlink($theirs . '/.index.lock');
symlink($dir . '/made_elsewhere', $theirs . '/.index.lock');
StaticPageCache::setCacheDirForTests($theirs, $someone);
StaticPageCache::invalidatePaths(array('/gone', '/outside'), array());
check(!file_exists($theirs . '/gone.html') && file_exists($theirs . '/stays.html'), 'the page whose content changed is deleted, and no other');
check(file_exists($dir . '/outside.txt'), 'a name in the index that leads out of the folder deletes nothing');
check(StaticPageCache::createCache('/new', [], $html) === false && !file_exists($theirs . '/new.html'), 'no page is saved');
StaticPageCache::markAsNostatic('/stays', []);
StaticPageCache::tidyIndex();
check((string)file_get_contents($theirs . '/index.json') === $theirs_index, 'the index stays as it was');
check(!file_exists($dir . '/made_elsewhere'), 'and no lock file is made, nor anything where its name leads');
@unlink($dir . '/made_elsewhere');
unlink($theirs . '/.index.lock');
StaticPageCache::setCacheDirForTests($theirs);
$index = StaticPageCache::checkCache('/gone', []) === false ? json_decode((string)file_get_contents($theirs . '/index.json'), true) : array();
check(isset($index['stays']) && !isset($index['gone']), 'the web user\'s next request for the page drops its entry', json_encode(array_keys($index)));
array_map('unlink', array_merge(glob($theirs . '/*') ?: array(), glob($theirs . '/.index.lock') ?: array()));
@rmdir($theirs);
@unlink($dir . '/outside.txt');

// In a process of its own, on a site whose cache folder is a link.
$site = $dir . '/site';
foreach (array('/cache', '/somebodys') as $sub) { mkdir($site . $sub, 0775, true); }
file_put_contents($site . '/somebodys/notes.txt', 'somebody\'s');
symlink($site . '/somebodys', $site . '/cache/static_pages');
$code = 'class PathHelper { static function getSiteRoot() { return ' . var_export($site, true) . '; } }'
    . ' require ' . var_export(PathHelper::getIncludePath('includes/StaticPageCache.php'), true) . '; echo StaticPageCache::clearAll();';
$said = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'));
check($said === '0' && file_exists($site . '/somebodys/notes.txt'), 'a cache folder that is a link is left alone on the command line', $said);
harness_remove_tree($site);
StaticPageCache::setCacheDirForTests($dir);

section('a CLI clearAll() deletes files and never rewrites the index');

StaticPageCache::createCache('/about', [], $html);
$before = (string)file_get_contents($dir . '/index.json');
$removed = StaticPageCache::clearAll();
check($removed >= 1 && !file_exists($dir . '/about.html'), 'the cached files are gone', (string)$removed);
check((string)file_get_contents($dir . '/index.json') === $before, 'the index file is byte-for-byte what it was');
check(StaticPageCache::checkCache('/about', []) === false, 'the stale entry drops out on the next request for it');

section('an upgrade\'s flush keeps the index, so a cache turned off stays off');

// upgrade.php flushes the cache with find, as the root it often runs as. It
// deleted index.json with the pages, and a missing index reads as "on": a cache
// its operator had turned off came back on at every upgrade. Its own command is
// run here against a cache that is off.
$upgrade_src = (string)file_get_contents(PathHelper::getIncludePath('utils/upgrade.php'));
$flush = preg_match('/exec\(\'find \' \. escapeshellarg\(\$cache_dir\) \. \'([^\']*)\'/', $upgrade_src, $m) ? $m[1] : '';
check($flush !== '', 'upgrade.php flushes the cache directory with find', $flush);
$up_dir = $dir . '/upgrade_flush';
@mkdir($up_dir, 0775, true);
$off = json_encode([StaticPageCache::CONFIG_KEY => ['enabled' => false]]);
file_put_contents($up_dir . '/index.json', $off);
file_put_contents($up_dir . '/about.html', $html);
exec('find ' . escapeshellarg($up_dir) . $flush, $flush_out, $flush_rc);
check($flush_rc === 0 && !file_exists($up_dir . '/about.html'), 'its command deletes the saved pages', implode("\n", $flush_out));
check((string)@file_get_contents($up_dir . '/index.json') === $off, 'and keeps the index that says the cache is off');
array_map('unlink', glob($up_dir . '/*') ?: array());
@rmdir($up_dir);


section('Writers saving at once never collide');

// Every write goes through a temporary name and a rename. With one shared
// "{file}.tmp", two requests saving together renamed each other's temporary
// away and the loser failed on a file that was gone — crashing whatever test
// or request it ran in. Six processes each saving the same page and the index
// forty times, into this run's directory.
$race_dir = $dir . '/race';
@mkdir($race_dir, 0775, true);
$child = 'require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';'
	. 'set_error_handler(function ($n, $m) { fwrite(STDERR, "E: $m\n"); return true; });'
	. 'StaticPageCache::setCacheDirForTests(' . var_export($race_dir, true) . ');'
	. '$html = "<!DOCTYPE html><html><head></head><body>" . str_repeat("x", 20000) . "</body></html>";'
	. 'for ($i = 0; $i < 40; $i++) { StaticPageCache::createCache("/race-page", array(), $html); }'
	. 'echo "done";';
$procs = array();
for ($i = 0; $i < 6; $i++) {
	$procs[] = proc_open(array('php', '-r', $child), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes_i);
	$race_pipes[] = $pipes_i;
}
$errors = ''; $done = 0;
foreach ($procs as $k => $p) {
	$out = stream_get_contents($race_pipes[$k][1]);
	$errors .= stream_get_contents($race_pipes[$k][2]);
	proc_close($p);
	if (strpos($out, 'done') !== false) { $done++; }
}
check($done === 6 && $errors === '', 'six writers finish with no error between them', trim($errors));
check(!glob($race_dir . '/*.tmp'), 'and leave no temporary behind');
array_map('unlink', array_merge(glob($race_dir . '/*') ?: array(), glob($race_dir . '/.index.lock') ?: array()));
@rmdir($race_dir);

section('a page\'s security headers are kept once, not once per page');

// Almost every page of a site is built with the same headers, and they are
// most of an entry. Kept per entry, the index was a thousand copies of one
// string, read whole on every anonymous page view.
$hs_dir = $dir . '/header_sets';
@mkdir($hs_dir, 0775, true);
StaticPageCache::setCacheDirForTests($hs_dir);
$hs_html = '<!DOCTYPE html><html><head></head><body>hi</body></html>';
$hs_transport = array('headers' => array('X-Frame-Options: SAMEORIGIN',
	"Content-Security-Policy: default-src 'self'; img-src https://example.test/a/b"), 'https_redirect' => false);
$hs_other = array('headers' => array('X-Frame-Options: DENY'), 'https_redirect' => false);
StaticPageCache::createCache('/hs-one', array(), $hs_html, $hs_transport);
StaticPageCache::createCache('/hs-two', array(), $hs_html, $hs_transport);
StaticPageCache::createCache('/hs-three', array(), $hs_html, $hs_other);
$hs_index = json_decode((string)file_get_contents($hs_dir . '/index.json'), true);
check(is_array($hs_index[StaticPageCache::HEADERS_KEY] ?? null) && count($hs_index[StaticPageCache::HEADERS_KEY]) === 2,
	'two distinct header sets are stored for three pages', json_encode(array_keys($hs_index)));
check(!isset($hs_index['hs-one']['headers']) && isset($hs_index['hs-one']['headers_id'])
	&& $hs_index['hs-one']['headers_id'] === $hs_index['hs-two']['headers_id']
	&& $hs_index['hs-one']['headers_id'] !== $hs_index['hs-three']['headers_id'],
	'an entry names its set, and pages built alike name the same one');
$hs_meta = StaticPageCache::getCacheMetadata('/hs-one', array());
check(is_array($hs_meta) && ($hs_meta['headers'] ?? null) === $hs_transport['headers'],
	'a page is handed back the headers it was built with', json_encode($hs_meta));
check(StaticPageCache::getCacheMetadata('/hs-three', array())['headers'] === $hs_other['headers'],
	'and a page built differently gets its own');
check(StaticPageCache::countPath('/hs-one') === 1 && StaticPageCache::getCacheStats()['cached_urls'] === 3,
	'the stored sets are not counted as pages');
StaticPageCache::invalidateUrl('/hs-three', array());
$hs_index = json_decode((string)file_get_contents($hs_dir . '/index.json'), true);
check(count($hs_index[StaticPageCache::HEADERS_KEY] ?? array()) === 1, 'a set no page names any more is dropped');

// An index written before sets were shared: each entry carries its own
// headers. It is read as it is, and moved onto sets at the next change.
$hs_old = array(
	StaticPageCache::CONFIG_KEY => array('enabled' => true),
	'old-page' => array('status' => 'cached', 'url' => '/old-page', 'time' => time(), 'extension' => '.html',
		'headers' => $hs_transport['headers'], 'https_redirect' => false),
);
file_put_contents($hs_dir . '/index.json', json_encode($hs_old));
file_put_contents($hs_dir . '/old-page.html', $hs_html);
StaticPageCache::setCacheDirForTests($hs_dir);
check(StaticPageCache::checkCache('/old-page', array()) === $hs_dir . '/old-page.html'
	&& StaticPageCache::getCacheMetadata('/old-page', array())['headers'] === $hs_transport['headers'],
	'an entry that carries its own headers is still served with them');
StaticPageCache::markAsNostatic('/hs-unrelated', array());
$hs_index = json_decode((string)file_get_contents($hs_dir . '/index.json'), true);
check(!isset($hs_index['old-page']['headers']) && isset($hs_index['old-page']['headers_id'])
	&& StaticPageCache::getCacheMetadata('/old-page', array())['headers'] === $hs_transport['headers'],
	'and is moved onto a shared set at the next change, with the same headers');

// An entry naming a set the index does not hold has no headers recorded:
// serve() builds such a page afresh rather than sending it bare.
$hs_index['old-page']['headers_id'] = 'no-such-set';
file_put_contents($hs_dir . '/index.json', json_encode($hs_index));
StaticPageCache::setCacheDirForTests($hs_dir);
check(!isset(StaticPageCache::getCacheMetadata('/old-page', array())['headers']),
	'an entry whose set is missing is handed back with no headers');

section('an unknown URL is forgotten without rewriting the index');

$hs_before = file_get_contents($hs_dir . '/index.json');
$hs_inode = fileinode($hs_dir . '/index.json');
StaticPageCache::invalidateUrl('/never-heard-of-it', array('a' => '1'));
clearstatcache();
check(file_get_contents($hs_dir . '/index.json') === $hs_before && fileinode($hs_dir . '/index.json') === $hs_inode,
	'the index file is the same file, untouched');

section('two requests changing the index at once keep both changes');

// Each change used to be made to the copy a request read when it started and
// written back whole, so the later writer threw the earlier one's change away:
// a lost "this page changed" left a stale page being served. Six processes
// each write down forty URLs of their own; every one must be there after.
$lu_dir = $dir . '/lost_update';
@mkdir($lu_dir, 0775, true);
$lu_child = 'require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';'
	. 'set_error_handler(function ($n, $m) { fwrite(STDERR, "E: $m\n"); return true; });'
	. '$_SERVER["HTTP_USER_AGENT"] = "Mozilla/5.0";'
	. 'StaticPageCache::setCacheDirForTests(' . var_export($lu_dir, true) . ');'
	. 'for ($i = 0; $i < 40; $i++) { StaticPageCache::markAsNostatic("/w" . $argv[1] . "-" . $i, array()); }'
	. 'echo "done";';
$lu_procs = array(); $lu_pipes = array();
for ($i = 0; $i < 6; $i++) {
	$lu_procs[] = proc_open(array('php', '-r', $lu_child, '--', (string)$i), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $lu_p);
	$lu_pipes[] = $lu_p;
}
$lu_errors = ''; $lu_done = 0;
foreach ($lu_procs as $k => $p) {
	$out = stream_get_contents($lu_pipes[$k][1]);
	$lu_errors .= stream_get_contents($lu_pipes[$k][2]);
	proc_close($p);
	if (strpos($out, 'done') !== false) { $lu_done++; }
}
$lu_index = json_decode((string)file_get_contents($lu_dir . '/index.json'), true);
$lu_entries = 0;
foreach ((array)$lu_index as $key => $entry) {
	if (is_array($entry) && ($entry['status'] ?? '') === 'nostatic') { $lu_entries++; }
}
check($lu_done === 6 && $lu_errors === '', 'six writers finish with no error between them', trim($lu_errors));
check($lu_entries === 240, 'all 240 of their entries are in the index', "$lu_entries of 240");
check(!glob($lu_dir . '/*.tmp'), 'and no temporary is left behind');

section('a click id is not part of a page\'s name');

$ck_dir = $dir . '/click_ids';
@mkdir($ck_dir, 0775, true);
StaticPageCache::setCacheDirForTests($ck_dir);
StaticPageCache::createCache('/pricing', array(), $hs_html, $hs_transport);
$ck_file = $ck_dir . '/pricing.html';
check(StaticPageCache::checkCache('/pricing', array('fbclid' => 'IwAR0abc123')) === $ck_file,
	'/pricing?fbclid=... is served the copy of /pricing');
check(StaticPageCache::checkCache('/pricing', array('gclid' => 'Cj0KCQ', 'msclkid' => 'f00')) === $ck_file,
	'so is one with several click ids');
check(StaticPageCache::checkCache('/pricing', array('plan' => 'pro', 'fbclid' => 'x')) === false,
	'a real parameter beside a click id is still its own page');
// The page built for a click-id request is never the copy: a view may print
// the address it was asked for, and that address is the visitor's to choose.
check(StaticPageCache::carriesClickId(array('fbclid' => 'x')) && StaticPageCache::carriesClickId(array('a' => '1', 'gclid' => ''))
	&& !StaticPageCache::carriesClickId(array('page' => '2')) && !StaticPageCache::carriesClickId(array()),
	'a click id is told from an ordinary query');
check(StaticPageCache::createCache('/features', array('fbclid' => 'IwAR0zzz'), $hs_html, $hs_transport) === false
	&& !file_exists($ck_dir . '/features.html'),
	'a page built for a click-id request is not saved as the page\'s copy');
check(StaticPageCache::checkCache('/features', array()) === false,
	'so the next plain request builds /features from its own address');
for ($i = 0; $i < 25; $i++) {
	StaticPageCache::markAsNostatic('/landing', array('fbclid' => 'click' . $i));
}
check(StaticPageCache::countPath('/landing') === 0, 'twenty-five click ids on one page leave no entry at all');

section('a request carrying campaign tags is always built');

// The visit a campaign link describes is recorded when its page is built
// (SessionControl::save_visitor_event() reads utm_source and the rest), and a
// copy served from the cache builds nothing. So such a request is never
// served a copy, never saved as one, and leaves no entry behind.
$ck_campaign = array('utm_source' => 'newsletter', 'utm_campaign' => 'spring');
check(StaticPageCache::carriesCampaign($ck_campaign) && StaticPageCache::carriesCampaign(array('vs' => 'fb'))
	&& StaticPageCache::carriesCampaign(array('UTM_Medium' => 'email')),
	'utm_ tags in any case, and the site\'s short forms, are campaign tags');
check(!StaticPageCache::carriesCampaign(array()) && !StaticPageCache::carriesCampaign(array('page' => '2', 'fbclid' => 'x')),
	'an ordinary query and a click id are not');
check(StaticPageCache::checkCache('/pricing', $ck_campaign) === 'nostatic',
	'/pricing?utm_source=... is not served the copy of /pricing');
check(StaticPageCache::createCache('/pricing', $ck_campaign, $hs_html, $hs_transport) === false
	&& StaticPageCache::markAsNostatic('/pricing', $ck_campaign) === false,
	'it is not saved, and cannot be marked');
check(StaticPageCache::countPath('/pricing') === 1 && StaticPageCache::checkCache('/pricing', array()) === $ck_file,
	'and the copy of /pricing is still the one copy, still served');

StaticPageCache::setCacheDirForTests(null);
foreach (array($hs_dir, $lu_dir, $ck_dir) as $made) {
	array_map('unlink', array_merge(glob($made . '/*') ?: array(), glob($made . '/.index.lock') ?: array()));
	@rmdir($made);
}

section('one person\'s confirmation pages are never cached');

// A forwarding confirmation's token is ?t=, which the signed-link rule does
// not see, and a confirmed page carries no form: the route itself says so, or
// each link's page, naming both addresses, would be saved under its own key.
// It is mailbox's name page; its route file declares routes and nothing else.
$fc_routes = (function () {
	$routes = array();
	include(PathHelper::getIncludePath('plugins/mailbox/serve.php'));
	return $routes;
})();
check(($fc_routes['dynamic']['/mailbox/forward-confirm']['static_cache'] ?? null) === false,
	'/mailbox/forward-confirm is a route that is never cached', json_encode($fc_routes));

// A list confirmation names the person's lists the same way. Matched as a
// visitor asks for it, through the lists area's word.
if (PluginHelper::isPluginActive('email_lists')) {
	$lc_path = PluginHelper::url('email_lists', 'lists', 'confirm');
	$lc_match = harness_match_route($lc_path);
	check(is_array($lc_match) && !empty($lc_match['matched']) && is_array($lc_match['config'] ?? null)
		&& ($lc_match['config']['static_cache'] ?? null) === false,
		"$lc_path (the list confirmation) is a route that is never cached", json_encode($lc_match));
}

section('Two paths never share a cache key');
$key_of = new ReflectionMethod('StaticPageCache', 'generateCacheKey');
$k = function ($url, $params = array()) use ($key_of) { return $key_of->invoke(null, $url, $params); };
check($k('/blog/a-post') === 'blog_a-post', 'a path of letters, digits, hyphens and slashes keeps its plain name', $k('/blog/a-post'));
check($k('/a/b') !== $k('/a_b'), '/a/b and /a_b are two entries');
check($k('/a.b') !== $k('/a-b'), '/a.b and /a-b are two entries');
check($k('/a/b') !== $k('/a', array('b' => '')), 'a path and a query are two entries');
check($k('/a_b') === $k('/a_b'), 'the same path gives the same key');
// The hash is joined with a character no plain name holds, so the path that
// spells out another path's key does not get it.
$hashed = $k('/a_b');
check($k('/' . str_replace(array('_', '.'), '/', $hashed)) !== $hashed && $k('/' . str_replace('.', '/', $hashed)) !== $hashed,
	'a path written to look like another path\'s key is a different entry', $hashed);
check(strpos($k('/blog/a-post'), '.') === false && strpos($hashed, '.') !== false, 'only a hashed key holds a dot');

section('made-up query strings stop adding copies at the path\'s cap');

StaticPageCache::setCacheDirForTests($dir);   // never the site's own cache

for ($i = 0; $i < StaticPageCache::MAX_QUERY_COPIES; $i++) {
    StaticPageCache::createCache('/flood', ['x' => (string)$i], $html);
}
check(StaticPageCache::countPath('/flood') === StaticPageCache::MAX_QUERY_COPIES, 'the path fills to its cap', (string)StaticPageCache::countPath('/flood'));
check(StaticPageCache::createCache('/flood', ['x' => 'one-more'], $html) === false, 'a new query past the cap adds no copy');
check(StaticPageCache::countPath('/flood') === StaticPageCache::MAX_QUERY_COPIES, 'the index holds no more entries for it');
check(StaticPageCache::createCache('/flood', ['x' => '3'], $html) !== false, 'a query already held is saved again');
check(StaticPageCache::createCache('/flood', [], $html) !== false, 'the page itself, with no query, is always saved');

section('a page is kept only when it was asked for by its own address');
$kept_uri = $_SERVER['REQUEST_URI'] ?? null;
foreach (array('/kept/', '/kept%2F', '/%6bept', '/other') as $typed) {
	$_SERVER['REQUEST_URI'] = $typed . '?q=1';
	check(StaticPageCache::createCache('/kept', array(), $html) === false
		&& StaticPageCache::checkCache('/kept', array()) === false, "asked for as $typed, /kept is not saved");
}
$_SERVER['REQUEST_URI'] = '/kept?q=1';
check(StaticPageCache::createCache('/kept', array(), $html) !== false, 'asked for as /kept it is saved');
$_SERVER['REQUEST_URI'] = '/kept/';
check(is_string(StaticPageCache::checkCache('/kept', array())) && StaticPageCache::checkCache('/kept', array()) !== 'nostatic', 'and /kept/ is served that copy');
$_SERVER['REQUEST_URI'] = '/';
check(!StaticPageCache::askedByAnotherAddress('/'), 'the home page\'s own address is /');
$_SERVER['REQUEST_URI'] = '/admin/admin_static_cache';
check(StaticPageCache::markAsNostatic('/kept') !== false && StaticPageCache::checkCache('/kept', array()) === 'nostatic', 'an admin can mark a page from the cache\'s own admin page');
if ($kept_uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $kept_uri; }

section('a mark a person set stays until they delete it');
$mark_uri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/admin/admin_static_cache';
$mark_status = function (string $path) use ($dir): string {
	StaticPageCache::setCacheDirForTests($dir . '/marks');
	foreach (StaticPageCache::listEntries() as $e) {
		if ($e['url'] === $path) return $e['status'] . ($e['by_admin'] ? ' by admin' : '');
	}
	return 'none';
};
StaticPageCache::setCacheDirForTests($dir . '/marks');
unset($_SERVER['REQUEST_URI']);
StaticPageCache::createCache('/mine', array(), $html);
check(file_exists($dir . '/marks/mine.html'), 'a page is saved');
check(StaticPageCache::markAsNostatic('/mine', array()) === true && $mark_status('/mine') === 'nostatic by admin'
	&& !file_exists($dir . '/marks/mine.html'), 'marking it takes the saved copy away', $mark_status('/mine'));
StaticPageCache::invalidateUrl('/mine', array());
check($mark_status('/mine') === 'nostatic by admin', 'the refresh leaves the mark', $mark_status('/mine'));
check(StaticPageCache::checkCache('/mine', array()) === 'nostatic', 'so the page is still not served from the cache');
StaticPageCache::createCache('/mine/child', array(), $html);
check(StaticPageCache::invalidatePath('/mine', true) === 1 && $mark_status('/mine') === 'nostatic by admin' && $mark_status('/mine/child') === 'none',
	'a change to the page and those under it leaves the mark and drops the copies', $mark_status('/mine'));
check(StaticPageCache::createCache('/mine', array(), $html) === false && $mark_status('/mine') === 'nostatic by admin'
	&& !file_exists($dir . '/marks/mine.html'), 'a page that was being built when the mark was set is not saved', $mark_status('/mine'));
StaticPageCache::deleteEntry('/mine', array());
check($mark_status('/mine') === 'none' && StaticPageCache::checkCache('/mine', array()) === false, 'deleting it lets the page be saved again', $mark_status('/mine'));
StaticPageCache::createCache('/race', array(), $html);
$race = json_decode((string)file_get_contents($dir . '/marks/index.json'), true);
foreach ($race as $key => $e) if (($e['url'] ?? '') === '/race') $race[$key] = array('status' => 'nostatic', 'url' => '/race', 'time' => 1, 'set_by' => 'admin');
file_put_contents($dir . '/marks/index.json', json_encode($race));
unlink($dir . '/marks/race.html');
check(StaticPageCache::checkCache('/race', array()) === false && $mark_status('/race') === 'nostatic by admin',
	'a request that read the index before the mark was set does not take it away', $mark_status('/race'));
StaticPageCache::deleteEntry('/race', array());
StaticPageCache::createCache('/gone', array(), $html);
StaticPageCache::createCache('/gone.xml', array(), '<?xml version="1.0"?><a/>');
$gone_files = function () use ($dir) { return count(glob($dir . '/marks/gone*') ?: array()); };
check($gone_files() === 2, 'two pages are saved, one of them not HTML', (string)$gone_files());
StaticPageCache::invalidateUrl('/gone', array());
StaticPageCache::invalidateUrl('/gone.xml', array());
check($gone_files() === 0, 'invalidateUrl() deletes the saved file with the entry', (string)$gone_files());
StaticPageCache::createCache('/gone', array(), $html);
StaticPageCache::createCache('/gone.xml', array(), '<?xml version="1.0"?><a/>');
StaticPageCache::invalidatePaths(array('/gone', '/gone.xml'), array());
check($gone_files() === 0, 'and so does invalidatePaths()', (string)$gone_files());

StaticPageCache::markAsNostatic('/login', array());
check(StaticPageCache::isExcludedPath('/login') && StaticPageCache::checkCache('/login', array()) === 'nostatic' && $mark_status('/login') === 'nostatic by admin', 'a mark on a path that is never cached is left alone too');
StaticPageCache::skipThisRequest();
check(StaticPageCache::markAsNostatic('/skipped', array()) === true,
	'a person can set one from a page that is itself never cached');
StaticPageCache::setCacheDirForTests($dir . '/marks');
for ($i = 0; $i < StaticPageCache::MAX_QUERY_COPIES; $i++) $flood['q' . $i] = array('status' => 'cached', 'url' => '/full?x=' . $i, 'time' => time() + 1000 + $i);
foreach (array_keys($flood) as $key) touch($dir . '/marks/' . $key . '.html');
file_put_contents($dir . '/marks/index.json', json_encode($flood + (array)json_decode((string)file_get_contents($dir . '/marks/index.json'), true)));
StaticPageCache::setCacheDirForTests($dir . '/marks');
check(StaticPageCache::createCache('/full', array('x' => 'new'), $html) === false && StaticPageCache::markAsNostatic('/full', array('x' => 'new')) === true,
	"and on a path whose made-up queries have used up its entries");
check(StaticPageCache::markAsNostatic('/full', array('utm_source' => 'x')) === false, 'a campaign link is refused, and says so');
$listed = StaticPageCache::listEntries();
check(array_unique(array_column(array_slice($listed, 0, 3), 'by_admin')) === array(true) && $listed[3]['by_admin'] === false
	&& $listed[3]['modified'] >= $listed[4]['modified'], "the list puts a person's marks first, then the newest");
array_map('unlink', array_filter(glob($dir . '/marks/{,.}*', GLOB_BRACE) ?: array(), 'is_file'));
@rmdir($dir . '/marks');
StaticPageCache::setCacheDirForTests($dir);
if ($mark_uri !== null) $_SERVER['REQUEST_URI'] = $mark_uri;

section('the index holds kept pages and a person\'s marks, and only so many pages of one area');
$bound_dir = $dir . '/bounds';
StaticPageCache::setCacheDirForTests($bound_dir);
$bound_uri = $_SERVER['REQUEST_URI'] ?? null;
unset($_SERVER['REQUEST_URI']);
$bound_now = time();
$bound_index = array(StaticPageCache::CONFIG_KEY => array('enabled' => true));
$bound_page = function (string $key, string $url, int $age) use (&$bound_index, $bound_dir, $bound_now) {
	$bound_index[$key] = array('status' => 'cached', 'url' => $url, 'time' => $bound_now - $age, 'extension' => '.html');
	touch($bound_dir . '/' . $key . '.html');
};
foreach (array('about', 'pricing', 'forum') as $name) $bound_page($name, '/' . $name, 9000000);   // the oldest of all
for ($i = 0; $i < 90; $i++) $bound_page('documentation_d' . $i, '/documentation/d' . $i, 8000000);
// One area full: made-up dates in several spellings of its name, newest first, and ten of its pages asked for with a query just now.
for ($i = 0; $i < StaticPageCache::MAX_PER_AREA - 10; $i++) {
	$bound_page('event_' . $i, array('/event/', '/Event/', '/%65vent/')[$i % 3] . 'x/' . $i, 1000 + $i);
}
for ($i = 0; $i < 10; $i++) $bound_page('event_q' . $i, '/event/x?page=' . $i, 1);
// What an index of an earlier release holds: a line for a page that was not kept.
for ($i = 0; $i < 3000; $i++) $bound_index['made-up-' . $i] = array('status' => 'nostatic', 'url' => '/documentation/made-up-' . $i, 'time' => $bound_now);
$bound_index['older'] = 'nostatic';
$bound_index['event_marked'] = array('status' => 'nostatic', 'url' => '/event/marked', 'time' => 1, 'set_by' => 'admin');
file_put_contents($bound_dir . '/index.json', json_encode($bound_index));
StaticPageCache::setCacheDirForTests($bound_dir);
check(StaticPageCache::checkCache('/documentation/made-up-1') === false, 'an old line for a page that was not kept holds nothing back');
$bound_held = function () use ($bound_dir): array {
	$held = array('lines' => 0);
	foreach ((array)json_decode((string)file_get_contents($bound_dir . '/index.json'), true) as $key => $entry) {
		if ($key[0] === '.') continue;
		$held['lines']++;
		$area = is_array($entry) ? strtolower(rawurldecode(explode('/', (string)$entry['url'])[1])) : 'old';
		$held[$area] = ($held[$area] ?? 0) + 1;
	}
	return $held;
};
StaticPageCache::tidyIndex();
check($bound_held() === array('lines' => 1094, 'about' => 1, 'pricing' => 1, 'forum' => 1, 'documentation' => 90, 'event' => 1001),
	'brought within its bounds, every such line goes and every kept page stays', json_encode($bound_held()));
StaticPageCache::createCache('/event/x/one-more', array(), $html);
check($bound_held() === array('lines' => 994, 'about' => 1, 'pricing' => 1, 'forum' => 1, 'documentation' => 90, 'event' => StaticPageCache::KEPT_PER_AREA + 1),
	'one page past an area\'s most brings that area down, and no other', json_encode($bound_held()));
check(StaticPageCache::checkCache('/event/marked') === 'nostatic', 'a person\'s mark in the full area stays');
check(is_string(StaticPageCache::checkCache('/event/x/one-more')) && file_exists($bound_dir . '/event_0.html') && !file_exists($bound_dir . '/event_' . (StaticPageCache::MAX_PER_AREA - 11) . '.html')
	&& !glob($bound_dir . '/event_q*'), 'its copies with a query go first, then its oldest, each with its file');
foreach (glob($bound_dir . '/{,.}*', GLOB_BRACE) as $made) if (is_file($made)) unlink($made);
@rmdir($bound_dir);
StaticPageCache::setCacheDirForTests($dir);
if ($bound_uri !== null) $_SERVER['REQUEST_URI'] = $bound_uri;

section('an address is read as it was written');
foreach (array('/about' => array('/about', ''), 'https://example.com/about?b=2&a=1' => array('/about', 'b=2&a=1'), 'https://example.com' => array('/', ''), '' => array('/', ''),
	'/schedule/10:30' => array('/schedule/10:30', ''), 'https://example.com:8080/schedule/10:30?x=1' => array('/schedule/10:30', 'x=1'),
	'/watch?t=1:30' => array('/watch', 't=1:30'), '/a?b=http://c:80/' => array('/a', 'b=http://c:80/'), '/a?b=1#frag' => array('/a', 'b=1')) as $address => $parts) {
	check(StaticPageCache::splitAddress($address) === $parts, $address === '' ? '(nothing)' : $address, json_encode(StaticPageCache::splitAddress($address)));
}
$mark_uri = $_SERVER['REQUEST_URI'] ?? null;
unset($_SERVER['REQUEST_URI']);
StaticPageCache::setCacheDirForTests($dir . '/marks');
$kept = function (string $path): bool { return StaticPageCache::getCacheMetadata($path, array()) !== null; };
foreach (array('/', '/schedule/10:30', '/blog/tag/AI', '/blog/tag/chronic%20pain', '/blog/tag/other') as $path) StaticPageCache::createCache($path, array(), $html);
StaticPageCache::invalidatePath('/');
check(!$kept('/') && $kept('/schedule/10:30'), 'a change to the homepage leaves /schedule/10:30 saved');
StaticPageCache::invalidatePaths(array('/schedule/10:30', '/blog/tag/ai', '/blog/tag/chronic pain'), array());
check(!$kept('/schedule/10:30') && !$kept('/blog/tag/AI') && !$kept('/blog/tag/chronic%20pain') && $kept('/blog/tag/other'),
	'a changed page is found whatever capitals and %-codes its copy was asked for with, and no other goes');

section('a copy that goes between the look and the read');
StaticPageCache::createCache('/vanishes', array(), $html);
$file = StaticPageCache::checkCache('/vanishes', array());
check(is_string($file) && unlink($file), 'the copy is found, then goes');
ob_start();
$answered = StaticPageCache::serve($file, '/vanishes', array());
$sent = ob_get_clean();
check($answered === false && $sent === '' && $kept('/vanishes'), 'the page is built, not answered empty');
array_map('unlink', array_filter(glob($dir . '/marks/{,.}*', GLOB_BRACE) ?: array(), 'is_file'));
@rmdir($dir . '/marks');
StaticPageCache::setCacheDirForTests($dir);
if ($mark_uri !== null) $_SERVER['REQUEST_URI'] = $mark_uri;

harness_finish();
