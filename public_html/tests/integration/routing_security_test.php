<?php
/** @joinery-test
 * name: routing_security
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/views/components/*.php]
 */
/**
 * Security unit test for RouteHelper::validatePath() — the front controller's
 * path-traversal / sensitive-file gate. Runs in-process against the real static
 * method (no HTTP), so it is deterministic and prod-safe.
 *
 * The prior estate tested routing only over HTTP with accept-lists so broad they
 * could not distinguish a refused traversal from a generic redirect. This pins
 * the actual filter: the traversal family (raw, encoded, double-encoded),
 * null bytes, and backslashes are rejected; ordinary relative paths pass through.
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/route.php');
require_once(__DIR__ . '/../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/RouteHelper.php'));

harness_boot();

/** A path that must be REJECTED (validatePath returns false). */
function reject($label, $path) {
	ok($label . ' rejected', RouteHelper::validatePath($path) === false);
}
/** A path that must be ACCEPTED (returns a non-false sanitized string). */
function accept($label, $path) {
	$r = RouteHelper::validatePath($path);
	ok($label . ' accepted', is_string($r) && $r !== false);
}

section('raw traversal sequences rejected');
reject('parent of root ../config', '../config/Globalvars_site.php');
reject('deep traversal a/../../etc', 'a/../../etc/passwd');
reject('mid-path foo/../bar', 'foo/../bar');
reject('leading ..', '..');
reject('leading ../', '../');
reject('windows ..\\ traversal', '..\\config');
reject('trailing .. segment', 'assets/x/..');
reject('encoded trailing %2e%2e', 'assets/%2e%2e');
reject('encoded backslash %5c', 'a%5cb/c');

section('separator / null-byte tricks rejected');
reject('backslash path', 'config\\secrets');
reject('null byte injection', "theme/app.css\0.php");
reject('bytes that are not UTF-8', "uploads/\xb0.jpg");

section('URL-encoded traversal rejected');
reject('single-encoded %2e%2e%2f', '%2e%2e%2fconfig');
reject('single-encoded %2e%2e/', '%2e%2e/config');
reject('encoded slash ..%2f', '..%2fconfig');
// Double- and triple-encoding: a single urldecode misses these; the iterative
// decode in validatePath must still catch them, since a downstream second
// decode would revive "../".
reject('double-encoded %252e%252e%252f', '%252e%252e%252fconfig');
reject('triple-encoded %25252e...', '%25252e%25252e%25252fetc/passwd');

section('legitimate paths pass through');
accept('theme asset', 'theme/joinery-system/assets/app.css');
accept('nested view path', 'views/profile/settings.php');
accept('root path (empty)', '');
accept('single segment', 'pricing');
// A filename that merely contains dots but no traversal must NOT be rejected.
accept('dotted filename app.min.css', 'assets/app.min.css');
accept('a UTF-8 name', "uploads/caf\xc3\xa9.jpg");

section('a name of the wrong shape finds no view instead of throwing');
// validatePath lets 'foo..bar' through (no traversal); routing then looks the
// name up with throw_on_fail false, which must answer not found, not throw
// (/foo..bar, /profile/x..y and any URL holding %5C answered 500).
accept('a segment holding .. is not a traversal', 'foo..bar');
$wrong_shapes = array(
	array('foo..bar.php', 'views'),
	array('y.php', 'views/profile/x..y'),
	array('foo\\bar.php', 'views'),
	array('..\\..\\windows\\win.ini.php', 'views'),
	array('apache2.php', 'views/..\\..\\var/log'),
	array('b.php', 'views/a\\b'),
);
foreach ($wrong_shapes as $ask) {
	try {
		$found = PathHelper::getThemeFilePath($ask[0], $ask[1], 'system', null, null, false, false);
		ok('lookup of ' . $ask[1] . '/' . $ask[0] . ' is not found', $found === false);
	} catch (Exception $e) {
		ok('lookup of ' . $ask[1] . '/' . $ask[0] . ' is not found', false, $e->getMessage());
	}
}
$threw = false;
try {
	PathHelper::getThemeFilePath('foo..bar.php', 'views');
} catch (Exception $e) {
	$threw = strpos($e->getMessage(), 'Path traversal') !== false;
}
ok('a caller that asks to throw still gets the traversal refusal', $threw);
$threw = false;
try {
	PathHelper::getThemeFilePath('foo\\bar.php', 'views');
} catch (Exception $e) {
	$threw = strpos($e->getMessage(), 'cannot contain slashes') !== false;
}
ok('a caller that asks to throw still gets the slash refusal', $threw);

section('the door: a malformed decoded path matches no route');
// A request for /assets/%2e%2e/%2e%2e/logs/error.log is asked for in REQUEST_URI
// just so. The static route once served the error log from outside the web root
// for a doubly encoded one (200 on production, 2026-10-23). processRoutes()
// refuses the path before any route is matched, and the static handler refuses
// it again on its own.
foreach (array('/assets/../../logs/error.log', '/assets/%2e%2e/%2e%2e/logs/error.log', '/assets/%252e%252e/%252e%252e/logs/error.log',
		'/assets/../CLAUDE.md', '/a%5Cb/c', '/assets/app.css%00', '/a%0Ab', '/a%7Fb', '/x%0AROUTING%20ERROR.php') as $bad) {
	$match = harness_match_route($bad);
	ok("request $bad matches no route",
		is_array($match) && empty($match['matched']) && ($match['type'] ?? '') === 'malformed', json_encode($match));
}
ob_start();
$served = RouteHelper::handleStaticRoute(array('pattern' => '/assets/*', 'path' => '/assets/../CLAUDE.md', 'cache' => 0), array(), null);
$leaked = ob_get_clean();
ok('the static handler refuses a parent segment on its own', $served === false && $leaked === '', strlen($leaked) . ' bytes served');

