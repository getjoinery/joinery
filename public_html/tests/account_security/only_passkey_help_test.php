<?php
/** @joinery-test
 * name: only_passkey_help
 * tier: db
 * env: any
 * needs: [db]
 */
/**
 * What the pages say to an account whose only second factor is a passkey.
 *
 * Adding a first passkey makes sign-in ask for it, so a person who loses it
 * (deleted from a password manager, a broken phone) is out. Each page that asks
 * for it says how to get back in, the pages that show it say to add another,
 * the confirmation page names the passkeys that can answer (a new key about to
 * be added cannot), and the setup wizard says which passkeys can hold an
 * encryption key before one is chosen, not after.
 *
 * Run: php tests/run.php db --only=tests/account_security/only_passkey_help_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');

$member = make_user('OnlyPasskey');
vault_fixture_passkey((int)$member->key, 'Bitwarden <laptop>');
$admin = make_user('OnlyPasskeyAdmin', 10);
vault_fixture_passkey((int)$admin->key, 'Admin key');
$both = make_user('PasskeyAndApp');
vault_fixture_passkey((int)$both->key, 'Phone');
$both->enable_totp('JBSWY3DPEHPK3PXP');
$fresh = make_user('NoPasskey');
$pair = make_user('TouchKeyAndPasskey');

$on = array('settings' => array('passkeys_enabled' => '1'));
$page = function (string $path, User $user, string $uri, array $get = array()) use (&$on): string {
	list($out, , $err) = harness_page_in_child($path, $on + array('uri' => $uri, 'get' => $get, 'user' => (int)$user->key,
		'level' => (int)$user->get('usr_permission')));
	return html_entity_decode($out !== '' ? $out : $err, ENT_QUOTES);
};
/** The sign-in confirmation page, for an account whose password was just accepted. */
$confirm = function (User $user) use (&$on): string {
	list($out, , $err) = harness_page_in_child('', $on + array('uri' => '/verify-totp', 'code' =>
		'$_SESSION["totp_pending_user_id"] = ' . (int)$user->key . '; $_SESSION["totp_pending_expires"] = time() + 600; $_SESSION["totp_pending_generation"] = ' . (int)$user->get('usr_session_generation') . ';'
		. ' require(PathHelper::getIncludePath("views/verify-totp.php"));'));
	return html_entity_decode($out !== '' ? $out : $err, ENT_QUOTES);
};
$tool = 'reset_admin_password.php --clear-second-factor';

section('Signing in: the page that asks for the passkey says what to do without it');
$out = $confirm($member);
check(strpos($out, 'login-2fa-passkey-btn') !== false, 'the page asks for the passkey', substr(strip_tags($out), -300));
check(strpos($out, 'Ask this site\'s administrator to let you back in') !== false, 'a member is told who can help');
check(strpos($out, $tool) === false, 'and nothing about the server');
check(strpos($confirm($admin), $tool) !== false, 'an administrator is told of the server\'s tool');
$on['settings']['hosted_plan_state'] = 'subscribed';
$out = $confirm($admin);
check(strpos($out, 'contact support') !== false && strpos($out, $tool) === false, 'but not on a hosted site, where there is no server to run it on');
unset($on['settings']['hosted_plan_state']);
$out = $confirm($both);
check(strpos($out, 'Lost access to your authenticator?') !== false && strpos($out, 'Lost your passkey?') === false,
	'an account with an authenticator app keeps the backup-code words');

section('Confirming a sensitive change');
$out = $page('views/profile/verify-stepup.php', $member, '/profile/verify-stepup', array('return' => '/profile/security'));
check(strpos($out, 'Use a passkey this account already has: Bitwarden <laptop>.') !== false, 'the page names the passkey that can answer',
	substr(strip_tags($out), 0, 300));
check(strpos($out, 'A new one you are about to add can\'t confirm this.') !== false, 'and says a new one cannot');
check(strpos($out, 'Lost your passkey?') !== false, 'and what to do when it is lost');
check(strpos($page('views/profile/verify-stepup.php', $both, '/profile/verify-stepup'), 'Lost your passkey?') === false,
	'an account with an authenticator app confirms with that instead');

$old_key = vault_fixture_passkey((int)$pair->key, 'Old touch key');
$old_key->set('pkc_source_json', '{"uvInitialized":false}');
$old_key->set('pkc_attachment', 'cross-platform');
$old_key->save();
vault_fixture_passkey((int)$pair->key, 'Laptop');
check(strpos($page('views/profile/verify-stepup.php', $pair, '/profile/verify-stepup'), 'already has: Laptop.') !== false,
	'a key that can only be touched is not named: it cannot confirm');

section('One passkey and nothing else: add another');
$words = 'This passkey is the only one on your account.';
check(strpos($page('views/profile/security.php', $member, '/profile/security'), $words) !== false, 'the security page says so');
check(strpos($page('views/profile/security.php', $both, '/profile/security'), $words) === false, 'not to an account with an app too');
check(strpos($page('views/setup.php', $member, '/setup', array('step' => 'signin_security')), $words) !== false, 'and so does the setup wizard');

section('The wizard says which passkeys can hold a key before one is added');
$out = $page('views/setup.php', $fresh, '/setup', array('step' => 'signin_security'));
check(strpos($out, 'setup-pk-add') !== false && strpos($out, 'YubiKey 5 with a PIN set') !== false
	&& strpos($out, 'usually can only sign you in') !== false, 'above its Add a passkey button', substr(strip_tags($out), 0, 400));

harness_finish();
