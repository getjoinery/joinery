<?php
/** @joinery-test
 * name: plugin_area_words
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Plugin areas and the words they answer at (specs/plugin_page_addresses.md §2):
 *   - an area takes its manifest word, else its fallback word, else answers at
 *     its internal address, and activation succeeds either way;
 *   - an area keeps the word it got: a plugin activated later never takes it;
 *   - the router rewrites a word to the area's internal address and forwards
 *     the internal address (query string kept, 301/308), in match-only mode
 *     without exiting;
 *   - PluginHelper::url(), areaPath(), a model's $url_area and stored
 *     {area:...} links follow the word, and url() is null with the plugin off
 *     and throws on an undeclared area or page;
 *   - a plugin update that changes an area's word moves the area, clears the
 *     page cache and moves its SEO rows; a dropped or relabelled area lets go
 *     of its word; a malformed area keeps it;
 *   - the gatekeeper: core pages and routes, reserved words, plugin names and
 *     rows hold words; install refuses a name a word holds (R11); a word core
 *     later answers stays the site's and is reported;
 *   - profile scope is its own space of words;
 *   - with the words table missing, everything answers at internal addresses;
 *   - deactivation keeps the words, uninstall deletes them;
 *   - uninstall puts a homepage setting that names one of the plugin's pages
 *     back to its default, and leaves one that names another page.
 *
 * Two fixture plugins are written under plugins/ for the run (routing finds
 * plugins there only) and installed on the test database.
 *
 * @version 1.3 - uninstall and the homepage settings
 * @version 1.2 - words from the manifest only: word, fallback, internal address; an update that changes a word
 * @version 1.1 - review fixes: encoded and 308 forwards, folders hold names, the losing area's SEO rows, relabelled and malformed areas, cache cleared at uninstall
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/test_plugins.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
require_once(__DIR__ . '/../lib/route.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$root = rtrim(PathHelper::getIncludePath(''), '/');
$A = 'zzareaone';
$B = 'zzareatwo';

$rm_tree = function (string $dir) {
	if (!is_dir($dir)) { return; }
	foreach (tree_walk($dir, RecursiveIteratorIterator::CHILD_FIRST) as $p) {
		$p->isDir() ? @rmdir($p->getPathname()) : @unlink($p->getPathname());
	}
	@rmdir($dir);
};
$clean = function () use ($rm_tree, $db, $root, $A, $B) {
	$rm_tree("$root/plugins/zzareathree");
	foreach (array($A, $B) as $name) {
		$rm_tree("$root/plugins/$name");
		foreach (array('pil_plugin_install_ledger' => 'pil_plugin', 'plm_plugin_migrations' => 'plm_plugin_name',
				'paw_plugin_area_words' => 'paw_plugin', 'plg_plugins' => 'plg_name') as $table => $col) {
			$db->prepare("DELETE FROM $table WHERE $col = ?")->execute(array($name));
		}
	}
	$db->prepare("DELETE FROM spm_seo_page_metadata WHERE spm_path LIKE '/zz%'")->execute();
	PluginAreas::forget();
	PluginHelper::forgetActiveSet();
};
// The tree's modes (755/644).
$write = function (string $path, string $content) {
	@mkdir(dirname($path), 0755, true);
	@chmod(dirname($path), 0755);
	file_put_contents($path, $content);
	@chmod($path, 0644);
};
$fixture = function (string $name, array $areas, array $routes, array $views) use ($write, $root) {
	$dir = "$root/plugins/$name";
	$write("$dir/plugin.json", json_encode(array(
		'name' => "Area words fixture $name", 'version' => '1.0.0', 'description' => 'Harness fixture; safe to delete',
		'author' => 'Joinery', 'license' => 'PolyForm-Noncommercial-1.0.0', 'status' => 'experimental',
		'areas' => $areas,
	), JSON_PRETTY_PRINT));
	$write("$dir/LICENSE.md", (string)file_get_contents("$root/plugins/joinery_blog/LICENSE.md"));
	$write("$dir/serve.php", "<?php\n\$routes = " . var_export(array('dynamic' => $routes), true) . ";\n");
	foreach ($views as $view) {
		$write("$dir/$view.php", "<?php echo 'fixture $name $view';\n");
	}
	// PluginHelper keeps each manifest for the process: read the new one.
	(new ReflectionProperty('PluginHelper', 'instances'))->setValue(null, array());
};

/** What routing would do with a path, without doing it. */
function paw_match(string $path, array $get = array()): ?array {
	return harness_match_route($path, $get);
}
function paw_location(?array $m): string {
	return ($m['type'] ?? '') === 'area_redirect' ? (string)$m['config']['location'] : '(no redirect: ' . json_encode($m) . ')';
}
function paw_pattern(?array $m): string {
	return !empty($m['matched']) && in_array($m['type'] ?? '', array('dynamic', 'custom'), true) ? (string)$m['pattern'] : '(no route: ' . json_encode($m) . ')';
}