section('sanitization normalizes without weakening');
$norm = RouteHelper::validatePath('foo//bar///baz');
ok('collapses repeated slashes', $norm === 'foo/bar/baz', var_export($norm, true));
$trim = RouteHelper::validatePath('/leading/and/trailing/');
ok('trims leading+trailing slashes', $trim === 'leading/and/trailing', var_export($trim, true));

section('one spelling of a request address');
foreach (array('/', '/login', '/login/', '/blog/a-post?x=//y&z=/./', '/files/a%2Fb.txt', '/x/..y/z', '/caf%C3%A9', '/%2570roducts', '/a%20b%40%5B%60%7B%2F', 'https://site.test/x', '') as $clean) {
	ok('already clean: ' . var_export($clean, true), RouteHelper::cleanRequestUri($clean) === null, var_export(RouteHelper::cleanRequestUri($clean), true));
}
foreach (array(
	'//login' => '/login',
	'//evil.example/x?y=1' => '/evil.example/x?y=1',
	'/./login' => '/login',
	'/login/.' => '/login',
	'/login//' => '/login/',
	'/a//b/./c/?q=//k' => '/a/b/c/?q=//k',
	'/%2e/login' => '/login',
	'/%252e/login' => '/login',
	'///' => '/',
	'/%6cogin' => '/login',
	'/%6Cog%69n?a=%6c' => '/login?a=%6c',
	'/a%2Db%2dc%2E%5F%7e%39%5a%7A' => '/a-b-c._~9Zz',
	'/%%36%63ogin' => '/login',
) as $typed => $want) {
	$got = RouteHelper::cleanRequestUri($typed);
	ok("$typed becomes $want", $got === $want, var_export($got, true));
	ok("and $want is clean when asked again", RouteHelper::cleanRequestUri($want) === null);
	ok("and it is a path on this site", SessionControl::is_local_path($want));
}
foreach (array('//evil.example/../login', '/a/../b', '/a/%2e%2e/b', '/a/%252e%252e/b', '/..') as $refused) {
	ok("$refused is refused", RouteHelper::cleanRequestUri($refused) === false, var_export(RouteHelper::cleanRequestUri($refused), true));
}

section('the path routed is the path of the address asked for');
foreach (array(
	'/' => '/', '/login?__route=x' => '/login', '/blog/tag/a%20b' => '/blog/tag/a b', '/tag/a+b' => '/tag/a+b', '/tag/a%2Bb' => '/tag/a+b',
	'/a%26__route=x' => '/a&__route=x', '/a%23b' => '/a#b', '/a%3Fb?c=1' => '/a?b', '/a%252Fb' => '/a%2Fb', '/a%2Fb' => '/a/b', '/caf%C3%A9' => '/café',
) as $typed => $want) {
	$got = RouteHelper::pathAsked($typed);
	ok("$typed is routed as '$want'", $got === $want, var_export($got, true));
}
$plain = harness_match_route('/login');
foreach (array('/login?__route=register', '/login?a=1&__route=register', '//login', '/./login', '/%6cogin', '/l%6Fgin', 'https://site.test/login?x=1') as $typed) {
	ok("$typed is routed as /login", !empty($plain['matched']) && harness_match_route($typed) === $plain, json_encode(harness_match_route($typed)));
}
$_REQUEST['__route'] = $_POST['__route'] = 'register';
ok('a posted __route chooses nothing', harness_match_route('/login') === $plain);
unset($_REQUEST['__route'], $_POST['__route']);
ok('an absolute form with no path is the home page', harness_match_route('https://site.test?x=1') === harness_match_route('/'));
foreach (array('/login%23x', '/%256cogin', '/login%26a=1', '/login%3Fa=1') as $typed) {
	ok("$typed is not /login", harness_match_route($typed) !== $plain, json_encode(harness_match_route($typed)));
}
foreach (array('/serve.php?__route=login', '/%73erve.php', '//serve.php', '/./serve.php', '/serve%2Ephp', 'https://site.test/serve.php?__route=login') as $typed) {
	$match = harness_match_route($typed);
	ok("$typed is a .php address, not found", empty($match['matched']) && ($match['type'] ?? '') === 'php_extension', json_encode($match));
}

section('a page block has no address');
$blocks = glob(PathHelper::getIncludePath('views/components') . '/*.php');
foreach (array_merge(array_map(function ($f) { return '/components/' . basename($f, '.php'); }, array_slice($blocks, 0, 3)), array('/./components/accordion', '//components/accordion',
	'/components%2Faccordion', '/Components/accordion', '/components/list_signup', '/email_lists/components/list_signup')) as $typed) {
	$match = harness_match_route($typed);
	ok("$typed is not a page", empty($match['matched']), json_encode($match));
}

harness_finish();
