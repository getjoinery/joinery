<?php
/**
 * Passkey as a second factor at password sign-in — options
 * (specs/mailbox_security_levels.md § 5.4).
 *
 * An alternative to TOTP in the pending-login state that login_logic sets. The
 * pending user is identified from $_SESSION (they already passed the password),
 * so this needs no login session of its own — it mirrors the sessionless dispatch
 * of the reset ceremonies while operating on the pending-login user.
 *
 * @version 1.2 - a sign-in that no longer stands is refused; its limit is its own, not the authenticator code's
 * @version 1.1 - asks the sign-in's own ceremony (PasskeyService::getSecondFactorOptions()), which a key that can only be
 *   touched may answer
 * @version 1.0
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function login_2fa_passkey_options_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$user = Login2fa::pendingUser();
	if ($user === null || Login2fa::pendingCodeOnly()) {
		return LogicResult::error('Your sign-in request has expired. Please sign in again.');
	}

	// Counted apart from the authenticator code, so a passkey that keeps
	// failing does not shut the code out as well.
	if (!RequestLogger::check_attempt_limit('login_2fa_passkey', 10, 300, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	try {
		$service = new PasskeyService();
		$options = $service->getSecondFactorOptions($user);
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}

	return LogicResult::render(['options' => $options]);
}

function login_2fa_passkey_options_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Begin passkey second-factor confirmation during password sign-in',
	];
}
?>
