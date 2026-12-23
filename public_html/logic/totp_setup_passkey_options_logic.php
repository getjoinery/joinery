<?php
/**
 * Setting up an authenticator app on an account whose only second factor is a
 * key that can be touched and no more (SessionControl::only_touch_factors()):
 * the options for that touch.
 *
 * Adding a factor asks for a step-up, which such a key cannot give. This
 * account gives its password and a touch instead, for the set-up alone:
 * totp_setup_passkey_verify checks both and security_logic's start_enable and
 * confirm_enable read the proof. Every other account is sent to the step-up.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function totp_setup_passkey_options_logic(array $input): LogicResult {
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

	try {
		$options = (new PasskeyService())->getAppSetupOptions($user);
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render(['options' => $options]);
}

function totp_setup_passkey_options_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Begin the touch that, with the password, lets an account whose keys can only be touched set up an authenticator app (returns WebAuthn request options)',
	];
}
?>
