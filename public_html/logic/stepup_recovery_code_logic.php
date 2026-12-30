<?php
/**
 * Confirm it is you with a vault recovery code (/profile/verify-stepup).
 *
 * For a signed-in person whose passkey is lost, reset or on another device.
 * The code is spent and the session is marked confirmed, exactly as a passkey
 * or an authenticator code marks it. It opens no vault and signs nobody in,
 * and the account is told by email. The page posts only the account half of
 * the code's KEK; the code itself never reaches here.
 *
 * Its wrong codes count with those of vault_unlock_recovery: two doors for the
 * same code, one limit. A session held to adding a new second factor is
 * refused before this runs (AccountHold).
 *
 * @version 1.0
 */
function stepup_recovery_code_logic(array $input): LogicResult {
	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	// Before a code is spent: a confirmation belongs to a browser session.
	if (!session_id()) {
		return LogicResult::error('Sign in again, then use the code.');
	}
	if (!RequestLogger::check_attempt_limit('vault_unlock_recovery', 10, 900, false)) {
		return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
	}
	$vault = UserEncryptionVault::loadForUser((int)$user->key);
	if (!$vault) {
		return LogicResult::error('This account has no vault, so it has no recovery codes.');
	}

	try {
		$left = (new VaultCeremonies())->confirmWithRecoveryKek($user, $vault, VaultCeremonies::decodeKek($input['code_kek'] ?? ''));
	} catch (VaultCeremonyException $e) {
		RequestLogger::log('vault_unlock_recovery', 'stepup', false, array('user_id' => $user->key));
		return LogicResult::error($e->getMessage());
	}
	$session->stamp_second_factor();
	RequestLogger::log('vault_unlock_recovery', 'stepup', true, array('user_id' => $user->key));

	// Best effort: a failed alert never undoes the confirmation.
	try {
		$to = (string)$user->get('usr_email');
		if ($to !== '') {
			EmailSender::quickSend(
				$to,
				trim((string)$settings->get_setting('site_name') . ' security alert'),
				'A vault recovery code was just used on your account to confirm a sensitive change. '
				. 'That code is used up, and you have ' . $left . ' left. If this was you, no action is needed. '
				. 'If this was NOT you, change your password immediately from a device you trust.'
			);
		}
	} catch (\Throwable $e) {
		error_log('stepup_recovery_code: alert email failed for user ' . $user->key . ': ' . $e->getMessage());
	}

	return LogicResult::render(array('verified' => true, 'codes_left' => $left));
}

function stepup_recovery_code_logic_descriptor() {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Confirm a signed-in person with a one-time vault recovery code: the account half of its KEK, derived in the browser (the code itself is never sent). Spends the code, marks the session recently re-verified, opens no vault',
		'input' => array(
			'code_kek' => array('type' => 'password', 'required' => true, 'label' => 'Account half of the recovery code KEK (base64url, 32 bytes)'),
		),
	);
}
?>
