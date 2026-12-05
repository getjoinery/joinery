<?php
/** @joinery-test
 * name: local_ai_app_publisher
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * The Joinery Local AI installer beside the release (LocalAiAppPublisher):
 * a publish checks the .pkg the tree's local_ai_app.json names is served from
 * static_files/local_ai/ with its SHA-256 and refuses when it is not; a republishing site fetches it from
 * upstream and keeps it only when the SHA-256 matches. A small stand-in file
 * plays the .pkg.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$work = harness_scratch_dir('local_ai_app_publisher') . '/run-' . getmypid();
harness_defer(function () use ($work) { exec('rm -rf ' . escapeshellarg($work)); });
$site = $work . '/site';
@mkdir(dirname($site . '/' . LocalAiAppPublisher::PIN_FILE), 0755, true);
@mkdir($site . '/' . LocalAiAppPublisher::STATIC_SUBDIR, 0755, true);
$name = 'JoineryLocalAI-0.1.0-macos-arm64.pkg';
$bytes = 'stand-in installer ' . microtime(true);
$pin = function ($file, $sha, $size = 100) use ($site) {
	file_put_contents($site . '/' . LocalAiAppPublisher::PIN_FILE, json_encode(array(
		'version' => '0.1.0', 'file' => $file, 'size' => $size, 'sha256' => $sha, 'signed' => false)));
};
$served = $site . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $name;
$opts = array();

section('Nothing to serve without local_ai_app.json');
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_ABSENT, 'no pin: absent', $r['message']);

section('A named installer that is nowhere refuses the publish');
$pin($name, hash('sha256', $bytes));
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && strpos($r['message'], 'Copy the .pkg') !== false,
	'failed, saying where to put it', $r['message']);

section('A different file under that name is refused');
file_put_contents($served, 'something else');
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && strpos($r['message'], 'SHA-256 differs') !== false, 'failed, saying it is not the named file', $r['message']);

section('The right file is accepted');
file_put_contents($served, $bytes);
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_SKIPPED && file_get_contents($served) === $bytes, 'served and left alone', $r['message']);

section('A pin that is not whole refuses');
file_put_contents($site . '/' . LocalAiAppPublisher::PIN_FILE, '{"file":"../../etc/passwd","sha256":"x","size":1}');
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && LocalAiAppPublisher::readPin($site . '/' . LocalAiAppPublisher::PIN_FILE) === null,
	'a name outside the pattern is not a pin', $r['message']);

section('A republishing site fetches from upstream and checks');
$down = $work . '/downstream';
@mkdir(dirname($down . '/' . LocalAiAppPublisher::PIN_FILE), 0755, true);
copy($site . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $name, $work . '/upstream.pkg');
file_put_contents($down . '/' . LocalAiAppPublisher::PIN_FILE, json_encode(array('version' => '0.1.0', 'file' => $name, 'size' => 100, 'sha256' => hash('sha256', $bytes))));
$asked = '';
$good = function ($url, $dest) use (&$asked, $work) { $asked = $url; copy($work . '/upstream.pkg', $dest); };
$bad = function ($url, $dest) { file_put_contents($dest, 'tampered'); };
$r = LocalAiAppPublisher::publish($down, null, array('republish' => true, 'upstream' => 'https://up.example', 'fetcher' => $bad));
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && !is_file($down . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $name),
	'a file with another SHA-256 is not served', $r['message']);
$r = LocalAiAppPublisher::publish($down, null, array('republish' => true, 'upstream' => 'https://up.example', 'fetcher' => $good));
check($r['status'] === LocalAiAppPublisher::STATUS_FETCHED && trim((string)@file_get_contents($down . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $name . '.sha256')) === hash('sha256', $bytes) . '  ' . $name && $asked === 'https://up.example/static_files/local_ai/' . $name
	&& file_get_contents($down . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $name) === $bytes,
	'the right one is fetched from upstream\'s static_files/local_ai and served', $r['message'] . ' ' . $asked);

section('The publish and the download address use it');
$src = (string)file_get_contents(PathHelper::getBasePath() . 'plugins/server_manager/includes/publish_upgrade.php');
check(strpos($src, 'LocalAiAppPublisher::publish($full_site_dir') !== false && strpos($src, 'LocalAiAppPublisher::STATUS_FAILED') !== false,
	'publish_upgrade.php runs it and refuses on failure');
$dl = (string)file_get_contents(PathHelper::getBasePath() . 'utils/local_ai_app.php');
check(strpos($dl, 'LocalAiAppPublisher::PKG_PATTERN') !== false && strpos($dl, 'is_root()') !== false,
	'utils/local_ai_app.php checks the name and stops chaining at the root');
$real = PathHelper::getBasePath() . 'plugins/joinery_ai/local_ai_app.json';
check(!file_exists($real) || LocalAiAppPublisher::readPin($real) !== null, 'the committed local_ai_app.json, if any, is whole');
$core = file_exists($real) ? LocalAiAppPublisher::readPin($real) : null;
$plugin = AiHostProfiles::installer();
check(($core === null && $plugin === null) || ($core !== null && $plugin !== null && $core['file'] === $plugin['file'] && $core['sha256'] === $plugin['sha256']),
	'the plugin reads the same installer core serves');
check(strpos((string)file_get_contents(PathHelper::getBasePath() . 'plugins/joinery_ai/includes/AiHostProfiles.php'), 'LocalAiAppPublisher') === false,
	'the plugin does not need the core class (a plugin update can arrive before core)');

harness_finish();
