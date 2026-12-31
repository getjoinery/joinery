<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function passkey_login_verify_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('data/logins_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkey sign-in is not enabled.');
	}

	if (!RequestLogger::check_attempt_limit('passkey_login', 20, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$credential = $input['credential'] ?? null;
	if (!is_array($credential)) {
		return LogicResult::error('Missing passkey credential response.');
	}

	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

	// The vault-activation flip (docs/sealed_vault.md): a passkey never signs a
	// vault holder in - password sign-in stays the second factor alongside it.
	// Refused before the session opens, so the visitor's own session stays as it
	// was: the password form on this same page, and the page to go on to.
	$vault_holder = null;
	$refuse = function (User $user) use (&$vault_holder): ?string {
		if (!UserEncryptionVault::loadForUser($user->key)) {
			return null;
		}
		$vault_holder = (int)$user->key;
		return 'This account signs in with a password - your vault requires it as a second factor. '
			. 'Your passkey still works to confirm sensitive actions and unlock your vault.';
	};
	try {
		$service = new PasskeyService();
		$user = $service->verifyAuthentication(json_encode($credential), $refuse);
	} catch (Exception $e) {
		RequestLogger::log('passkey_login', 'verify', false, $vault_holder !== null ? ['user_id' => $vault_holder] : []);
		return LogicResult::error($e->getMessage());
	}

	if ($service->owesCode()) {
		// The key was only touched and the account has an authenticator app
		// and no password: the touch was the first step, its code is the second.
		$session = SessionControl::get_instance();
		$return = $session->get_return();
		$session->clear_return();
		SessionGuard::rotate();
		Login2fa::leavePending($user, ['return' => $return, 'code_only' => true]);
		return LogicResult::render(['redirect' => '/verify-totp']);
	}

	Login::record($user->key, Login::LOGIN_FORM);

	RequestLogger::log('passkey_login', 'verify', true, ['user_id' => $user->key]);

	// The page that sent the visitor to sign in is in the session's return
	// slot, the same one a password sign-in reads; a passkey sign-in goes
	// there too, under the same local-path rule.
	$session = SessionControl::get_instance();
	$returnurl = $session->get_return();
	$session->clear_return();
	if (!$returnurl || !SessionControl::is_safe_return($returnurl)) {
		$returnurl = RouteHelper::memberHomepage();
	}
	return LogicResult::render([
		'user' => [
			'usr_user_id' => $user->key,
			'usr_email'   => $user->get('usr_email'),
			'usr_first_name' => $user->get('usr_first_name'),
			'usr_last_name'  => $user->get('usr_last_name'),
		],
		'redirect' => $returnurl,
	]);
}

function passkey_login_verify_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Complete passwordless passkey sign-in and establish the browser session',
		'input' => [
			'credential' => ['type' => 'object', 'required' => true, 'label' => 'WebAuthn credential response'],
		],
	];
}
?>
