<?php
/** @joinery-test
 * name: one_touch_change
 * tier: db
 * env: dev-test
 * needs: []
 * covers: [public_html/logic/stepup_recovery_code_logic.php, public_html/logic/passkey_register_options_logic.php, public_html/logic/passkey_register_verify_logic.php, public_html/logic/vault_regenerate_codes_logic.php, public_html/includes/VaultCeremonies.php]
 */
/**
 * A change that owes a step-up and also needs the vault opened (adding a
 * passkey that opens it, replacing the recovery codes) takes one answer of a
 * passkey for both (VaultCeremonies::confirmWithUnlocker()). Here: what counts
 * as that answer and what does not, that a refused one enrolls nothing, and
 * that an answer is good for one request. And the other half of the same
 * promise: a recovery code confirms, but never the last one, which is what
 * lets a new passkey open the vault when the others are lost.
 *
 * Run: php tests/run.php db --filter=one_touch_change
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(__DIR__ . '/../lib/soft_authenticator.php');
require_once(__DIR__ . '/../lib/vault_fixtures.php');

harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');
if (session_id() === '') {
	@session_start();
}
$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$host = (string)parse_url($origin, PHP_URL_HOST);
$suffix = substr(md5((string)microtime(true)), 0, 6);
harness_defer(function () use ($db) {
	$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
});

$call = function (string $action, array $input) {
	return harness_call_logic('logic/' . $action . '_logic.php', $action . '_logic', $input, 'POST');
};
/** Forget any confirmation, as five minutes would. Signing in changes the session's id, so it is read each time. */
$unconfirm = function () use ($db, $session) {
	$db->prepare("DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'stepup'")->execute(array(session_id()));
	if ($session->has_recent_second_factor()) {
		throw new Exception('the confirmation was not forgotten: every check after this would prove nothing');
	}
};
/** A vault opened by a key this test holds: [user, SoftKey, PRF output, fixture]. */
$member = function (string $name, array $fx) use ($origin, $host, $session, $db): array {
	$session->store_session_variables($fx['user']);
	$key = new SoftKey();
	$service = new PasskeyService();
	list($passkey) = $service->verifyRegistration(pkt_register_response($key, $service->getRegistrationOptions($fx['user']), $origin, $host), 'Key ' . $name);
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	// The setup's wrapping is under the fixture's KEK: hand it to the key that can answer.
	$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_pkc_passkey_credential_id = ? WHERE uew_pkc_passkey_credential_id = ?')
		->execute(array((int)$passkey->key, (int)$fx['passkey']->key));
	return array($fx['user'], $key, $fx['kek'], $fx);
};
/** The unlocker a page sends: $key's answer to fresh unlock options. */
$unlocker = function (User $user, SoftKey $key, string $prf, array $mut = array()) use ($call, $origin, $host): array {
	$options = $call('vault_unlock_options', array('with_root' => 1))->data['options'];
	return array('credential' => json_decode(pkt_assert_response($key, $options, $origin, $host,
		pkt_b64u((string)$user->key), array('prf' => $prf) + $mut), true));
};
/** What a browser sends for a new key; with $prf it made the vault's secret at creation. */
$new_key = function (array $options, ?string $prf = null) use ($origin, $host): array {
	$made = json_decode(pkt_register_response(new SoftKey(), $options, $origin, $host), true);
	if ($prf !== null) {
		$made['clientExtensionResults']['prf']['results'] = array('first' => pkt_b64u($prf));
	}
	return $made;
};
$passkeys = function (User $user): int { return count(new MultiPasskey(array('user_id' => (int)$user->key))); };

// Both vaults before anybody signs in: a member may write only their own.
$vault_b = vault_fixture_vault('b' . $suffix);
$vault_a = vault_fixture_vault('a' . $suffix);
$first_timer = make_user('NoKey' . $suffix);
list($other, $other_key, $other_prf) = $member('b', $vault_b);
list($user, $key, $prf, $fx) = $member('a', $vault_a);
$had = $passkeys($user);

section('Asking to add a passkey');
$unconfirm();
$r = $call('passkey_register_options', array());
check(!empty($r->data['second_factor_required']) && empty($r->data['options']), 'with no confirmation it is asked for');
$r = $call('passkey_register_options', array('confirm_with_unlocker' => 1, 'with_root' => 1));
$options = $r->data['options'] ?? array();
check(!empty($options) && !empty($options['extensions']['prf']['eval']['second']),
	'a page that holds a passkey\'s answer gets the options, asking for the root\'s secret too', json_encode($options['extensions'] ?? null));
