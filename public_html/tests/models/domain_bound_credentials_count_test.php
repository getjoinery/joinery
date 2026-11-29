<?php
/** @joinery-test
 * name: domain_bound_credentials_count
 * tier: test-db
 * env: any
 * needs: []
 * covers: [public_html/includes/DomainBoundCredentials.php]
 */
/**
 * DomainBoundCredentials::count() over fixture rows: who a domain change
 * blocks from signing in, who an administrator could not help afterwards (the
 * unlocker floor), and whose sealed data only passkeys open, counted per vault
 * and per current key generation. Rows go in inside a transaction that is
 * rolled back; the counts are read as changes from what the database already
 * held. That assumes no other suite commits a passkey or a vault to the test
 * database between the two reads: test-db suites run one at a time (only the
 * safe tier's parallel pool runs side by side, docs/testing.md), so they do.
 *
 * Run: php tests/run.php test-db --filter=domain_bound_credentials_count
 *
 * @version 1.3 - count() for a named domain: a restore under a new name counts the backup's passkeys
 * @version 1.2 - reenroll_users in place of the blocked and stuck groups
 * @version 1.1 - a passkey made for another domain is not counted (pk7)
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$suffix = substr(md5((string)microtime(true)), 0, 6);
$users = array();
foreach (array('pk1', 'pk2', 'pk3', 'pk4', 'pk5', 'pk6', 'pk7') as $label) {
	$users[$label] = make_user_row('dbc' . $label . $suffix);
}
$passkeys_on = (bool)Globalvars::get_instance()->get_setting('passkeys_enabled');

$before = DomainBoundCredentials::count();
$old_before = DomainBoundCredentials::count('old-domain.example');
$db->beginTransaction();
try {
	$user_update = $db->prepare('UPDATE usr_users SET usr_totp_enabled_time = ?, usr_2fa_cadence = ?, usr_is_machine = ? WHERE usr_user_id = ?');
	$add_passkey = $db->prepare("INSERT INTO pkc_passkey_credentials (pkc_usr_user_id, pkc_credential_id, pkc_source_json, pkc_rp_id)
		VALUES (?, ?, '{}', ?) RETURNING pkc_passkey_credential_id");
	$add_vault = $db->prepare("INSERT INTO uev_user_encryption_vaults (uev_usr_user_id, uev_scope, uev_public_key, uev_salt, uev_key_generation)
		VALUES (?, ?, 'pk', 'salt', ?) RETURNING uev_user_encryption_vault_id");
	$add_wrap = $db->prepare("INSERT INTO uew_user_encryption_wrappings (uew_uev_user_encryption_vault_id, uew_unlocker_type,
		uew_pkc_passkey_credential_id, uew_wrapped_secret_key, uew_key_generation, uew_is_used) VALUES (?, ?, ?, ?, ?, ?)");
	$passkey = function (User $u, ?string $rp = null) use ($add_passkey, $suffix): int {
		$add_passkey->execute(array($u->key, 'cred-' . $u->key . '-' . $suffix, $rp ?? Passkey::current_rp_id()));
		return (int)$add_passkey->fetchColumn();
	};
	$vault = function (User $u, string $scope, int $gen = 1) use ($add_vault): int {
		$add_vault->execute(array($u->key, $scope, $gen));
		return (int)$add_vault->fetchColumn();
	};
	$wrap = function (int $vault_id, string $type, ?int $cred = null, int $gen = 1, bool $used = false, string $secret = 'sealed') use ($add_wrap) {
		$add_wrap->execute(array($vault_id, $type, $cred, $secret, $gen, $used ? 'true' : 'false'));
	};
	$now = gmdate('Y-m-d H:i:s');

	// pk1: passkey only, asked every sign-in, vault with a passkey and 3 unused codes.
	$user_update->execute(array(null, 'every_login', 'false', $users['pk1']->key));
	$c = $passkey($users['pk1']);
	$v = $vault($users['pk1'], 'user');
	$wrap($v, 'passkey', $c);
	for ($i = 0; $i < 3; $i++) { $wrap($v, 'recovery'); }

	// pk2: the same with 1 unused code (and 1 used): an administrator could not remove the passkey.
	$user_update->execute(array(null, 'every_login', 'false', $users['pk2']->key));
	$c = $passkey($users['pk2']);
	$v = $vault($users['pk2'], 'user');
	$wrap($v, 'passkey', $c);
	$wrap($v, 'recovery');
	$wrap($v, 'recovery', null, 1, true);

	// pk3: has an authenticator app; a passphrase on one vault, only a passkey on the other.
	$user_update->execute(array($now, 'every_login', 'false', $users['pk3']->key));
	$c = $passkey($users['pk3']);
	$v1 = $vault($users['pk3'], 'user');
	$wrap($v1, 'passphrase');
	$wrap($v1, 'passkey', $c);
	$v2 = $vault($users['pk3'], 'root');
	$wrap($v2, 'passkey', $c);

	// pk4: no authenticator app but asked only for sensitive actions: signs in with a password.
	$user_update->execute(array(null, 'sensitive_only', 'false', $users['pk4']->key));
	$passkey($users['pk4']);

	// pk5: a machine account: never counted.
	$user_update->execute(array(null, 'every_login', 'true', $users['pk5']->key));
	$passkey($users['pk5']);

	// pk6: authenticator app; its vault's only other unlock is a recovery code for the NEXT key generation.
	$user_update->execute(array($now, 'every_login', 'false', $users['pk6']->key));
	$c = $passkey($users['pk6']);
	$v = $vault($users['pk6'], 'user', 1);
	$wrap($v, 'passkey', $c, 1);
	$wrap($v, 'recovery', null, 2);
	$wrap($v, 'passphrase', null, 1, false, 'scrubbed');

	// pk7: no authenticator app, every sign-in, a passkey made for a domain the
	// site has moved off and a vault only it opens: nothing here, it is already dead.
	$user_update->execute(array(null, 'every_login', 'false', $users['pk7']->key));
	$c = $passkey($users['pk7'], 'old-domain.example');
	$v = $vault($users['pk7'], 'user');
	$wrap($v, 'passkey', $c);

	$after = DomainBoundCredentials::count();
	$old_after = DomainBoundCredentials::count('HTTPS://Old-Domain.Example/');
} finally {
	$db->rollBack();
}

$delta = function (string $key) use ($before, $after): int { return $after[$key] - $before[$key]; };

section('Who holds a passkey');
check($delta('passkeys') === 5, 'five passkeys counted: the machine account\'s and one made for another domain left out (got ' . $delta('passkeys') . ')');
check($delta('passkey_users') === 5, 'five people (got ' . $delta('passkey_users') . ')');

section('Who must add a new factor after the move');
if ($passkeys_on) {
	check($delta('reenroll_users') === 3, 'pk1, pk2 and pk4: no authenticator app, whatever their sign-in cadence (got ' . $delta('reenroll_users') . ')');
} else {
	check($delta('reenroll_users') === 0, 'passkeys are off on this site, so no passkey is anyone\'s second factor');
}

section('Whose sealed data only a passkey opens');
check($delta('vault_passkey_users') === 4, 'pk1, pk2, pk3, pk6 unlock with a passkey (got ' . $delta('vault_passkey_users') . ')');
check($delta('vault_lost_users') === 2, 'pk3 (passphrase on another vault only) and pk6 (codes for the next generation only, passphrase scrubbed) (got ' . $delta('vault_lost_users') . ')');

section('Counted for a named domain (a restore under a new name)');
check($old_after['passkeys'] - $old_before['passkeys'] === 1,
	'pk7\'s passkey counts for the domain it was made on, named in any case with its scheme (got '
	. ($old_after['passkeys'] - $old_before['passkeys']) . ')');
check($old_after['vault_lost_users'] - $old_before['vault_lost_users'] === 1, 'and so does the vault only it opens');

harness_finish();
