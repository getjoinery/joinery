<?php
/** @joinery-test
 * name: app_unlock_ending
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * What ends a phone's window on Private content, what removes the phone
 * (includes/AppUnlock.php, docs/sealed_vault.md § A phone that opens the vault),
 * and what a phone never counts for.
 *
 * Each way is driven through the code a person's tap runs: the action of the
 * website's page, or the model an admin page saves.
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
$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();

$fx = app_unlock_person('Ending', 10);
$uid = (int)$fx['user']->key;
harness_defer(function () use ($uid) { VaultUnlock::leaveCredentialWindowForTests(); VaultUnlock::lockAll($uid); });

/** A phone of $fx's person, set up and open. */
$open_phone = function (string $name, ?array $of = null) use ($fx): AppUnlockPhone {
	$of = $of ?? $fx;
	$phone = new AppUnlockPhone($of['user'], $name);
	$r = $phone->setUp($of['confirm']);
	if ($r->error || !$phone->reads()) {
		throw new Exception('the fixture phone was not set up: ' . $r->error);
	}
	return $phone;
};
/** How many closes this phone has in the log, and the last one's reason. */
$closes = function (AppUnlockPhone $phone): array {
	$mine = array_values(array_filter(app_unlock_events((int)$phone->user->key, VaultAudit::EVENT_CLOSED),
		function ($note) use ($phone) { return strpos($note, 'session=apk' . $phone->key->key . ' ') !== false; }));
	return array(count($mine), $mine ? (preg_match('/reason=(\S+)/', end($mine), $m) ? $m[1] : '') : '');
};
/** The phone's row, removed or not: [removed, wrapping, sealed bytes]. */
$stored = function (AppUnlockPhone $phone) use ($db): ?array {
	$q = $db->prepare('SELECT uew_delete_time IS NOT NULL AS gone, uew_wrapped_secret_key, uew_app_unlock FROM uew_user_encryption_wrappings
		WHERE uew_apk_api_key_id = ? ORDER BY 1, uew_user_encryption_wrapping_id DESC LIMIT 1');
	$q->execute(array((int)$phone->key->key));
	$row = $q->fetch(PDO::FETCH_NUM);
	return $row ? $row : null;
};
/** The phone is removed: no window, one close in the log, a row with nothing left in it, and set up again is asked for. */
$gone = function (AppUnlockPhone $phone, string $what, string $reason = '') use ($closes, $stored) {
	$row = $stored($phone);
	[$n, $why] = $closes($phone);
	$r = $phone->call('app_unlock_status');
	check(!$phone->reads() && $phone->row() === null && ($row === null || ($row[0] && $row[1] === 'scrubbed' && $row[2] === null))
		&& $n === 1 && ($reason === '' || $why === $reason) && ($r->error || $r->data['phone'] === null), $what,
		json_encode(array('reads' => $phone->reads(), 'closes' => $n, 'reason' => $why, 'row' => $row ? array($row[0], strlen((string)$row[1]), $row[2] !== null) : null)));
};
$meta = function (AppUnlockPhone $phone): string { return 'vaultmeta:~apk' . $phone->key->key . ':' . $phone->user->key . ':user'; };

section('The window ends, and the phone stays set up');
$a = $open_phone('A');
$b = $open_phone('B');
$m = vault_store_get($meta($a));
$m['armed'] -= 86401;
vault_store_put($meta($a), $m);
check(!$a->reads() && $b->reads(), 'after 24 hours it is locked, however much was read; the other phone is not');
$a->reads();
check($closes($a) === array(1, 'absolute_cap'), 'one close in the log', json_encode($closes($a)));
check($a->unlock()->error === null && $a->reads(), 'and it opens again by itself');
foreach (array('vault:', 'vaultmeta:') as $kind) {
	vault_store_delete($kind . '~apk' . $a->key->key . ':' . $uid . ':user');
}
check(!$a->reads(''), 'idle: the slot ran out with nobody there');
check($closes($a) === array(2, 'idle_expired'), 'the next request, with no window secret, writes that down', json_encode($closes($a)));
$a->reads('');
check($closes($a)[0] === 2, 'once');
$a->unlock();
$a->call('app_unlock_lock');
check(!$a->reads() && $b->reads() && $closes($a) === array(3, 'explicit_lock'), 'Lock Now in the app locks this phone alone', json_encode($closes($a)));
$a->unlock();
$copy = app_unlock_events($uid, VaultAudit::EVENT_CLOSED);
$setting = new AppUnlockPhone($fx['user'], 'Being set up');
$request = $setting->call('app_unlock_start', $setting->startInput())->data['request'];
$page = app_unlock_page('confirm', array('request' => $request) + $fx['confirm'](app_unlock_page('options', array('request' => $request))->data));
app_unlock_browser($fx);
app_unlock_browser_call('vault_lock');
check(!$a->reads() && !$b->reads(), 'Lock now on the website locks every phone, from a browser that is locked itself');
check(count(app_unlock_events($uid, VaultAudit::EVENT_CLOSED)) === count($copy) + 2, 'one close for each');
check(!$page->error && app_unlock_reason($setting->finish($request, app_unlock_code($page->data['return_url']))) === 'expired' && $setting->row() === null,
	'and a phone that was being set up starts over');
check($a->unlock()->error === null && $b->unlock()->error === null, 'both open again');
VaultUnlock::lockAll($uid);
check(!$a->reads() && !$b->reads() && $a->row() !== null, 'what ends every window ends these, and leaves the phones');
$session->clear_api_user();

$short = ApiKey::live_session_key((int)$a->key->key);
$short->set('apk_expires_time', gmdate('Y-m-d H:i:s', time() + 600));
check(VaultUnlock::capsForApp($uid, $short)['absolute'] <= 600, 'never longer than the sign-in lasts');
$short->set('apk_expires_time', gmdate('Y-m-d H:i:s'));
check(VaultUnlock::capsForApp($uid, $short)['absolute'] === 1, 'a sign-in in its last second gets a second, and never a window without an end');

section('What others see of it');
$a->unlock();
$r = $a->call('app_unlock_status', array(), '');
check($r->data['unlocked'] === false && $r->data['phone'] !== null, 'the app without its window secret is told it is locked, while the window is open');
check($a->call('app_unlock_status')->data['unlocked'] === true, 'with it, that it is open');
$list = VaultUnlock::borrowedWindows($uid);
check(count($list) === 1 && $list[0]['name'] === 'A' && $list[0]['label'] === 'Joinery app' && $list[0]['ends_at'] > time() + 86000,
	'the lock chip names the phone and its end', json_encode($list));
app_unlock_browser($fx);
$status = app_unlock_browser_call('vault_status');
check(strpos(json_encode($status->data['borrowed'] ?? null), '"A"') !== false, 'vault_status says so to a browser', json_encode($status->data['borrowed'] ?? $status->error));
check(!VaultUnlock::isOpen($uid), 'the browser itself stays locked');
check(VaultUnlock::openElsewhere($uid) && !VaultUnlock::openElsewhere((int)($uid . '0')) && !VaultUnlock::openElsewhere((int)substr((string)$uid, 1)),
	'so the page\'s padlock offers Lock now, to this person alone');
$wiped = 0;
VaultUnlock::onWipe(function () use (&$wiped) { $wiped++; });
$machine = make_machine_key($uid, 'machine')['api_key'];
$computer = ApiKey::CreateDriveKey($uid, 'Computer')['api_key'];
harness_register_model('ApiKey', (int)$computer->key);
$machine->soft_delete();
$computer->soft_delete();
$unset = new AppUnlockPhone($fx['user'], 'Never set up');
$unset->key->soft_delete();
check($wiped === 0, 'a machine key, a computer or a phone that opens nothing goes without clearing a browser\'s search copy', $wiped . ' wipes');

section('A name somebody typed stays a name in the mail');
$mails = harness_captured_mail(function () use ($fx) { SecurityAlert::changed($fx['user'], 'The passkey "<!-- <b>x" was just added to your account.'); });
check(count($mails) === 1 && strpos($mails[0]['text'], '"<!-- <b>x" was just added') !== false && strpos($mails[0]['text'], 'If this was NOT you') !== false,
	'it is sent as typed, and hides nothing after it', $mails[0]['text'] ?? 'no mail');

section('The sign-in goes, and the phone with it');
$p = $open_phone('Signed out');
(new ApiKey((int)$p->key->key, TRUE))->soft_delete();
$gone($p, 'signing out', 'app_credential_revoked');
check($wiped === 1, 'and what the site built while it was open is cleared');
$p = $open_phone('Switched off');
$k = new ApiKey((int)$p->key->key, TRUE);
$k->set('apk_is_active', FALSE);
$k->save();
$gone($p, 'the sign-in switched off');
$p = $open_phone('New secret');
$k = new ApiKey((int)$p->key->key, TRUE);
$k->set('apk_secret_key', hash('sha256', 'another'));
$k->save();
$gone($p, 'its secret changed');
$p = $open_phone('For good');
(new ApiKey((int)$p->key->key, TRUE))->permanent_delete();
check($stored($p) === null && $closes($p)[0] === 1 && vault_store_get('vault:~apk' . $p->key->key . ':' . $uid . ':user') === null,
	'the sign-in deleted for good: no row is left and no window');
$p = $open_phone('Renamed');
$k = new ApiKey((int)$p->key->key, TRUE);
$k->set('apk_name', 'Another name');
$k->save();
check($p->reads() && $p->row() !== null, 'a new name changes nothing');
ApiKey::RevokeSessionKeysForUser($uid);
$gone($p, 'a new password signs every app out');
$session->clear_api_user();

section('What approved it goes');
$second = new SoftKey(-7);
$second_kek = random_bytes(32);
$second_pk = app_unlock_register($fx['user'], $second);
$wrapping = UserEncryptionWrapping::reserve((int)$fx['vault']->key, UserEncryptionWrapping::TYPE_PASSKEY, (int)$second_pk->key, 'Second', 1);
$from = UserEncryptionWrapping::forPasskey($fx['vault'], (int)$fx['passkey']->key);
$made = VaultUnlock::openKey($uid, $from->unlocker($fx['kek']), array($wrapping->wrapEntry($second_kek)));
$wrapping->storeWrapped($made['wrappings'][0]);
VaultUnlock::release($made['key']);
$other = $fx;
$other['confirm'] = function (array $options) use ($second, $second_kek, $fx) {
	return array('credential' => app_unlock_touch($second, $fx['user'], $options['options'], $second_kek));
};
$first_phone = $open_phone('By the first');
$second_phone = $open_phone('By the second', $other);
app_unlock_browser($fx);
$r = app_unlock_browser_call('vault_passkey_deactivate', array('credential_id' => (int)$second_pk->key));
check(!$r->error && ($r->data['phones_removed'] ?? null) === array('By the second'), 'a passkey stops opening the vault: its answer names the phone it approved', json_encode($r->data) . $r->error);
$gone($second_phone, 'which is gone');
check($first_phone->row() !== null && $first_phone->unlock()->error === null, 'the one another passkey approved is not');

$hand = $open_phone('By hand');
$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_approved_by_wrapping_id = ? WHERE uew_apk_api_key_id = ?')
	->execute(array((int)$wrapping->key, (int)$hand->key->key));
check(app_unlock_reason($hand->unlock()) === 'set_up_again' && !$hand->reads(), 'an approver that went in a way no code saw is asked about at every unlock');
$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_approved_by_wrapping_id = 2147483000 WHERE uew_apk_api_key_id = ?')->execute(array((int)$hand->key->key));
check(app_unlock_reason($hand->unlock()) === 'set_up_again', 'and one that is not there at all');

section('A phone is no way back in');
app_unlock_browser($fx);
$codes = new MultiUserEncryptionWrapping(array('vault_id' => (int)$fx['vault']->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_RECOVERY));
$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_is_used = true WHERE uew_uev_user_encryption_vault_id IN
	(SELECT uev_user_encryption_vault_id FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ?) AND uew_unlocker_type = \'recovery\'')->execute(array($uid));
