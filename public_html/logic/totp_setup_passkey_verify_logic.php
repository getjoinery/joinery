<?php
/**
 * Setting up an authenticator app on an account whose only second factor is a
 * key that can be touched and no more: checks the touch and the password
 * together (PasskeyService::verifyAppSetup()).
 *
 * Both, because either may have been stolen alone: a password opens a session
 * without the key where the factor is asked at sensitive actions only. What it
 * leaves is a proof for the set-up and nothing else, never a step-up.
 *
 * Wrong answers are counted as at sign-in: by network, and for the account
 * whatever networks they come from, since each is also a guess at its password.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function totp_setup_passkey_verify_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	if (!$session->only_touch_factors($user)) {
		return LogicResult::render(['second_factor_required' => true,
			'error' => 'Confirm your identity with your second factor, then try again.']);
	}
	if ((string)$user->get('usr_password') === '') {
		return LogicResult::error(Passkey::TOUCH_ONLY_WORDS . ' ' . Passkey::TOUCH_ONLY_ADMIN);
	}

	$row = ['user_id' => (int)$user->key, 'key' => 'app_setup:' . (int)$user->key];
	list($max, $seconds) = SecondFactorCode::ACCOUNT;
	if (!RequestLogger::check_attempt_limit('totp', 10, 300, false)
			|| !RequestLogger::rate_limit_state('totp', $max, $seconds, false, null, $row['key'])['allowed']) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$credential = $input['credential'] ?? null;
	if (!is_array($credential)) {
		return LogicResult::error('Missing passkey credential response.');
	}
	$password = is_string($input['current_password'] ?? null) ? $input['current_password'] : '';

	try {
		(new PasskeyService())->verifyAppSetup(json_encode($credential), $user, $password);
	} catch (Exception $e) {
		RequestLogger::log('totp', 'app_setup', false, $row);
		return LogicResult::error($e->getMessage());
	}

	RequestLogger::log('totp', 'app_setup', true, $row);
	return LogicResult::render(['proven' => true]);
}

function totp_setup_passkey_verify_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Check the password and a touch of the key together, so an account whose keys can only be touched may set up an authenticator app; confirms nothing else',
		'input' => [
			'credential' => ['type' => 'object', 'required' => true, 'label' => 'WebAuthn credential response'],
			'current_password' => ['type' => 'password', 'required' => true, 'label' => 'Current password'],
		],
	];
}
?>
