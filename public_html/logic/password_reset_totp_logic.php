<?php
/**
 * TOTP-alone password reset (specs/mailbox_security_levels.md § Password reset,
 * Population 3) — for accounts WITHOUT a vault only.
 *
 * Proving possession of the enrolled authenticator is at least as strong as
 * proving control of an inbox, so a no-vault account may reset with email + a
 * current TOTP/backup code. A VAULT HOLDER is refused here and steered to the
 * passkey reset: a bare TOTP would re-issue the session while the passkey (the
 * vault's own gate) sits unused, exactly the transitive both-doors shape the
 * passkey path closes. Wrong codes are limited by network, by the name typed
 * and by account (SecondFactorCode); the completion path notifies like every
 * reset.
 *
 * @version 1.4 - wrong codes are limited for each account and each typed name too, ten a day, whatever networks they come from
 * @version 1.3 - every refusal gives one answer; a vault holder's account is no longer told apart
 * @version 1.2 - open whether or not the site takes sign-ups (register_active gates registering only)
 * @version 1.1
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function password_reset_totp_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/PasswordResetAuthorizers.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$session = SessionControl::get_instance();
	$page_vars = array('session' => $session, 'settings' => Globalvars::get_instance());
	$page_vars['error'] = null;
	$page_vars['email'] = isset($input['email']) ? trim((string)$input['email']) : '';


	if (empty($_POST)) {
		return LogicResult::render($page_vars);
	}

	$email = strtolower(trim((string)($input['email'] ?? '')));

	// One answer for every refusal, so the page says nothing about an account:
	// not that it exists, not that it has a code, not that it protects sealed
	// mail. The passkey hint is for the vault holder and is shown to everyone.
	$generic = 'That email or username and code combination was not recognized. '
		. 'An account that protects sealed mail cannot be reset with a code: '
		. '<a href="/password-reset-1">reset with your passkey</a> instead.';

	$user = $email !== '' ? User::GetByLogin($email) : null;

	// A vault holder is not eligible for TOTP-alone reset — steer to the passkey
	// path. The code of an account refused here is never tried, so a denied
	// reset never consumes a finite backup code (verify_backup_code burns the
	// code on match). The answer is the same one every refusal gets.
	$refuse_as = null;
	if ($user && $user->has_active_vault()) {
		$refuse_as = 'totp_reset_refused_vault';
	} elseif ($user && $user->get('usr_password_recovery_disabled')) {
		$refuse_as = 'totp_reset';
	}

	// Validate possession of the enrolled authenticator.
	$checked = SecondFactorCode::check('reset_by_code', $user ?: null, $input['totp_code'] ?? '', array(
		'typed'     => $email,
		'note'      => 'TOTP-alone reset for: ' . $email,
		'refuse_as' => $refuse_as,
	));
	if ($checked['reason'] === 'limited') {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}
	if (!$checked['ok']) {
		// The name's own count reads alike for a name nobody has. An account
		// whose count another of its names filled gets the one answer.
		$page_vars['error'] = $checked['reason'] === 'limited_name'
			? 'Too many wrong codes for that email or username. Wait a day and try again, or <a href="/password-reset-1">reset another way</a>.'
			: $generic;
		return LogicResult::render($page_vars);
	}

	return LogicResult::redirect(PasswordResetAuthorizers::issueResetUrl($user));
}

function password_reset_totp_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Reset a password using email plus an authenticator code (accounts without a vault only)',
		'input' => [
			'email' => ['type' => 'string', 'required' => false, 'label' => 'Email or username'],
			'totp_code' => ['type' => 'password', 'required' => false, 'label' => 'Authenticator code'],
		],
	];
}
?>