$r = app_unlock_browser_call('passkey_revoke', array('credential_id' => (int)$fx['passkey']->key));
check((bool)$r->error && $first_phone->row() !== null, 'the last passkey stays, whatever phones are set up', (string)$r->error);
$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_is_used = false WHERE uew_uev_user_encryption_vault_id IN
	(SELECT uev_user_encryption_vault_id FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ?) AND uew_unlocker_type = \'recovery\'')->execute(array($uid));
$with = json_encode(array(RecoveryReadiness::memberVaultItems($session), $session->get_user_id()));
$file = VaultCeremonies::keyFile($fx['vault']);
check(!in_array('app', array_column($file['wrappings'], 'unlocker_type'), true), 'the key file leaves phones out');
AppUnlock::forget($uid);
check(json_encode(array(RecoveryReadiness::memberVaultItems($session), $session->get_user_id())) === $with, 'and what a person is told about their ways back in is the same with and without one');
check($first_phone->row() === null && !$first_phone->reads() && $stored($first_phone)[1] === 'scrubbed', 'forgetting every phone took this one');

section('A new key for the vault, a recovery code');
$p = $open_phone('Before the change');
app_unlock_browser($fx);
SealedEgressGuard::reset();
$set = vault_fixture_code_set($fx['root_salt'], 10);
$r = (new VaultCeremonies())->rotate($fx['user'], new UserEncryptionVault((int)$fx['vault']->key, TRUE), (int)$fx['passkey']->key, 'label', $fx['kek'], '',
	$set['set'], array('recovery' => vault_fixture_root_recovery($fx['root_salt'], $set, $fx['root_secret'])), false);
