<?php
/** @joinery-test
 * name: app_unlock
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Setting up a phone that opens Private content, and unlocking with it
 * (includes/AppUnlock.php), with a software passkey, a passphrase vault and a
 * phone in PHP that works out its own answers.
 *
 * What ends such a phone is app_unlock_ending_test.php; two requests at once and
 * the daemon are app_unlock_race_test.php.
 *
 * @version 1.0
 */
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

/** Every stored byte of this box's window store, as one string. */
function aut_store(): string {
	$all = '';
	foreach (RamStore::keys('appunlock', RamStore::LIFETIME) as $name) {
		$all .= $name . serialize(RamStore::get($name, $ok, RamStore::LIFETIME));
	}
	return $all;
}

section('The whole way, with a passkey');
$fx = app_unlock_person('Main');
$uid = (int)$fx['user']->key;
$vault_id = (int)$fx['vault']->key;
harness_defer(function () use ($uid) { VaultUnlock::leaveCredentialWindowForTests(); VaultUnlock::lockAll($uid); });
$phone = new AppUnlockPhone($fx['user'], 'My own words');
$second = new AppUnlockPhone($fx['user'], 'Second phone');
$status = $phone->call('app_unlock_status');
check(!$status->error && $status->data === array('vault' => true, 'phone' => null, 'unlocked' => false, 'ends_time' => null),
	'before it: a vault, no phone, locked', json_encode($status->data) . $status->error);

$started = $phone->call('app_unlock_start', $phone->startInput());
check(!$started->error, 'the app starts', (string)$started->error);
$request = (string)($started->data['request'] ?? '');
check(str_ends_with((string)($started->data['page_url'] ?? ''), '/unlock_app#' . $request), 'the page\'s address carries the request after the #');
$options = app_unlock_page('options', array('request' => $request));
check(($options->data['way'] ?? '') === 'passkey' && ($options->data['kind'] ?? '') === 'iPhone' && ($options->data['name'] ?? '') === 'My own words',
	'the page is told the kind of phone and its name', json_encode(array_diff_key((array)$options->data, array('options' => 1))) . $options->error);
$confirmed = app_unlock_page('confirm', array('request' => $request) + $fx['confirm']($options->data));
$url = (string)($confirmed->data['return_url'] ?? '');
$code = app_unlock_code($url);
check($code !== '' && strpos($url, 'com.getjoinery.member://unlocked?request=' . $request . '&code=') === 0,
	'the passkey gives the link back to the app', $confirmed->error . ' ' . preg_replace('/[0-9a-f]{64}/', '…', $url));
$store = aut_store();
check($store !== '' && strpos($store, $fx['kek']) === false && strpos($store, base64_encode($fx['kek'])) === false
	&& strpos($store, SealedBox::b64url($fx['kek'])) === false && strpos($store, $code) === false && strpos($store, (string)hex2bin($code)) === false
	&& strpos($store, $request) === false, 'what waits in the store holds neither the vault\'s key nor the code nor the request');
check(!$phone->reads() && $phone->row() === null, 'nothing is set up or open yet');

$mails = harness_captured_mail(function () use ($phone, $request, $code, &$finished) { $finished = $phone->finish($request, $code); });
check(!$finished->error && $finished->data['set_up'] === true && $finished->data['unlocked'] === true, 'the app finishes', (string)$finished->error);
$ends = strtotime($finished->data['ends_time'] . ' UTC') - time();
check($ends > 86300 && $ends <= 86400, 'its window ends after a day at the latest', $ends . ' s');
$row = $phone->row();
check($row !== null && (string)$row->get('uew_label') === 'iPhone' && (int)$row->get('uew_approved_by_wrapping_id')
	=== (int)UserEncryptionWrapping::forPasskey($fx['vault'], (int)$fx['passkey']->key)->key, 'one row, approved by the passkey that answered');
check($phone->reads(), 'the app reads');
check(!$phone->reads('') && !$phone->reads(bin2hex(random_bytes(32))), 'the same sign-in without the window secret, or with another, does not');
check(!$second->reads($phone->secret), 'a second phone does not');
check(!VaultUnlock::isOpen($uid), 'nor the browser');
check(count($mails) === 1 && strpos($mails[0]['text'], 'An iPhone can now open your Private') !== false && strpos($mails[0]['text'], 'My own words') === false,
	'one email, naming the kind of phone and not its own name for itself', count($mails) . ' mails');