$clean();
harness_defer($clean);

$A_areas = array(
	'shelf' => array('word' => 'zzshelf', 'fallback' => 'zzshelfb', 'pages' => array('home' => '', 'item' => 'item')),
	'taken' => array('word' => 'login', 'fallback' => 'search'),
	'mine'  => array('word' => 'zzmine', 'scope' => 'profile', 'pages' => array('home' => '')),
	'extra' => array('word' => 'zzextra'),
);
$B_areas = array(
	'other' => array('word' => 'zzshelf', 'fallback' => 'zzother'),
	'stuck' => array('word' => 'zzextra'),
	'spare' => array('word' => 'zzspare', 'pages' => array('home' => '')),
);
$fixture($A, $A_areas, array(
	"/$A/shelf" => array('view' => 'views/shelf'),
	"/$A/shelf/item" => array('view' => 'views/item'),
	"/$A/taken" => array('view' => 'views/taken'),
	"/profile/$A/mine" => array('view' => 'views/profile/mine'),
), array('views/shelf', 'views/item', 'views/taken', 'views/profile/mine'));
$fixture($B, $B_areas, array(
	"/$B/other" => array('view' => 'views/other'),
	"/$B/stuck" => array('view' => 'views/stuck'),
	"/$B/spare" => array('view' => 'views/spare'),
), array('views/other', 'views/stuck', 'views/spare'));

// ── Manifest checks ─────────────────────────────────────────────────────────
section('Install checks the areas in plugin.json');
check(PluginAreas::manifestErrors('x', array()) === array(), 'no areas is fine');
check(PluginAreas::manifestErrors('x', array('areas' => array('ok' => array('word' => 'fine', 'fallback' => 'also', 'pages' => array('a' => 'b/c'))))) === array(),
	'a well-formed area passes');
$errors = PluginAreas::manifestErrors('x', array('areas' => array(
	'Bad Label' => array('word' => 'y'),
	'scope' => array('word' => 'z', 'scope' => 'admin'),
	'self' => array('word' => 'x'),
	'noword' => array('fallback' => 'nw'),
	'pages' => array('word' => 'p', 'pages' => array('k' => '/leading')),
	'badfall' => array('word' => 'bf', 'fallback' => 'Bad/Fall'),
	'samefall' => array('word' => 'sf', 'fallback' => 'sf'),
)));
check(count($errors) === 7, 'a bad label, scope, own-name word, missing word, leading-slash page, malformed fallback and fallback equal to its word are each refused', implode("\n", $errors));
check(PluginAreas::manifestErrors('x', array('areas' => array('a', 'b'))) !== array(), 'a list in place of an object is refused');
check(count(PluginAreas::manifestErrors('x', array('areas' => array('one' => array('word' => 'w'), 'two' => array('word' => 'v', 'fallback' => 'w'))))) === 1,
	'two areas naming one word in one scope are refused');

