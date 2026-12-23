<?php
/**
 * Passkey as a second factor at password sign-in — verify
 * (specs/mailbox_security_levels.md § 5.4).
 *
 * Verifies the passkey's answer against the pending-login user and, on success,
 * completes the login through the shared Login2fa helper — the same completion the
 * TOTP path uses. This is what makes a passkey a first-class alternative to TOTP
 * at sign-in, closing the quirk where a passkey-only user was never asked a second
 * factor.
 *
 * A touch is enough from a key that can give no more, and then the session has
 * confirmed nothing sensitive (PasskeyService::verifySecondFactor()).
 *
 * @version 1.3 - checks the sign-in's own ceremony, not a step-up
 * @version 1.2.1 - comment wording
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function login_2fa_passkey_verify_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('includes/Login2fa.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$uid = $_SESSION['totp_pending_user_id'] ?? null;
	$expires = $_SESSION['totp_pending_expires'] ?? 0;
	if (!$uid || $expires < time()) {
		return LogicResult::error('Your sign-in request has expired. Please sign in again.');
	}

	if (!RequestLogger::check_attempt_limit('totp', 10, 300, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$credential = $input['credential'] ?? null;
	if (!is_array($credential)) {
		return LogicResult::error('Missing passkey credential response.');
	}

	$user = new User((int)$uid, TRUE);
	if (!$user || !$user->key) {
		return LogicResult::error('Your sign-in request has expired. Please sign in again.');
	}

	try {
		$service = new PasskeyService();
		$service->verifySecondFactor(json_encode($credential), $user);
	} catch (Exception $e) {
		RequestLogger::log('totp', 'passkey_2fa', false, ['user_id' => (int)$uid]);
		return LogicResult::error($e->getMessage());
	}

	RequestLogger::log('totp', 'passkey_2fa', true, ['user_id' => (int)$uid]);
	$redirect = Login2fa::completePendingLogin($user, !empty($input['trust_device']));
	return LogicResult::render(['redirect' => $redirect]);
}

function login_2fa_passkey_verify_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Complete passkey second-factor confirmation and finish password sign-in',
		'input' => [
			'credential' => ['type' => 'object', 'required' => true, 'label' => 'WebAuthn credential response'],
			'trust_device' => ['type' => 'bool', 'required' => false, 'label' => 'Remember this device'],
		],
	];
}
?>
