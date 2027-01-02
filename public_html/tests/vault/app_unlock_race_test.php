<?php
/** @joinery-test
 * name: app_unlock_race
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [maintenance_scripts/install_tools/joinery_unseal/bin/*]
 */
/**
 * A phone's unlock while something else happens to the same person
 * (includes/AppUnlock.php): requests in their own processes, put in order by
 * the person's lock itself.
 *
 * An unlock takes that lock twice: to open and write the row, and again to look
 * at everything once more before the window is armed. The lock's queue is first
 * come, first served, so a test that holds it, lets the unlock queue up and then
 * the removal, puts the removal exactly between the two.
 *
 * Also: two unlocks at once, a lock that cannot be had, and an unseal daemon that
 * does not answer.
 *
 * @version 1.0
 */
if (($argv[1] ?? '') === 'worker') {
	// One request of its own: [script, worker, store, lock timeout ms, work].
	require_once(__DIR__ . '/../../includes/PathHelper.php');
	RamStore::useDirectory($argv[2]);
	// A program from the command line keeps windows of its own; these stand for
	// requests of one website, which share them.
	RamStore::$generation_override = (string)getenv('AUR_GENERATION');
	DbConnector::get_instance()->get_db_link()->exec("SET application_name = 'aur_" . getenv('AUR_NAME') . "'");
	if ((int)$argv[3] > 0) {
		DbConnector::get_instance()->get_db_link()->exec('SET lock_timeout = ' . (int)$argv[3]);
	}
	EmailSender::$capture = function () { return true; };
	if (getenv('AUR_DAEMON')) {
		VaultUnlock::useDaemonForTests(json_decode((string)getenv('AUR_DAEMON'), true));
		VaultUnlock::$daemon_retry_us = $argv[4] === 'finish' ? 400000 : 900000;
	}
	$in = json_decode((string)getenv('AUR_IN'), true);
	$out = array('ok' => true);
	try {
		switch ($argv[4]) {
			case 'open':
				$out['data'] = AppUnlock::open(new User($in['user'], TRUE), new ApiKey($in['key'], TRUE), $in['answer'], $in['hash'], $in['holder']);
				break;
			case 'finish':
				$out['data'] = AppUnlock::finish(new User($in['user'], TRUE), new ApiKey($in['key'], TRUE), $in['request'], $in['code'], $in['holder']);
				break;
			case 'forget':
				AppUnlock::forget($in['user'], $in['key']);
				break;
			case 'approver':
				VaultUnlock::holdUnlockers($in['user'], function () use ($in) { (new UserEncryptionWrapping($in['approver'], TRUE))->soft_delete(); });
				break;
			case 'hold':
				VaultUnlock::holdUnlockers($in['user'], function () use ($in) { usleep($in['ms'] * 1000); });
				break;
			case 'recovery':
				(new VaultCeremonies())->unlockWithRecoveryKek(new User($in['user'], TRUE), new UserEncryptionVault($in['vault'], TRUE),
					base64_decode($in['kek']), false);
				break;
			case 'rotate':
				(new VaultCeremonies())->rotate(new User($in['user'], TRUE), new UserEncryptionVault($in['vault'], TRUE), $in['passkey'], 'label',
					base64_decode($in['kek']), '', VaultCeremonies::codeSet($in['set']), array('recovery' => $in['twins']), false);
				break;
		}
	} catch (Throwable $e) {
		$out = array('ok' => false, 'reason' => $e->reason ?? get_class($e), 'message' => $e->getMessage());
	}
	echo "\nRESULT:" . json_encode($out) . "\n";
	exit;
}

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/app_unlock_phone.php');

if (SealedBox::pqReadyReason() !== null || !vault_ensure_session()) {
	harness_skip('this process cannot seal with post-quantum keys, or has no session');
	harness_finish();
}
harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('app_return_schemes', 'com.getjoinery.member');
app_unlock_new_address();
app_unlock_no_mail();
$db = DbConnector::get_instance()->get_db_link();

