<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function passkey_register_options_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	$service = new PasskeyService();

	// A session thief must not be able to add a persistent passkey quietly -
	// enrollment always demands proof beyond the session cookie. With at
	// least one credential enrolled, that proof is a fresh second-factor
	// confirmation (below); for the very first passkey (nothing to step up
	// with yet) it is the account password. Accounts with no password at all
	// (e.g. OAuth-only) have only the session as an anchor for the bootstrap
	// enrollment. A passkey made for an address the site has left can confirm
	// nothing here, so it does not count: asking for it would be a dead end.
	$has_credentials = (new MultiPasskey(['user_id' => $user->key]))->count_all() > 0;
	if (!$has_credentials && $user->get('usr_password')) {
		$confirmed = $user->confirm_password($input['current_password'] ?? '');
		if ($confirmed === 'limited') {
			return LogicResult::error(User::PASSWORD_CONFIRM_LIMITED);
		}
		if ($confirmed !== '') {
			return LogicResult::error('Please confirm your current password to add your first passkey.');
		}
	}

	// An account that already holds a passkey or another second factor (e.g. a
	// TOTP user enrolling their FIRST passkey) must have a recent second-factor
	// step-up (specs/mailbox_security_levels.md § 5.5). Either factor confirms
	// it: someone replacing a lost passkey has only their authenticator app.
	// Returning the flag before the WebAuthn dialog means the prompt precedes
	// the ceremony rather than rejecting it after. A no-op when no factor is
	// enrolled.
	if (($has_credentials || $session->user_has_second_factor($user)) && !$session->has_recent_second_factor()) {
		return LogicResult::render(['second_factor_required' => true,
			'error' => 'Confirm your identity with your second factor, then try again.']);
	}

	try {
		$options = $service->getRegistrationOptions($user);
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}

	return LogicResult::render(['options' => $options]);
}

function passkey_register_options_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Begin passkey enrollment (returns WebAuthn creation options, always requesting PRF and credProps); requires a recent step-up',
		'input' => [
			'current_password' => ['type' => 'password', 'required' => false, 'label' => 'Current password (first passkey only)'],
		],
	];
}
?>
