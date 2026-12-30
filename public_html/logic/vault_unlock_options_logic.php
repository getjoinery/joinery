<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function vault_unlock_options_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	if (!UserEncryptionVault::loadForUser($user->key)) {
		return LogicResult::error('Your vault is not set up yet.');
	}

	// A phrase-only vault (the compatibility fallback) has no passkey wrapping,
	// so a passkey ceremony can never unlock it. Refuse with a pointer to the
	// unlocker that works instead of listing credentials that open nothing.
	if (!VaultUnlock::hasPasskeyRoute((int)$user->key, UserEncryptionVault::SCOPE_USER)) {
		return LogicResult::error(
			'No passkey currently unlocks your vault - use your bypass phrase or a recovery code. Adding a passkey from your security page while unlocked gives you the passkey route.',
			['no_passkey_route' => true]
		);
	}

	// with_root: the same touch also yields the root vault's secret, kept by
	// the browser — one unlock opens every vault (specs/one_vault_experience.md
	// § R1). Asked for whether or not the root exists yet: a first unlock
	// creates it from this very output.
	$second = !empty($input['with_root']) ? VaultScopes::prfContext(VaultScopes::ROOT_SCOPE) : null;
	$offered = VaultUnlock::offerableCredentialIds((int)$user->key, UserEncryptionVault::SCOPE_USER);
	try {
		$service = new PasskeyService();
		$options = $service->getDerivationOptions($user, 'vault-kek', $offered, '', $second);
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}

	// Named as a step-up's are, for a page that asks this touch to confirm a change too.
	return LogicResult::render(['options' => $options,
		'passkeys' => Passkey::names_that_confirm($user, 0, $offered ?: null),
		'unfamiliar' => Passkey::UNFAMILIAR_WORDS]);
}

function vault_unlock_options_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Begin unlocking the vault with a passkey (returns WebAuthn PRF request options, userVerification required). with_root also asks the same touch for the root vault\'s secret, which the browser keeps and must strip before posting the assertion',
		'input' => [
			'with_root' => ['type' => 'bool', 'required' => false, 'label' => 'Also derive the root vault secret (kept in the browser)'],
		],
	];
}
?>
