<?php
/** @joinery-test
 * name: local_ai_app_download
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [utils/local_ai_app.php, includes/LocalAiAppPublisher.php]
 */
/**
 * The Joinery Local AI download address (utils/local_ai_app.php), over HTTP
 * against this site: a bad name is refused; an installer this site serves is
 * served by the name asked; one it does not serve is asked for upstream by the
 * same name, with a hop count, and the chain stops at MAX_HOPS. A stand-in
 * file in static_files/local_ai/ plays a served installer.
 *
 * An installed app asks what the newest installer is (?proof=) and is told only
 * where the release's signed listing covers it.
 *
 * @version 1.2 - ?proof=
 * @version 1.1 - a Windows installer name
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/http.php');
harness_boot();

$get = function ($query) {
	return harness_request('GET', '/utils/local_ai_app' . $query, array('follow' => false));
};
$dir = PathHelper::getSiteRoot() . '/' . LocalAiAppPublisher::STATIC_SUBDIR;
$here = 'JoineryLocalAI-0.0.1-alpha.' . getmypid() . '-macos-arm64.pkg';
$elsewhere = 'JoineryLocalAI-0.0.2-alpha.' . getmypid() . '-macos-arm64.pkg';
$here_win = 'JoineryLocalAI-0.0.1-alpha.' . getmypid() . '-windows-x64-setup.exe';
$made_dir = !is_dir($dir) && @mkdir($dir, 0775, true);
file_put_contents($dir . '/' . $here, 'stand-in');
file_put_contents($dir . '/' . $here_win, 'stand-in');
harness_defer(function () use ($dir, $here, $here_win, $made_dir) {
	@unlink($dir . '/' . $here);
	@unlink($dir . '/' . $here_win);
	if ($made_dir) @rmdir($dir);
});

section('Names');
$r = $get('?file=' . rawurlencode('../../config/Globalvars_site.php'));
check($r['status'] === 400, 'a name that is not an installer is refused', (string)$r['status']);

section('What an installed app asks');
$r = $get('?proof=linux');
check($r['status'] === 400, 'a kind of computer there is no app for is refused', (string)$r['status']);
$r = $get('?proof[]=macos');
check($r['status'] === 400, 'and so is a list', (string)$r['status']);
foreach (array('macos', 'windows') as $platform) {
	$r = $get('?proof=' . $platform);
	$proof = LocalAiAppPublisher::proof(PathHelper::getSiteRoot(), $platform);
	$said = json_decode($r['body'], true);
	check($proof === null ? $r['status'] === 404 && isset($said['error']) : $r['status'] === 200 && $said === $proof,
		"$platform: told what this site can show for its installer, or that it cannot", $r['status'] . ' ' . substr($r['body'], 0, 120));
}

section('An installer this site serves');
$r = $get('?file=' . rawurlencode($here));
check($r['status'] === 302 && $r['redirect_url'] !== '' && substr($r['redirect_url'], -strlen('/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $here)) === '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $here,
	'is served by the name asked', $r['redirect_url']);

$r = $get('?file=' . rawurlencode($here_win));
check($r['status'] === 302 && substr($r['redirect_url'], -strlen('/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $here_win)) === '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $here_win,
	'a Windows installer is served by the name asked', $r['status'] . ' ' . $r['redirect_url']);
$r = $get('?file=' . rawurlencode('JoineryLocalAI-0.0.1-windows-arm64-setup.exe'));
check($r['status'] === 400, 'a Windows name outside the pattern is refused', (string)$r['status']);

section('An installer this site does not serve');
$source = rtrim((string)Globalvars::get_instance()->get_setting('upgrade_source'), '/');
$r = $get('?file=' . rawurlencode($elsewhere));
if ($source !== '' && !MarketplaceClient::is_root()) {
	check($r['status'] === 302 && strpos($r['redirect_url'], $source . '/utils/local_ai_app?') === 0
		&& strpos($r['redirect_url'], 'file=' . rawurlencode($elsewhere)) !== false && strpos($r['redirect_url'], 'hop=1') !== false,
		'is asked for upstream by the same name, hop 1', $r['redirect_url']);
} else {
	check($r['status'] !== 302 || strpos($r['redirect_url'], '/utils/local_ai_app') === false, 'the origin does not forward', $r['redirect_url']);
}
$r = $get('?file=' . rawurlencode($elsewhere) . '&hop=' . LocalAiAppPublisher::MAX_HOPS);
check(!($r['status'] === 302 && strpos($r['redirect_url'], '/utils/local_ai_app') !== false),
	'after MAX_HOPS forwards it stops looking upstream', $r['status'] . ' ' . $r['redirect_url']);

harness_finish();
