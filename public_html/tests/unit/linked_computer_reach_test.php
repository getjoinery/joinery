<?php
/** @joinery-test
 * name: linked_computer_reach
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [sync/jd-core/src/*, sync/jd-proto/src/*, sync/jd-daemon/src/*]
 */
/**
 * How far a linked computer's key reaches (ApiKey::REACH_DRIVE).
 *
 *  - ApiKey::DRIVE_ACTIONS is exactly what the Drive app calls, read from its
 *    source (sync/): an action missing here would be refused on every linked
 *    computer, one too many would be a door nobody needs
 *  - reaches(): those actions, its uploads, who am I and sign out, and no other
 *    request, however it is spelled; a reach nobody knows opens nothing; a key
 *    with none reaches everything
 *  - only a session key with no reach becomes a website session
 *  - the key with full reach is made where a person signs in, and nowhere else
 *
 * Run: php tests/run.php safe --filter=linked_computer_reach
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

$root = dirname(__DIR__, 2);

section('The list is what the Drive app calls');
$sync = dirname($root) . '/sync';
if (!is_dir($sync . '/jd-core/src')) {
	harness_skip('the Drive app\'s calls', 'its source is not on this site');
} else {
	$called = array();
	$files = 0;
	foreach (array('jd-core/src', 'jd-proto/src', 'jd-daemon/src') as $dir) {
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sync . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
			// src/bin holds programs run by hand, which sign in by password.
			if ($f->getExtension() !== 'rs' || strpos($f->getPathname(), '/src/bin/') !== false) continue;
			$files++;
			$text = preg_replace('~^\s*//.*$~m', '', (string)file_get_contents($f->getPathname()));
			// .action("name", on one line or the next; "action/name" as a path; and a
			// name kept in a variable: any quoted word that is an action of ours.
			preg_match_all('~\.action(?:_\w+)?\(\s*"([a-z0-9_/]+)"~', $text, $a);
			preg_match_all('~"(?:/api/v1/)?action/([a-z0-9_/]+)"~', $text, $b);
			preg_match_all('~"((?:drive|vault|device)_[a-z0-9_]+)"~', $text, $c);
			$named = array_filter($c[1], fn($n) => is_file($root . '/logic/' . $n . '_logic.php')
				&& strpos((string)file_get_contents($root . '/logic/' . $n . '_logic.php'), 'function ' . $n . '_logic_descriptor') !== false);
			foreach (array_merge($a[1], $b[1], $named) as $name) $called[$name] = true;
		}
	}
	$called = array_keys($called);
	sort($called);
	$list = ApiKey::DRIVE_ACTIONS;
	sort($list);
	check($files > 20 && count($called) > 5, 'the source was read', $files . ' files, ' . count($called) . ' actions');
	check(array_diff($called, $list) === array(), 'every action it calls is in ApiKey::DRIVE_ACTIONS', implode(', ', array_diff($called, $list)));
	check(array_diff($list, $called) === array(), 'and nothing else is', implode(', ', array_diff($list, $called)));
}
foreach (ApiKey::DRIVE_ACTIONS as $name) {
	if (!is_file($root . '/logic/' . $name . '_logic.php')) check(false, $name . ' is an action of this site');
}

section('What the key reaches');
$key = function (?string $reach, string $type = ApiKey::TYPE_SESSION): ApiKey {
	$k = new ApiKey(NULL);
	$k->set('apk_type', $type);
	$k->set('apk_reach', $reach);
	return $k;
};
$asks = fn(ApiKey $k, string $path): bool => $k->reaches(explode('/', 'api/v1/' . $path));
$drive = $key(ApiKey::REACH_DRIVE);
$yes = array('auth/session', 'auth/logout', 'drive_upload/' . str_repeat('a', 64), 'Auth/session');
foreach (ApiKey::DRIVE_ACTIONS as $name) $yes[] = 'action/' . $name;
$refused = array_filter($yes, fn($p) => !$asks($drive, $p));
check($refused === array(), 'its actions, its uploads, who am I and sign out', implode(', ', $refused));
$no = array('', 'auth', 'auth/web_session', 'auth/login', 'User/1', 'Users', 'Messages', 'app/navigation', 'form/devices_link', 'form/drive_list',
	'management/health', 'actions', 'action', 'action/', 'action/device_key_enroll', 'action/drive_device_link_approve', 'action/drive_devices',
	'action/drive_share', 'action/drive_restore', 'action/account_edit', 'action/vault_client_status', 'action/mailbox/drive_list',
	'action/drive_list/drive_list', 'action/Drive_List', 'action/drive%5Flist', 'action/drive_list ', 'action//drive_list', 'drive_list', 'rollout/status');
$let_in = array_filter($no, fn($p) => $asks($drive, $p));
check($let_in === array(), 'and nothing else', implode(', ', $let_in));
check($drive->reaches_vault('drive') && !$drive->reaches_vault('mail') && !$drive->reaches_vault('root') && !$drive->reaches_vault(''),
	'of the vaults, Drive\'s alone');

$odd = $key('calendar');
check(array_filter($yes, fn($p) => $asks($odd, $p)) === array() && !$odd->reaches_vault('drive') && !$odd->opens_web_session(),
	'a reach nobody knows opens nothing');
foreach (array('a phone\'s key' => $key(null), 'a machine key' => $key(null, ApiKey::TYPE_MACHINE), 'an empty reach' => $key('')) as $who => $k) {
	check(array_filter(array_merge($yes, $no), fn($p) => !$asks($k, $p)) === array(), $who . ' is not held here');
}

section('Which key becomes a website session');
check($key(null)->opens_web_session(), 'a phone app\'s does');
check(!$drive->opens_web_session(), 'a linked computer\'s does not');
check(!$key(null, ApiKey::TYPE_MACHINE)->opens_web_session() && !$key(null, ApiKey::TYPE_APP_PASSWORD)->opens_web_session(), 'nor a machine key, nor an app password');

section('Who makes a key with full reach');
$makers = array();
foreach (array('adm', 'ajax', 'api', 'data', 'includes', 'logic', 'plugins', 'utils', 'views') as $dir) {
	$walk = tree_walk($root . '/' . $dir, RecursiveIteratorIterator::LEAVES_ONLY, function ($f) {
		return $f->isDir() ? !in_array($f->getFilename(), array('tests', 'node_modules', 'vendor', 'assets'), true) : $f->getExtension() === 'php';
	});
	foreach ($walk as $file) {
		$n = preg_match_all('/ApiKey::CreateSessionKey\(\s*\$/', (string)file_get_contents($file->getPathname()));
		if ($n) $makers[substr($file->getPathname(), strlen($root) + 1)] = $n;
	}
}
check($makers === array('includes/ApiAuth.php' => 2), 'the password and the passkey sign-in of an app; a computer linked by a code gets CreateDriveKey()', json_encode($makers));

harness_finish();
