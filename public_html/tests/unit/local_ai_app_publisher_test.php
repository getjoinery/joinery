<?php
/** @joinery-test
 * name: local_ai_app_publisher
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/LocalAiAppPublisher.php, sync/jla/src/update.rs, maintenance_scripts/install_tools/release_keys/**]
 */
/**
 * The Joinery Local AI installer beside the release (LocalAiAppPublisher):
 * a publish checks the .pkg the tree's local_ai_app.json names is served from
 * static_files/local_ai/ with its SHA-256 and refuses when it is not; a republishing site fetches it from
 * upstream and keeps it only when the SHA-256 matches. A small stand-in file
 * plays the .pkg.
 *
 * An installed app is told what the newest installer is with the release's
 * signed listing, and only where that listing covers the pin and the installer
 * is served (proof()).
 *
 * @version 1.4 - proof()
 * @version 1.3 - a pin's `engines`: copies of the programs the app downloads
 * @version 1.2 - a pin's `from`: the publishing site fetches what it does not have
 * @version 1.1 - a Windows pin file beside the Mac's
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

section('What an installed app is told');
$keys = sodium_crypto_sign_keypair();
$told = $work . '/told';
$listed = function (array $files) use ($told, $keys) {
	$list = '';
	foreach ($files as $path => $sha) $list .= $sha . '  ' . $path . "\n";
	$plugin = $told . '/public_html/plugins/joinery_ai/';
	file_put_contents($plugin . 'RELEASE_MANIFEST', $list);
	file_put_contents($plugin . 'RELEASE_MANIFEST.sig', base64_encode(sodium_crypto_sign_detached($list, sodium_crypto_sign_secretkey($keys))) . "\n");
	return $list;
};
@mkdir($told . '/public_html/plugins/joinery_ai', 0755, true);
@mkdir($told . '/' . LocalAiAppPublisher::STATIC_SUBDIR, 0755, true);
foreach (array('macos' => 'macos-arm64.pkg', 'windows' => 'windows-x64-setup.exe') as $platform => $ending) {
	$file = 'JoineryLocalAI-0.1.0-' . $ending;
	$pin_file = LocalAiAppPublisher::PIN_FILES[$platform];
	$text = json_encode(array('version' => '0.1.0', 'file' => $file, 'size' => 9, 'sha256' => str_repeat('a', 64)), JSON_PRETTY_PRINT) . "\n";
	file_put_contents($told . '/' . $pin_file, $text);
	check(LocalAiAppPublisher::proof($told, $platform) === null, "$platform: nothing where the tree carries no signed listing of it");
	$list = $listed(array('public_html/plugins/joinery_ai/x.php' => str_repeat('b', 64), $pin_file => hash('sha256', $text)));
	check(LocalAiAppPublisher::proof($told, $platform) === null, "$platform: nor while the installer is not served here");
	file_put_contents($told . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $file, 'x');
	$proof = LocalAiAppPublisher::proof($told, $platform);
	check($proof !== null && $proof['list'] === $list && $proof['pin'] === $text
		&& sodium_crypto_sign_verify_detached(hex2bin($proof['signature']), $proof['list'], sodium_crypto_sign_publickey($keys)),
		"$platform: the listing, a signature that holds for it, and the pin byte for byte");
	file_put_contents($told . '/' . $pin_file, $text . ' ');
	check(LocalAiAppPublisher::proof($told, $platform) === null, "$platform: nothing once the pin file was changed");
}
check(LocalAiAppPublisher::proof($told, 'linux') === null, 'nor for a computer there is no app for');
$repo = dirname(rtrim(PathHelper::getBasePath(), '/'));
if (is_file($repo . '/sync/jla/src/update.rs')) {
	preg_match('/RELEASE_KEYS: &\[\[u8; 32\]\] = &\[(.*?)\];\n/s', (string)file_get_contents($repo . '/sync/jla/src/update.rs'), $m);
	preg_match_all('/0x([0-9a-f]{2})/', $m[1] ?? '', $hex);
	$carried = array_map(function ($key) { return base64_encode((string)hex2bin(implode('', $key))); }, array_chunk($hex[1], 32));
	$signs = array();
	foreach (glob($repo . '/maintenance_scripts/install_tools/release_keys/release/*.pub') as $f) {
		if (preg_match('#^[A-Za-z0-9+/]{43}=$#m', (string)file_get_contents($f), $m)) $signs[] = $m[0];
	}
	sort($carried);
	sort($signs);
	check($signs && $carried === $signs, 'the app carries the keys releases are signed with (RELEASE_KEYS in sync/jla/src/update.rs)', json_encode(array($carried, $signs)));
}

section('A named installer that is nowhere refuses the publish');
$pin($name, hash('sha256', $bytes));
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && strpos($r['message'], 'Copy the installer') !== false,
	'failed, saying where to put it', $r['message']);

section('A different file under that name is refused');
file_put_contents($served, 'something else');
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && strpos($r['message'], 'SHA-256 differs') !== false, 'failed, saying it is not the named file', $r['message']);

section('The right file is accepted');
file_put_contents($served, $bytes);
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_SKIPPED && file_get_contents($served) === $bytes, 'served and left alone', $r['message']);

section('A publishing site fetches what it does not have from the pin\'s address');
$from = 'https://builds.example/a/' . $name;
$pin_from = function ($address) use ($site, $name, $bytes) {
	file_put_contents($site . '/' . LocalAiAppPublisher::PIN_FILE, json_encode(array(
		'version' => '0.1.0', 'file' => $name, 'size' => 100, 'sha256' => hash('sha256', $bytes), 'signed' => false, 'from' => $address)));
};
$asked_from = array();
$gives = function ($what) use (&$asked_from) {
	return array('fetcher' => function ($url, $dest) use (&$asked_from, $what) { $asked_from[] = $url; file_put_contents($dest, $what); });
};
$pin_from($from);
$r = LocalAiAppPublisher::publish($site, null, $gives('other bytes'));
check($r['status'] === LocalAiAppPublisher::STATUS_SKIPPED && !$asked_from, 'one already served is not fetched', $r['message']);
unlink($served);
$r = LocalAiAppPublisher::publish($site, null, $gives('other bytes'));
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && !is_file($served) && count(glob(dirname($served) . '/{,.}*.new', GLOB_BRACE)) === 0,
	'other bytes refuse the publish and leave nothing behind', $r['message']);
$r = LocalAiAppPublisher::publish($site, null, array('fetcher' => function () { throw new Exception('no answer'); }));
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && !is_file($served), 'an address that does not answer refuses it', $r['message']);
$r = LocalAiAppPublisher::publish($site, null, $gives($bytes));
check($r['status'] === LocalAiAppPublisher::STATUS_FETCHED && @file_get_contents($served) === $bytes && end($asked_from) === $from,
	'the named installer is fetched from that address and served', $r['message']);
// A wrong file already under the name is replaced, and only by the right one.
file_put_contents($served, 'something else');
foreach (array('other bytes' => $gives('other bytes'), 'no answer' => array('fetcher' => function () { throw new Exception('no answer'); })) as $case => $with) {
	$r = LocalAiAppPublisher::publish($site, null, $with);
	check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && file_get_contents($served) === 'something else',
		"a wrong file already there, $case: refused and left as it was", $r['message']);
}
$r = LocalAiAppPublisher::publish($site, null, $gives($bytes));
check($r['status'] === LocalAiAppPublisher::STATUS_FETCHED && file_get_contents($served) === $bytes
	&& count(glob(dirname($served) . '/{,.}*.new', GLOB_BRACE)) === 0, 'a wrong file already there is replaced by the named one', $r['message']);
foreach (array("https://builds.example/a/x.pkg\n", 'http://builds.example/a/x.pkg', 'file:///etc/passwd', 'https://', '') as $address) {
	$pin_from($address);
	$bad_from[$address] = LocalAiAppPublisher::readPin($site . '/' . LocalAiAppPublisher::PIN_FILE);
}
check(!array_filter($bad_from), 'an address that is not https is not a pin', json_encode($bad_from));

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

section('Copies of the programs the app downloads are served beside the installer');
$engine = array('version' => '1.2.3', 'file' => 'ollama-darwin-1.2.3.tgz', 'size' => 100, 'sha256' => hash('sha256', 'an ollama'), 'from' => 'https://github.example/ollama-darwin.tgz');
$pin_engines = function ($at, $engines) use ($name, $bytes) {
	file_put_contents($at . '/' . LocalAiAppPublisher::PIN_FILE, json_encode(array('version' => '0.1.0', 'file' => $name, 'size' => 100, 'sha256' => hash('sha256', $bytes), 'engines' => $engines)));
};
$copy = $site . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $engine['file'];
$pin_engines($site, array($engine));
$r = LocalAiAppPublisher::publish($site, null, $gives('another ollama'));
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && !is_file($copy) && strpos($r['message'], $name . ' already served') !== false,
	'a copy that is not the named file refuses the publish, though the installer is there', $r['message']);
$r = LocalAiAppPublisher::publish($site, null, $gives('an ollama'));
check($r['status'] === LocalAiAppPublisher::STATUS_FETCHED && @file_get_contents($copy) === 'an ollama' && end($asked_from) === $engine['from'] && $r['files'] === array($name, $engine['file']),
	'the named one is fetched from its publisher', $r['message']);
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_SKIPPED, 'and then left alone', $r['message']);
$pin_engines($down, array($engine));
$r = LocalAiAppPublisher::publish($down, null, array('republish' => true, 'upstream' => 'https://up.example') + $gives('an ollama'));
check($r['status'] === LocalAiAppPublisher::STATUS_FETCHED && end($asked_from) === 'https://up.example/static_files/local_ai/' . $engine['file'],
	'a republishing site takes it from its upstream', $r['message'] . ' ' . end($asked_from));
$not_whole = array();
foreach (array(array('file' => '../ollama-1.tgz'), array('file' => "ollama-1.tgz\n"), array('file' => 'python-3.tgz'), array('from' => ''), array('from' => 'http://github.example/x'), array('sha256' => 'x'), array('size' => 0)) as $change) {
	$pin_engines($site, array($change + $engine));
	$not_whole[] = LocalAiAppPublisher::readPin($site . '/' . LocalAiAppPublisher::PIN_FILE);
}
$pin_engines($site, 'x');
$not_whole[] = LocalAiAppPublisher::readPin($site . '/' . LocalAiAppPublisher::PIN_FILE);
check(!array_filter($not_whole), 'one with another name, no https address, no SHA-256 or no size makes the pin not whole', json_encode($not_whole));

section('A Windows pin is checked beside the Mac\'s');
$wname = 'JoineryLocalAI-0.2.0-windows-x64-setup.exe';
$wbytes = 'stand-in setup ' . microtime(true);
$wpin_path = $site . '/' . LocalAiAppPublisher::PIN_FILE_WINDOWS;
file_put_contents($wpin_path, json_encode(array('version' => '0.2.0', 'file' => $wname, 'size' => 100, 'sha256' => hash('sha256', $wbytes), 'signed' => false)));
$pin($name, hash('sha256', $bytes));
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED && strpos($r['message'], $wname) !== false && strpos($r['message'], $name . ' already served') !== false,
	'the Mac installer served but the Windows one not: refused, naming it', $r['message']);
file_put_contents($site . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . $wname, $wbytes);
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_SKIPPED && $r['files'] === array($name, $wname), 'both served: accepted', $r['message']);
unlink($site . '/' . LocalAiAppPublisher::PIN_FILE);
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_SKIPPED && $r['files'] === array($wname), 'a Windows pin alone is checked too', $r['message']);
file_put_contents($wpin_path, json_encode(array('version' => '0.2.0', 'file' => 'JoineryLocalAI-0.2.0-windows-arm64-setup.exe', 'size' => 100, 'sha256' => hash('sha256', $wbytes))));
$r = LocalAiAppPublisher::publish($site, null, $opts);
check($r['status'] === LocalAiAppPublisher::STATUS_FAILED, 'a Windows name outside the pattern is not a pin', $r['message']);
unlink($wpin_path);
check(preg_match(LocalAiAppPublisher::INSTALLER_PATTERN, 'JoineryLocalAI-1.2.3-pre.4-windows-x64-setup.exe') === 1
	&& preg_match(LocalAiAppPublisher::INSTALLER_PATTERN, 'JoineryLocalAI-1.2.3-macos-arm64.pkg') === 1
	&& !preg_match(LocalAiAppPublisher::INSTALLER_PATTERN, 'JoineryLocalAI-1.2.3-windows-x64-setup.exe.bat')
	&& LocalAiAppPublisher::platformOf($wname) === 'windows' && LocalAiAppPublisher::platformOf($name) === 'macos',
	'the installer pattern takes both platforms\' names, and tells them apart');

section('The publish and the download address use it');
$src = (string)file_get_contents(PathHelper::getBasePath() . 'plugins/server_manager/includes/publish_upgrade.php');
check(strpos($src, 'LocalAiAppPublisher::publish($full_site_dir') !== false && strpos($src, 'LocalAiAppPublisher::STATUS_FAILED') !== false,
	'publish_upgrade.php runs it and refuses on failure');
$dl = (string)file_get_contents(PathHelper::getBasePath() . 'utils/local_ai_app.php');
check(strpos($dl, 'LocalAiAppPublisher::INSTALLER_PATTERN') !== false && strpos($dl, 'is_root()') !== false,
	'utils/local_ai_app.php checks the name and stops chaining at the root');
$real = PathHelper::getBasePath() . 'plugins/joinery_ai/local_ai_app.json';
check(!file_exists($real) || LocalAiAppPublisher::readPin($real) !== null, 'the committed local_ai_app.json, if any, is whole');
$core = file_exists($real) ? LocalAiAppPublisher::readPin($real) : null;
// The app's source is in the project, not on a site; it runs ahead of the pin until its installer is built.
$app = PathHelper::getSiteRoot() . '/sync/jla/';
if ($core !== null && preg_match('/^version = "([^"]+)"/m', (string)@file_get_contents($app . 'Cargo.toml'), $m) && $m[1] === $core['version']) {
	$pins = (string)file_get_contents($app . 'src/dist.rs');
	$other = array_filter($core['engines'], function ($e) use ($pins) {
		return strpos($pins, 'sha256: "' . $e['sha256'] . '"') === false || strpos($pins, '/static_files/local_ai/' . $e['file'] . '"') === false || strpos($pins, 'url: "' . $e['from'] . '"') === false;
	});
	check($core['engines'] && !$other, 'the copies it lists are the files the app of that version asks for', json_encode($other));
}
$plugin = AiHostProfiles::installers()['macos'] ?? null;
check(($core === null && $plugin === null) || ($core !== null && $plugin !== null && $core['file'] === $plugin['file'] && $core['sha256'] === $plugin['sha256']),
	'the plugin reads the same installer core serves');
$real_w = PathHelper::getBasePath() . 'plugins/joinery_ai/local_ai_app_windows.json';
check(!file_exists($real_w) || LocalAiAppPublisher::readPin($real_w) !== null, 'the committed local_ai_app_windows.json, if any, is whole');
$core_w = file_exists($real_w) ? LocalAiAppPublisher::readPin($real_w) : null;
$plugin_w = AiHostProfiles::installers()['windows'] ?? null;
check(($core_w === null && $plugin_w === null) || ($core_w !== null && $plugin_w !== null && $core_w['file'] === $plugin_w['file'] && $core_w['sha256'] === $plugin_w['sha256']),
	'the plugin reads the same Windows installer core serves');
check(strpos((string)file_get_contents(PathHelper::getBasePath() . 'plugins/joinery_ai/includes/AiHostProfiles.php'), 'LocalAiAppPublisher') === false,
	'the plugin does not need the core class (a plugin update can arrive before core)');

harness_finish();