/** Start one request in a process of its own. */
$start = function (string $name, string $work, array $in, int $lock_ms = 0): array {
	$tag = $name . getmypid();
	$p = proc_open(array(PHP_BINARY, __FILE__, 'worker', RamStore::directory(), (string)$lock_ms, $work),
		array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null,
		array('AUR_IN' => json_encode($in), 'AUR_NAME' => $tag, 'AUR_GENERATION' => RamStore::generation()) + getenv());
	return array($p, $pipes, $tag);
};
/** Its answer: [ok, reason]. */
$finish = function (array $w): array {
	$out = stream_get_contents($w[1][1]);
	$err = stream_get_contents($w[1][2]);
	proc_close($w[0]);
	return preg_match('/RESULT:(.*)/', $out, $m) ? json_decode($m[1], true) : array('ok' => false, 'reason' => 'no answer', 'message' => substr($out . $err, -300));
};
/** Wait until $n of these requests stand in the lock's queue. */
$queued = function (array $workers) use ($db): bool {
	$names = array_map(function ($w) { return 'aur_' . $w[2]; }, $workers);
	$q = $db->prepare("SELECT count(*) FROM pg_stat_activity WHERE application_name IN (" . implode(',', array_fill(0, count($names), '?'))
		. ") AND wait_event_type = 'Lock' AND wait_event = 'advisory'");
	for ($i = 0; $i < 400; $i++) {
		$db->exec('SELECT pg_stat_clear_snapshot()');
		$q->execute($names);
		if ((int)$q->fetchColumn() === count($names)) {
			return true;
		}
		usleep(10000);
	}
	return false;
};
/** What a phone sends to open, worked out now. */
$answer = function (AppUnlockPhone $phone): array {
	$app = $phone->row()->app_unlock();
	return array('user' => (int)$phone->user->key, 'key' => (int)$phone->key->key, 'holder' => $phone->newSecret(),
		'answer' => SealedBox::b64url($phone->kek($app['sealed'], $app['chip_ephemeral'])), 'hash' => hash('sha256', $app['sealed']));
};
$new_phone = function (array $fx, string $name): AppUnlockPhone {
	$phone = new AppUnlockPhone($fx['user'], $name);
	$r = $phone->setUp($fx['confirm']);
	if ($r->error) {
		throw new Exception('the fixture phone was not set up: ' . $r->error);
	}
	$phone->call('app_unlock_lock');
	return $phone;
};
/** Run $first, then $second in between its two holds of the lock. Returns both answers. */
$between = function (int $uid, array $first, array $second) use ($start, $queued, $finish): array {
	$workers = array();
	VaultUnlock::holdUnlockers($uid, function () use (&$workers, $first, $second, $start, $queued, $finish) {
		$workers[0] = $start('first', ...$first);
		if (!$queued(array($workers[0]))) { throw new Exception('the first request never asked for the lock'); }
		$workers[1] = $start('second', ...$second);
		if (!$queued($workers)) { throw new Exception('the second request never asked for the lock: ' . json_encode($finish($workers[1]))); }
	});
	return array($finish($workers[0]), $finish($workers[1]));
};
$slot = function (AppUnlockPhone $phone) { return vault_store_get('vault:~apk' . $phone->key->key . ':' . $phone->user->key . ':user'); };

$fx = app_unlock_person('Race', 10);
$uid = (int)$fx['user']->key;
harness_defer(function () use ($uid) { VaultUnlock::leaveCredentialWindowForTests(); VaultUnlock::lockAll($uid); });

section('Something takes the phone away while it unlocks');
$phone = $new_phone($fx, 'Removed');
[$one, $two] = $between($uid, array('open', $answer($phone)), array('forget', array('user' => $uid, 'key' => (int)$phone->key->key)));
check(!$one['ok'] && $one['reason'] === 'set_up_again' && $two['ok'] && $slot($phone) === null && $phone->row() === null,
	'the phone is removed: no window', json_encode(array($one, $two)));

$phone = $new_phone($fx, 'Code used');
$code = array_values($fx['code_set']['codes'])[0];
[$one, $two] = $between($uid, array('open', $answer($phone)), array('recovery', array('user' => $uid, 'vault' => (int)$fx['vault']->key,
	'kek' => base64_encode(VaultUnlockerKdf::codeKekAccount($code, $fx['root_salt'])))));
check(!$one['ok'] && $one['reason'] === 'set_up_again' && $two['ok'] && $slot($phone) === null, 'a recovery code is used: no window', json_encode(array($one, $two)));

