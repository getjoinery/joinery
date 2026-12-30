<?php
/**
 * @version 1.3 - an account whose only factor is a passkey is told what to do when it is lost
 * @version 1.2 - wrong codes are limited for the account too, whatever networks they come from (SecondFactorCode)
 * @version 1.1 - a refused code re-shows the form with the reason, and a code already used to sign in says so
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function verify_totp_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/logins_class.php'));

	$session = SessionControl::get_instance();
	$page_vars = array();
	$page_vars['session'] = $session;
	$page_vars['settings'] = Globalvars::get_instance();

	if (empty($_SESSION['totp_pending_user_id'])) {
		return LogicResult::redirect('/login');
	}

	if (empty($_SESSION['totp_pending_expires']) || $_SESSION['totp_pending_expires'] < time()) {
		unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_pending_remember'],
			$_SESSION['totp_pending_return'], $_SESSION['totp_pending_expires'],
			$_SESSION['totp_pending_from_cookie']);
		return LogicResult::redirect('/login?msgtext=session_expired');
	}

	// Which factors this pending user can present (specs/mailbox_security_levels.md
	// § 5.4): TOTP and/or a passkey step-up. A passkey-only user (enrolled via a
	// step-up passkey, no TOTP) sees only the passkey button — the whole point
	// of keying the login divert on user_has_second_factor rather than TOTP alone.
	$pending_user = new User($_SESSION['totp_pending_user_id'], TRUE);
	if (!$pending_user || !$pending_user->key) {
		unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_pending_remember'],
			$_SESSION['totp_pending_return'], $_SESSION['totp_pending_expires'],
			$_SESSION['totp_pending_from_cookie']);
		return LogicResult::redirect('/login');
	}
	$page_vars['has_totp'] = $pending_user->has_totp_enabled();
	require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
	$pending_passkeys = new MultiPasskey(array('user_id' => (int)$pending_user->key));
	$pending_passkeys->load();
	$page_vars['has_passkey'] = (count($pending_passkeys) > 0)
		&& (bool)$page_vars['settings']->get_setting('passkeys_enabled');
	// A passkey and nothing else: the page says how to get in without it.
	$page_vars['lost_passkey'] = ($page_vars['has_passkey'] && !$page_vars['has_totp'])
		? Passkey::lost_words($pending_user) : '';
	// The "Trust this device" offer: hidden entirely when the trusted-device
	// duration is 0 (the cookie would never be issued anyway).
	$page_vars['trust_days'] = (int)$page_vars['settings']->get_setting('totp_remember_device_days');

	if (!empty($_POST) && $page_vars['has_totp']) {
		$user = $pending_user;
		$checked = SecondFactorCode::check('sign_in', $user, $input['totp_code'] ?? '');
		if (!$checked['ok']) {
			// A refusal re-shows the form with the reason (the page data rides
			// along); over the API it is the same error.
			$words = array(
				'limited'         => 'Too many verification attempts. Please wait 5 minutes and try again.',
				'limited_account' => SecondFactorCode::ACCOUNT_LIMITED,
				'format'          => 'Please enter a 6-digit code from your authenticator app, or an 8-character backup code.',
				'used'            => 'That code was already used to sign in. Wait for the next code in your app and enter that one.',
				'no_match'        => 'That code did not match. Please try again.',
			);
			return LogicResult::error($words[$checked['reason']], $page_vars);
		}

		// Verified — complete the login
		if ($checked['backup']) {
			$msgtxt = 'A backup code was used to log in. Consider regenerating your backup codes from the security settings page.';
			$message = new DisplayMessage($msgtxt, 'Backup code used', '/.*/',
				DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'topbox', TRUE);
			$session->save_message($message);
		}

		require_once(PathHelper::getIncludePath('includes/Login2fa.php'));
		return LogicResult::redirect(Login2fa::completePendingLogin($user, !empty($input['trust_device'])));
	}

	return LogicResult::render($page_vars);
}

function verify_totp_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Verify a TOTP or backup code to complete two-factor login.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => [
			'totp_code' => ['type' => 'string', 'required' => true, 'label' => 'Authenticator code or backup code'],
			'trust_device' => ['type' => 'string', 'required' => false, 'label' => 'Trust this device (skip the second factor here for the configured duration)'],
		],
	];
}
?>
