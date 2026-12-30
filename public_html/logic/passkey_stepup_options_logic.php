<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function passkey_stepup_options_logic(array $input): LogicResult {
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

	try {
		$service = new PasskeyService();
		$only = (int)($input['credential_id'] ?? 0);
		$options = $service->getStepUpOptions($user, [], $only > 0 ? $only : null);
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}

	// Named beside the options: a page says which passkeys can answer before the
	// browser asks for one, which it never says itself (JoineryPasskeys.stepUp()).
	return LogicResult::render([
		'options'    => $options,
		'passkeys'   => Passkey::names_that_confirm($user),
		'unfamiliar' => Passkey::UNFAMILIAR_WORDS,
	]);
}

function passkey_stepup_options_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Begin passkey step-up confirmation (returns WebAuthn request options scoped to the current user, and the names of the passkeys that can answer)',
		'input' => [
			'credential_id' => ['type' => 'int', 'required' => false, 'label' => 'Ask for this one of your passkeys only, to see whether it works'],
		],
	];
}
?>
