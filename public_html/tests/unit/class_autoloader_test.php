<?php
/** @joinery-test
 * name: class_autoloader
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/plugins/**includes/*.php, public_html/plugins/**data/*_class.php]
 */
/**
 * The class map is data, and nothing executes it.
 *
 * The map that resolves every platform class by name is cached. On CLI, where
 * APCu is not enabled, that cache is a file under the site root's cache/
 * directory — a directory the web user writes. It used to be class_map.php,
 * loaded with include(): a file the pool wrote and then executed on every
 * request, which is the exact shape specs/read_only_tree.md exists to remove.
 * One bug that let an attacker write one file there was a PHP shell that ran
 * itself on the next page view.
 *
 * It is class_map.json now, read with json_decode. This suite holds that: the
 * cache is JSON, nothing include()s it, and a class_map.php left behind by an
 * older release is removed rather than left sitting in the tree's cache.
 *
 * It also holds what the cache carries beyond the map: the model prefix index
 * FormWriter reads instead of loading every data class, and the fingerprint
 * that lets a lookup miss answer from a stat walk when the tree has not
 * changed — a probe for a class that does not exist here used to tokenize
 * every file on the platform, on every request that made one.
 *
 * Run: php tests/unit/class_autoloader_test.php
 *
 * @version 1.10 - the map is a file of this run's own (B618): in the site's cache a plugin suite beside it
 *               flushed the map between two checks, and this suite's poisoned maps and flush reached the others
 * @version 1.9 - the APCu read is ApcuStore::fetch()
 * @version 1.8 - the poisoned lookup follows an ordinary miss, which used to spend the rebuild (reviewer2 B1);
 *               a planted entry whose file is not written yet is healed too (B5); scratch removed on exit
 * @version 1.7 - a map entry outside the tree's includes/ and data/, or not a .php file, is never
 *               required, from APCu or from the JSON file, and the map is rebuilt (v1_key_retirement C1)
 * @version 1.6 - the timed miss runs after a priming one: another session's edit since the map was
 *               cached made the measured miss pay a rebuild it was owed
 * @version 1.5 - a cached map is one site's and one plugin set's (B47): per-site APCu key, the plugin set
 *               stored and checked on read, a set that cannot be read never cached
 * @version 1.4 - no prefix lists two models (InboundEmailFilter took ief)
 * @version 1.3 - the shared-prefix case is fil (ContentVersion took cvn)
 * @version 1.2 - the shared-prefix case is cnv; abt has one owner (specs/implemented/shared_prefixes_first_three.md)
 * @version 1.1 - the prefix index and the fingerprinted miss
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$site_cache = PathHelper::getSiteRoot() . '/cache';
$legacy_map = $site_cache . '/class_map.php';
// This run's own map. The site's is every process's: a suite that switches a
// plugin on or off beside this one removes it, and the maps poisoned below
// would be read by whoever looks a class up next. The folder has the site
// cache's group where this account may give it, so the group check below has
// two groups to tell apart.
$cache_dir  = harness_owned_scratch_dir('class_autoloader');
$json_map   = $cache_dir . '/class_map.json';
@chgrp($cache_dir, (int)filegroup($site_cache));
clearstatcache();
$src        = file_get_contents(PathHelper::getIncludePath('includes/ClassAutoloader.php'));

section('The cache is JSON, not PHP');

// APCu under the web server, a file on CLI. This suite is the CLI case, which
// is the one that writes a file at all.
check(strpos($src, "'/cache/class_map.json'") !== false,
	'the cache file is class_map.json');
check(strpos($src, 'json_decode') !== false && strpos($src, 'json_encode') !== false,
	'it is written and read as JSON');
check(preg_match('/function flush\(\).*?unlink\(\$file\)/s', $src) === 1,
	'flush() removes the cache file');

// The point of the whole change: no path through this class hands the cache to
// the PHP parser. include/require of a cache file is what made a writable
// cache an executable one.
check(preg_match('/\b(include|require)(_once)?\s*\(\s*\$file/', $src) !== 1,
	'no include() or require() of the cache file remains',
	'a cache the web user writes must never reach the parser');

check(class_exists('Product'), 'a model class resolves by name');

// Everything below works on the cache FILE, each step in a process of its own,
// as a request or a cron run meets it.
//
// APCu off, because the file cache is the CLI backend: under APCu (which the
// runner enables, and the web server has) nothing is written to disk at all.
// The no-APCu case is what a cron run and a hand-run script have, and the one
// where a writable, executable cache file used to exist.
$boot = 'require_once("' . PathHelper::getIncludePath('includes/PathHelper.php') . '");'
	. ' ClassAutoloader::useCacheFileForTest(' . var_export($json_map, true) . ');';
$php_no_apcu = escapeshellarg(PHP_BINARY) . ' -d apc.enable_cli=0 -r ' . escapeshellarg($boot . ' class_exists("Product");');
// A map built while a class file is being written is used and not kept
// (stampIsSettled()), so a step that needs the map written is done again when
// somebody's edit landed in it. On a tree nobody wrote to it runs once.
$fingerprint = new ReflectionMethod('ClassAutoloader', 'fingerprint');
$on_a_settled_tree = function (callable $step) use ($fingerprint) {
	for ($try = 1; ; $try++) {
		$began = time();
		$answer = $step();
		if ($try === 20 || ClassAutoloader::stampIsSettled((string)$fingerprint->invoke(null), $began)) {
			return $answer;
		}
		sleep(1);
	}
};
$on_a_settled_tree(function () use ($php_no_apcu) { shell_exec($php_no_apcu . ' 2>/dev/null'); });
check(is_file($json_map), 'a lookup with no APCu writes the cache to disk');

$raw = (string)file_get_contents($json_map);
check(strpos($raw, '<?php') === false,
	'the cache carries no PHP open tag',
	'first 20 bytes: ' . substr($raw, 0, 20));
$decoded = json_decode($raw, true);
check(is_array($decoded) && $decoded !== [], 'it parses as a non-empty JSON object');
check(isset($decoded['map']['Product']) && strpos((string)$decoded['map']['Product'], 'products_class.php') !== false,
	'and maps a class to the file that declares it');

section('The cache carries the model prefix index and a tree fingerprint');

check(isset($decoded['prefixes']['usr']) && $decoded['prefixes']['usr'] === array('User'),
	'a model prefix names the class declaring it',
	json_encode($decoded['prefixes']['usr'] ?? null));
$shared = array_filter($decoded['prefixes'], function ($classes) { return count($classes) > 1; });
check(count($shared) === 0,
	'no prefix lists two models (the index keeps a list so a deliberate pair would show both)',
	json_encode($shared));
check(($decoded['prefixes']['abt'] ?? null) === array('AppBridgeToken'),
	'a prefix retired from sharing lists its one owner (abt is AppBridgeToken since AbTest took abx)',
	json_encode($decoded['prefixes']['abt'] ?? null));
check(!isset($decoded['prefixes']['']) && !isset($decoded['map']['']),
	'nothing is indexed under an empty name');
check(preg_match('/^\d+:\d+:\d+$/', (string)($decoded['stamp'] ?? '')) === 1,
	'the map records a fingerprint of the tree it was built from',
	(string)($decoded['stamp'] ?? ''));
check(isset($decoded['built']) && abs(time() - intval($decoded['built'])) < 600,
	'and when it was built');

// The same index, in-process, is what FormWriter asks for.
$prefixes = ClassAutoloader::modelPrefixes();
check(($prefixes['iem'] ?? null) === array('InboundEmailMessage') || !PluginHelper::isPluginActive('mailbox'),
	'modelPrefixes() answers in-process, plugin models included while the plugin is active',
	json_encode($prefixes['iem'] ?? null));

// A miss against an unchanged tree must not rebuild: it walks the tree once
// (a few ms) and stops. Measured in a subprocess with a warm file cache, so the
// probe is the only work — a rebuild tokenizes every file and takes hundreds
// of milliseconds, a walk takes single digits. A first probe primes: on a box
// where other sessions edit the tree, the cached map is often older than the
// last edit, and that miss rightly rebuilds. The second is the one timed.
$probe = escapeshellarg(PHP_BINARY) . ' -r '
	. escapeshellarg($boot
		. ' class_exists("Product"); $t = microtime(true);'
		. ' class_exists("NoSuchClassAnywhere_" . getmypid());'
		. ' echo round((microtime(true) - $t) * 1000);');
shell_exec($probe . ' 2>/dev/null');
$miss_ms = (int)shell_exec($probe . ' 2>/dev/null');
check($miss_ms < 100,
	'a miss against an unchanged tree costs a stat walk, not a rebuild',
	$miss_ms . ' ms');

section('A cached map is one site\'s and one plugin set\'s (B47)');

// After getjoinery's data root move (10-10) its server_manager classes stopped
// resolving: a map that did not have them stood in the shared cache. Two holes
// let that happen, and both are closed here.
check(preg_match('/function cache_key\(\).*?md5\(PathHelper::getSiteRoot\(\)\)/s', $src) === 1
	&& strpos($src, 'ApcuStore::fetch(self::cache_key()') !== false && strpos($src, 'apcu_store(self::cache_key()') !== false,
	'the APCu key names the site: every site on a host shares one PHP-FPM pool, and two sites on one release fingerprint alike');
check(strpos($src, "'plugins'  => self::\$plugins") !== false,
	'the cached map carries the active plugins it was built for');
check(preg_match('/function cache_read\(\).*?\$current !== \$value\[\'plugins\'\]/s', $src) === 1,
	'and is used only while they are still the active set');
check(preg_match('/function cache_read\(\).*?if \(!\$complete\) \{.*?return \$value;.*?CACHE_TTL/s', $src) === 1,
	'while the set cannot be read the last good map stands, past its TTL too (reviewer2 F4)');
check(strpos($src, 'PluginHelper::activePluginNames()') !== false,
	'the set comes from activePluginNames(), which throws when it cannot tell');
$ph_src = file_get_contents(PathHelper::getIncludePath('includes/PluginHelper.php'));
check(preg_match('/function activePluginNames\(\).*?throw new RuntimeException/s', $ph_src) === 1,
	'activePluginNames() throws rather than answer "none" when the database does not answer');

// Live: a cache file claiming another plugin set, with a map missing every
// plugin class, is thrown away by the next lookup and rebuilt for the real set.
$real_plugins = PluginHelper::activePluginNames();
$probe_class = '';
foreach ($real_plugins as $pl) {
	foreach ((array)glob(PathHelper::getIncludePath('plugins/' . $pl . '/includes') . '/*.php') as $f) {
		if (preg_match('/^\s*(?:final\s+|abstract\s+)?class\s+([A-Za-z_][A-Za-z0-9_]*)/m', (string)file_get_contents($f), $m)) {
			$probe_class = $m[1];
			break 2;
		}
	}
}
check($probe_class !== '', 'an active plugin\'s class to probe with', $probe_class);
$poisoned = $decoded;
$poisoned['map'] = array_filter($decoded['map'], function ($path) { return strpos($path, '/plugins/') === false; });
$poisoned['plugins'] = array();
$poisoned['built'] = time();
$lookup = escapeshellarg(PHP_BINARY) . ' -d apc.enable_cli=0 -r '
	. escapeshellarg($boot
		. ' echo class_exists("' . $probe_class . '") ? "yes" : "no";');
$answer = $on_a_settled_tree(function () use ($json_map, $poisoned, $lookup) {
	file_put_contents($json_map . '.poison', json_encode($poisoned));
	rename($json_map . '.poison', $json_map);
	return trim((string)shell_exec($lookup . ' 2>/dev/null'));
});
check($answer === 'yes',
	'a map cached for another plugin set (none) does not stand: the plugin class resolves at once');
$after = json_decode((string)file_get_contents($json_map), true);
check(($after['plugins'] ?? null) === $real_plugins,
	'and the cache is rebuilt for the real set', json_encode($after['plugins'] ?? null));

section('A map entry outside the tree is never required (C1)');

// The map is data the web user writes, and the autoloader requires whatever
// file it names. Code that ran once in a worker could store a map naming its
// own file for a model every request loads, and run in every later request. A
// mapped path is required only when it is a .php file under core includes/ or
// data/ or a plugin's, by real path. Each case below plants a map in the cache
// a fresh process reads, then asks for the classes it poisoned.
$scratch = sys_get_temp_dir() . '/c1_autoload_' . getmypid();
@mkdir($scratch, 0700, true);
$planted = $scratch . '/planted.php';
register_shutdown_function(function () use ($scratch) {
	foreach ((array)glob($scratch . '/*') as $f) {
		@unlink($f);
	}
	@rmdir($scratch);
});
$marker  = $scratch . '/ran';
file_put_contents($planted, '<?php file_put_contents(' . var_export($marker, true) . ', "ran"); class Product {} class MultiProduct {}');
$json_data = PathHelper::getIncludePath('includes/core_tier_features.json');
check(is_file($json_data), 'a non-PHP file under includes/ to aim at', $json_data);
$json_head = substr(trim((string)file_get_contents($json_data)), 0, 40);
$dotdot = PathHelper::getIncludePath('includes') . '/../../' . basename(PathHelper::getSiteRoot()) . '/public_html/includes/../' . str_repeat('../', 8) . ltrim($planted, '/');

// What a fresh process reports: whether each class resolved, from which file,
// and what the poisoned cache holds after it ran.
$report = 'echo json_encode(array('
	. '"product" => class_exists("Product") ? (new ReflectionClass("Product"))->getFileName() : null,'
	. '"multi" => class_exists("MultiProduct") ? (new ReflectionClass("MultiProduct"))->getFileName() : null,'
	. '"coupon" => class_exists("CouponCode") ? (new ReflectionClass("CouponCode"))->getFileName() : null,'
	. '"map" => ClassAutoloader::map()));';

// From cache/class_map.json, the cache a cron run and a CLI script read.
shell_exec($php_no_apcu . ' 2>/dev/null');
$base = json_decode((string)file_get_contents($json_map), true);
$poisoned = $base;
$poisoned['map']['Product'] = $planted;
$poisoned['map']['MultiProduct'] = $json_data;
$poisoned['map']['CouponCode'] = $dotdot;
$poisoned['map']['Address'] = $scratch . '/not_written_yet.php';
$poisoned['built'] = time();
@unlink($marker);
// An absent class is probed first, as a request that checks for an inactive
// plugin's class does: that ordinary miss spends the process's one rebuild, and
// the refusal must still rebuild (reviewer2 B1).
$probe_first = ' class_exists("NoSuchClass_c1probe_" . getmypid());';
$out = $on_a_settled_tree(function () use ($json_map, $poisoned, $boot, $probe_first, $report) {
	file_put_contents($json_map . '.poison', json_encode($poisoned));
	rename($json_map . '.poison', $json_map);
	return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d apc.enable_cli=0 -r ' . escapeshellarg($boot . $probe_first . ' ' . $report) . ' 2>/dev/null');
});
check(!is_file($marker), 'JSON map: a planted file in /tmp named for Product never runs');
check(strpos($out, $json_head) === false, 'JSON map: a .json file under includes/ is not required (its contents never reach the output)');
$got = json_decode(substr($out, (int)strpos($out, '{"product"')), true);
check(is_array($got) && strpos((string)$got['product'], '/data/products_class.php') !== false,
	'JSON map: Product still resolves, from its real file', (string)($got['product'] ?? $out));
check(is_array($got) && strpos((string)$got['multi'], '/data/products_class.php') !== false,
	'JSON map: and so does MultiProduct', (string)($got['multi'] ?? ''));
check(is_array($got) && strpos((string)$got['coupon'], '/data/coupon_codes_class.php') !== false,
	'JSON map: a path that climbs out with .. is refused by its real path', (string)($got['coupon'] ?? ''));
$healed = json_decode((string)file_get_contents($json_map), true);
check(strpos((string)($healed['map']['Address'] ?? ''), '/data/users_addrs_class.php') !== false,
	'JSON map: an entry naming a file outside the tree that is not written yet is refused and healed too',
	(string)($healed['map']['Address'] ?? ''));
check(strpos((string)($healed['map']['Product'] ?? ''), '/data/products_class.php') !== false
	&& ($healed['map']['MultiProduct'] ?? '') === ($healed['map']['Product'] ?? ''),
	'JSON map: the refusal rebuilds the map, and the cache file is rewritten from the tree');

// From APCu, the cache the web server reads. APCu does not outlive a CLI
// process, so one process caches the real map, poisons it, forgets its
// in-process copy and looks again — what the next request on a worker does.
$apcu_script = $boot
	. ' if (!function_exists("apcu_enabled") || !apcu_enabled()) { echo "no-apcu"; exit; }'
	. ' ClassAutoloader::map();'
	. ' $key = ClassAutoloader::CACHE_KEY . ":" . md5(PathHelper::getSiteRoot());'
	. ' $v = apcu_fetch($key); if (!is_array($v)) { echo "not-cached"; exit; }'
	. ' $v["map"]["Product"] = ' . var_export($planted, true) . ';'
	. ' $v["map"]["MultiProduct"] = ' . var_export($json_data, true) . ';'
	. ' $v["map"]["CouponCode"] = ' . var_export($dotdot, true) . ';'
	. ' apcu_store($key, $v);'
	. ' foreach (array("map" => null, "prefixes" => null, "stamp" => null, "plugins" => null, "rebuilt" => false) as $p => $val) {'
	. '   (new ReflectionProperty("ClassAutoloader", $p))->setValue(null, $val); }'
	. $probe_first
	. ' ob_start(); $r = array("product" => class_exists("Product") ? (new ReflectionClass("Product"))->getFileName() : null,'
	. '   "multi" => class_exists("MultiProduct") ? (new ReflectionClass("MultiProduct"))->getFileName() : null,'
	. '   "coupon" => class_exists("CouponCode") ? (new ReflectionClass("CouponCode"))->getFileName() : null);'
	. ' $r["echoed"] = ob_get_clean(); $after = apcu_fetch($key); $r["healed"] = $after["map"]["Product"] ?? null;'
	. ' echo json_encode($r);';
@unlink($marker);
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d apc.enable_cli=1 -r ' . escapeshellarg($apcu_script) . ' 2>/dev/null');
$got = json_decode($out, true);
check(is_array($got), 'APCu: the poisoned-cache process ran', substr($out, 0, 200));
check(!is_file($marker), 'APCu map: a planted file in /tmp named for Product never runs');
check(is_array($got) && $got['echoed'] === '', 'APCu map: a .json file under includes/ is not required (nothing echoed)',
	substr((string)($got['echoed'] ?? ''), 0, 80));
check(is_array($got) && strpos((string)$got['product'], '/data/products_class.php') !== false
	&& strpos((string)$got['multi'], '/data/products_class.php') !== false
	&& strpos((string)$got['coupon'], '/data/coupon_codes_class.php') !== false,
	'APCu map: Product, MultiProduct and CouponCode resolve from their real files', $out);
check(is_array($got) && strpos((string)$got['healed'], '/data/products_class.php') !== false,
	'APCu map: the refusal rebuilds the map and rewrites the APCu entry', (string)($got['healed'] ?? ''));

// Every class the real map names passes the check: the rule refuses nothing
// the tree itself builds, core or plugin, active or not.
$check_path = new ReflectionMethod('ClassAutoloader', 'trusted_path');
$refused = array();
foreach ($healed['map'] ?? array() as $class => $path) {
	if ($check_path->invoke(null, $path) === null) {
		$refused[] = $class . ' => ' . $path;
	}
}
check(count($healed['map'] ?? array()) > 500 && $refused === array(),
	'every class in the real map passes the check (' . count($healed['map'] ?? array()) . ' classes)',
	implode('; ', array_slice($refused, 0, 5)));
$inactive = array();
foreach ((array)glob(PathHelper::getIncludePath('plugins') . '/*/data/*_class.php') as $f) {
	$name = basename(dirname(dirname($f)));
	if (!in_array($name, PluginHelper::activePluginNames(), true)) {
		$inactive[] = $f;
	}
}
check($inactive === array() || $check_path->invoke(null, $inactive[0]) !== null,
	'an inactive plugin\'s data file passes too: the rule is the shape, not the database\'s plugin list',
	$inactive[0] ?? 'every plugin is active here');

@unlink($marker);
@unlink($planted);
@rmdir($scratch);

section('The cache is not writable by the whole machine');

// 0666 was the old mode. Any local account could then rewrite the map — and a
// map is a list of files the autoloader will require by name, so a writable map
// chooses what code every later request loads.
clearstatcache();
$st = @stat($json_map);
check($st !== false, 'the cache file is there to look at');
check($st !== false && ($st['mode'] & 0002) === 0,
	'the cache file is not world-writable', $st === false ? 'no file' : sprintf('%o', $st['mode'] & 0777));
check(preg_match('/chmod\s*\([^)]*0666/', $src) !== 1,
	'and the autoloader chmods nothing to 0666');
// With the writer's own primary group on it, the other accounts the directory is
// open to could not read the map and would build their own on every run.
check($st !== false && $st['gid'] === filegroup($cache_dir),
	'the cache file carries the cache directory\'s group, so every writer can read it',
	'file ' . ($st === false ? 'missing' : $st['gid']) . ', directory ' . filegroup($cache_dir) . ', this account ' . posix_getegid());

section('An account the cache directory does not belong to writes nothing there');

// /tmp stands in for the web user's directory: another account's, and open to us.
if (posix_geteuid() === fileowner('/tmp')) {
	harness_skip('the map in another account\'s directory', '/tmp is this account\'s own');
} else {
	$theirs = '/tmp/joinery_class_map_test_' . getmypid() . '.json';
	$victim = $cache_dir . '/somebodys_script';
	file_put_contents($victim, 'as it was');
	$link = '(' . var_export($theirs, true) . ' . "." . getmypid() . ".tmp")';
	$code = str_replace(var_export($json_map, true), var_export($theirs, true), $boot)
		. ' symlink(' . var_export($victim, true) . ', ' . $link . ');'
		. ' echo class_exists("Product") ? "found" : "missing"; @unlink(' . $link . ');';
	$said = $on_a_settled_tree(function () use ($code) {
		return trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d apc.enable_cli=0 -r ' . escapeshellarg($code) . ' 2>/dev/null'));
	});
	clearstatcache();
	check($said === 'found', 'its classes resolve from the map it built', $said);
	check((string)file_get_contents($victim) === 'as it was', 'nothing is written through a name that was waiting there',
		substr((string)file_get_contents($victim), 0, 60));
	check(!file_exists($theirs) && !is_link($theirs), 'and no map is left there');
	@unlink($theirs);
	@unlink($victim);
}

section('A class_map.php left by an older release is removed');

// An upgraded site carries one until something clears it. It is inert the
// moment cache_file() stops naming it, but an executable file the web user owns
// does not get to sit in the tree's cache because nothing happens to read it.
// It is planted in the site's own cache, the only place it was ever written;
// any process that looks a class up removes it, so only the write is checked.
check(file_put_contents($legacy_map, "<?php\n// left by an older release\nreturn ['Marker' => 'x'];\n") !== false,
	'a legacy class_map.php can be planted');

// The read path removes it, whichever backend is in use, so a site that never
// flushes still loses it on the first request after the upgrade. In a
// subprocess, so the removal is attributable to the read.
$read = escapeshellarg(PHP_BINARY) . ' -r '
	. escapeshellarg($boot . ' class_exists("MultiProduct");');
shell_exec($read . ' 2>/dev/null');
check(!is_file($legacy_map), 'the first cache read after an upgrade removes it');

// And flush() removes it too, for the paths that call that instead.
file_put_contents($legacy_map, "<?php\nreturn ['Marker' => 'x'];\n");
$flush = escapeshellarg(PHP_BINARY) . ' -r '
	. escapeshellarg($boot . ' ClassAutoloader::flush();');
shell_exec($flush . ' 2>/dev/null');
check(!is_file($legacy_map), 'and so does flush()');

// Nothing from it ever reached the resolver.
check(!class_exists('Marker', false), 'nothing declared in it was ever loaded');

harness_finish();
