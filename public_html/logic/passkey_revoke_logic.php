<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function passkey_revoke_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	// Revoking a passkey is a sensitive action (specs/mailbox_security_levels.md
	// § 5.5): re-confirm the second factor first. Returns a flag the client uses
	// to run the step-up ceremony and retry (API surface — no redirect).
	if ($session->user_has_second_factor($user) && !$session->has_recent_second_factor()) {
		return LogicResult::render(['second_factor_required' => true,
			'error' => 'Confirm your identity with your second factor, then try again.']);
	}

	// The 30 days after a DNS account recovery: this waits for a passkey the
	// account held before it (DnsRecovery::brakeMessage()).
	$brake = DnsRecovery::brakeMessage($user);
	if ($brake !== null) {
		return LogicResult::error($brake);
	}

	$credential_id = (int)($input['credential_id'] ?? 0);

	// The vault's unlocker floor vetoes a revocation that would strand a
	// vault (< 1 remaining passkey wrapping AND < 3 unused recovery codes);
	// on success, the vault also cleans up the now-dead wrapping tied to
	// this credential.
	VaultUnlock::registerRevocationHooks();

	$name = trim((string)(new Passkey($credential_id, TRUE))->get('pkc_label')) ?: 'Passkey';
	$phones = AppUnlock::phones((int)$user->key);
	try {
		$service = new PasskeyService();
		$service->revoke($credential_id, $user);
	} catch (Exception $e) {
		// Covers both a not-found/not-owned passkey and a veto from a consumer's
		// unlocker floor (PasskeyRevocationVetoException) - either way the
		// message is safe to surface verbatim.
		return LogicResult::error($e->getMessage());
	}

	// A credential event ends every unlock window, wherever it is open: the
	// passkey removed may be the one that opened it.
	VaultUnlock::lockAll((int)$user->key);
	$phones_removed = AppUnlock::phonesGone((int)$user->key, $phones);

	// Removing a factor is the moment device trust re-earns: rotate the
	// trusted-device HMAC key so every skip-second-factor cookie dies
	// (specs/second_factor_ux_coherence.md).
	$user->rotate_second_factor_hmac_key();
	$session->delete_trusted_device_cookie();

	// Asked for with it (a lost or stolen device): everything a password
	// change ends goes, and this browser stays. Told apart by the generation,
	// which moves only when the other browsers were really ended.
	$signed_out = null;
	if (!empty($input['sign_out_elsewhere'])) {
		$generation = (int)$user->get('usr_session_generation');
		ApiKey::RevokeSessionKeysForUser((int)$user->key);
		$session->end_other_sessions($user);
		$signed_out = (int)$user->get('usr_session_generation') !== $generation;
	}
	SecurityAlert::changed($user, 'The passkey "' . $name . '" was just removed from your account.'
		. ($signed_out ? ' Every other browser, app and linked computer was signed out.' : ''));

	return LogicResult::render(['revoked' => true, 'signed_out_elsewhere' => $signed_out, 'phones_removed' => $phones_removed]);
}

function passkey_revoke_logic_descriptor() {
	return [
		'requires_session' => true,
		// session_write: this browser's session is stamped anew, so it outlives the sign-out it asked for.
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true, 'session_write' => true),
		'description' => 'Revoke an enrolled passkey (may be refused if a consumer\'s unlocker floor requires it), and with sign_out_elsewhere '
			. 'end every other browser session, app session, app password and linked device of the account. signed_out_elsewhere '
			. 'answers whether that was done, null when it was not asked for. phones_removed names the phones this passkey had let '
			. 'open Private content, which have to be set up again',
		'input' => [
			'credential_id' => ['type' => 'int', 'required' => true, 'label' => 'Passkey ID'],
			'sign_out_elsewhere' => ['type' => 'bool', 'required' => false, 'label' => 'Sign out everywhere else'],
		],
	];
}
?>
