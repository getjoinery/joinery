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
 * passkey path closes. Rate-limited; the completion path notifies like every
 * reset.
 *
 * @version 1.3 - every refusal gives one answer; a vault holder's account is no longer told apart
 * @version 1.2 - open whether or not the site takes sign-ups (register_active gates registering only)
 * @version 1.1
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function password_reset_totp_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasswordResetAuthorizers.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$session = SessionControl::get_instance();
	$page_vars = array('session' => $session, 'settings' => Globalvars::get_instance());
	$page_vars['error'] = null;
	$page_vars['email'] = isset($input['email']) ? trim((string)$input['email']) : '';


	if (empty($_POST)) {
		return LogicResult::render($page_vars);
	}

	if (!RequestLogger::check_attempt_limit('password_reset', 5, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$email = strtolower(trim((string)($input['email'] ?? '')));
	$submitted = isset($input['totp_code']) ? trim((string)$input['totp_code']) : '';
	$canonical = strtoupper(preg_replace('/[\s-]+/', '', $submitted));

	// One answer for every refusal, so the page says nothing about an account:
	// not that it exists, not that it has a code, not that it protects sealed
	// mail. The passkey hint is for the vault holder and is shown to everyone.
	$generic = 'That email or username and code combination was not recognized. '
		. 'An account that protects sealed mail cannot be reset with a code: '
		. '<a href="/password-reset-1">reset with your passkey</a> instead.';

	$user = $email !== '' ? User::GetByLogin($email) : null;

	// A vault holder is not eligible for TOTP-alone reset — steer to the passkey
	// path. Checked BEFORE verifying the code so a denied reset never consumes a
	// finite backup code (verify_backup_code burns the code on match). The
	// answer is the same one every refusal gets.
	if ($user && $user->key && $user->has_active_vault()) {
		RequestLogger::log('password_reset', 'totp_reset_refused_vault', false, ['user_id' => (int)$user->key]);
		$page_vars['error'] = $generic;
		return LogicResult::render($page_vars);
	}

	// Validate possession of the enrolled authenticator.
	$valid = false;
	if ($user && $user->key && $user->has_totp_enabled() && !$user->get('usr_password_recovery_disabled')) {
		if (preg_match('/^\d{6}$/', $canonical)) {
			$valid = $user->verify_totp($canonical);
		} elseif (preg_match('/^[A-Z0-9]{8}$/', $canonical)) {
			$valid = $user->verify_backup_code($canonical);
		}
	}

	if (!$valid) {
		RequestLogger::log('password_reset', 'totp_reset', false, ['note' => 'TOTP-alone reset for: ' . $email]);
		$page_vars['error'] = $generic;
		return LogicResult::render($page_vars);
	}

	RequestLogger::log('password_reset', 'totp_reset', true, ['user_id' => (int)$user->key]);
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
