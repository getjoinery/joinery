<?php
/** @joinery-test
 * name: totp_enroll_stepup
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Adding an authenticator app to an account that already holds a second factor
 * asks for that factor first.
 *
 * Every step-up gate accepts any factor the account holds. So if a signed-in
 * session could enroll an app without proving the passkey the account already
 * has, a stolen session would enroll its own app and then confirm everything
 * with it: add a passkey, revoke the owner's, change the password. An account
 * with no factor has nothing to prove and enrolls freely.
 *
 * Run: php tests/account_security/totp_enroll_stepup_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
require_once(PathHelper::getIncludePath('logic/security_logic.php'));

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('authenticator enrolment step-up suite', 'no session could be started on the CLI');
	harness_finish();
}

harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');

$session = SessionControl::get_instance();
$_SERVER['REQUEST_METHOD'] = 'POST';   // what is asked of the page here is asked by its buttons

/** Where a result redirects to, or '' when it renders. */
function tes_redirect(LogicResult $r): string {
	return (string)($r->redirect ?? '');
}

// ---------------------------------------------------------------------------
section('An account holding a passkey proves it before an app is set up');

$holder = make_user('TesHolder');
vault_fixture_passkey((int)$holder->key, 'Enrolment step-up probe');
$session->store_session_variables($holder);
unset($_SESSION['totp_setup_secret']);

$r = security_logic(array('action' => 'start_enable'));
check(strpos(tes_redirect($r), '/profile/verify-stepup') === 0,
	'starting setup without a recent confirmation goes to the step-up page', 'redirect: ' . tes_redirect($r));
check(empty($_SESSION['totp_setup_secret']), 'no setup secret was made');

// A setup the owner began and left is not something a session thief can finish:
// a wrong code would otherwise re-show the pending secret.
$_SESSION['totp_setup_secret'] = 'JBSWY3DPEHPK3PXP';
$r = security_logic(array('action' => 'confirm_enable', 'totp_code' => '000000'));
check(strpos(tes_redirect($r), '/profile/verify-stepup') === 0,
	'confirming setup without a recent confirmation goes to the step-up page', 'redirect: ' . tes_redirect($r));
$holder->load();
check(!$holder->has_totp_enabled(), 'no app was enrolled');
unset($_SESSION['totp_setup_secret']);

$session->stamp_second_factor();
$r = security_logic(array('action' => 'start_enable'));
check(tes_redirect($r) === '' && !empty($_SESSION['totp_setup_secret']),
	'with a recent confirmation, setup starts', 'redirect: ' . tes_redirect($r));
unset($_SESSION['totp_setup_secret']);

// ---------------------------------------------------------------------------
section('An account with no factor enrolls freely');

$plain = make_user('TesPlain');
$session->store_session_variables($plain);
$r = security_logic(array('action' => 'start_enable'));
check(tes_redirect($r) === '' && !empty($_SESSION['totp_setup_secret']),
	'setup starts with nothing to prove', 'redirect: ' . tes_redirect($r));
unset($_SESSION['totp_setup_secret']);

harness_finish();