$phone = $new_phone($fx, 'New key');
$set = vault_fixture_code_set($fx['root_salt'], 10);
[$one, $two] = $between($uid, array('open', $answer($phone)), array('rotate', array('user' => $uid, 'vault' => (int)$fx['vault']->key,
	'passkey' => (int)$fx['passkey']->key, 'kek' => base64_encode($fx['kek']), 'set' => $set['post'],
	'twins' => vault_fixture_root_recovery($fx['root_salt'], $set, $fx['root_secret']))));
// A change of the key goes on after it had the lock, and ends every window last:
// the unlock may have been answered before that, and has nothing left either way.
check($two['ok'] && $slot($phone) === null && $phone->row() === null && !$phone->reads(), 'the vault\'s key is changed: no window is left', json_encode(array($one, $two)));

// The same for the step that sets a phone up.
$begin = function (AppUnlockPhone $p) use (&$fx): array {
	$request = $p->call('app_unlock_start', $p->startInput())->data['request'];
	$c = app_unlock_page('confirm', array('request' => $request) + $fx['confirm'](app_unlock_page('options', array('request' => $request))->data));
	return array('user' => (int)$p->user->key, 'key' => (int)$p->key->key, 'request' => $request, 'code' => app_unlock_code($c->data['return_url']), 'holder' => $p->newSecret());
};
$setting = new AppUnlockPhone($fx['user'], 'Being set up');
[$one, $two] = $between($uid, array('finish', $begin($setting)), array('forget', array('user' => $uid, 'key' => (int)$setting->key->key)));
check(!$one['ok'] && $one['reason'] === 'set_up_again' && $two['ok'] && $slot($setting) === null && $setting->row() === null,
	'the same while a phone is set up', json_encode(array($one, $two)));
// The other way round: what forgets every phone (a recovery code does) has the
// lock first, and the set-up it did not find yet comes after it.
$late = new AppUnlockPhone($fx['user'], 'Too late');
[$one, $two] = $between($uid, array('forget', array('user' => $uid, 'key' => null)), array('finish', $begin($late)));
check($one['ok'] && !$two['ok'] && $two['reason'] === 'expired' && $slot($late) === null && $late->row() === null,
	'every phone is forgotten just before the last step has the lock: that phone does not come in after it', json_encode(array($one, $two)));

$phone = $new_phone($fx, 'Approver');
$approver = (int)$phone->row()->get('uew_approved_by_wrapping_id');
[$one, $two] = $between($uid, array('open', $answer($phone)), array('approver', array('user' => $uid, 'approver' => $approver)));
check(!$one['ok'] && $one['reason'] === 'set_up_again' && $two['ok'] && $slot($phone) === null && $phone->row() === null,
	'the passkey that approved it goes: no window, no phone', json_encode(array($one, $two)));

section('Two at once, and one again');
$fx = app_unlock_person('Race2', 5);
$uid = (int)$fx['user']->key;
harness_defer(function () use ($uid) { VaultUnlock::lockAll($uid); });
$phone = $new_phone($fx, 'Twice');
$same = $answer($phone);
$row_id = (int)$phone->row()->key;
[$one, $two] = $between($uid, array('open', $same), array('open', $same));
$reasons = array($one['reason'] ?? 'ok', $two['reason'] ?? 'ok');
check($reasons === array('ok', 'ask_again'), 'the same answer twice: one window, the other is told to ask again', json_encode(array($one, $two)));
check($phone->reads() && (int)$phone->row()->key === $row_id, 'the phone reads, from the one row it has');
$counted = $db->prepare("SELECT count(*) FROM rql_request_logs WHERE rql_feature = 'app_unlock_open' AND rql_usr_user_id = ?");
$counted->execute(array($uid));
check((int)$counted->fetchColumn() === 0, 'and nothing is counted as a wrong answer');
check($phone->unlock()->error === null && $phone->reads(), 'the phone opens it afterwards');

$same = $begin($phone);
[$one, $two] = $between($uid, array('finish', $same), array('finish', $same));
check($one['ok'] && !$two['ok'] && $two['reason'] === 'expired' && $slot($phone) !== null, 'the last step of a set-up sent twice at once: done once', json_encode(array($one, $two)));