// ── Activation gives words ──────────────────────────────────────────────────
section('Activation gives each area its word where it is free');
$manager->install($A, false);
$manager->activate($A);
check(PluginHelper::isPluginActive($A), "$A is on");
check(PluginAreas::activeWord($A, 'shelf') === 'zzshelf', 'shelf took its word zzshelf');
check(PluginAreas::activeWord($A, 'taken') === null, "taken got neither 'login' nor its fallback 'search', which core holds");
check(PluginAreas::basePath($A, 'taken') === "/$A/taken", 'and answers at its internal address', PluginAreas::basePath($A, 'taken'));
$status = PluginAreas::status($A);
check(strpos((string)$status['taken']['reason'], 'core') !== false, 'the Plugins page is told why', (string)$status['taken']['reason']);
check($status['shelf']['reason'] === null, 'and nothing for an area at its word');
check(PluginAreas::activeWord($A, 'mine') === 'zzmine' && PluginAreas::basePath($A, 'mine') === '/profile/zzmine',
	'a profile area takes its word after /profile/', PluginAreas::basePath($A, 'mine'));

// ── Routing ─────────────────────────────────────────────────────────────────
section('The router answers a word at the area\'s internal address');
check(paw_pattern(paw_match('/zzshelf')) === "/$A/shelf", '/zzshelf is the plugin\'s /zzareaone/shelf route', paw_pattern(paw_match('/zzshelf')));
check(RouteHelper::getAreaRewrite() === array('from' => '/zzshelf', 'to' => "/$A/shelf"), 'and the rewrite is reported', json_encode(RouteHelper::getAreaRewrite()));
check(paw_pattern(paw_match('/zzshelf/item')) === "/$A/shelf/item", '/zzshelf/item is /zzareaone/shelf/item');
check(paw_pattern(paw_match('/profile/zzmine')) === "/profile/$A/mine", '/profile/zzmine is /profile/zzareaone/mine');
check(paw_location(paw_match("/$A/shelf/item", array('x' => '1'))) === '/zzshelf/item?x=1',
	'the internal address forwards to the word, query string kept', paw_location(paw_match("/$A/shelf/item", array('x' => '1'))));
check(paw_location(paw_match("/profile/$A/mine")) === '/profile/zzmine', 'in profile scope too');
check((PluginAreas::route("/$A/shelf/a?b#c d")['redirect'] ?? '') === '/zzshelf/a%3Fb%23c%20d',
	'a forward encodes the path again, so ? and # stay in the path', json_encode(PluginAreas::route("/$A/shelf/a?b#c d")));
