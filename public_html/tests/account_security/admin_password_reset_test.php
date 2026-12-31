<?php
/** @joinery-test
 * name: admin_password_reset
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The recovery path of last resort: resetting a password from the server itself.
 *
 * Every other way back into an account is remote — an email, a passkey, a code.
 * A day-one site holds none of them, and on most cloud providers outbound port
 * 25 is blocked at the account level, so a fresh install cannot even mail a
 * reset link to itself. `maintenance_scripts/sysadmin_tools/reset_admin_password.php`
 * is what stands between a forgotten password and hand-editing Postgres, and it
 * is also what `_site_init.sh` uses to give every fresh site its own admin
 * password instead of a shared default. Both of those make it load-bearing.
 *
 * The tool is exercised as a real subprocess against real accounts, because the
 * thing worth checking is not that the code runs but that a password typed into
 * it actually signs in afterwards.
 *
 * One property is asserted structurally rather than executed: that it refuses to
 * run under a web SAPI. There is no CGI binary here to run it under, so what is
 * checked instead is that no route can reach it — it lives outside the web root
 * and has no twin in utils/. The guard itself is pinned by installer_contract.
 *
 * The first run is the tool as shipped, hashing at full strength. The others
 * hash at a test process's cost (User::password_hash_options()): a full hash
 * and its check take most of a second, and prove nothing more.
 *
 * Run: php tests/account_security/admin_password_reset_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(__DIR__ . '/../lib/vault_fixtures.php');

$tool = dirname(PathHelper::getRootDir()) . '/maintenance_scripts/sysadmin_tools/reset_admin_password.php';

/** Makes the tool hash at a test process's cost. */
const APR_CHEAP_HASH = "<?php define('JOINERY_TEST_FAST_HASH', true);\n";

/**
 * Run the tool with a password handed over in a file, the way callers are
 * expected to (an argument would be visible in ps and in shell history).
 * $prepend: a PHP file run before the tool ('' for none; left out, one that
 * makes its hashes cheap). Returns [exit_code, combined_output].
 */
function apr_run($tool, array $args, $password = null, $prepend = null) {
	static $cheap = null;
	if ($prepend === null) {
		if ($cheap === null) {
			$cheap = tempnam(sys_get_temp_dir(), 'aprc');
			file_put_contents($cheap, APR_CHEAP_HASH);
			harness_defer(function () use ($cheap) { @unlink($cheap); });
		}
		$prepend = $cheap;
	}
	$pw_file = null;
	if ($password !== null) {
		$pw_file = tempnam(sys_get_temp_dir(), 'apr');
		chmod($pw_file, 0600);
		file_put_contents($pw_file, $password . "\n");
		$args[] = '--password-file=' . $pw_file;
	}
	$cmd = escapeshellarg(PHP_BINARY) . ($prepend !== '' ? ' -d auto_prepend_file=' . escapeshellarg($prepend) : '') . ' ' . escapeshellarg($tool);
	foreach ($args as $arg) {
		$cmd .= ' ' . escapeshellarg($arg);
	}
	$out = array();
	$rc = 0;
	exec($cmd . ' 2>&1 < /dev/null', $out, $rc);
	if ($pw_file !== null) {
		@unlink($pw_file);
	}
	return array($rc, implode("\n", $out));
}

/** Re-read a user from the database so we are asserting on stored state. */
function apr_reload($user_id) {
	return new User($user_id, TRUE);
}


section('The tool is where the installer expects it');

check(is_file($tool), 'reset_admin_password.php exists', $tool);
check(strpos(realpath($tool), realpath(PathHelper::getRootDir())) !== 0,
	'it is outside the web root',
	'a password reset under /utils/ would be one forgotten permission check from an account takeover');
check(!file_exists(PathHelper::getIncludePath('utils/reset_admin_password.php')),
	'there is no web-routable copy of it');


section('A reset produces a password that works');

$target = make_user('ResetTarget', 10);
$target_email = $target->get('usr_email');
$new_password = 'HarnessReset_' . bin2hex(random_bytes(6));

list($rc, $out) = apr_run($tool, array('--email=' . $target_email, '--yes'), $new_password, '');
check($rc === 0, 'the tool exits cleanly', $out);

$reloaded = apr_reload($target->key);
check($reloaded->check_password($new_password), 'the new password authenticates');
check(!password_needs_rehash((string)$reloaded->get('usr_password'), PASSWORD_ARGON2ID), 'and is stored at full strength');
check((bool)$reloaded->get('usr_force_password_change'),
	'the account is flagged to choose a new password at next sign-in',
	'what is typed here is a way in, not a permanent credential');

// A password the owner chose on a deploy form is theirs to keep: the install
// passes --chosen and the account is NOT flagged (a tester was made to replace
// a password they had picked a minute earlier).
$chosen_password = 'HarnessChosen_' . bin2hex(random_bytes(6));
list($rc, $out) = apr_run($tool, array('--email=' . $target_email, '--chosen', '--yes'), $chosen_password);
check($rc === 0, '--chosen exits cleanly', $out);
$reloaded = apr_reload($target->key);
check($reloaded->check_password($chosen_password), 'the chosen password authenticates');
check(!(bool)$reloaded->get('usr_force_password_change'),
	'with --chosen the account is not flagged for a change at next sign-in');


