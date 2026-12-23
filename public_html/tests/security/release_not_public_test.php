<?php
/** @joinery-test
 * name: release_not_public
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/**.php]
 */
/**
 * A site does not tell visitors which release it runs.
 *
 * Someone looking for sites with a known fault would only have to read it. A
 * management node learns the release from the site's agent, so no page names
 * it. /utils/latest_release does, in X-Joinery-Version: it hands out the
 * release, and a machine whose agent never joined reads there which one it is.
 * Every answer that came through PHP says X-Joinery, with no number. The admin
 * theme's footer shows the release to an administrator and to nobody else,
 * since a site may use that theme for its public pages.
 *
 * Run: php tests/run.php safe --filter=release_not_public
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/http.php');
harness_boot();

$base = rtrim(PathHelper::getBasePath(), '/');

section('One file sends the release in a header');
$skip = array('/specs/', '/vendor/', '/node_modules/', '/tests/', '/.git/');
$senders = array();
$files = 0;
$tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
	RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
foreach ($tree as $f) {
	$path = substr($f->getPathname(), strlen($base));
	if (substr($path, -4) !== '.php') { continue; }
	foreach ($skip as $s) { if (strpos($path, $s) !== false) { continue 2; } }
	$files++;
	if (preg_match('/\bheader\s*\(\s*[\'"]X-Joinery-Version/i', (string)@file_get_contents($f->getPathname()))) { $senders[] = $path; }
}
check($files > 500, 'the tree was read', $files . ' files');
check($senders === array('/utils/latest_release.php'), 'only the download address sends X-Joinery-Version', implode(', ', $senders));

section('The live site\'s answers');
$release = trim((string)@file_get_contents($base . '/VERSION'));
check(preg_match('/^\d+\.\d+\.\d+$/', $release) === 1, 'this site has a release to look for', $release);
foreach (array('/' => 'the front page', '/login' => 'the sign-in page', '/no-such-page-' . bin2hex(random_bytes(4)) => 'a page that is not there') as $path => $what) {
	$r = harness_request('GET', $path, array('accept' => 'text/html'));
	check($r['status'] > 0 && $r['status'] < 500, "{$what} answers ({$r['status']})");
	$sent = implode("\n", (array)$r['headers']);
	check(preg_match('/^X-Joinery:/mi', $sent) === 1, '  it says it is a Joinery site');
	check($sent !== '' && stripos($sent, 'X-Joinery-Version') === false && strpos($sent, $release) === false, '  no header names the release');
	check(strpos((string)$r['body'], $release) === false, '  nor does the page');
}

section('The admin theme\'s footer');
if (session_id() === '') { @session_start(); }
$footer = function ($user_id, $permission) {
	$kept = $_SESSION ?? array();
	$_SESSION['usr_user_id'] = $user_id;
	$_SESSION['permission'] = $permission;
	$_SESSION['loggedin'] = $user_id ? 1 : 0;
	ob_start();
	(new PublicPageJoinerySystem())->public_footer();
	$html = (string)ob_get_clean();
	$_SESSION = $kept;
	return $html;
};
$shown = 'v' . $release;
foreach (array(array(null, 0, 'a visitor'), array(1, 0, 'a member')) as $who) {
	$html = $footer($who[0], $who[1]);
	check(strpos($html, '/license') !== false && strpos($html, $release) === false, "{$who[2]} sees the footer without the release");
}
check(strpos($footer(1, 5), $shown) !== false, 'an administrator sees it');

harness_finish();