$m = paw_match("/$A/shelf/item");
check(($m['config']['status'] ?? 0) === 301, 'a GET is forwarded with 301', json_encode($m));
$saved_method = $_SERVER['REQUEST_METHOD'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$m = paw_match("/$A/shelf/item");
$_SERVER['REQUEST_METHOD'] = $saved_method;
check(($m['config']['status'] ?? 0) === 308, 'a POST is forwarded with 308, keeping its method and body', json_encode($m));
check(paw_pattern(paw_match("/$A/taken")) === "/$A/taken", 'an area with no word answers at its internal address');
check(($m = paw_match('/zzmine')) === null || ($m['type'] ?? '') !== 'area_redirect' && strpos(json_encode($m), $A) === false,
	'a profile word is not a public word', json_encode($m));

// ── Links ───────────────────────────────────────────────────────────────────
section('Links follow the word');
check(PluginHelper::url($A, 'shelf', 'item') === '/zzshelf/item', 'url() gives the page under the word');
check(PluginHelper::url($A, 'shelf', 'home', array('q' => 'a b')) === '/zzshelf?q=a+b', 'with a query string');
check(strpos((string)PluginHelper::url($A, 'shelf', 'item', array(), true), 'http') === 0, 'and absolute');
check(PluginHelper::getInstance($A)->areaPath('taken', 'x/y') === "/$A/taken/x/y", 'areaPath() under a fallback');
$threw = function (callable $f): bool { try { $f(); } catch (InvalidArgumentException $e) { return true; } return false; };
check($threw(function () use ($A) { PluginHelper::url($A, 'nope', 'home'); }), 'url() throws on an undeclared area');
check($threw(function () use ($A) { PluginHelper::url($A, 'shelf', 'nope'); }), 'and on an undeclared page');
check(PluginAreas::expandToken($A, '{area:shelf}/item') === "{area:$A.shelf}/item", 'a manifest link is stored naming its plugin');
check(PluginAreas::resolveLink("{area:$A.shelf}/item") === '/zzshelf/item', 'a stored link resolves to the word');
check(PluginAreas::resolveLink('/plain') === '/plain', 'a plain link is left alone');
check(PluginAreas::resolveLink('{area:zznotaplugin.shelf}') === null, 'a link to a plugin that is not on hides');

class PawFixtureRecord extends SystemBase {
	public static $prefix = 'pfr';
	public static $tablename = 'pfr_paw_fixture_records';
	public static $pkey_column = 'pfr_paw_fixture_record_id';
	public static $access_class = 'config';
	public static $url_area = array('zzareaone', 'shelf', 'item');
	public static $field_specifications = array(
		'pfr_paw_fixture_record_id' => array('type' => 'int8', 'serial' => true, 'is_nullable' => false),
		'pfr_link' => array('type' => 'varchar(64)'),
	);
}
$record = new PawFixtureRecord(null);
$record->set('pfr_link', 'blue-mug');
check($record->get_url() === '/zzshelf/item/blue-mug', 'a model\'s $url_area address follows the word', (string)$record->get_url());

// ── The gatekeeper ──────────────────────────────────────────────────────────
section('Who holds a word');
check((AddressSpace::holder('public', 'login')['kind'] ?? '') === 'core', 'a core page holds its name');
check((AddressSpace::holder('public', 'admin')['kind'] ?? '') === 'core', 'a core route holds its first segment');
check((AddressSpace::holder('public', 'search')['kind'] ?? '') === 'core', 'a reserved word is core\'s');
check((AddressSpace::holder('public', 'serve.php')['kind'] ?? '') === 'core', 'a top-level file is core\'s');
check((AddressSpace::holder('profile', 'security')['kind'] ?? '') === 'core' || is_file("$root/views/profile/security.php") === false,
	'a core profile page holds its name in profile scope');
check((AddressSpace::holder('public', $A)['kind'] ?? '') === 'plugin', 'a plugin\'s name');
check((AddressSpace::holder('public', 'zzshelf')['kind'] ?? '') === 'word', 'a word a row holds');
check(AddressSpace::holder('profile', 'zzshelf') === null, 'a public word is free in profile scope');
check(AddressSpace::holder('public', 'zzfreeword') === null, 'a free word');
@mkdir("$root/plugins/zzareathree", 0755);
check((AddressSpace::holder('public', 'zzareathree')['kind'] ?? '') === 'plugin', 'a plugin folder on disk that is not installed holds its name');
@rmdir("$root/plugins/zzareathree");

// ── A second plugin ─────────────────────────────────────────────────────────
section('A second plugin: its word taken, an area takes its fallback; with no fallback, its internal address');
$manager->install($B, false);
$manager->activate($B);
check(PluginHelper::isPluginActive($B), "$B is on");
check(PluginAreas::activeWord($A, 'shelf') === 'zzshelf', "$A keeps zzshelf: a plugin activated later never takes a word");
check(PluginAreas::activeWord($B, 'other') === 'zzother', "other took its fallback zzother, because $A holds zzshelf");
check(strpos((string)PluginAreas::status($B)['other']['reason'], "'zzshelf' is taken") !== false, 'and the Plugins page says why',
	(string)PluginAreas::status($B)['other']['reason']);
check(PluginAreas::activeWord($B, 'stuck') === null && PluginAreas::basePath($B, 'stuck') === "/$B/stuck",
	'stuck, with no fallback, answers at its internal address');
check(PluginAreas::activeWord($B, 'spare') === 'zzspare', 'spare took zzspare');
check(PluginAreas::nameRefusal('zzspare') !== null, 'install refuses a plugin named after a word (R11)');
check(PluginAreas::nameRefusal('zzunheld') === null, 'and allows a name no word holds');
check(PluginAreas::assign($B) !== array() && PluginAreas::activeWord($B, 'other') === 'zzother', 'a sync leaves every area where it is');

// ── An update changes a word ────────────────────────────────────────────────
section('A plugin update that changes an area\'s word moves the area');
StaticPageCache::setCacheDirForTests(harness_scratch_dir('plugin_area_words_pages'));   // the site's own folder is the web user's
harness_defer(function () { StaticPageCache::setCacheDirForTests(null); });
StaticPageCache::createCache('/zzshelf/item', array(), '<html><body>cached zzshelf item page with enough words to be kept</body></html>');
check(StaticPageCache::checkCache('/zzshelf/item', array()) !== false, 'a page is cached at the old word (precondition)');
$seo = new SeoPageMetadata(null);
$seo->set('spm_path', '/zzshelf/item');
$seo->set('spm_title', 'Fixture SEO title');
$seo->save();
$A_areas['shelf']['word'] = 'zzshelf2';
$fixture($A, $A_areas, array(
	"/$A/shelf" => array('view' => 'views/shelf'),
	"/$A/shelf/item" => array('view' => 'views/item'),
	"/$A/taken" => array('view' => 'views/taken'),
	"/profile/$A/mine" => array('view' => 'views/profile/mine'),
), array('views/shelf', 'views/item', 'views/taken', 'views/profile/mine'));
PluginAreas::assign($A);
check(PluginAreas::activeWord($A, 'shelf') === 'zzshelf2', 'shelf answers at its new word zzshelf2');
check(paw_pattern(paw_match('/zzshelf2/item')) === "/$A/shelf/item", '/zzshelf2/item reaches the page');
check(PluginHelper::url($A, 'shelf', 'item') === '/zzshelf2/item', 'url() follows');
check($record->get_url() === '/zzshelf2/item/blue-mug', 'get_url() follows');
check(PluginAreas::resolveLink("{area:$A.shelf}/item") === '/zzshelf2/item', 'a stored link follows with nothing rewritten');
check(StaticPageCache::checkCache('/zzshelf/item', array()) === false, 'the page cache was cleared');
check(count(new MultiSeoPageMetadata(array('path' => '/zzshelf2/item'))) === 1
	&& count(new MultiSeoPageMetadata(array('path' => '/zzshelf/item'))) === 0, 'the SEO row moved to the new address');
check(AddressSpace::holder('public', 'zzshelf') === null, 'the old word is free');
check(($m = paw_match('/zzshelf/item')) === null || strpos(json_encode($m), $A) === false, 'and no longer reaches the plugin', json_encode($m));
PluginAreas::assign($B);
check(PluginAreas::activeWord($B, 'other') === 'zzother', 'other keeps its fallback while its manifest still names it');
$B_areas['stuck']['word'] = 'zzshelf';
$fixture($B, $B_areas, array("/$B/other" => array('view' => 'views/other'), "/$B/stuck" => array('view' => 'views/stuck'),
	"/$B/spare" => array('view' => 'views/spare')), array('views/other', 'views/stuck', 'views/spare'));
check(PluginAreas::manifestErrors($B, array('areas' => $B_areas)) !== array(), '(other and stuck now both name zzshelf: install would refuse this manifest)');
$B_areas['other']['word'] = 'zzother3';
$fixture($B, $B_areas, array("/$B/other" => array('view' => 'views/other'), "/$B/stuck" => array('view' => 'views/stuck'),
	"/$B/spare" => array('view' => 'views/spare')), array('views/other', 'views/stuck', 'views/spare'));
PluginAreas::assign($B);
check(PluginAreas::activeWord($B, 'stuck') === 'zzshelf', 'an update gives stuck the word zzshelf, free now, at the next sync');
check(PluginAreas::activeWord($B, 'other') === 'zzother', 'other keeps its fallback while its manifest still names it');

section('A word core later answers stays the area\'s and is reported (§2.8)');
$later = harness_scratch_dir('plugin_area_words_core');
@mkdir("$later/includes", 0770, true);
@mkdir("$later/views", 0770, true);
file_put_contents("$later/includes/core_routes.php", "<?php return ['dynamic' => ['/zzspare/x' => ['view' => 'views/x']]];");
$clashes = PluginAreas::coreClashes($later);
check(count($clashes) === 1 && strpos($clashes[0], '/zzspare') !== false, 'the clash is named', implode("\n", $clashes));
check(PluginAreas::activeWord($B, 'spare') === 'zzspare', 'and the area keeps its word');
check(PluginAreas::coreClashes() === array(), 'the running core clashes with nothing', implode("\n", PluginAreas::coreClashes()));

// ── Missing table ───────────────────────────────────────────────────────────
section('With the words table missing, areas answer at internal addresses (R9)');
$db->beginTransaction();
try {
	$db->exec('ALTER TABLE paw_plugin_area_words RENAME TO paw_plugin_area_words_hidden');
	PluginAreas::forget();
	check(PluginAreas::rows() === array(), 'no words, and nothing throws');
	check(PluginHelper::url($B, 'spare', 'home') === "/$B/spare", 'links use the internal address');
	check(PluginAreas::route('/zzspare') === null, 'and the word is not rewritten');
	check(PluginAreas::assign($B) === array(), 'assign() does nothing');
} finally {
	$db->rollBack();
	PluginAreas::forget();
}
check(PluginAreas::activeWord($B, 'spare') === 'zzspare', 'the table is back');

// ── A manifest an upgrade changed ───────────────────────────────────────────
section('An upgraded manifest: a relabelled area takes its word back, a malformed area is left out');
$A_relabel = $A_areas;
$A_relabel['rack'] = $A_relabel['shelf'];
unset($A_relabel['shelf']);
$A_relabel['bad'] = array('word' => 'Shop/x', 'scope' => 'member');
$fixture($A, $A_relabel, array("/$A/rack" => array('view' => 'views/shelf')), array('views/shelf'));
check(!isset(PluginAreas::declared($A)['bad']) && isset(PluginAreas::declared($A)['rack']), 'the malformed area is left out of what the plugin declares');
// A malformed entry for an area that holds a word: it keeps the word.
$bad_word = new PluginAreaWord(null);
$bad_word->set('paw_scope', 'public');
$bad_word->set('paw_word', 'zzbadword');
$bad_word->set('paw_plugin', $A);
$bad_word->set('paw_area', 'bad');
$bad_word->save();
PluginAreas::forget();
$notes = array();
$error = '';
try {
	$notes = PluginAreas::assign($A);
	PluginAreas::status($A);
} catch (Throwable $e) {
	$error = $e->getMessage();
}
check($error === '', 'sync and the Plugins page do not throw over it', $error);
check(PluginAreas::activeWord($A, 'rack') === 'zzshelf2', 'the relabelled area took the word its old label held', implode("\n", $notes));
check(PluginAreas::activeWord($A, 'shelf') === null && count(array_filter(PluginAreas::rows(), function ($r) use ($A) { return $r['plugin'] === $A && $r['area'] === 'shelf'; })) === 0,
	'no word is left held for the old label');
check(count(array_filter(PluginAreas::rows(), function ($r) use ($A) { return $r['plugin'] === $A && $r['area'] === 'bad'; })) === 1,
	'an area left out for a malformed entry keeps its word');

// ── Two processes at once ───────────────────────────────────────────────────
section('An activation and a sync at the same moment: each word is given out once');
$words_of_B = function () use ($db, $B) {
	$q = $db->prepare('SELECT paw_scope, paw_word, paw_area FROM paw_plugin_area_words WHERE paw_plugin = ? ORDER BY 1, 2');
	$q->execute(array($B));
	return json_encode($q->fetchAll(PDO::FETCH_ASSOC));
};
$db->prepare('DELETE FROM paw_plugin_area_words WHERE paw_plugin = ?')->execute(array($B));
PluginAreas::forget();
// This process is the activation: its words are written, and not yet to be seen.
$db->beginTransaction();
PluginAreas::assign($B);
$given = $words_of_B();
$code = 'require ' . var_export($root . '/includes/PathHelper.php', true) . '; DbConnector::get_instance()->set_test_mode();'
	. ' PluginAreas::assign(' . var_export($B, true) . '); echo "ended";';
$sync = proc_open(array(PHP_BINARY, '-r', $code), array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
$waits = false;
for ($i = 0; $i < 200 && !$waits; $i++) {
	usleep(50000);
	$waits = (bool)$db->query('SELECT count(*) FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))')->fetchColumn();
}
$db->commit();
$said = trim((string)stream_get_contents($pipes[1]));
proc_close($sync);
PluginAreas::forget();
check($waits, 'the sync waits for the activation');
check($said === 'ended', 'and then ends well', substr($said, 0, 400));
check($given !== '[]' && $words_of_B() === $given, 'the words are the ones the activation gave out', $given . ' then ' . $words_of_B());

// ── Deactivate, uninstall ───────────────────────────────────────────────────
section('Deactivation keeps the words; uninstall deletes them');
$manager->deactivate($B);
check(PluginHelper::url($B, 'spare', 'home') === null, 'url() is null with the plugin off');
check(PluginAreas::activeWord($B, 'spare') === 'zzspare', 'the word is kept');
$m = paw_match('/zzspare');
check(empty($m['matched']) || ($m['type'] ?? '') === 'view_fallback' && strpos(json_encode($m), $B) === false,
	'its pages do not answer', json_encode($m));
StaticPageCache::createCache('/zzspare', array(), '<html><body>cached zzspare page with enough words to be kept</body></html>');
check(StaticPageCache::checkCache('/zzspare', array()) !== false, 'a page is cached at its word (precondition)');
$homepages = function () use ($db): array {
	$q = $db->query("SELECT stg_name, stg_value FROM stg_settings WHERE stg_name IN ('alternate_homepage', 'alternate_loggedin_homepage') ORDER BY 1");
	return $q->fetchAll(PDO::FETCH_KEY_PAIR);
};
$homepages_before = $homepages();
harness_defer(function () use ($homepages_before) {
	foreach ($homepages_before as $setting => $value) { Setting::put($setting, $value); }
});
Setting::put('alternate_homepage', '/zzspare?from=home');
Setting::put('alternate_loggedin_homepage', "/profile/$B");
check(RouteHelper::homepageAnswer('/zzspare?from=home') === array('route' => null, 'forward' => null),
	'a homepage that is a page of a plugin switched off is the welcome page');
$manager->uninstall($B);
check($homepages() === array('alternate_homepage' => '/welcome', 'alternate_loggedin_homepage' => '/profile'),
	'uninstall puts both homepages that name its pages back to their defaults, by word and by name', json_encode($homepages()));
check(StaticPageCache::checkCache('/zzspare', array()) === false, 'uninstall cleared the page cache');
check(PluginAreas::activeWord($B, 'spare') === null && AddressSpace::holder('public', 'zzspare') === null,
	'uninstall freed its words');

section('An uninstall leaves the homepages of others, and does not need the files');
$page_of_A = PluginAreas::areaPath($A, 'rack', 'item');
check(PluginAreas::route($page_of_A) !== null && strpos($page_of_A, "/$A") !== 0, 'the other plugin has a word (precondition)', $page_of_A);
Setting::put('alternate_homepage', $page_of_A);
Setting::put('alternate_loggedin_homepage', '/login');
RouteHelper::resetHomepagesOf($B);
check($homepages() === array('alternate_homepage' => $page_of_A, 'alternate_loggedin_homepage' => '/login'),
	"another plugin's page and a core page stay", json_encode($homepages()));
Setting::put('alternate_homepage', rtrim(LibraryFunctions::get_absolute_url('/'), '/') . $page_of_A);
Setting::put('alternate_loggedin_homepage', 'https://example.com' . $page_of_A);
$manager->deactivate($A);
$rm_tree("$root/plugins/$A");
(new ReflectionProperty('PluginHelper', 'instances'))->setValue(null, array());
$manager->uninstall($A);
check($homepages() === array('alternate_homepage' => '/welcome', 'alternate_loggedin_homepage' => 'https://example.com' . $page_of_A),
	"a plugin whose folder is gone takes its homepage with it too, named by this site's full address; another site's page at the same path stays", json_encode($homepages()));

harness_finish();