section('On a site still being installed, and when it fails');

// An install sets the admin password before it installs the Composer packages.
$prepend = tempnam(sys_get_temp_dir(), 'aprp');
harness_defer(function () use ($prepend) { @unlink($prepend); });
$no_packages = APR_CHEAP_HASH . 'require_once(' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ");\n"
	. "PathHelper::setComposerVendorPath('/nonexistent/vendor');\n";
file_put_contents($prepend, $no_packages);
$early_password = 'HarnessEarly_' . bin2hex(random_bytes(6));
list($rc, $out) = apr_run($tool, array('--email=' . $target_email, '--yes'), $early_password, $prepend);
check($rc === 0, 'the reset needs no Composer package', $out);
check(apr_reload($target->key)->check_password($early_password), 'and the password authenticates');

// The installer sets the owner's address in the same run.
$owner_email = 'harness_owner_' . bin2hex(random_bytes(4)) . '@' . substr(strrchr($target_email, '@'), 1);
list($rc, $out) = apr_run($tool, array('--user-id=' . $target->key, '--set-email=' . $owner_email, '--yes'), $early_password . 'b', $prepend);
$after = apr_reload($target->key);
check($rc === 0 && $after->check_password($early_password . 'b') && $after->get('usr_email') === $owner_email, 'nor does one that sets the address too', $out);
list($rc, $out) = apr_run($tool, array('--user-id=' . $target->key, '--set-email=' . $target_email, '--yes'), $early_password, $prepend);
check($rc === 0 && apr_reload($target->key)->check_password($early_password), 'fixture: the address and the password are put back', $out);

// The save's last step, signing the other sessions out, logs its own failure
// and carries on. PostgreSQL then writes nothing at the commit, and the commit
// does not say so. A temporary table of the same name makes that step fail.
file_put_contents($prepend, $no_packages . "class Activation { public static function endAccountLinks(\$id) {\n"
	. "\tDbConnector::get_instance()->get_db_link()->exec('CREATE TEMP TABLE usr_users (usr_user_id int)');\n} }\n");
list($rc, $out) = apr_run($tool, array('--email=' . $target_email, '--yes'), 'HarnessQuiet_1234', $prepend);
check(!apr_reload($target->key)->check_password('HarnessQuiet_1234'), 'fixture: a step that failed quietly took the new password with it', $out);
check($rc !== 0 && strpos($out, 'Password reset for') === false, 'and the tool does not say the password was set', $out);

// A step after the row is written fails.
file_put_contents($prepend, $no_packages . 'require_once(PathHelper::getIncludePath(\'includes/ClassAutoloader.php\'));' . "\n"
	. "class Activation { public static function endAccountLinks(\$id) { throw new Error('the links were not ended'); } }\n");
list($rc, $out) = apr_run($tool, array('--email=' . $target_email, '--yes'), 'HarnessLost_1234', $prepend);
check($rc !== 0 && strpos($out, 'ERROR: the links were not ended') !== false, 'a reset that fails says why', $out);
check(apr_reload($target->key)->check_password($early_password), 'and leaves the password as it was');


section('The account is chosen deliberately');

list($rc, $out) = apr_run($tool, array('--email=nobody-' . bin2hex(random_bytes(4)) . '@invalid.test', '--yes'), 'Whatever_123');
check($rc !== 0, 'an unknown address is refused');
check(stripos($out, 'no account found') !== false, 'and says so plainly', $out);

// A second superadmin makes "the sole permission-10 account" ambiguous. Guessing
// there would reset the wrong person's password, so it must refuse.
$second_admin = make_user('ResetOther', 10);
list($rc, $out) = apr_run($tool, array('--yes'), 'Whatever_123');
check($rc !== 0, 'with no --email and several superadmins, it refuses rather than guessing');
check(stripos($out, 'permission-10 accounts') !== false, 'and lists the candidates', $out);

$untouched = apr_reload($second_admin->key);
check($untouched->check_password('TestPassword_ResetOther'),
	'the ambiguous run changed nothing');


section('The password never becomes an argument');

list($rc, $out) = apr_run($tool, array('--email=' . $target_email, '--yes', 'SomePassword_123'));
check($rc !== 0, 'a positional password is rejected outright');
check(stripos($out, 'never passed on the command line') !== false,
	'and explains why', $out);


section('The second factor survives unless you say otherwise');

/** The user's live passkeys. */
$passkeys = function (User $user): int {
	return (new MultiPasskey(array('user_id' => (int)$user->key, 'any_domain' => true)))->count_all();
};
// It holds a vault that its 10 recovery codes open without the passkeys.
$held = vault_fixture_vault('ResetFactored');
$factored = $held['user'];
$factored->set('usr_totp_secret', 'JBSWY3DPEHPK3PXP');
$factored->set('usr_totp_enabled_time', gmdate('Y-m-d H:i:s'));
$factored->set('usr_second_factor_hmac_key', bin2hex(random_bytes(64)));
$factored->save();
vault_fixture_passkey((int)$factored->key, 'Another');
$hmac_before = apr_reload($factored->key)->get('usr_second_factor_hmac_key');

