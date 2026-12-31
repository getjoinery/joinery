<?php
/** @joinery-test
 * name: stepup_recovery_code
 * tier: db
 * env: any
 * needs: [db]
 */
/**
 * A vault recovery code confirms a signed-in person (/profile/verify-stepup).
 *
 * The account here holds a vault, one passkey that is not at hand and no
 * authenticator app. Without this door it could never remove that passkey. The
 * code is spent, once, with its root twin; the session is confirmed; and
 * nothing else happens: no vault opens and no window anywhere is ended, which
 * is what unlocking with a code does. A session held to adding a new factor,
 * and the review of a DNS recovery, are not offered it.
 *
 * Run: php tests/run.php db --only=tests/account_security/stepup_recovery_code_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');
require_once(PathHelper::getIncludePath('logic/stepup_recovery_code_logic.php'));
require_once(PathHelper::getIncludePath('logic/passkey_stepup_options_logic.php'));
require_once(PathHelper::getIncludePath('logic/passkey_revoke_logic.php'));

if (!vault_ensure_session()) {
	harness_skip('step-up by recovery code', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');

$db = DbConnector::get_instance()->get_db_link();
$fx = vault_fixture_vault('StepupCode');
$user = $fx['user'];
$uid = (int)$user->key;
$other = vault_fixture_vault('StepupCodeOther');
$plain = make_user('StepupNoVault');
vault_fixture_passkey((int)$plain->key, 'Phone');
$ids = array($uid, (int)$other['user']->key);
harness_defer(function () use ($db, $ids) {
	foreach ($ids as $id) {
		VaultUnlock::lockAll($id);
		$db->prepare('DELETE FROM rql_request_logs WHERE rql_usr_user_id = ?')->execute(array($id));
	}
	$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
});
$session = SessionControl::get_instance();
$session->store_session_variables($user);
$kek = function (int $i) use ($fx): array { return array('code_kek' => vault_fixture_code_kek($fx['recovery_codes'][$i], $fx['root_salt'])); };
/** Unused codes of a scope's vault. */
$unused = function (string $scope) use ($db, $uid): int {
	$q = $db->prepare("SELECT count(*) FROM uew_user_encryption_wrappings JOIN uev_user_encryption_vaults
		ON uev_user_encryption_vault_id = uew_uev_user_encryption_vault_id
		WHERE uev_usr_user_id = ? AND uev_scope = ? AND uew_unlocker_type = 'recovery' AND NOT COALESCE(uew_is_used, false) AND uew_delete_time IS NULL");
	$q->execute(array($uid, $scope));
	return (int)$q->fetchColumn();
};

section('Before: the passkey that is not at hand cannot be removed');
$r = passkey_revoke_logic(array('credential_id' => (int)$fx['passkey']->key));
check(!empty($r->data['second_factor_required']), 'removing it asks for a confirmation', json_encode(array($r->error, $r->data)));
$r = passkey_stepup_options_logic(array());
check(($r->data['passkeys'] ?? null) === array('Vault Test Passkey') && ($r->data['unfamiliar'] ?? '') === Passkey::UNFAMILIAR_WORDS,
	'the page is given the names of the passkeys that can answer', json_encode(array($r->error, $r->data['passkeys'] ?? null)));

$where = function (?string $transports, string $source) use ($plain): bool {
	$p = new Passkey(NULL);
	$p->set('pkc_usr_user_id', (int)$plain->key);
	$p->set('pkc_transports', $transports);
	$p->set('pkc_source_json', $source);
	return $p->only_on_its_device();
};
check($where('["internal"]', '{"backupEligible":false}'), 'a passkey built into one computer is known to be only there');
check(!$where('["internal","hybrid"]', '{"backupEligible":true}') && !$where('["internal","hybrid"]', '{"backupEligible":false}'),
	'not one a password manager copies, nor a phone\'s that a code reaches');
check(!$where('["nfc","usb"]', '{"backupEligible":false}'), 'nor a security key, which goes where its owner goes');
check(!$where(null, '{}') && !$where('["internal"]', '{}'), 'and nothing is claimed where the browser did not say');
$fx['passkey']->set('pkc_transports', '["internal"]');
$fx['passkey']->set('pkc_source_json', '{"backupEligible":false}');
$fx['passkey']->save();
check((passkey_stepup_options_logic(array())->data['passkeys'] ?? null) === array('Vault Test Passkey (only on the device it was added on)'),
	'and its name says so');

section('What is refused spends nothing and confirms nothing');
foreach (array(
	'no code at all'                    => array(),
	'the code itself, not its key'      => array('code' => $fx['recovery_codes'][0], 'code_kek' => $fx['recovery_codes'][0]),
	'a key no code makes'               => array('code_kek' => SealedBox::b64url(random_bytes(32))),
	'a code of another account'         => array('code_kek' => vault_fixture_code_kek($other['recovery_codes'][0], $other['root_salt'])),
) as $what => $input) {
	$r = stepup_recovery_code_logic($input);
	check($r->error !== null && !$session->has_recent_second_factor() && $unused('user') === 10, $what, (string)$r->error);
}

section('A code confirms, once');
vault_fixture_open_window($uid, (new SealedBox())->generateKeypair()['secret']);
check(VaultUnlock::isOpen($uid), 'the vault is open in this session');
$r = stepup_recovery_code_logic($kek(0));
check($r->error === null && !empty($r->data['verified']) && $session->has_recent_second_factor(), 'the session is confirmed', (string)$r->error);
check($r->data['codes_left'] === 9 && $unused('user') === 9 && $unused('root') === 9, 'the code is spent with its root twin, and the count is told',
	json_encode(array($r->data, $unused('user'), $unused('root'))));
check(VaultUnlock::isOpen($uid), 'the open window is left alone');
$q = $db->prepare("SELECT count(*) FROM rql_request_logs WHERE rql_usr_user_id = ? AND rql_feature = 'vault_unlock_recovery' AND rql_action = 'stepup' AND rql_was_success");
$q->execute(array($uid));
check((int)$q->fetchColumn() === 1, 'and it is in the request log');
$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
$r = stepup_recovery_code_logic($kek(0));
check($r->error !== null && !$session->has_recent_second_factor() && $unused('user') === 9, 'the same code does not confirm again', (string)$r->error);

section('With the vault shut it stays shut');
VaultUnlock::lockAll($uid);
$r = stepup_recovery_code_logic($kek(1));
check($r->error === null && $session->has_recent_second_factor() && !VaultUnlock::isOpen($uid), 'confirmed, and no window opens', (string)$r->error);
$r = passkey_revoke_logic(array('credential_id' => (int)$fx['passkey']->key));
check(empty($r->data['second_factor_required']), 'removing the passkey asks for no other confirmation', json_encode(array($r->error, $r->data)));

section('Wrong codes count with those of unlocking');
$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
$left = $unused('user');
$last = null;
for ($i = 0; $i < 11 && strpos((string)$last, 'Too many') === false; $i++) {
	$last = stepup_recovery_code_logic(array('code_kek' => SealedBox::b64url(random_bytes(32))))->error;
}
check(strpos((string)$last, 'Too many attempts') === 0, 'the wrong ones run out', (string)$last);
$r = stepup_recovery_code_logic($kek(2));
check($r->error !== null && $unused('user') === $left, 'and then a right one is not tried, so it is not spent', (string)$r->error);
require_once(PathHelper::getIncludePath('logic/vault_unlock_recovery_logic.php'));
check(strpos((string)vault_unlock_recovery_logic($kek(2))->error, 'Too many attempts') === 0, 'unlocking counts them too');
$db->prepare("DELETE FROM rql_request_logs WHERE rql_usr_user_id = ?")->execute(array($uid));

section('Who may ask');
$auth = stepup_recovery_code_logic_descriptor();
check(!empty($auth['requires_session']) && !empty($auth['auth']['requires_browser_session']), 'a signed-in browser session only');
check(!in_array('stepup_recovery_code', AccountHold::ENROLLING_ACTIONS, true), 'not one held to adding a new second factor');

section('The page');
$page = function (User $who, string $return = '/profile/security'): string {
	list($out, , $err) = harness_page_in_child('views/profile/verify-stepup.php', array('settings' => array('passkeys_enabled' => '1'),
		'uri' => '/profile/verify-stepup', 'get' => array('return' => $return), 'user' => (int)$who->key, 'level' => 0));
	return html_entity_decode($out !== '' ? $out : $err, ENT_QUOTES);
};
$out = $page($other['user']);
check(strpos($out, 'id="stepup-code-btn"') !== false && strpos($out, 'you have 10 left') !== false, 'offers a code and says how many are left', substr(strip_tags($out), 0, 300));
check(strpos($out, 'vault-keyring.js') !== false && strpos($out, 'passkey-pages.js') !== false, 'with the scripts that derive its key');
check(strpos($out, Passkey::UNFAMILIAR_WORDS) !== false, 'says what a key that does not look familiar means');
check(strpos($out, 'Lost your passkey?') === false, 'and does not send the person to an administrator');
$out = $page($plain);
check(strpos($out, 'stepup-passkey-btn') !== false && strpos($out, 'stepup-code-btn') === false && strpos($out, 'Lost your passkey?') !== false,
	'an account with no vault is offered none, and told who can help');
$leave = function (int $n) use ($db, $other): void {
	$db->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = (uew_code_index >= ?) WHERE uew_uev_user_encryption_vault_id = ?
		AND uew_unlocker_type = 'recovery' AND uew_delete_time IS NULL")->execute(array($n, (int)$other['vault']->key));
};
$leave(2);
check(strpos($page($other['user']), 'you have 2 left') !== false, 'with two codes left one is offered');
$leave(1);
$out = $page($other['user']);
check(strpos($out, 'stepup-code-btn') === false && strpos($out, VaultCeremonies::LAST_CODE_WORDS) !== false && strpos($out, 'Lost your passkey?') !== false,
	'with one it is not: the page says why, and who can help');
$leave(10);
$waived = $other['user'];
$db->prepare('UPDATE usr_users SET usr_factor_recovery_until = ? WHERE usr_user_id = ?')->execute(array(gmdate('Y-m-d H:i:s', time() + 86400), (int)$waived->key));
check(strpos($page($waived), 'stepup-code-btn') === false, 'nor is a session held to adding a new factor');
$db->prepare('UPDATE usr_users SET usr_factor_recovery_until = NULL, usr_dns_recovered_until = ? WHERE usr_user_id = ?')
	->execute(array(gmdate('Y-m-d H:i:s', time() + 20 * 86400), (int)$waived->key));
check(strpos($page($waived), 'stepup-code-btn') !== false && strpos($page($waived, DnsRecoveryNotice::REVIEW_URL), 'stepup-code-btn') === false,
	'nor is the review of a DNS recovery, which wants a passkey from before it');

harness_finish();
