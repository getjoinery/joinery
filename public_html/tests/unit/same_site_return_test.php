<?php
/** @joinery-test
 * name: same_site_return
 * tier: safe
 * env: any
 * needs: [node]
 */
/**
 * The step-up ceremony's return path stays on this site
 * (SessionControl::same_site_return, used by require_recent_second_factor,
 * stepup_redirect and verify_stepup_logic). Browsers read `/\host` as
 * `//host` and drop tabs and newlines inside a URL, so each of those is
 * another site and must come back as /profile.
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

section('Same-site paths pass through');
foreach (array('/profile', '/drive?folder=3', '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=3&target_level=private',
		'/x?y=%2F%2Fevil.com') as $ok) {
	check(SessionControl::same_site_return($ok) === $ok, 'kept: ' . $ok);
}

section('Anything that can reach another site becomes /profile');
foreach (array('' => 'empty', 'profile' => 'no leading slash', 'https://evil.com' => 'absolute', '//evil.com' => 'protocol-relative',
		"/\\evil.com" => 'slash-backslash', "/\t/evil.com" => 'a tab', "/\n/evil.com" => 'a newline', "/\r/evil.com" => 'a carriage return',
		"/a b" => 'a space', "/p\\q" => 'a backslash later on', "/x\x7f" => 'DEL') as $bad => $why) {
	check(SessionControl::same_site_return($bad) === '/profile', 'refused: ' . $why);
	check(!SessionControl::is_safe_return($bad), 'is_safe_return refuses it too (the sign-in return): ' . $why);
}
check(SessionControl::is_safe_return('/profile?a=1') && !SessionControl::is_safe_return('/login?x=1'),
	'is_safe_return keeps a local path and refuses /login');
check(strpos((string)SessionControl::stepup_redirect("/\t/evil.com")->redirect, rawurlencode('/profile')) !== false,
	'stepup_redirect sends a bad return to /profile too');

section('The stored return is a path on this site or nothing');
// A page is served at more than one spelling of its address, and the stored
// return is the address as it was typed: //other.site/../admin/admin_users is
// this site's page and another site's address.
$session = SessionControl::get_instance();
$kept_uri = $_SERVER['REQUEST_URI'] ?? null;
$kept_return = $_SESSION['returnurl'] ?? null;
$session->set_return('/admin/admin_users?page=2');
check($session->get_return() === '/admin/admin_users?page=2', 'a local path is stored and read back');
foreach (array('//evil.example/../admin/admin_users' => 'two leading slashes', "/\\evil.example/x" => 'slash-backslash',
		'https://evil.example/' => 'absolute') as $bad => $why) {
	$_SERVER['REQUEST_URI'] = $bad;
	$session->set_return();
	// A backslash in the request address is stored encoded, which a browser
	// reads as a plain character: no longer another site's address.
	$stored = $session->get_return();
	check($stored === false || ($stored[1] !== '/' && strpos($stored, '\\') === false),
		'the request address is not stored as another site\'s: ' . $why, json_encode($stored));
	$session->set_return('/profile');
	$session->set_return($bad);
	check($session->get_return() === false, 'nor is it when handed in: ' . $why, json_encode($session->get_return()));
	$_SESSION['returnurl'] = $bad;
	check($session->get_return() === false, 'and one already in a session is not read back: ' . $why);
}
$_SERVER['REQUEST_URI'] = '/admin/admin_users?searchterm=a\\b';
$session->set_return();
check($session->get_return() === '/admin/admin_users?searchterm=a%5Cb',
	'a backslash a browser left in the query string is encoded, and the page still has a way back', json_encode($session->get_return()));
if ($kept_uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $kept_uri; }
$_SESSION['returnurl'] = $kept_return;

section('The other places an address comes from: a tracker\'s link, and the security page\'s return');
$stays = array('/profile', '/profile/mailbox/settings?tab=a:b#your-model');
$leaves = array('', 'profile', 'https://evil.com', '//evil.com', "/\\evil.com", "/\t/evil.com", "/\n/evil.com", "/\r/evil.com", '/a b', "/\\/evil.com");
foreach ($stays as $path) { check(Tracking::same_site($path) === $path, 'a tracker\'s link is kept: ' . $path); }
foreach ($leaves as $url) { check(Tracking::same_site($url) === '', 'a tracker\'s link is dropped: ' . json_encode($url)); }

// The page's own script, run by node: the address bar holds ?return=, and what it assigns is where the browser goes.
$driver = tempnam(sys_get_temp_dir(), 'ssr');
file_put_contents($driver, <<<'JS'
const fs = require('fs'), vm = require('vm');
const [, , base, page, list] = process.argv;
const rule = fs.readFileSync(base, 'utf8').match(/^function joinerySameSitePath\(to\) \{[\s\S]*?^\}/m)[0];
const out = [];
for (const to of JSON.parse(list)) {
	const location = { href: 'https://site.test/profile/security', origin: 'https://site.test', search: '?return=' + encodeURIComponent(to), went: null,
		assign(u) { this.went = u; } };
	const box = { location, URL, URLSearchParams, console, setTimeout, document: { addEventListener() {}, getElementById: () => null, querySelectorAll: () => [] } };
	box.window = box;
	vm.createContext(box);
	vm.runInContext(rule + fs.readFileSync(page, 'utf8'), box);
	out.push([box.jyMaybeReturn(), location.went]);
}
console.log(JSON.stringify(out));
JS);
harness_defer(function () use ($driver) { @unlink($driver); });
$ran = (string)shell_exec('node ' . escapeshellarg($driver) . ' ' . escapeshellarg(PathHelper::getIncludePath('assets/js/base.js')) . ' '
	. escapeshellarg(PathHelper::getIncludePath('assets/js/profile-security.js')) . ' ' . escapeshellarg(json_encode(array_merge($stays, $leaves))) . ' 2>&1');
$went = json_decode($ran, true);
check(is_array($went) && count($went) === count($stays) + count($leaves), 'the security page\'s script ran', substr($ran, 0, 300));
foreach (array_merge($stays, $leaves) as $n => $to) {
	$want = $n < count($stays) ? array(true, $to) : array(false, null);
	check(($went[$n] ?? null) === $want, 'the security page ' . ($want[0] ? 'goes back to ' : 'stays where it is for ') . json_encode($to), json_encode($went[$n] ?? null));
}

section('Every page that takes a return address asks the one test');
// A hand-rolled check is how a tab got through: these files are the ones that
// take a return or redirect address from a request, and each must ask
// SessionControl (is_local_path, is_safe_return or same_site_return).
foreach (array('logic/test_mode_logic.php', 'logic/oauth_callback_logic.php', 'adm/logic/admin_oauth_providers_logic.php',
		'includes/AdminPage.php', 'includes/ErrorClasses.php', 'includes/ApiAuthEndpoint.php',
		'plugins/joinery_pages/data/ab_tests_class.php') as $rel) {
	$src = (string)file_get_contents(PathHelper::getIncludePath($rel));
	check(strpos($src, 'SessionControl::is_local_path(') !== false, $rel . ' asks SessionControl::is_local_path()');
	check(!preg_match('/\[1\]\s*(!==|===|!=|==)\s*[\'"]\/[\'"]/', $src), $rel . ' has no second-character test of its own');
}
$hand_rolled = array();
foreach (array('logic', 'adm', 'views', 'includes', 'data', 'ajax', 'api', 'plugins') as $dir) {
	$walk = tree_walk(PathHelper::getIncludePath($dir));
	foreach ($walk as $file) {
		$path = $file->getPathname();
		if ($file->getExtension() !== 'php' || strpos($path, '/tests/') !== false || strpos($path, '/vendor/') !== false) { continue; }
		if (preg_match('/\$\w+\[1\]\s*(!==|===|!=|==)\s*[\'"]\/[\'"]/', (string)file_get_contents($path))
				|| strpos((string)file_get_contents($path), "'~^/(?![/\\\\\\\\])~'") !== false) {
			$hand_rolled[] = substr($path, strlen(rtrim(PathHelper::getIncludePath(''), '/')) + 1);
		}
	}
}
// The opposite walk: a redirect fed straight from the address as typed, or
// from the referring page, with no is_local_path() in the same statement or
// the three lines before it.
$raw_redirects = array();
foreach (array('logic', 'adm', 'views', 'includes', 'data', 'ajax', 'api', 'plugins') as $dir) {
	$walk = tree_walk(PathHelper::getIncludePath($dir));
	foreach ($walk as $file) {
		$path = $file->getPathname();
		if ($file->getExtension() !== 'php' || strpos($path, '/tests/') !== false || strpos($path, '/vendor/') !== false) { continue; }
		$lines = file($path);
		foreach ($lines as $n => $line) {
			if (!preg_match('/(::redirect\(|Location:)[^;]*\$_SERVER\[[\'"](REQUEST_URI|HTTP_REFERER)/', $line)) { continue; }
			// Handed to the step-up page as its return, which checks it (same_site_return), or anchored to this site's host.
			if (strpos($line, '/profile/verify-stepup?return=') !== false || strpos($line, "\$_SERVER['HTTP_HOST']") !== false) { continue; }
			if (strpos(implode('', array_slice($lines, max(0, $n - 3), 4)), 'is_local_path(') !== false) { continue; }
			$raw_redirects[] = substr($path, strlen(rtrim(PathHelper::getIncludePath(''), '/')) + 1) . ':' . ($n + 1);
		}
	}
}
check($raw_redirects === array(), 'no redirect is fed from the address as typed without the test', implode(', ', $raw_redirects));
sort($hand_rolled);
// The helper itself, and PageOutline, which reads an HTML closing tag.
check($hand_rolled === array('includes/PageOutline.php', 'includes/SessionControl.php'),
	'no other file tests an address by its second character', implode(', ', $hand_rolled));

harness_finish();
?>
