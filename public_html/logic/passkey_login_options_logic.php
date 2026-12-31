<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function passkey_login_options_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkey sign-in is not enabled.');
	}

	if (!RequestLogger::check_attempt_limit('passkey_login', 20, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$email = isset($input['email']) ? trim($input['email']) : '';
	if (!PasskeyService::mayAskByName($email)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	// A typed name gets the same kind of answer whoever it belongs to, or
	// nobody: a vault holder, who signs in with a password, is told so only
	// after the passkey is proved (passkey_login_verify), never here.
	try {
		$service = new PasskeyService();
		$options = $service->getAuthenticationOptions($email !== '' ? $email : null);
	} catch (Exception $e) {
		RequestLogger::log('passkey_login', 'options', false);
		return LogicResult::error($e->getMessage());
	}

	return LogicResult::render(['options' => $options]);
}

function passkey_login_options_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Begin passwordless passkey sign-in (returns WebAuthn request options)',
		'input' => [
			'email' => ['type' => 'string', 'required' => false, 'label' => 'Email or username (omit for a discoverable credential)'],
		],
	];
}
?>
