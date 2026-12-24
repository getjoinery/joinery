<?php
/**
 * The member the sign-in gates suite signs in as (phase2_gate.sh,
 * SignInGatesUITests): their authenticator app is asked at every sign-in, and
 * they owe a new password. Deleted by the gate when it ends.
 *
 * Usage:
 *   php signin_gates_fixture.php make         prints "email=", "password=" and "code=" (a backup code), a line each
 *   php signin_gates_fixture.php drop <email> deletes that member
 *
 * @version 1.0.0
 */
require_once(__DIR__ . '/../api/api_test_harness.php');
harness_require_debug_mode();

const SIGNIN_GATES_DOMAIN = '@signin-gates.example';

$cmd = $argv[1] ?? '';
if ($cmd === 'make') {
	$mark = bin2hex(random_bytes(5));
	$password = 'Gate_' . bin2hex(random_bytes(9));
	$user = new User(NULL);
	$user->set('usr_first_name', 'Gate');
	$user->set('usr_last_name', 'Member' . $mark);
	$user->set('usr_email', $mark . SIGNIN_GATES_DOMAIN);
	$user->set('usr_password', User::GeneratePassword($password));
	$user->set('usr_is_activated', TRUE);
	$user->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
	SetupSteps::markPastOnboarding($user);
	$user->set('usr_2fa_cadence', 'every_login');
	$user->set('usr_force_password_change', TRUE);
	$user->save();
	$user->enable_totp('JBSWY3DPEHPK3PXP');
	$codes = $user->generate_backup_codes();
	echo 'email=' . $user->get('usr_email') . "\npassword=$password\ncode=" . str_replace('-', '', $codes[0]) . "\n";
	exit(0);
}
if ($cmd === 'drop' && str_ends_with($argv[2] ?? '', SIGNIN_GATES_DOMAIN)) {
	$user = User::GetByEmail($argv[2]);
	if ($user && $user->key) { $user->permanent_delete(); }
	exit(0);
}
fwrite(STDERR, "usage: php signin_gates_fixture.php make | drop <email" . SIGNIN_GATES_DOMAIN . ">\n");
exit(1);