check(($r['phones_removed'] ?? null) === array('Before the change'), 'changing the vault\'s key names the phone', json_encode($r['phones_removed'] ?? null));
$gone($p, 'and removes it');
check(app_unlock_reason($p->unlock()) === 'set_up_again', 'it is told to set up again');
$p = $open_phone('After it');
$q = $open_phone('And another');
(new VaultCeremonies())->unlockWithRecoveryKek($fx['user'], new UserEncryptionVault((int)$fx['vault']->key, TRUE),
	VaultUnlockerKdf::codeKekAccount(array_values($set['codes'])[0], $fx['root_salt']), false);
$gone($p, 'a recovery code used removes every phone');
$gone($q, 'every one');

section('The passphrase is changed, or removed');
$signed_out = function () { foreach (array('loggedin', 'usr_user_id', 'initial_usr_user_id', 'permission') as $k) { unset($_SESSION[$k]); } SessionControl::forget_user(); };
$signed_out();
$ph = app_unlock_phrase_person('EndPhrase', 'first long passphrase', true);
$puid = (int)$ph['user']->key;
harness_defer(function () use ($puid) { VaultUnlock::lockAll($puid); });
$pp = $open_phone('Phrase phone', $ph);
app_unlock_browser($ph);
[$new_account, $new_root] = vault_fixture_passphrase('second long passphrase', $ph['root_salt']);
$r = app_unlock_browser_call('vault_passphrase_enroll', array('passphrase_kek' => SealedBox::b64url($new_account),
	'unlocker' => array('passphrase_kek' => SealedBox::b64url($ph['passphrase_kek'])),
	'root_passphrase' => array('unlocker_type' => 'passphrase', 'salt' => $ph['root_salt'],
		'wrapped_secret_key' => vault_fixture_wrap($ph['root_secret'], $new_root, 'vault:root:passphrase'))));
check(!$r->error && ($r->data['phones_removed'] ?? null) === array('Phrase phone'), 'a new phrase: its answer names the phone the old one approved', json_encode($r->data) . $r->error);
// This process is the browser as well: the phrase just typed opened its own
// window, which a request of the app, with no browser session, never has.
check(vault_store_get('vault:' . session_id() . ':' . $puid . ':user') !== null, 'the browser that changed it is open');
VaultUnlock::close($puid);
$gone($pp, 'which is gone');

section('The account stops');
$signed_out();
$stop = app_unlock_person('Stopped');
$p = $open_phone('Of a disabled account', $stop);
$u = new User((int)$stop['user']->key, TRUE);
$u->set('usr_is_disabled', true);
$u->save();
check(!$p->reads() && $p->row() === null && $closes($p)[0] === 1, 'disabled: no window and no phone', json_encode($closes($p)));
$stop = app_unlock_person('Removed');
$p = $open_phone('Of a removed account', $stop);
(new User((int)$stop['user']->key, TRUE))->soft_delete();
check(!$p->reads() && $p->row() === null && $closes($p)[0] === 1, 'removed: the same');

harness_finish();
?>
