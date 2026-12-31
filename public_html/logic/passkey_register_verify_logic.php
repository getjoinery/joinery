<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function passkey_register_verify_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('includes/VaultCeremonies.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);

	// Enrolling a passkey is a sensitive action (specs/mailbox_security_levels.md
	// § 5.5): the account's second factor must have been re-confirmed recently.
	// A no-op for a first passkey (no factor yet — the first-passkey ceremony
	// gates on the account password instead). API surface, so it returns a flag
	// the client uses to run the step-up ceremony and retry, not a redirect.
	// The unlocker in this request, when it is a passkey's answer, is that
	// confirmation too, so one touch does both.
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	$user = new User($session->get_user_id(), TRUE);
	if (Access::person((int)$user->key) !== (int)$user->key) {
		return LogicResult::error('Only the person whose account this is can add a passkey to it. You are signed in as them through Log in as user.');
	}
	$ceremonies = new VaultCeremonies();
	if ($session->user_has_second_factor($user) && !$session->has_recent_second_factor()) {
		if (!$ceremonies->confirmWithUnlocker($user, $input['unlocker'] ?? null)) {
			return LogicResult::render(['second_factor_required' => true,
				'error' => 'Confirm your identity with your second factor, then try again.']);
		}
		$session->stamp_second_factor();
	}

	$credential = $input['credential'] ?? null;
	if (!is_array($credential)) {
		return LogicResult::error('Missing passkey credential response.');
	}
	$label = isset($input['label']) ? trim($input['label']) : '';
	// A second PRF output (the root vault's) never leaves the browser, at
	// creation as at assertion (specs/one_vault_experience.md § R1).
	$derivation = is_array($input['derivation'] ?? null) ? $input['derivation'] : null;
	try {
		VaultCeremonies::assertNoSecondPrfOutput($credential);
		if ($derivation !== null) {
			VaultCeremonies::assertNoSecondPrfOutput($derivation);
		}
	} catch (VaultCeremonyException $e) {
		return LogicResult::error($e->getMessage());
	}

	// Enrolling a first factor silently changes sign-in behavior (the account
	// starts being asked for it), so the moment the predicate flips is reported
	// for the page to say so (specs/second_factor_ux_coherence.md Change 3).
	$had_second_factor = $session->user_has_second_factor($user);

	try {
		$service = new PasskeyService();
		[$passkey, $prf_output_b64url] = $service->verifyRegistration(json_encode($credential), $label);
	} catch (Exception $e) {
		return LogicResult::error($e->getMessage());
	}

	// The authenticator evaluated the vault context during creation, so the
	// credential can be activated without the separate ceremony — when the
	// request also presents a fresh unlocker (specs/unseal_daemon.md B1).
	// Best-effort: the same guards as vault_add_passkey_verify, and any refusal
	// leaves an ordinary not-yet-activated passkey behind — never a failed
	// enrollment. A refusal's reason rides back for the page to show.
	$vault_activated = false;
	$vault_activation_error = null;
	// Most security keys make no secret until they are used: the page then used
	// the new passkey once more (vault_add_passkey_options) and sends that answer
	// too, so the unlocker is asked for once. Only the new passkey's counts.
	if ($prf_output_b64url === null && $derivation !== null && isset($input['unlocker'])) {
		try {
			[, $answered, $prf_output] = $service->verifyDerivation(json_encode($derivation), 'vault-kek', 'add');
			if ((int)$answered->key !== (int)$passkey->key) {
				throw new PasskeyException('Another passkey answered, not the new one.');
			}
			$passkey = $answered;
			$prf_output_b64url = ParagonIE\ConstantTime\Base64UrlSafe::encodeUnpadded($prf_output);
		} catch (Exception $e) {
			$vault_activation_error = $e->getMessage();
		}
	}
	if ($prf_output_b64url !== null && isset($input['unlocker'])) {
		[$vault_activated, $vault_activation_error] = _passkey_register_try_vault_activation(
			$ceremonies, $user, $passkey, $prf_output_b64url, $input['unlocker']);
	}

	SecurityAlert::changed($user, 'The passkey "' . (trim((string)$passkey->get('pkc_label')) ?: 'Passkey')
		. '" was just added to your account' . ($vault_activated ? ' and opens your encrypted vault.' : '.'));

	return LogicResult::render([
		'passkey' => $passkey->export_for_api(),
		'vault_activated' => $vault_activated,
		'vault_activation_error' => $vault_activation_error,
		'became_second_factor' => !$had_second_factor && $session->user_has_second_factor($user),
		// A key that can only be touched protects password sign-in and confirms
		// nothing sensitive: the page says that an app is needed for the rest.
		'touch_only' => $passkey->touch_only(),
	]);
}

/**
 * Wrap the vault's secret under the creation-time PRF output, in an open under
 * the presented unlocker. Mirrors vault_add_passkey_verify's guards (no
 * duplicate wrapping, one live key generation); returns [activated, reason].
 * FALSE is a normal outcome, not an error - the passkey stays enrolled and the
 * Activate action remains available.
 */
function _passkey_register_try_vault_activation(VaultCeremonies $ceremonies, $user, $passkey, string $prf_output_b64url, $unlocker_input): array {
	try {
		$vault = UserEncryptionVault::loadForUser((int)$user->key);
		if (!$vault) {
			return [false, null];
		}
		$existing = new MultiUserEncryptionWrapping([
			'vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_PASSKEY, 'credential_id' => $passkey->key,
		]);
		if ($existing->count_all() > 0) {
			return [true, null];
		}
		if (count(UserEncryptionWrapping::liveGenerations((int)$vault->key)) > 1) {
			return [false, VaultCeremonies::unfinishedRotationMessage((int)$user->key, 'activate this passkey')];
		}
		$prf_output = ParagonIE\ConstantTime\Base64UrlSafe::decodeNoPadding($prf_output_b64url);
		$wrapping = UserEncryptionWrapping::reserve(
			$vault->key, UserEncryptionWrapping::TYPE_PASSKEY,
			$passkey->key, $passkey->get('pkc_label'), (int)$vault->get('uev_key_generation')
		);
		try {
			$opened = $ceremonies->openWithUnlocker($user, $vault, $unlocker_input,
				[$wrapping->wrapEntry($prf_output)]);
		} catch (VaultCeremonyException $e) {
			$wrapping->soft_delete();
			return [false, $e->getMessage()];
		}
		$wrapping->storeWrapped($opened['wrappings'][0]);
		return [true, null];
	} catch (\Throwable $e) {
		error_log('passkey_register: creation-time vault activation failed for user '
			. $user->key . ' credential ' . $passkey->key . ': ' . $e->getMessage());
		return [false, null];
	}
}

function passkey_register_verify_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Complete passkey enrollment and persist the new credential; with unlocker ({credential} from vault_unlock_options, {passphrase_kek} or {code_kek}) also activates it for the vault, and a {credential} is the recent step-up as well',
		'input' => [
			'credential' => ['type' => 'object', 'required' => true, 'label' => 'WebAuthn credential response'],
			'label' => ['type' => 'string', 'required' => false, 'label' => 'Passkey label'],
			'unlocker' => ['type' => 'object', 'required' => false, 'label' => 'Fresh unlocker: {credential} from vault_unlock_options, {passphrase_kek} or {code_kek}'],
			'derivation' => ['type' => 'object', 'required' => false, 'label' => 'The new passkey\'s answer to vault_add_passkey_options, when creating it made no vault secret'],
		],
	];
}
?>