section('Trouble on the way: nothing is open, and the phone opens the next time');
$phone->call('app_unlock_lock');
[$one] = $between($uid, array('open', $answer($phone), 1500), array('hold', array('user' => $uid, 'ms' => 2100)));
check(!$one['ok'] && $one['reason'] === 'try_again' && $slot($phone) === null, 'the lock cannot be had for the second look: try again, and no window', json_encode($one));
check($phone->unlock()->error === null && $phone->reads(), 'the row it had written opens with the next answer');

$phone->call('app_unlock_lock');
$was = $phone->row();
$db->beginTransaction();
$db->exec('SELECT 1 FROM uew_user_encryption_wrappings WHERE uew_user_encryption_wrapping_id = ' . (int)$was->key . ' FOR UPDATE');
$w = $start('killed', 'open', $answer($phone));
$waiting = $db->prepare("SELECT count(*) FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock'");
for ($i = 0, $seen = 0; $i < 400 && !$seen; $i++) {
	usleep(10000);
	$db->exec('SELECT pg_stat_clear_snapshot()');
	$waiting->execute(array('aur_' . $w[2]));
	$seen = (int)$waiting->fetchColumn();
}
proc_terminate($w[0], 9);
$finish($w);
$db->rollBack();
check($seen === 1 && $phone->row()->get('uew_wrapped_secret_key') === $was->get('uew_wrapped_secret_key') && $slot($phone) === null,
	'stopped dead while it wrote the row: the row is as it was');
check($phone->unlock()->error === null && $phone->reads(), 'and the phone opens it');

// The log row is written after the window is made, before the commit: held up
// there, the connection is cut, and the commit cannot succeed.
$db->beginTransaction();
$db->exec('LOCK TABLE evl_event_logs IN SHARE MODE');
$w = $start('cut', 'open', $answer($phone));
for ($i = 0, $seen = 0; $i < 400 && !$seen; $i++) {
	usleep(10000);
	$db->exec('SELECT pg_stat_clear_snapshot()');
	$waiting->execute(array('aur_' . $w[2]));
	$seen = (int)$waiting->fetchColumn();
}
$made = $slot($phone) !== null;
$db->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = ?')->execute(array('aur_' . $w[2]));
$db->rollBack();
$one = $finish($w);
check($seen === 1 && $made && !$one['ok'] && $one['reason'] === 'try_again' && $slot($phone) === null,
	'the database goes after the window was made and before the commit: the window goes too', json_encode(array($seen, $made, $one)));
check($phone->unlock()->error === null && $phone->reads(), 'and the phone opens the next time');

// A scheduled job has no browser session, and ends a window all the same.
$one = $finish($start('job', 'forget', array('user' => $uid, 'key' => (int)$phone->key->key)));
$log = app_unlock_events($uid, VaultAudit::EVENT_CLOSED);
check($one['ok'] && $slot($phone) === null && strpos((string)end($log), 'reason=app_credential_revoked session=apk' . $phone->key->key . ' ') !== false,
	'a job with no session takes an open phone away: its window ends, and the log says so', json_encode(array($one, end($log))));

$refused = 0;
foreach (array('open', 'finish') as $which) {
	try {
		DbConnector::transaction(function () use ($which, $phone) {
			$which === 'open' ? AppUnlock::open($phone->user, $phone->key, str_repeat('A', 43), str_repeat('0', 64), str_repeat('0', 64))
				: AppUnlock::finish($phone->user, $phone->key, str_repeat('0', 64), str_repeat('0', 64), str_repeat('0', 64));
		});
	} catch (LogicException $e) { $refused++; }
}
check($refused === 2, 'inside somebody else\'s transaction neither step runs');