$opened = app_unlock_events($uid, VaultAudit::EVENT_OPENED);
check(count($opened) === 1 && strpos(end($opened), 'via=app ') !== false && strpos(end($opened), 'session=apk' . $phone->key->key . ' ') !== false,
	'the log names the way in and the sign-in', implode(' | ', $opened));
check(app_unlock_reason($phone->finish($request, $code)) === 'expired', 'a second finish is refused');
check($phone->reads() === false && $phone->unlock()->error === null && $phone->reads(), 'the phone unlocks again by itself');

section('Every unlock has an answer of its own');
$before = $phone->row();
$old = $phone->sent;
$old_kek = (string)SealedBox::b64url_decode($old[0]);
$r = $phone->unlock();
$now = $phone->row();
check(!$r->error && (int)$now->key === (int)$before->key && $now->get('uew_wrapped_secret_key') !== $before->get('uew_wrapped_secret_key')
	&& $now->app_unlock()['sealed'] !== $before->app_unlock()['sealed'], 'the same row, with a new wrapping and new sealed bytes', (string)$r->error);
$r = $phone->open($old[0], $old[1]);
check(app_unlock_reason($r) === 'ask_again', 'the answer before it is for an earlier unlock', app_unlock_reason($r) . ' ' . $r->error);
$opens = function (UserEncryptionWrapping $row, string $kek): bool {
	try { (new SealedBox())->unwrapKey((string)$row->get('uew_wrapped_secret_key'), $kek, $row->ad()); return true; }
	catch (RuntimeException $e) { return false; }
};
check($opens($before, $phone->kek($before->app_unlock()['sealed'], $before->app_unlock()['chip_ephemeral'])) === true
	&& !$opens($now, $old_kek), 'and opens nothing against the row as it now stands');
$r = $phone->open($old[0], hash('sha256', $now->app_unlock()['sealed']));
check(app_unlock_reason($r) === 'set_up_again', 'said to be for the present bytes, it is a wrong answer', app_unlock_reason($r));
check($phone->unlock()->error === null, 'and the phone still opens with a right one');

section('A row somebody changed opens nothing');
$row = $phone->row();
$good = (string)$row->get('uew_app_unlock');
$other = new AppUnlockPhone($fx['user'], 'Other', true);
$db = DbConnector::get_instance()->get_db_link();
$put = function (string $column, $value) use ($db, $row) {
	$db->prepare("UPDATE uew_user_encryption_wrappings SET $column = ? WHERE uew_user_encryption_wrapping_id = ?")->execute(array($value, (int)$row->key));
};
$change = function (array $parts) use ($good) { return json_encode($parts + json_decode($good, true)); };
$wrapped = (string)$row->get('uew_wrapped_secret_key');
foreach (array(
	'the phone\'s key'           => array('x_public' => base64_encode($other->x_public)),
	'the chip\'s key'            => array('chip_public' => base64_encode($other->chip_public)),
	'the chip\'s key, taken away' => array('chip_public' => '', 'chip_ephemeral' => ''),
	'the address'                => array('host' => 'other.test'),
) as $what => $parts) {
	$put('uew_app_unlock', $change($parts));
	$r = $phone->unlock();
	$q = $phone->row();
	check(app_unlock_reason($r) === 'set_up_again' && !$phone->reads() && (string)$q->get('uew_wrapped_secret_key') === $wrapped,
		'changed: ' . $what . ': refused, and nothing wrapped anew', app_unlock_reason($r) . ' ' . $r->error);
}
$put('uew_app_unlock', $good);
$put('uew_apk_api_key_id', (int)$second->key->key);
$second->seed = $phone->seed; $second->chip = $phone->chip;
check(app_unlock_reason($second->unlock()) === 'set_up_again', 'given to another sign-in: refused there');
$put('uew_apk_api_key_id', (int)$phone->key->key);
$db->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'app_unlock_open' AND rql_usr_user_id = ?")->execute(array($uid));
check($phone->unlock()->error === null, 'put back, it opens');

