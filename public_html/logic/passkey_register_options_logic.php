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
	if (Access::person((int)$user->key) !== (int)$user->key) {
		return LogicResult::error('Only the person whose account this is can add a passkey to it. You are signed in as them through Log in as user.');
	}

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
	// confirm_with_unlocker: the page already holds the answer of a passkey that
	// opens the vault, and sends it with passkey_register_verify, which takes it
	// as this confirmation or refuses. These options enroll nothing by themselves.
	$comes_later = !empty($input['confirm_with_unlocker']) && $has_credentials && $session->user_has_second_factor($user);
	if (($has_credentials || $session->user_has_second_factor($user)) && !$session->has_recent_second_factor() && !$comes_later) {
		return LogicResult::render(['second_factor_required' => true,
			'error' => 'Confirm your identity with your second factor, then try again.']);
	}

	try {
		$options = $service->getRegistrationOptions($user,
			!empty($input['with_root']) ? VaultScopes::prfContext(VaultScopes::ROOT_SCOPE) : null);
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}

	return LogicResult::render(['options' => $options]);
}

function passkey_register_options_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Begin passkey enrollment (returns WebAuthn creation options, always requesting PRF and credProps); requires a recent step-up, or confirm_with_unlocker',
		'input' => [
			'current_password' => ['type' => 'password', 'required' => false, 'label' => 'Current password (first passkey only)'],
			'confirm_with_unlocker' => ['type' => 'bool', 'required' => false, 'label' => 'The confirmation comes with passkey_register_verify, as its unlocker'],
			'with_root' => ['type' => 'bool', 'required' => false, 'label' => 'Also derive the root vault secret (kept in the browser)'],
		],
	];
}
?>