// Someone who lost a password may still hold their authenticator. Wiping it as
// a side effect of a routine reset would be a downgrade nobody asked for.
list($rc, $out) = apr_run($tool, array('--email=' . $factored->get('usr_email'), '--yes'), 'FirstReset_' . bin2hex(random_bytes(4)));
check($rc === 0, 'a plain reset succeeds on an account with TOTP', $out);

$after_plain = apr_reload($factored->key);
check($after_plain->get('usr_totp_secret') !== null && $after_plain->get('usr_totp_secret') !== '',
	'TOTP is still enrolled');
check($after_plain->get('usr_second_factor_hmac_key') === $hmac_before,
	'trusted devices stay trusted');
check($passkeys($factored) === 2, 'the passkeys are still there');
check(strpos($out, 'Second factor left on') !== false, 'and it says sign-in still asks for one of them', $out);

// The other half of the story: same phone, same laptop, both gone. Then the
// factor has to go too, or the reset does not actually restore access. An
// earlier waiver is running.
$after_plain->set('usr_factor_recovery_until', gmdate('Y-m-d H:i:s', time() + 86400));
$after_plain->save();
list($rc, $out) = apr_run($tool,
	array('--email=' . $factored->get('usr_email'), '--clear-second-factor', '--yes'),
	'SecondReset_' . bin2hex(random_bytes(4)));
check($rc === 0, '--clear-second-factor succeeds', $out);

$after_clear = apr_reload($factored->key);
check($after_clear->get('usr_totp_secret') === null || $after_clear->get('usr_totp_secret') === '',
	'TOTP is cleared');
check($after_clear->get('usr_totp_enabled_time') === null,
	'and no longer counts as enrolled');
check($after_clear->get('usr_second_factor_hmac_key') !== $hmac_before,
	'every trusted device is signed out of the skip-second-factor grant');
// Sign-in asks for a passkey as it asks for a code, so one left behind would
// leave the person outside with their new password.
check($passkeys($factored) === 0, 'the passkeys are gone too', $out);
check(strpos($out, '2 passkey(s) removed') !== false, 'and it says how many', $out);
$left = (new MultiUserEncryptionWrapping(array('credential_id' => (int)$held['passkey']->key)))->count_all();
check($left === 0, 'and the way into the vault each one held goes with it', 'left=' . $left);
check(!Login2fa::owesFactor($after_clear), 'the new password signs in on its own');
check(!DnsRecovery::factorWaived($after_clear), 'and an earlier waiver does not hold them to a new app: no factor is left to get past');
check((int)$after_clear->get('usr_session_generation') > (int)$after_plain->get('usr_session_generation'),
	'every browser signed in before is signed out, and any vault it had open ends');


section('Passkeys encrypted content still needs are kept, and the person gets in');

// The first one is in the person's hand and the newer one is lost: the tool
// cannot tell, so it keeps both. The one that opens nothing goes.
$sealed = vault_fixture_vault('ResetVault');
$id = (int)$sealed['user']->key;
$newer = vault_fixture_passkey($id, 'YubiKey, lost');
foreach (new MultiUserEncryptionVault(array('user_id' => $id)) as $vault) {
	UserEncryptionWrapping::reserve((int)$vault->key, UserEncryptionWrapping::TYPE_PASSKEY, (int)$newer->key, 'YubiKey, lost')
		->storeWrapped('STAND_IN_' . bin2hex(random_bytes(16)));
}
vault_fixture_passkey($id, 'Signs in only');
DbConnector::get_instance()->get_db_link()->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = (uew_code_index >= 2)
	WHERE uew_unlocker_type = 'recovery' AND uew_uev_user_encryption_vault_id IN
		(SELECT uev_user_encryption_vault_id FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ?)")->execute(array($id));
list($rc, $out) = apr_run($tool, array('--user-id=' . $id, '--clear-second-factor', '--yes'), 'ThirdReset_' . bin2hex(random_bytes(4)));
check($rc === 0 && $passkeys($sealed['user']) === 2, 'with 2 recovery codes left both that open it stay', $out);
check(strpos($out, 'Kept: "' . $sealed['passkey']->get('pkc_label') . '", "YubiKey, lost".') !== false
	&& strpos($out, '1 passkey(s) removed') !== false, 'they are named, and the one that opens nothing is removed', $out);
$after = apr_reload($id);
check(!Login2fa::owesFactor($after) && DnsRecovery::factorWaived($after), 'the password signs in past them, held to setting up an app');
DnsRecovery::notePasskeyProved($sealed['passkey']);
$after = apr_reload($id);
check(!DnsRecovery::factorWaived($after) && Login2fa::owesFactor($after),
	'confirming with the one they still have ends that: sign-in asks for a passkey again');

harness_finish();