$session->store_session_variables($first_timer);
$r = $call('passkey_register_options', array('confirm_with_unlocker' => 1));
check(empty($r->data['options']) && strpos((string)$r->error, 'password') !== false, 'a first passkey still takes the password', (string)$r->error);
$session->store_session_variables($user);

section('What is no confirmation enrolls nothing');
$refused = function (string $what, $given) use ($call, $new_key, $passkeys, $user, $had, $session, $unconfirm) {
	$unconfirm();
	$options = $call('passkey_register_options', array('confirm_with_unlocker' => 1))->data['options'];
	$given = is_callable($given) ? $given() : $given;
	$r = $call('passkey_register_verify', array('credential' => $new_key($options), 'label' => 'x', 'unlocker' => $given));
	check(!empty($r->data['second_factor_required']) && $passkeys($user) === $had && !$session->has_recent_second_factor(),
		$what, json_encode(array($r->error, array_keys((array)$r->data))));
};
$refused('no unlocker', null);
$refused('a recovery code', array('code_kek' => vault_fixture_code_kek($fx['recovery_codes'][0], $fx['root_salt'])));
$refused('an answer that verified nobody', function () use ($unlocker, $user, $key, $prf) { return $unlocker($user, $key, $prf, array('flags' => FLAG_UP)); });
$refused('an answer with a signature that is not the key\'s', function () use ($unlocker, $user, $key, $prf) { return $unlocker($user, $key, $prf, array('signature' => random_bytes(70))); });
$refused('an answer still carrying the root\'s secret', function () use ($unlocker, $user, $key, $prf) {
	$u = $unlocker($user, $key, $prf);
	$u['credential']['clientExtensionResults']['prf']['results']['second'] = pkt_b64u(random_bytes(32));
	return $u;
});
$refused('somebody else\'s passkey', function () use ($unlocker, $user, $other, $other_key, $other_prf, $session) {
	$session->store_session_variables($other);
	$u = $unlocker($other, $other_key, $other_prf);
	$session->store_session_variables($user);
	return $u;
});
check((new MultiUserEncryptionWrapping(array('vault_id' => (int)$fx['vault']->key, 'unlocker_type' => 'recovery', 'is_used' => false)))->count_all() === 10,
	'and the recovery code offered was not spent');

section('One answer does both');
$unconfirm();
$options = $call('passkey_register_options', array('confirm_with_unlocker' => 1, 'with_root' => 1))->data['options'];
$answer = $unlocker($user, $key, $prf);
$new_prf = random_bytes(32);
$r = $call('passkey_register_verify', array('credential' => $new_key($options, $new_prf), 'label' => 'Second', 'unlocker' => $answer));
$second = (int)($r->data['passkey']['pkc_passkey_credential_id'] ?? 0);
harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', $second);
check($second > 0 && !empty($r->data['vault_activated']), 'the passkey is added and opens the vault', json_encode(array($r->error, $r->data['vault_activation_error'] ?? null)));
check($session->has_recent_second_factor(), 'and the confirmation holds for what comes next, as a step-up does');

