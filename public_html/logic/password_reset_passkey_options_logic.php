<?php
/**
 * Sessionless passkey password-reset — step 1: request options
 * (specs/mailbox_security_levels.md § Password reset, Population 3).
 *
 * Mirrors passkey_login_options exactly (usernameless-capable), but is a RESET
 * authorizer, not a sign-in: it never establishes a login by itself. The verify
 * step decides whether a vault holder additionally needs an independent second
 * factor before the reset is authorized.
 *
 * @version 1.3 - names asked for are limited together with the sign-in page's (PasskeyService::mayAskByName())
 * @version 1.2 - open whether or not the site takes sign-ups (register_active gates registering only)
 * @version 1.1
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function password_reset_passkey_options_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkey sign-in is not enabled.');
	}

	if (!RequestLogger::check_attempt_limit('password_reset', 10, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$email = isset($input['email']) ? trim($input['email']) : '';
	if (!PasskeyService::mayAskByName($email)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	try {
		$service = new PasskeyService();
		$options = $service->getAuthenticationOptions($email !== '' ? $email : null);
	} catch (Exception $e) {
		RequestLogger::log('password_reset', 'passkey_options', false);
		return LogicResult::error($e->getMessage());
	}

	return LogicResult::render(['options' => $options]);
}

function password_reset_passkey_options_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Begin a passkey password reset (returns WebAuthn request options)',
		'input' => [
			'email' => ['type' => 'string', 'required' => false, 'label' => 'Email or username'],
		],
	];
}
?>
