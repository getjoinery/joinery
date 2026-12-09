<?php
/**
 * Vault-holder passkey reset — second factor via a DIFFERENT passkey: verify
 * (specs/mailbox_security_levels.md § Password reset, Population 3).
 *
 * Verifies the step-up assertion against the pending account and confirms the
 * responding credential is NOT the passkey that authorized the reset — checked
 * against the client-sent id before the ceremony (fast path) and against the
 * server-verified credential after it (the authoritative check). On success the
 * passkey + an independent second factor are both proven, so it hands off to
 * the built completion path.
 *
 * @version 1.3 - the second passkey is compared with the first by their own rows; a ticket naming no first passkey is refused
 * @version 1.2
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function password_reset_2fa_passkey_verify_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('includes/PasswordResetAuthorizers.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$uid = $_SESSION['pwreset_pk_user_id'] ?? null;
	$expires = $_SESSION['pwreset_pk_expires'] ?? 0;
	if (!$uid || $expires < time()) {
		return LogicResult::error('Your reset request has expired. Please start again.');
	}

	if (!RequestLogger::check_attempt_limit('password_reset', 10, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$credential = $input['credential'] ?? null;
	if (!is_array($credential)) {
		return LogicResult::error('Missing passkey credential response.');
	}

	$user = new User((int)$uid, TRUE);
	if (!$user || !$user->key) {
		return LogicResult::error('Your reset request has expired. Please start again.');
	}

	$used_cred = (string)($_SESSION['pwreset_pk_used_cred'] ?? '');
	$responding = PasswordResetAuthorizers::usedCredentialId($credential);
	if ($responding !== '' && $responding === $used_cred) {
		RequestLogger::log('password_reset', 'passkey_reset_2fa_passkey', false, ['user_id' => (int)$uid]);
		return LogicResult::error('Use a different passkey than the one you started the reset with.');
	}

	try {
		$service = new PasskeyService();
		$verified_cred = $service->verifyStepUp(json_encode($credential), $user);
	} catch (Exception $e) {
		RequestLogger::log('password_reset', 'passkey_reset_2fa_passkey', false, ['user_id' => (int)$uid]);
		return LogicResult::error($e->getMessage());
	}

	// The independence guarantee: the passkey this ceremony verified against
	// the one the first step verified, both read from the passkeys' own rows.
	// The check above is only an early answer from the id the browser sent. A
	// ticket with no first passkey on it proves nothing and is refused.
	if ($used_cred === '' || $verified_cred === $used_cred) {
		RequestLogger::log('password_reset', 'passkey_reset_2fa_passkey', false, ['user_id' => (int)$uid]);
		return LogicResult::error('Use a different passkey than the one you started the reset with.');
	}

	unset($_SESSION['pwreset_pk_user_id'], $_SESSION['pwreset_pk_used_cred'], $_SESSION['pwreset_pk_expires']);
	RequestLogger::log('password_reset', 'passkey_reset_2fa_passkey', true, ['user_id' => (int)$uid]);
	return LogicResult::render([
		'reset_authorized' => true,
		'redirect' => PasswordResetAuthorizers::issueResetUrl($user),
	]);
}

function password_reset_2fa_passkey_verify_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Complete the passkey second factor for a vault-holder password reset',
		'input' => [
			'credential' => ['type' => 'object', 'required' => true, 'label' => 'WebAuthn credential response'],
		],
	];
}
?>