section('The vault service does not answer');
$shipped = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/joinery_unseal/bin/joinery-unseal-' . php_uname('m');
if (!is_file($shipped) || posix_geteuid() === 0) {
	harness_skip('no unseal daemon to run here');
	harness_finish();
}
$dir = harness_scratch_dir('app_unlock_race');
$bin = $dir . '/joinery-unseal';
copy($shipped, $bin);
chmod($bin, 0700);
// A socket's path may not be longer than 107 characters.
$sock = sys_get_temp_dir() . '/aur_' . getmypid() . '.sock';
$daemon = null;
$stop = function () use (&$daemon, $sock) {
	if ($daemon) { proc_terminate($daemon, 9); proc_close($daemon); $daemon = null; }
	@unlink($sock);
	DaemonVaultKey::resetClientsForTests();
};
$run = function () use (&$daemon, $bin, $sock, $dir, $stop): bool {
	$stop();
	$daemon = proc_open(array($bin, '--socket', $sock, '--allow-uid', (string)posix_geteuid(), '--hold-file', $dir . '/hold', '--unlocked-memory'),
		array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $dir . '/out.log', 'a'), 2 => array('file', $dir . '/out.log', 'a')), $pipes);
	for ($i = 0; $i < 100; $i++) {
		if (file_exists($sock) && ($c = @stream_socket_client('unix://' . $sock, $e, $m, 1))) { fclose($c); DaemonVaultKey::resetClientsForTests(); return true; }
		usleep(20000);
	}
	return false;
};
harness_defer(function () use ($stop) {
	VaultUnlock::useDaemonForTests(null);
	VaultUnlock::$daemon_retry_us = 3000000;
	RamStore::delete(VaultUnlock::DAEMON_DOWN_KEY, RamStore::LIFETIME);
	$stop();
});
if (!$run()) {
	harness_skip('the daemon did not start', (string)@file_get_contents($dir . '/out.log'));
	harness_finish();
}
$record = array('socket' => $sock, 'allow_uid' => posix_geteuid(), 'pool_user' => '', 'init' => 'test');
VaultUnlock::useDaemonForTests($record);
VaultUnlock::$daemon_retry_us = 1000;
$fx = app_unlock_person('Race3', 5);
$uid = (int)$fx['user']->key;
harness_defer(function () use ($uid) { VaultUnlock::lockAll($uid); });
$phone = $new_phone($fx, 'With the daemon');
check($phone->unlock()->error === null && $phone->reads(), 'with its key in the daemon the phone unlocks and reads');
$phone->call('app_unlock_lock');
$sent = $answer($phone);
$late = new AppUnlockPhone($fx['user'], 'Too late');
$setting_up = $begin($late);
$stop();
putenv('AUR_DAEMON=' . json_encode($record));
VaultUnlock::holdUnlockers($uid, function () use (&$w, $start, $queued, $sent) {
	$w = $start('silent', 'open', $sent);
	if (!$queued(array($w))) { throw new Exception('the request never asked for the lock'); }
});
$began = microtime(true);
$got = false;
$try = $db->prepare("SELECT pg_try_advisory_lock(hashtext('account_unlockers'), ?)");
while (!$got && proc_get_status($w[0])['running'] && microtime(true) - $began < 5) {
	usleep(5000);
	$try->execute(array($uid));
	$got = (bool)$try->fetchColumn();
}
$at = microtime(true) - $began;
$running = proc_get_status($w[0])['running'];
if ($got) { $db->prepare("SELECT pg_advisory_unlock(hashtext('account_unlockers'), ?)")->execute(array($uid)); }
$one = $finish($w);
$took = microtime(true) - $began;
putenv('AUR_DAEMON');
check(!$one['ok'] && $one['reason'] === 'try_again', 'the service is gone: try again', json_encode($one));
check($got && $running && $took - $at > 0.5, 'and while it waited to ask once more, somebody else had the person\'s lock', sprintf('had it after %.2f s of %.2f', $at, $took));
$counted->execute(array($uid));
check((int)$counted->fetchColumn() === 0, 'nothing is counted as a wrong answer');
RamStore::delete(VaultUnlock::DAEMON_DOWN_KEY, RamStore::LIFETIME);
$run();
check($phone->unlock()->error === null && $phone->reads(), 'and once it answers, the phone opens');

// A set-up waits outside the lock too: forgetting every phone gets in there.
$stop();
putenv('AUR_DAEMON=' . json_encode($record));
VaultUnlock::holdUnlockers($uid, function () use (&$w, $start, $queued, $setting_up) {
	$w = $start('waits', 'finish', $setting_up);
	if (!$queued(array($w))) { throw new Exception('the set-up never asked for the lock'); }
});
AppUnlock::forget($uid);
$waited = proc_get_status($w[0])['running'];
$one = $finish($w);
putenv('AUR_DAEMON');
check($waited && !$one['ok'] && $one['reason'] === 'expired' && $slot($late) === null && $late->row() === null,
	'every phone is forgotten while a set-up waits for the service: it does not come in after it', json_encode(array($waited, $one)));

harness_finish();
?>
