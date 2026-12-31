<?php
/**
 * Sessionless passkey password-reset — step 2: verify
 * (specs/mailbox_security_levels.md § Password reset, Population 3).
 *
 * The security-critical authorizer. It verifies the passkey assertion and that
 * the account may use it (PasskeyService::verifyAccount()), then:
 *
 *   - For an account with NO active vault (or a vault holder with no INDEPENDENT
 *     second factor): the passkey alone authorizes the reset — a no-vault passkey
 *     is the unphishable front door, and a vault holder who never enrolled a
 *     factor separate from that passkey accepts passkey-alone as their floor.
 *   - For a vault holder WITH an independent second factor: the passkey is not
 *     enough. A stolen authorizer could otherwise reset + log in + unlock with a
 *     single key (the passkey transitively opening both doors, which § The role
 *     split forbids). So the response demands the second factor first; the
 *     browser runs it against /password-reset-2fa, then completes.
 *
 * Where the passkey alone authorizes, it must have verified its person: a touch
 * says that somebody holds the key, not who (PasskeyService::refuseTouchAlone()).
 * Whoever found the key would choose the password too, and a key that can only be
 * touched is then the second factor at sign-in as well, whatever else the account
 * holds.
 *
 * No session is opened: a reset must NOT leave a passkey-only login standing —
 * least of all for a vault holder, for whom sole passkey sign-in is disabled
 * account-wide. What the browser's session held is dropped, and a second factor
 * still owed leaves a scoped, expiring reset ticket in it. Authorization always
 * completes on /password-reset-2.
 *
 * @version 1.7 - a touch alone resets no account's password, whatever other factors it holds
 * @version 1.6 - a touch alone does not reset the password of an account whose keys can only be touched
 * @version 1.5 - no session is opened and thrown away; an account whose email is unconfirmed may still reset
 * @version 1.4 - the session id changes through SessionGuard::rotate()
 * @version 1.3 - the reset ticket names the passkey that was verified, from its own row, not the id the browser sent
 * @version 1.2 - open whether or not the site takes sign-ups (register_active gates registering only)
 * @version 1.1
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function password_reset_passkey_verify_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
	require_once(PathHelper::getIncludePath('includes/PasswordResetAuthorizers.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkey sign-in is not enabled.');
	}

	if (!RequestLogger::check_attempt_limit('password_reset', 10, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}

	$credential = $input['credential'] ?? null;
	if (!is_array($credential)) {
		return LogicResult::error('Missing passkey credential response.');
	}

	try {
		$service = new PasskeyService();
		$user = $service->verifyAccount(json_encode($credential), false);
	} catch (Exception $e) {
		RequestLogger::log('password_reset', 'passkey_verify', false);
		return LogicResult::error($e->getMessage());
	}

	$uid = (int)$user->key;
	if ($user->get('usr_password_recovery_disabled')) {
		return LogicResult::error('Password recovery is turned off for this account. Please contact us.');
	}

	$is_vault  = $user->has_active_vault();
	// Which passkey this was is read from the passkey's own row. The id the
	// browser sends beside its answer is not signed: a made-up one there
	// would make the same passkey look like a second one at the next step.
	$used_cred = $service->verifiedCredentialId();
	$second    = PasswordResetAuthorizers::secondFactorRequirement($user, $used_cred);
	$second_owed = $is_vault && $second['needs'];

	if (!$second_owed) {
		try {
			$service->refuseTouchAlone('Reset your password by email instead, or ask this site\'s administrator to help you.');
		} catch (PasskeyException $e) {
			RequestLogger::log('password_reset', 'passkey_verify', false, ['user_id' => $uid]);
			return LogicResult::error($e->getMessage());
		}
	}

	// Whoever this browser was signed in as, the reset starts from an empty
	// session with an id of its own.
	$_SESSION = array();
	SessionGuard::rotate();

	if ($second_owed) {
		// Stash a scoped, expiring ticket: passkey proven, second factor pending.
		$_SESSION['pwreset_pk_user_id']  = $uid;
		$_SESSION['pwreset_pk_used_cred'] = $used_cred;
		$_SESSION['pwreset_pk_expires']  = time() + PasswordResetAuthorizers::PENDING_TTL;
		RequestLogger::log('password_reset', 'passkey_verify_pending_2fa', true, ['user_id' => $uid]);
		return LogicResult::render([
			'second_factor_required' => true,
			'redirect' => '/password-reset-2fa',
		]);
	}

	// Passkey alone authorizes: no vault, or vault holder with no independent factor.
	RequestLogger::log('password_reset', 'passkey_verify', true, ['user_id' => $uid]);
	return LogicResult::render([
		'reset_authorized' => true,
		'redirect' => PasswordResetAuthorizers::issueResetUrl($user),
	]);
}

function password_reset_passkey_verify_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => false,
		'description' => 'Complete a passkey password reset; vault holders are told when a second factor is still required',
		'input' => [
			'credential' => ['type' => 'object', 'required' => true, 'label' => 'WebAuthn credential response'],
		],
	];
}
?>