section('A key that makes no secret until it is used');
$opens = function (int $passkey_id) use ($fx): int {
	return (new MultiUserEncryptionWrapping(array('vault_id' => (int)$fx['vault']->key, 'unlocker_type' => 'passkey', 'credential_id' => $passkey_id)))->count_all();
};
$add_key = function (SoftKey $uses, SoftKey $new, array $mut = array()) use ($call, $unconfirm, $unlocker, $user, $key, $prf, $origin, $host) {
	$unconfirm();
	$options = $call('passkey_register_options', array('confirm_with_unlocker' => 1))->data['options'];
	$old = $unlocker($user, $key, $prf);
	$made = json_decode(pkt_register_response($new, $options, $origin, $host), true);
	$use = $call('vault_add_passkey_options', array('with_root' => 1))->data['options'];
	$used = json_decode(pkt_assert_response($uses, $use, $origin, $host, pkt_b64u((string)$user->key), $mut + array('prf' => random_bytes(32))), true);
	$r = $call('passkey_register_verify', array('credential' => $made, 'label' => 'Key', 'unlocker' => $old, 'derivation' => $used));
	$id = (int)($r->data['passkey']['pkc_passkey_credential_id'] ?? 0);
	if ($id) { harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', $id); }
	return array($r, $id);
};
$new = new SoftKey();
list($r, $id) = $add_key($new, $new);
check($id > 0 && !empty($r->data['vault_activated']) && $opens($id) === 1, 'is added and opens the vault on one answer of the old passkey', json_encode(array($r->error, $r->data['vault_activation_error'] ?? null)));
list($r, $id) = $add_key($key, new SoftKey());
check($id > 0 && empty($r->data['vault_activated']) && !empty($r->data['vault_activation_error']) && $opens($id) === 0,
	'another passkey\'s answer in its place activates nothing', (string)($r->data['vault_activation_error'] ?? ''));
$new = new SoftKey();
list($r, $id) = $add_key($new, $new, array('flags' => FLAG_UP));
check($id > 0 && empty($r->data['vault_activated']) && $opens($id) === 0, 'nor does a bare touch of the new one');
$had = $passkeys($user);

section('An answer is good for one request');
$unconfirm();
$options = $call('passkey_register_options', array('confirm_with_unlocker' => 1))->data['options'];
$r = $call('passkey_register_verify', array('credential' => $new_key($options), 'label' => 'x', 'unlocker' => $answer));
check(!empty($r->data['second_factor_required']) && $passkeys($user) === $had, 'the same answer sent again confirms nothing');

section('Replacing the recovery codes');
$codes = vault_fixture_code_set($fx['root_salt']);
$body = array('code_set' => $codes['post'], 'root_wrappings' => vault_fixture_root_recovery($fx['root_salt'], $codes, $fx['root_secret']));
$r = $call('vault_regenerate_codes', $body);
check(!empty($r->data['second_factor_required']), 'with no answer the confirmation is asked for');
$r = $call('vault_regenerate_codes', $body + array('unlocker' => array('code_kek' => vault_fixture_code_kek($fx['recovery_codes'][0], $fx['root_salt']))));
check(!empty($r->data['second_factor_required']), 'a recovery code is no confirmation here');
$r = $call('vault_regenerate_codes', $body + array('unlocker' => $unlocker($user, $key, $prf)));
check(!empty($r->data['replaced']), 'one answer of a passkey replaces them', json_encode(array($r->error, $r->data)));

section('The last recovery code is kept for the vault');
$uid = (int)$user->key;
harness_defer(function () use ($db, $uid) {
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_usr_user_id = ?')->execute(array($uid));
});
$db->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = TRUE WHERE uew_uev_user_encryption_vault_id = ?
	AND uew_unlocker_type = 'recovery' AND uew_code_index > 1 AND uew_delete_time IS NULL")->execute(array((int)$fx['vault']->key));
$kek = function (int $i) use ($codes, $fx): array { return array('code_kek' => vault_fixture_code_kek($codes['codes'][$i], $fx['root_salt'])); };
check(VaultCeremonies::codesLeft($user) === 2, 'two are left');

// The other one is being spent by a request that has not finished: this one
// has to wait for it, or both would go.
$s = Globalvars::get_instance();
$beside = new PDO('pgsql:host=localhost port=5432 dbname=' . $db->query('SELECT current_database()')->fetchColumn(),
	$s->get_setting('dbusername'), $s->get_setting('dbpassword'), array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$beside->beginTransaction();
$beside->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = TRUE WHERE uew_uev_user_encryption_vault_id = ?
	AND uew_unlocker_type = 'recovery' AND uew_code_index = 0 AND uew_delete_time IS NULL")->execute(array((int)$fx['vault']->key));
$unconfirm();
$db->exec("SET lock_timeout = '400ms'");
$waited = '';
try {
	$call('stepup_recovery_code', $kek(1));
} catch (Throwable $e) {
	$waited = $e->getMessage();
}
$db->exec('SET lock_timeout = 0');
$beside->rollBack();
check(strpos($waited, 'lock timeout') !== false && !$session->has_recent_second_factor() && VaultCeremonies::codesLeft($user) === 2,
	'a second confirmation waits for the first', $waited);

$r = $call('stepup_recovery_code', $kek(0));
check(!empty($r->data['verified']) && $r->data['codes_left'] === 1 && $session->has_recent_second_factor(), 'with two, one confirms', (string)$r->error);
$unconfirm();
$r = $call('stepup_recovery_code', $kek(1));
check($r->error === VaultCeremonies::LAST_CODE_WORDS && !$session->has_recent_second_factor() && VaultCeremonies::codesLeft($user) === 1,
	'the last one is refused, and not spent', (string)$r->error);
$session->stamp_second_factor();   // confirmed another way: an authenticator app
$options = $call('passkey_register_options', array())->data['options'];
$r = $call('passkey_register_verify', array('credential' => $new_key($options, random_bytes(32)), 'label' => 'After the loss', 'unlocker' => $kek(1)));
harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)($r->data['passkey']['pkc_passkey_credential_id'] ?? 0));
check(!empty($r->data['vault_activated']) && VaultCeremonies::codesLeft($user) === 0, 'and it lets a new passkey open the vault',
	json_encode(array($r->error, $r->data['vault_activation_error'] ?? null)));

harness_finish();