section('A phone without a security chip, and answers that are not its own');
$plain = new AppUnlockPhone($fx['user'], 'No chip', false, 'android');
$r = $plain->setUp($fx['confirm']);
check(!$r->error && $plain->unlock()->error === null && $plain->reads(), 'an Android phone without a chip is set up and unlocks', (string)$r->error);
check((string)$plain->row()->get('uew_label') === 'Android phone' || (string)$plain->row()->get('uew_label') !== '', 'its row names it', (string)$plain->row()->get('uew_label'));
$thief = clone $phone;
$thief->chip = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
check(app_unlock_reason($thief->unlock()) === 'set_up_again', 'the phone\'s key with another chip: refused');
$thief = clone $phone;
$thief->host = 'copy.test';
check(app_unlock_reason($thief->unlock()) === 'set_up_again', 'the answer worked out for another address: refused');
$scope_ok = false;
try { SealedBox::openV2($phone->row()->app_unlock()['sealed'], $phone->seed); } catch (RuntimeException $e) { $scope_ok = true; }
check($scope_ok, 'the sealed bytes open as no other box');
check($phone->unlock()->error === null, 'the phone itself still opens');
$n = count(app_unlock_events($uid, VaultAudit::EVENT_OPENED));
check(app_unlock_reason($phone->open('x', str_repeat('0', 64))) === 'refused' && app_unlock_reason($phone->open($phone->sent[0], 'x')) === 'refused',
	'an answer in another form is refused before anything is asked');

section('Who finishes, and when');
$begin = function (AppUnlockPhone $p) use ($fx): array {
	$request = $p->call('app_unlock_start', $p->startInput())->data['request'];
	$options = app_unlock_page('options', array('request' => $request))->data;
	$c = app_unlock_page('confirm', array('request' => $request) + $fx['confirm']($options));
	return array($request, app_unlock_code((string)($c->data['return_url'] ?? '')));
};
$third = new AppUnlockPhone($fx['user'], 'Third');
[$q1, $c1] = $begin($third);
check(app_unlock_reason($second->finish($q1, $c1)) === 'expired' && $second->row() === null, 'another sign-in of the same person cannot');
check($third->finish($q1, $c1)->error === null, 'and did not spoil it for the one that started');
[$q1, $c1] = $begin($third);
check(app_unlock_reason($third->finish($q1, str_repeat('0', 64))) === 'expired' && app_unlock_reason($third->finish($q1, $c1)) === 'expired',
	'a wrong code ends the request');
check(app_unlock_reason($third->finish(str_repeat('a', 64), $c1)) === 'expired' && app_unlock_reason(app_unlock_page('options', array('request' => 'x'))) === 'expired',
	'a request nobody started is expired');
$row_before = (int)$third->row()->key;
[$q1, $c1] = $begin($third);
VaultUnlock::lockAll($uid);
check(app_unlock_reason($third->finish($q1, $c1)) === 'expired', 'Lock now on the website drops a set-up under way');
check((int)$third->row()->key === $row_before, 'and leaves the phone as it was');
[$q1, $c1] = $begin($third);
$third->finish($q1, $c1);
$rows = new MultiUserEncryptionWrapping(array('vault_id' => $vault_id, 'app_key_id' => (int)$third->key->key));
check($rows->count() === 1 && (int)$third->row()->key !== $row_before, 'set up again: one row, a new one');

