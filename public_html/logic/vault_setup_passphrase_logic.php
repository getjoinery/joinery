<?php
/**
 * Bypass-phrase Sealed Vault setup — the compatibility fallback for an account
 * whose every enrolled passkey has failed a real derivation (docs/sealed_vault.md
 * § When a passkey cannot hold the key).
 *
 * This is deliberately NOT a choice. The eligibility question is asked of the
 * credentials, not the user, and asked again inside VaultCeremonies::setup()
 * so that hiding the button is never the only thing standing between an
 * account with a working passkey and a weaker unlocker.
 *
 * The phrase and the recovery codes never reach this server: the browser
 * ran the slow derivation and made the codes, and posts only the account
 * halves of their KEKs (specs/one_vault_experience.md § R6, R7). The length
 * rule is the browser's, checked before it derives.
 *
 * @version 1.3 - the root vault is created with it (root)
 * @version 1.2
 */

function vault_setup_passphrase_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/VaultCeremonies.php'));
	require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	// The 30 days after a DNS account recovery: no vault is set up until the
	// person who held the account before answers the recovery's review. A
	// vault made by whoever recovered it would shield a passkey they added
	// from removal (DnsRecovery::brakeMessage(), DnsRecovery::disown()).
	$brake = DnsRecovery::brakeMessage($user);
	if ($brake !== null) {
		return LogicResult::error($brake);
	}

	if (!RequestLogger::check_attempt_limit('vault_setup_passphrase', 5, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	if (!$user->get('usr_password')) {
		return LogicResult::error(
			'Set an account password before enabling your vault - a vault holder always keeps password sign-in as a second factor.',
			['requires_password' => true]
		);
	}

	// Minting a vault under a memorized phrase is the one setup route with no
	// possession proof of its own (the passkey route's is the UV assertion),
	// so it demands the account's second factor: a session rider must not be
	// able to mint the vault and walk away holding its recovery codes. The
	// fallback cohort can always satisfy this — a PRF-incapable passkey still
	// steps up fine. As an API action this can't redirect, so it answers with
	// the flag and the client runs the ceremony first, then retries.
	if ($session->user_has_second_factor($user) && !$session->has_recent_second_factor()) {
		return LogicResult::render([
			'second_factor_required' => true,
			'error' => 'Confirm your identity with your second factor, then try again.',
		]);
	}

	if (empty($input['acknowledged'])) {
		return LogicResult::error(
			'You must acknowledge that losing your bypass phrase and recovery codes permanently loses everything sealed in your vault - there is no support-desk recovery.'
		);
	}

	// The gate. An account that has never tried a passkey, or holds one that
	// might still work, is sent back to the passkey route rather than handed
	// the weaker unlocker.
	if (!Passkey::userNeedsPassphraseFallback((int)$user->key)) {
		return LogicResult::error(
			'Your passkey can hold your encryption key, so it should - a bypass phrase alone is only for devices that cannot derive one.',
			['passkey_route_available' => true]
		);
	}

	try {
		$passphrase_kek = VaultCeremonies::decodeKek($input['passphrase_kek'] ?? '');
		$code_set = VaultCeremonies::codeSet($input['code_set'] ?? null);
		$ceremonies = new VaultCeremonies();
		// Credential id 0 = no passkey wrapping; the ceremony re-checks
		// eligibility itself before honouring that.
		$result = $ceremonies->setup($user, 0, null, '', $passphrase_kek, $code_set,
			is_array($input['root'] ?? null) ? $input['root'] : array());
	} catch (VaultCeremonyException $e) {
		RequestLogger::log('vault_setup_passphrase', 'setup', false, ['user_id' => $user->key]);
		return LogicResult::error($e->getMessage());
	}
	RequestLogger::log('vault_setup_passphrase', 'setup', true, ['user_id' => $user->key]);

	return LogicResult::render([
		'vault_id'       => (int)$result['vault']->key,
		'key_file'       => $result['key_file'],
	]);
}

function vault_setup_passphrase_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Set up a Sealed Vault unlocked by a passphrase, for an account whose passkeys cannot derive a key. The browser derives the phrase and makes the recovery codes; only the account halves of their KEKs are sent',
		'input' => array(
			'passphrase_kek'     => array('type' => 'password', 'required' => true, 'label' => 'Account half of the passphrase KEK (base64url, 32 bytes)'),
			'code_set'           => array('type' => 'object', 'required' => true, 'label' => 'Browser-made code set {id, entries:[{index, kek}]} (account halves only)'),
			'acknowledged'       => array('type' => 'bool',   'required' => true,  'label' => 'Permanent-loss acknowledgement'),
			'root'               => array('type' => 'object', 'required' => true,  'label' => 'The root vault the browser made: {public_key, salt, kdf_params, wrappings}'),
		),
	];
}
?>
