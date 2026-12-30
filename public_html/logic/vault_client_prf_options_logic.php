<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

/**
 * Mint WebAuthn PRF assertion options for a client-custody scope. The browser
 * runs the assertion and reads the PRF output LOCALLY as its KEK - it never
 * posts the output back (that would hand the server the key and defeat
 * zero-knowledge). There is no matching verify action for this reason; the
 * server provides only the challenge and the scope's PRF salt.
 */
function vault_client_prf_options_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('includes/VaultClientCustody.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	$scope = isset($input['scope']) ? (string)$input['scope'] : '';
	try {
		$context = VaultClientCustody::contextForScope($scope);
		// One endpoint serves both enrollment and unlock for a scope, and the
		// offer rule tells them apart without being told which is which: if this
		// scope's vault already has passkey wrappings, this is an unlock and only
		// those credentials can succeed. The server cannot read a client-custody
		// KEK, but it does know which credentials hold a wrapping for the scope.
		// `credential` names one passkey instead: a passkey the scope's vault is
		// about to learn, or the one that has just answered and must answer again.
		$ids = VaultUnlock::offerableCredentialIds((int)$user->key, $scope);
		if (!empty($input['credential'])) {
			$named = (new MultiPasskey(['user_id' => (int)$user->key,
				'pkc_credential_id' => rtrim((string)$input['credential'], '=')]))->first();
			if (!$named) {
				return LogicResult::error('That passkey is not enrolled on your account.');
			}
			$ids = array((int)$named->key);
		}
		$service = new PasskeyService();
		$options = $service->getDerivationOptions($user, $context, $ids);
	} catch (VaultClientCustodyException $e) {
		return LogicResult::error($e->getMessage());
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}

	return LogicResult::render(['options' => $options]);
}

function vault_client_prf_options_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'WebAuthn PRF assertion options for a client-custody scope (browser derives the KEK locally; the output is never sent back)',
		'input' => [
			'scope' => ['type' => 'string', 'required' => true, 'label' => 'Client-custody scope'],
			'credential' => ['type' => 'string', 'required' => false, 'label' => 'Ask only this passkey (its WebAuthn credential id)'],
		],
	];
}
?>