// What approved it stops being a way in, in a way no code saw.
$fourth = new AppUnlockPhone($fx['user'], 'Fourth');
$approver = (int)UserEncryptionWrapping::forPasskey($fx['vault'], (int)$fx['passkey']->key)->key;
$away = function (string $value) use ($db, $approver) {
	$db->prepare("UPDATE uew_user_encryption_wrappings SET uew_delete_time = $value WHERE uew_user_encryption_wrapping_id = ?")->execute(array($approver));
};
[$q1, $c1] = $begin($fourth);
$away('now()');
$r = $fourth->finish($q1, $c1);
$away('NULL');
check(app_unlock_reason($r) === 'expired' && $fourth->row() === null && !$fourth->reads(), 'the passkey is gone between the page and the app: no phone, no window', app_unlock_reason($r) . ' ' . $r->error);
// A change of the vault's key that stopped half-way: two generations live.
$q = $db->prepare("SELECT min(uew_user_encryption_wrapping_id) FROM uew_user_encryption_wrappings
	WHERE uew_uev_user_encryption_vault_id = ? AND uew_unlocker_type = 'recovery' AND uew_delete_time IS NULL");
$q->execute(array($vault_id));
$one_code = (int)$q->fetchColumn();
$generation = function (int $by) use ($db, $one_code) {
	$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_key_generation = uew_key_generation + ? WHERE uew_user_encryption_wrapping_id = ?')->execute(array($by, $one_code));
};
$unfinished = VaultCeremonies::unfinishedRotationMessage($uid, 'set up the phone');
$request = $fourth->call('app_unlock_start', $fourth->startInput())->data['request'];
$options = app_unlock_page('options', array('request' => $request))->data;
$generation(1);
$r = app_unlock_page('confirm', array('request' => $request) + $fx['confirm']($options));
$generation(-1);
check($r->error === $unfinished, 'a change of the key that is not finished: the page is refused', (string)$r->error);
[$q1, $c1] = $begin($fourth);
$generation(1);
$r = $fourth->finish($q1, $c1);
$generation(-1);
check($r->error === $unfinished && $fourth->row() === null && !$fourth->reads(), 'and so is the app', (string)$r->error);

section('What the page is given');
$wrong = new SoftKey(-7);
$stranger = app_unlock_person('Stranger');
$request = $third->call('app_unlock_start', $third->startInput())->data['request'];
$ask = function () use (&$request) { return app_unlock_page('options', array('request' => $request))->data; };
$answer = function (array $credential) use (&$request) { return app_unlock_page('confirm', array('request' => $request, 'credential' => $credential)); };
$r = $answer(app_unlock_touch($stranger['soft'], $stranger['user'], $ask()['options'], $stranger['kek']));
check((bool)$r->error, 'somebody else\'s passkey is refused', (string)$r->error);
$r = $answer(app_unlock_touch($fx['soft'], $fx['user'], $ask()['options'], random_bytes(32)));
check((bool)$r->error && app_unlock_reason($r) !== 'expired', 'a passkey whose secret opens nothing is refused', (string)$r->error);
$r = $answer(app_unlock_touch($fx['soft'], $fx['user'], $ask()['options'], null));
check((bool)$r->error && app_unlock_reason($r) === 'refused', 'one that returns no secret gets the website\'s words', (string)$r->error);
$r = app_unlock_page('confirm', array('request' => $request, 'passphrase_kek' => SealedBox::b64url($fx['kek'])));
check($r->error === 'Use your passkey.', 'a passphrase is not asked where a passkey opens the vault');
$r = $answer(app_unlock_touch($fx['soft'], $fx['user'], $ask()['options'], $fx['kek']));
check(!$r->error && !$third->finish($request, app_unlock_code($r->data['return_url']))->error, 'the right one still works after them', (string)$r->error);

SystemBase::server_initiated_write(function () use ($fx) {
	$pk = new Passkey((int)$fx['passkey']->key, TRUE);
	$pk->set('pkc_prf_capable', false);
	$pk->set('pkc_prf_failed_time', gmdate('Y-m-d H:i:s'));
	$pk->save();
});
app_unlock_new_address();
$r = $third->setUp($fx['confirm']);
$pk = new Passkey((int)$fx['passkey']->key, TRUE);
check(!$r->error && $pk->get('pkc_prf_capable') && !$pk->get('pkc_prf_failed_time'),
	'a passkey marked as failed before works, and is marked as working', (string)$r->error);

section('Ten answers to one request, and no more');
$request = $third->call('app_unlock_start', $third->startInput())->data['request'];
$reasons = array();
for ($i = 0; $i < 10; $i++) {
	if ($i % 5 === 0) { app_unlock_new_address(); }
	$reasons[] = app_unlock_reason(app_unlock_page('confirm', array('request' => $request, 'credential' => array('id' => 'x'))));
}
check(!in_array('ok', $reasons, true) && !in_array('wait', $reasons, true), 'ten wrong answers are refused', implode(',', $reasons));
check(app_unlock_reason(app_unlock_page('options', array('request' => $request))) === 'expired', 'and the request is gone');
app_unlock_new_address();
$reasons = array();
for ($i = 0; $i < 11; $i++) {
	if ($i % 9 === 0) { $request = $third->call('app_unlock_start', $third->startInput())->data['request']; }
	$reasons[] = app_unlock_reason(app_unlock_page('confirm', array('request' => $request, 'credential' => array('id' => 'x'))));
}
check($reasons[9] !== 'wait' && $reasons[10] === 'wait', 'ten wrong answers from one network, over two requests, and it waits', implode(',', $reasons));
app_unlock_new_address();

section('Ten wrong answers from one phone, and it waits');
$guess = new AppUnlockPhone($fx['user'], 'Guesser');
$guess->setUp($fx['confirm']);
$guess->call('app_unlock_lock');
$reasons = array();
for ($i = 0; $i < 10; $i++) {
	$reasons[] = app_unlock_reason($guess->open(SealedBox::b64url(random_bytes(32)), hash('sha256', $guess->row()->app_unlock()['sealed'])));
}
check(array_unique($reasons) === array('set_up_again'), 'ten are refused as wrong', implode(',', $reasons));
check(app_unlock_reason($guess->unlock()) === 'wait' && !$guess->reads(), 'then even the right one has to wait');
check($phone->unlock()->error === null, 'the person\'s other phone does not');

section('What start refuses');
$no = function (array $change) use ($third) { return $third->call('app_unlock_start', $third->startInput($change)); };
foreach (array('' => 'empty', 'com.other.app' => 'not in the setting', "com.getjoinery.member\n" => 'a newline after it') as $scheme => $what) {
	check((bool)$no(array('return_scheme' => $scheme))->error, 'a return scheme: ' . $what);
}
harness_set_setting_mem('app_return_schemes', 'com.getjoinery.member, javascript, https, data, file, intent');
foreach (array('javascript', 'https', 'data', 'file', 'intent') as $scheme) {
	check((bool)$no(array('return_scheme' => $scheme))->error, 'a return scheme the setting should never name: ' . $scheme);
}
harness_set_setting_mem('app_return_schemes', 'com.getjoinery.member');
$off_curve = "\x04" . str_repeat("\x01", 64);
check((bool)$no(array('chip_public' => SealedBox::b64url($off_curve)))->error, 'a chip key that is not on the curve');
check((bool)$no(array('x_public' => SealedBox::b64url(random_bytes(32))))->error, 'a key of another length');
check((bool)$no(array('platform' => 'mac'))->error, 'a computer');
check((bool)$no(array('host' => 'a b'))->error, 'an address that is none');
check((new AppUnlockPhone(make_user('AppUnlockNone'), 'None'))->call('app_unlock_start', $third->startInput())->error
	=== 'Your Private content is not set up yet. Set it up on the website\'s Security page first.', 'a person without a vault is told so');

section('With a passphrase');
$ph = app_unlock_phrase_person('Phrase');
harness_defer(function () use ($ph) { VaultUnlock::lockAll((int)$ph['user']->key); });
$pp = new AppUnlockPhone($ph['user'], 'Phrase phone');
$r = $pp->setUp($ph['confirm']);
check(strpos((string)$r->error, 'Turn on an authenticator app') === 0, 'a passkey that opens no vault is a second factor with no code to give: refused, and told what to do', (string)$r->error);
$ph['passkey']->soft_delete();
$r = $pp->setUp($ph['confirm']);
check(!$r->error && $pp->unlock()->error === null && $pp->reads(), 'no second factor: the phrase alone sets the phone up', (string)$r->error);
check((int)$pp->row()->get('uew_approved_by_wrapping_id') > 0, 'approved by the phrase');
$ph['user']->enable_totp('JBSWY3DPEHPK3PXP');
$ph['user']->save();
$totp = \OTPHP\TOTP::createFromSecret('JBSWY3DPEHPK3PXP');
$failed = function (string $feature) use ($db, $ph) {
	$q = $db->prepare('SELECT count(*) FROM rql_request_logs WHERE rql_feature = ? AND rql_usr_user_id = ? AND NOT rql_was_success');
	$q->execute(array($feature, (int)$ph['user']->key));
	return (int)$q->fetchColumn();
};
$request = $pp->call('app_unlock_start', $pp->startInput())->data['request'];
$o = app_unlock_page('options', array('request' => $request))->data;
check($o['way'] === 'passphrase' && $o['needs_code'] === true && $o['root']['salt'] === $ph['root_salt'], 'the page is told to ask for the phrase and a code');
$say = function (?string $kek, ?string $code) use (&$request, $ph) {
	return app_unlock_page('confirm', array('request' => $request, 'passphrase_kek' => array(SealedBox::b64url($kek ?? $ph['passphrase_kek'])), 'totp_code' => $code));
};
check(app_unlock_reason($say(null, null)) === 'code', 'the phrase without the code is refused');
$good_code = $totp->at(time());
$r = $say(random_bytes(32), $good_code);
check($r->error === 'Incorrect passphrase.' && $failed('app_unlock_code') <= 1, 'a wrong phrase is refused, and no code is looked at', (string)$r->error);
$had = $failed('app_unlock_code');
check(app_unlock_reason($say(null, $good_code === '000000' ? '111111' : '000000')) === 'code' && $failed('app_unlock_code') === $had + 1, 'a wrong code is refused and counted once');
check($failed('totp') === 0 && $failed('stepup') === 0, 'and leaves the tries of the sign-in page alone');
$r = $say(null, $totp->at(time()));
check(!$r->error, 'the phrase and the code: accepted, the code unspent by the wrong phrase', (string)$r->error);
check(!$pp->finish($request, app_unlock_code((string)($r->data['return_url'] ?? '')))->error, 'and the phone is set up');
$request = $pp->call('app_unlock_start', $pp->startInput())->data['request'];
check(app_unlock_reason($say(null, $good_code)) === 'code', 'a code already used is refused');

harness_finish();
?>
