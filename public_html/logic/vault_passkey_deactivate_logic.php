<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function vault_passkey_deactivate_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_wrappings_class.php'));
	require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	$vault = UserEncryptionVault::loadForUser($user->key);
	if (!$vault) {
		return LogicResult::error('Set up your vault first.');
	}

	if ($session->step_up_outstanding($user)) {
		// The flag sends the page to the step-up, which takes a passkey or an
		// authenticator code; it then comes back and the action is tried again.
		return LogicResult::render(['second_factor_required' => true,
			'error' => 'Confirm your identity with your second factor, then try again.']);
	}

	// The 30 days after a DNS account recovery: this waits for a passkey the
	// account held before it (DnsRecovery::brakeMessage()).
	$brake = DnsRecovery::brakeMessage($user);
	if ($brake !== null) {
		return LogicResult::error($brake);
	}

	$credential_id = isset($input['credential_id']) ? intval($input['credential_id']) : 0;
	$credential = new Passkey($credential_id, TRUE);
	if (!$credential->key || intval($credential->get('pkc_usr_user_id')) !== intval($user->key)) {
		return LogicResult::error('That passkey does not exist on your account.');
	}

	// In every vault it opens: the account's, the root and any content vault.
	if ((new MultiUserEncryptionWrapping(['credential_id' => $credential_id]))->count_all() === 0) {
		return LogicResult::error('This passkey is not activated for your vault.');
	}

	// The same unlocker floor that gates a passkey revocation: deactivating
	// must not leave the vault without a working unlocker set.
	$phones = AppUnlock::phones((int)$user->key);
	$refusal = VaultUnlock::holdUnlockers((int)$user->key, function () use ($user, $credential_id) {
		$refusal = VaultUnlock::passkeyFloorRefusal((int)$user->key, $credential_id, 'Deactivating');
		if ($refusal === null) {
			VaultUnlock::cleanupRevokedCredential((int)$user->key, $credential_id);
		}
		return $refusal;
	});
	if ($refusal !== null) {
		return LogicResult::error($refusal);
	}
	// A window this passkey opened, here or elsewhere, ends with it.
	VaultUnlock::lockAll((int)$user->key);
	SecurityAlert::changed($user, 'The passkey "' . (trim((string)$credential->get('pkc_label')) ?: 'Passkey')
		. '" was just stopped from opening your encrypted vault. It still signs you in.');

	return LogicResult::render(['deactivated' => true, 'phones_removed' => AppUnlock::phonesGone((int)$user->key, $phones)]);
}

function vault_passkey_deactivate_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Remove a passkey\'s wrapping from every vault it opens, so it can no longer unlock any of them, and end every open unlock window; requires a recent step-up',
		'input' => [
			'credential_id' => ['type' => 'int', 'required' => true, 'label' => 'Passkey ID'],
		],
	];
}
?>
