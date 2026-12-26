<?php
/** @joinery-test
 * name: marketplace_client
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Marketplace client mechanics that fail silently when they regress.
 *
 * Pins the catalog/local-status merge MarketplaceClient does for the
 * /admin/admin_marketplace page and the marketplace_catalog API action, the
 * input refusals on install(), and the FormWriter CSRF contract the install
 * buttons depend on: a POST handler constructs the form it is validating,
 * which replaces the session token — validateCSRF() must still honor the
 * token the submitted page carries, and must refuse its replay.
 *
 * Run: php tests/unit/marketplace_client_test.php
 *
 * @version 1.4 - reviewer2's C1, C2 and T1 to T3: entries a site cannot read, no source set, a corrected source, an answer naming
 *                no package, a copy that cannot be written, the copy read through the reader
 * @version 1.3 - the copy keeps the security fixes the source lists, tells "none" from "not known", stops
 *                believing an old "none", and an ask that fails is not repeated for an hour
 *                (package_security_fixes.md D3)
 * @version 1.2 - published_names(): the day-old copy answers, a stale copy
 *                stands in for a source that cannot be reached
 * @version 1.1 - install() is a root request (specs/package_signing.md WP4)
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (session_id() === '') { @session_start(); }

function mkt_threw(callable $fn, $class = 'Throwable') {
	try { $fn(); return false; } catch (Throwable $e) { return $e instanceof $class; }
}

// ------------------------------------------------- catalog/local-status merge

section('enrich_with_local_status');

$remote = array(
	array('name' => 'Alpha', 'directory_name' => 'alpha'),
	array('name' => 'beta'),                                  // no directory_name — falls back to name
	array('name' => 'Gamma', 'directory_name' => 'gamma'),
);
$enriched = MarketplaceClient::enrich_with_local_status($remote, array('alpha', 'beta'), 'plugin');

check(count($enriched) === 3, 'Every catalog item survives the merge');
check($enriched[0]['install_status'] === 'installed', 'Present directory_name marks installed');
check($enriched[1]['install_status'] === 'installed', 'Fallback to name marks installed', 'beta has no directory_name');
check($enriched[2]['install_status'] === 'not_installed', 'Absent directory marks not_installed');
check($enriched[0]['type'] === 'plugin', 'Type is stamped on each item');

// ------------------------------------------------------------ install refusals

section('install() refusals');

check(mkt_threw(function () { MarketplaceClient::install('module', 'x'); }, 'InvalidArgumentException'),
	'A type that is not theme/plugin is refused');
check(mkt_threw(function () { MarketplaceClient::install('plugin', ''); }, 'InvalidArgumentException'),
	'An empty name is refused');
check(mkt_threw(function () { MarketplaceClient::install('plugin', '..'); }, 'InvalidArgumentException'),
	'A traversal name is refused');
check(mkt_threw(function () { MarketplaceClient::fetch_catalog('theme'); }, 'InvalidArgumentException'),
	"fetch_catalog takes the list nouns 'themes'/'plugins', not the singular");
check(mkt_threw(function () { MarketplaceClient::install('plugin', 'has space'); }, 'InvalidArgumentException'),
	'A name the manager would not accept is refused');

// ------------------------------------------------------- no install from the pool

section('install() asks root; the pool never writes the tree (specs/package_signing.md WP4)');

// The tree belongs to root. install() queues install_plugin / install_theme
// and answers with the request id; root downloads, verifies against the
// release key, and installs. Every entry point that used to extract an
// archive from a web request refuses at the door.
$mc_src = (string)file_get_contents(PathHelper::getIncludePath('includes/MarketplaceClient.php'));
check(strpos($mc_src, "RootRequest::submit(\$type === 'plugin' ? 'install_plugin' : 'install_theme'") !== false,
	'install() submits a root request of the right kind');
$mc_install = substr($mc_src, strpos($mc_src, 'public static function install('));
check(strpos($mc_src, 'installFromTarGz') === false && strpos($mc_install, 'curl_init') === false
	&& strpos($mc_install, 'CURLOPT_FILE') === false,
	'and downloads nothing itself (the catalog fetch above it reads JSON and writes nothing)');
$aem_src = (string)file_get_contents(PathHelper::getIncludePath('includes/AbstractExtensionManager.php'));
foreach (array('refreshFromUpstream') as $entry) {
	$at = strpos($aem_src, 'public function ' . $entry . '(');
	$body = $at === false ? '' : substr($aem_src, $at, 400);
	check(strpos($body, "self::refuse_from_web('" . $entry . "')") !== false,
		$entry . '() refuses from a web request at the door');
}
check(strpos($aem_src, 'function installFromZip(') === false && strpos($aem_src, 'function installFromTarGz(') === false,
	'and the manager has no other way to unpack an archive: installs go through utils/install_extension.php');
check(strpos((string)file_get_contents(PathHelper::getIncludePath('logic/marketplace_install_logic.php')), "'request_id' => \$request_id") !== false,
	'the API install answers with the request id for the caller to poll');

// ------------------------------------------------------- audience visibility

section('audience visibility');

// An extension that names no audience is everybody's — the case almost every
// extension is in, and the reason the manifest key is optional.
check(MarketplaceClient::audience_allows(null, 'zoukphilly.com'), 'No audience is public');
check(MarketplaceClient::audience_allows(array(), 'zoukphilly.com'), 'An empty audience is public');
check(MarketplaceClient::audience_allows(null, ''), 'No audience is public even to an unidentified caller');

// An audience names the sites the extension was built for. Reserved .example
// domains throughout: a real domain here could collide with whatever this
// site names as its root node, and the root sees everything — which would
// make these checks pass for a reason they are not testing.
$audience = array('zoukphilly.example', 'second.example');
check(MarketplaceClient::audience_allows($audience, 'zoukphilly.example'), 'A named site sees it');
check(MarketplaceClient::audience_allows($audience, 'second.example'), 'A second named site sees it');
check(!MarketplaceClient::audience_allows($audience, 'zoukroom.example'), 'An unnamed site does not');
check(!MarketplaceClient::audience_allows($audience, ''), 'A caller claiming nothing does not');

// Hosts are compared in one normalized form, so an operator can write the
// domain the way it appears in a browser and still have it match.
check(MarketplaceClient::audience_allows($audience, 'https://www.ZoukPhilly.example/'),
	'Scheme, www, case and trailing path do not break the match');
check(MarketplaceClient::audience_allows(array('https://ZoukPhilly.example'), 'zoukphilly.example'),
	'An audience entry written as a URL still matches');
check(MarketplaceClient::normalize_host('http://Example.com:8080/path') === 'example.com',
	'normalize_host strips scheme, port and path');

// A malformed audience hides the extension rather than publishing it — a
// manifest typo must not be the thing that leaks a private theme.
check(!MarketplaceClient::audience_allows('zoukphilly.example', 'zoukphilly.example'),
	'A bare string audience hides the extension instead of matching');
check(!MarketplaceClient::audience_allows(array(array('site' => 'zoukphilly.example')), 'zoukphilly.example'),
	'A structured audience entry does not match');

// A subdomain is a different site, not a member of the parent's audience.
check(!MarketplaceClient::audience_allows(array('parent.example'), 'sub.parent.example'),
	'A subdomain is not covered by the parent domain');


// ------------------------------------------------------------- the root node

section('the root node');

// One deployment is the origin of the estate: the code is written there and
// the extensions are published from there. It holds every extension already,
// so it sees the whole catalog — and no manifest has to spend a line naming
// the box the work is done on.
$root = MarketplaceClient::root_node();

check($root === MarketplaceClient::normalize_host($root),
	'root_node is stored in the normalized form audience entries compare in');

if ($root !== '') {
	check(MarketplaceClient::audience_allows(array('nobody.example'), $root),
		'The root node sees an extension whose audience does not name it');
	check(MarketplaceClient::audience_allows(array('nobody.example'), 'HTTPS://WWW.' . strtoupper($root) . '/'),
		'and however the root writes its own domain');
	check(MarketplaceClient::is_root() === (MarketplaceClient::site_identity() === $root),
		'is_root() is this site measured against that name, nothing else');
}

if (MarketplaceClient::is_root()) {
	// The catalog here is this site's own disk, so everything in it is already
	// installed; an install could only overwrite the working tree with a
	// cached archive of itself.
	check(mkt_threw(function () { MarketplaceClient::install('theme', 'default'); }, 'Exception'),
		'The origin refuses an install that would overwrite its own working copy');
	check(RootRequest::pending() === array() || !in_array('install_theme', array_column(RootRequest::pending(), 'kind'), true),
		'and queues nothing');
	check(MarketplaceClient::source() === 'https://' . $root || MarketplaceClient::source() === 'http://' . $root,
		'and it sources the catalog from itself rather than from upgrade_source',
		'source() is ' . var_export(MarketplaceClient::source(), true));
} else {
	// No origin named — the ordinary case for a site that consumes releases.
	// The rule must then be inert rather than opening the catalog to anyone.
	check(!MarketplaceClient::audience_allows(array('nobody.example'), 'anyone.example'),
		'With no root node named, an audience still hides the extension');
	check(!MarketplaceClient::is_root(), 'and no site reads as the origin');
}

// Naming the origin by domain rather than by a flag is what makes a clone or
// a restored backup safe: it carries the same value, still naming the origin,
// and correctly concludes it is not the origin itself.
check(!MarketplaceClient::audience_allows(array('nobody.example'), 'a-clone-of-the-root.example'),
	'A site that is not the named origin gets no such pass');

// ------------------------------------------- FormWriter handler-side validateCSRF

section('validateCSRF from a POST handler');

// Render request: the page's form mints the token the browser will submit.
$render_form = new FormWriterV2HTML5('mkt_csrf_test');
$submitted_token = $render_form->getCSRFToken();
check(is_string($submitted_token) && strlen($submitted_token) === 64, 'Construction mints a token');

// POST request: the handler constructs the same form to validate. That
// replaces the session entry with a fresh token — the submitted one must
// still validate.
$handler_form = new FormWriterV2HTML5('mkt_csrf_test');
check($handler_form->validateCSRF(array('_csrf_token' => $submitted_token)) === true,
	'The submitted token validates in the handler that constructed the form');
check($handler_form->validateCSRF(array('_csrf_token' => $submitted_token)) === false,
	'Replaying the same token to the same handler is refused');

// A later request replaying the token: its handler instance holds the
// current session entry (a fresh token), not the replayed one.
$later_handler = new FormWriterV2HTML5('mkt_csrf_test');
check($later_handler->validateCSRF(array('_csrf_token' => $submitted_token)) === false,
	'Replaying the token in a later request is refused');

// The current-session-entry path: token minted and validated by the same
// instance in one request (a form whose render and submit share a request).
$same_request = new FormWriterV2HTML5('mkt_csrf_test_2');
check($same_request->validateCSRF(array('_csrf_token' => $same_request->getCSRFToken())) === true,
	'A token validates against the current session entry');

check($same_request->validateCSRF(array('_csrf_token' => '')) === false, 'An empty token is refused');
check($same_request->validateCSRF(array()) === false, 'A missing token is refused');

// ------------------------------------------------- published_names(): the copy

section('published_names answers from the day-old copy');

// The copy lives in the site's cache/; whatever is there is put back after.
$copy_file = PathHelper::getSiteRoot() . '/cache/marketplace_plugins.json';
$had_copy = is_file($copy_file) ? file_get_contents($copy_file) : null;
$had_mtime = is_file($copy_file) ? filemtime($copy_file) : null;
// Beside it, the time of the last ask that failed. Put back too, or a test
// run would stop this site asking its source for an hour.
$failed_file = PathHelper::getSiteRoot() . '/cache/marketplace_plugins.failed';
$had_failed = is_file($failed_file) ? filemtime($failed_file) : null;
harness_defer(function () use ($copy_file, $had_copy, $had_mtime, $failed_file, $had_failed) {
	MarketplaceClient::catalog_fetcher(null);
	if ($had_copy === null) {
		@unlink($copy_file);
	} else {
		file_put_contents($copy_file, $had_copy);
		@touch($copy_file, $had_mtime);
	}
	@unlink($failed_file);
	if ($had_failed !== null) {
		@touch($failed_file, $had_failed);
	}
});

check(mkt_threw(function () { MarketplaceClient::published_names('widgets'); }, 'InvalidArgumentException'),
	'An unknown type is refused');

// A copy the web server wrote is its own: only an owner may set a file's
// time, so the test's copy is a fresh file of its own.
@unlink($copy_file);
file_put_contents($copy_file, json_encode(array('fetched' => time(), 'names' => array('alpha', 'beta'))));
touch($copy_file, time() - 60);
check(MarketplaceClient::published_names('plugins') === array('alpha', 'beta'),
	'A fresh copy answers without the source being asked');
check(filemtime($copy_file) <= time() - 59, 'and is not rewritten');

// A copy older than a day is refreshed - on this box the source is not
// reachable from a safe-tier test (no upgrade_source, or a fetch that fails),
// and then the stale copy stands rather than nothing.
touch($copy_file, time() - MarketplaceClient::PUBLISHED_NAMES_MAX_AGE - 5);
$answer = MarketplaceClient::published_names('plugins');
check(is_array($answer) && count($answer) >= 2,
	'A stale copy is refreshed from the source, or stands when the source does not answer');
check(in_array('alpha', $answer, true) || filemtime($copy_file) > time() - 60,
	'either the stale names came back or a fresh copy was written');

file_put_contents($copy_file, 'not json');
touch($copy_file, time() - 60);
$answer = MarketplaceClient::published_names('plugins');
check($answer === null || (is_array($answer) && filemtime($copy_file) > time() - 60),
	'A corrupt copy is ignored: the source is asked, and with no answer nothing is known (null)');

// ------------------------------------- the copy and the security fixes it keeps

section('The copy keeps the security fixes the source lists');

// The source is the test's own from here: it counts the asks and answers
// with whatever $source_says holds (null is an ask that failed).
$asks = 0;
$source_says = null;
$own_source = function ($type) use (&$asks, &$source_says) { $asks++; return $source_says; };
$new_request = function () use ($own_source) { MarketplaceClient::catalog_fetcher($own_source); };
$new_request();

$too_many = array();
for ($i = 0; $i <= MarketplaceClient::SECURITY_FIXES_MAX_ENTRIES; $i++) { $too_many['9.0.' . $i] = 'fix ' . $i; }
$catalog = array('bytes' => 900, 'items' => array(
	array('directory_name' => 'alpha', 'version' => '1.0.2',
		'security_fixes' => array('1.0.1' => 'A hole', '1.0' => 'two numbers', '1.0.2' => "two\nlines", '0.9.9' => 'From before a renumbering')),
	array('directory_name' => 'beta', 'version' => '2.0.0', 'security_fixes' => array()),
	array('directory_name' => 'gamma', 'version' => '3.0.0'),
	array('directory_name' => 'delta', 'version' => '4.0.0', 'security_fixes' => $too_many),
	array('directory_name' => 'epsilon', 'version' => '5.0.0', 'security_fixes' => 'yes'),
));
@unlink($copy_file);
@unlink($failed_file);
$source_says = $catalog;
$fixes = MarketplaceClient::published_security_fixes('plugins');
check($asks === 1, 'with no copy the source is asked once', 'asks ' . $asks);
check(($fixes['alpha'] ?? null) === array('0.9.9' => 'From before a renumbering', '1.0.1' => 'A hole'),
	'the well-formed entries are kept, whatever their number', json_encode($fixes['alpha'] ?? null));
check(($fixes['beta'] ?? null) === array(), 'a package the source says has none is kept as none');
check(is_array($fixes) && !array_key_exists('gamma', $fixes), 'an item with no key is not known, not none');
check(is_array($fixes) && !array_key_exists('delta', $fixes), 'an item listing more than the limit is not known');
check(is_array($fixes) && !array_key_exists('epsilon', $fixes), 'an item whose key is not a list is not known');
check(MarketplaceClient::security_fixes_not_known('plugins', 'beta') === '', 'a package with a whole answer has no reason for not knowing');
check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'alpha'), 'cannot read') !== false,
	'a package with an entry that was dropped says the source lists fixes this site cannot read');
check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'gamma'), 'did not say') !== false, 'a listed package the source said nothing about: it did not say');
check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'omega'), 'does not offer this plugin') !== false, 'a package not in the catalog: not offered');
check(MarketplaceClient::published_versions('plugins') === array('alpha' => '1.0.2', 'beta' => '2.0.0', 'gamma' => '3.0.0', 'delta' => '4.0.0', 'epsilon' => '5.0.0')
	&& $asks === 1, 'names and versions are kept as before, from the same ask');
$raw = (string)file_get_contents($copy_file);
$on_disk = json_decode($raw, true);
check(strpos($raw, '"beta":{}') !== false && array_keys((array)($on_disk['security_fixes'] ?? null)) === array('alpha', 'beta'),
	'the copy on disk holds none as an empty object, and nothing for what is not known', substr($raw, 0, 300));

// A later request reads the copy, not the source.
touch($copy_file, time() - 120);
$new_request();
$again = MarketplaceClient::published_security_fixes('plugins');
check($again === $fixes && $asks === 1, 'a later request answers the same from the copy, asking nothing', json_encode($again));

section('A copy from before the fixes were kept');

file_put_contents($copy_file, json_encode(array('fetched' => time(), 'names' => array('alpha'), 'versions' => array('alpha' => '1.0.2'))));
touch($copy_file, time() - 60);
$new_request();
check(MarketplaceClient::published_security_fixes('plugins') === array(), 'it answers no package: every name is not known');
check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'alpha'), 'did not say') !== false, 'and says the source did not say');
check(MarketplaceClient::published_names('plugins') === array('alpha'), 'its names still answer');

section('An old "none" is not believed');

$write_copy = function (int $age) use ($copy_file) {
	file_put_contents($copy_file, json_encode(array('fetched' => time(), 'names' => array('alpha', 'beta'),
		'versions' => array('alpha' => '1.0.2', 'beta' => '2.0.0'),
		'security_fixes' => array('alpha' => array('1.0.1' => 'A hole'), 'beta' => new stdClass()))));
	touch($copy_file, time() - $age);
};
$write_copy(8 * 86400);
@unlink($failed_file);
$source_says = null;
$asks = 0;
$new_request();
$old = MarketplaceClient::published_security_fixes('plugins');
check(($old['alpha'] ?? null) === array('1.0.1' => 'A hole'), 'a copy eight days old still gives the fixes it knows');
check(is_array($old) && !array_key_exists('beta', $old), 'but its "none" has become not known');
check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'beta'), gmdate('Y-m-d', time() - 8 * 86400)) !== false
	&& strpos(MarketplaceClient::security_fixes_not_known('plugins', 'beta'), 'too old') !== false, 'and the reason gives the copy\'s date',
	MarketplaceClient::security_fixes_not_known('plugins', 'beta'));
$write_copy(6 * 86400);
file_put_contents($failed_file, "https://source.test\n");
$new_request();
$younger = MarketplaceClient::published_security_fixes('plugins');
check(($younger['beta'] ?? null) === array(), 'a copy six days old is still believed when it says none');

section('An ask that fails is not repeated for an hour');

$write_copy(2 * 86400);
@unlink($failed_file);
$source_says = null;
$asks = 0;
$new_request();
MarketplaceClient::published_names('plugins');
MarketplaceClient::published_versions('plugins');
MarketplaceClient::published_security_fixes('plugins');
MarketplaceClient::security_fixes_not_known('plugins', 'alpha');
check($asks === 1, 'four calls in one request with a source that fails make one ask', 'asks ' . $asks);
check(MarketplaceClient::published_names('plugins') === array('alpha', 'beta'), 'and the stale copy stands');
check(is_file($failed_file) && filemtime($copy_file) < time() - 86400, 'the failed ask is recorded beside the copy, whose own time is untouched');
$new_request();
MarketplaceClient::published_names('plugins');
check($asks === 1, 'a second request within the hour does not ask');
touch($failed_file, time() - MarketplaceClient::FAILED_ASK_WAIT - 5);
$new_request();
MarketplaceClient::published_names('plugins');
check($asks === 2, 'after the hour the source is asked again', 'asks ' . $asks);
// With no copy at all the same holds: nothing is known, and it is not asked again.
@unlink($copy_file);
@unlink($failed_file);
$asks = 0;
$new_request();
check(MarketplaceClient::published_names('plugins') === null && MarketplaceClient::published_security_fixes('plugins') === null && $asks === 1,
	'with no copy and no answer nothing is known, after one ask', 'asks ' . $asks);
check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'alpha'), 'no list of packages') !== false, 'and the reason says there is no list');
// The source answers again: the copy is written and the record of the failure goes.
$source_says = $catalog;
touch($failed_file, time() - MarketplaceClient::FAILED_ASK_WAIT - 5);
$new_request();
check(MarketplaceClient::published_names('plugins') === array('alpha', 'beta', 'gamma', 'delta', 'epsilon') && !is_file($failed_file)
	&& filemtime($copy_file) > time() - 60, 'when the source answers again the copy is fresh and the failure is forgotten');

section('No source set, a corrected source, and a record dated ahead');

// No source is nobody to ask: nothing is recorded as failed, so naming a
// source is answered at once.
@unlink($copy_file);
@unlink($failed_file);
$asks = 0;
$source_says = $catalog;
MarketplaceClient::catalog_fetcher($own_source, null);
check(MarketplaceClient::published_names('plugins') === null && $asks === 0 && !is_file($failed_file),
	'with no source set nothing is asked and no failed ask is recorded', 'asks ' . $asks . ', marker ' . json_encode(is_file($failed_file)));
$new_request();
check(MarketplaceClient::published_names('plugins') === array('alpha', 'beta', 'gamma', 'delta', 'epsilon') && $asks === 1,
	'a source named a moment later is answered at once', 'asks ' . $asks);
// A failed ask counts for the address it was made to.
@unlink($copy_file);
$source_says = null;
$asks = 0;
MarketplaceClient::catalog_fetcher($own_source, 'https://wrong.test');
MarketplaceClient::published_names('plugins');
check($asks === 1 && trim((string)@file_get_contents($failed_file)) === 'https://wrong.test', 'a failed ask records the address it was made to');
$source_says = $catalog;
$new_request();
check(MarketplaceClient::published_names('plugins') !== null && $asks === 2, 'a corrected address is asked at once, not after the hour', 'asks ' . $asks);
// An address saved with a space at an end still matches its own record.
@unlink($copy_file);
@unlink($failed_file);
$source_says = null;
$asks = 0;
foreach (array(1, 2, 3) as $page_load) {
	MarketplaceClient::catalog_fetcher($own_source, ' https://spaced.test ');
	MarketplaceClient::published_names('plugins');
}
check($asks === 1, 'three requests to an address with a stray space make one ask, not three', 'asks ' . $asks);
$source_says = $catalog;
// A record dated ahead of now is no record.
@unlink($copy_file);
file_put_contents($failed_file, "https://source.test\n");
touch($failed_file, time() + 86400);
$asks = 0;
$new_request();
check(MarketplaceClient::published_names('plugins') !== null && $asks === 1, 'a failed ask dated in the future does not stop the asking', 'asks ' . $asks);

section('An answer that names no package leaves the copy standing');

$write_copy(2 * 86400);
@unlink($failed_file);
$before = (string)file_get_contents($copy_file);
foreach (array('no items' => array(), 'items with no name' => array(array('version' => '1.0.0'), 'text')) as $what => $items) {
	$source_says = array('bytes' => 40, 'items' => $items);
	$asks = 0;
	@unlink($failed_file);
	$new_request();
	check(MarketplaceClient::published_names('plugins') === array('alpha', 'beta') && (string)file_get_contents($copy_file) === $before
		&& filemtime($copy_file) < time() - 86400, "$what: the copy is not written over, and its names still answer");
	MarketplaceClient::published_names('plugins');
	check($asks === 1 && is_file($failed_file), "$what: it counts as an ask that failed", 'asks ' . $asks);
}

section('A copy that cannot be written');

// A folder stands where the copy goes, so the write fails. The answer is
// good: this request keeps it, and does not ask again for every call.
@unlink($copy_file);
@unlink($failed_file);
mkdir($copy_file);
$source_says = $catalog;
$asks = 0;
$new_request();
$first = MarketplaceClient::published_names('plugins');
MarketplaceClient::published_versions('plugins');
$kept = MarketplaceClient::published_security_fixes('plugins');
check($first === array('alpha', 'beta', 'gamma', 'delta', 'epsilon') && ($kept['alpha'] ?? null) === array('0.9.9' => 'From before a renumbering', '1.0.1' => 'A hole'),
	'the answer is used though it could not be kept on disk');
check($asks === 1 && is_dir($copy_file), 'and three calls in the request make one ask', 'asks ' . $asks);
rmdir($copy_file);

section('The copy on disk is read as strictly as a source is');

file_put_contents($copy_file, json_encode(array('fetched' => time(), 'names' => array('alpha', 'beta'),
	'versions' => array('alpha' => '1.0.2', 'beta' => '2.0.0'),
	'security_fixes' => array('alpha' => array('1.0.1' => 'A hole', '1.0' => 'two numbers', '1.0.3' => "two\nlines", '1.0.4' => 7), 'beta' => 'none'),
	'security_fixes_unread' => array('alpha', 9, array('x')))));
touch($copy_file, time() - 60);
$new_request();
$from_disk = MarketplaceClient::published_security_fixes('plugins');
check($from_disk === array('alpha' => array('1.0.1' => 'A hole')), 'an entry in the copy that is not well formed is dropped, and a list that is not one is not known',
	json_encode($from_disk));
check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'alpha'), 'cannot read') !== false
	&& strpos(MarketplaceClient::security_fixes_not_known('plugins', 'beta'), 'did not say') !== false, 'and the reasons follow');

section('Entries this site cannot read are not "none"');

$fork_base = harness_scratch_dir('marketplace_unread');
$fork_of = function (string $name, array $own_fixes) use ($fork_base) {
	$dir = $fork_base . '/' . $name . '_' . count($own_fixes);
	@mkdir($dir, 0755, true);
	file_put_contents($dir . '/plugin.json', json_encode(array('name' => $name, 'version' => '1.0.0', 'receives_upgrades' => false)
		+ ($own_fixes ? array('security_fixes' => $own_fixes) : array())));
	return $dir;
};
@unlink($copy_file);
@unlink($failed_file);
$source_says = array('bytes' => 600, 'items' => array(
	array('directory_name' => 'alpha', 'version' => '1.0.2', 'security_fixes' => array('1.0.1' => 'A hole', '1.0.2' => str_repeat('x', 201))),
	array('directory_name' => 'beta', 'version' => '2.0.0', 'security_fixes' => array()),
	array('directory_name' => 'eta', 'version' => '1.0.0', 'security_fixes' => array('0.8.7.1' => 'four numbers')),
	array('directory_name' => 'theta', 'version' => '1.0.0', 'security_fixes' => array('a', 'b')),
));
$new_request();
foreach (array('as asked' => false, 'from the copy' => true) as $when => $reread) {
	if ($reread) {
		touch($copy_file, time() - 60);
		$new_request();
	}
	$unread = MarketplaceClient::published_security_fixes('plugins');
	check(is_array($unread) && !array_key_exists('eta', $unread) && !array_key_exists('theta', $unread),
		"$when: a package whose every entry was dropped is not kept as none", json_encode($unread));
	check(strpos(MarketplaceClient::security_fixes_not_known('plugins', 'eta'), 'cannot read') !== false
		&& strpos(MarketplaceClient::security_fixes_not_known('plugins', 'theta'), 'cannot read') !== false, "$when: and the reason says the source lists fixes this site cannot read");
	check(($unread['beta'] ?? null) === array() && MarketplaceClient::security_fixes_not_known('plugins', 'beta') === '', "$when: a source that sent none is still none");
	check(($unread['alpha'] ?? null) === array('1.0.1' => 'A hole'), "$when: the entries that could be read are kept");
	if (!MarketplaceClient::is_root()) {
		$l = ForkRecord::lacksFromSource($fork_of('alpha', array()), 'plugin', 'alpha');
		check($l['known'] === true && array_keys($l['missing']) === array('1.0.1'), "$when: a fork lacking a readable fix is told of it", json_encode($l));
		$l = ForkRecord::lacksFromSource($fork_of('alpha', array('1.0.1' => 'done here')), 'plugin', 'alpha');
		check($l['known'] === false && strpos($l['reason'], 'cannot read') !== false,
			"$when: a fork listing every readable fix is not told it lacks none", json_encode($l));
		$l = ForkRecord::lacksFromSource($fork_of('eta', array()), 'plugin', 'eta');
		check($l['known'] === false && strpos($l['reason'], 'cannot read') !== false, "$when: nor is a fork of a package whose entries were all dropped");
		$l = ForkRecord::lacksFromSource($fork_of('beta', array()), 'plugin', 'beta');
		check($l['known'] === true && $l['missing'] === array(), "$when: a fork of a package with none lacks none, known");
	}
}
// Put back the copy the next section reads.
@unlink($copy_file);
@unlink($failed_file);
$source_says = $catalog;
$new_request();
MarketplaceClient::published_names('plugins');

section('A fork is told what it lacks from the copy');

// ForkRecord::lacksFromSource() joins the two: what the copy says the source
// lists, and the manifest in the fork's own folder.
$fork_dir = harness_scratch_dir('marketplace_fork') . '/alpha';
@mkdir($fork_dir, 0755, true);
file_put_contents($fork_dir . '/plugin.json', json_encode(array('name' => 'alpha', 'version' => '7.7.7', 'receives_upgrades' => false)));
$asks_before = $asks;
$l = ForkRecord::lacksFromSource($fork_dir, 'plugin', 'alpha');
if (MarketplaceClient::is_root()) {
	check($l['known'] === false && strpos($l['reason'], 'the site releases come from') !== false, 'on the site releases come from nothing is known, and it says why');
} else {
	check($l['known'] === true && array_keys($l['missing']) === array('0.9.9', '1.0.1'),
		'a fork numbered above both fixes lacks both: no number is compared', json_encode($l));
	$l = ForkRecord::lacksFromSource($fork_dir, 'plugin', 'beta');
	check($l['known'] === true && $l['missing'] === array(), 'a package the source says has none: none, known');
	$l = ForkRecord::lacksFromSource($fork_dir, 'plugin', 'gamma');
	check($l['known'] === false && strpos($l['reason'], 'did not say') !== false, 'a package the source said nothing about: not known');
	$l = ForkRecord::lacksFromSource($fork_dir, 'plugin', 'omega');
	check($l['known'] === false && strpos($l['reason'], 'does not offer') !== false, 'a package the source does not offer: not known');
	check($asks === $asks_before, 'and none of it asked the source', 'asks ' . $asks . ', before ' . $asks_before);
}

section('An answer over the size limit');

@unlink($copy_file);
$source_says = array('bytes' => MarketplaceClient::CATALOG_MAX_BYTES + 1, 'items' => $catalog['items']);
$new_request();
check(MarketplaceClient::published_security_fixes('plugins') === array(), 'no security fixes are kept from it');
check(count((array)MarketplaceClient::published_names('plugins')) === 5, 'its names are');

harness_finish();
?>
