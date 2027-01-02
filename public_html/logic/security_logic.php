<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function security_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/api_keys_class.php'));

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$session->set_return();

	$settings = Globalvars::get_instance();
	require_once(PathHelper::getComposerAutoloadPath());

	$user = new User($session->get_user_id(), TRUE);

	$page_vars = array();
	$page_vars['settings'] = $settings;
	$page_vars['user'] = $user;
	$page_vars['totp_enabled'] = $user->has_totp_enabled();
	$page_vars['totp_enabled_time'] = $user->get('usr_totp_enabled_time');
	$page_vars['setup_in_progress'] = false;
	$page_vars['secret'] = null;
	$page_vars['qr_uri'] = null;
	$page_vars['provisioning_uri'] = null;
	$page_vars['backup_codes'] = null;
	$page_vars['just_enabled'] = false;
	$page_vars['has_second_factor'] = $session->user_has_second_factor($user);
	$page_vars['cadence'] = $user->two_factor_cadence();
	// Factor summary for the Second-factor sign-in panel — computed from the
	// same predicate the sign-in divert and step-up gates use, so the page can
	// never contradict what enforcement does (specs/second_factor_ux_coherence.md).
	$live_passkey_count = 0;
	if ($settings->get_setting('passkeys_enabled')) {
		require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
		$live_passkeys = new MultiPasskey(array('user_id' => (int)$user->key));
		$live_passkeys->load();
		$live_passkey_count = count($live_passkeys);
	}
	$page_vars['factor_summary'] = array(
		'active'        => $page_vars['has_second_factor'],
		'totp'          => $page_vars['totp_enabled'],
		'passkey_count' => $live_passkey_count,
	);
	// External recovery address (specs/mailbox_security_levels.md § Password reset).
	$page_vars['recovery_email'] = trim((string)$user->get('usr_recovery_email'));
	$page_vars['recovery_email_verified'] = $user->has_verified_recovery_email();

	$msgtxt_from_get = $input['msgtext'] ?? null;
	if ($msgtxt_from_get) {
		$message = new DisplayMessage(htmlspecialchars($msgtxt_from_get), 'Security',
			'/\/profile\/security.*/', DisplayMessage::MESSAGE_WARNING,
			DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
	}

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	$action = LibraryFunctions::isFormSubmission() ? (string)($input['action'] ?? '') : '';

	// An authenticator app and a recovery address outlive a password reset, so
	// the account's own address is confirmed before either is added.
	$page_vars['confirm_email_first'] = $user->confirm_email_first();
	if ($page_vars['confirm_email_first'] !== null
			&& in_array($action, array('start_enable', 'confirm_enable', 'set_recovery_email'), true)) {
		TotpSetup::forget();
		if ($session->is_api_context()) {
			return LogicResult::error($page_vars['confirm_email_first']);
		}
		$session->save_message(new DisplayMessage(htmlspecialchars($page_vars['confirm_email_first']), 'Not added',
			'/\/profile\/security.*/', DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'resend_confirmation') {
		list($said, $level) = Activation::resendConfirmation($user);
		$session->save_message(new DisplayMessage($said, 'Confirm your email', '/\/profile\/security.*/',
			$level, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'vault_code_check' || $action === 'vault_code_check_client') {
		// Recovery-code dry run (specs/recovery_readiness.md): checked, never
		// consumed. Sensitive enough to demand a fresh second factor, and
		// rate-limited so the check is no better a guessing oracle than the
		// real recovery flow. Text that is not shaped like a code is refused
		// first: no step-up for a paste of the wrong thing.
		if ($action === 'vault_code_check' && !SealedBox::isRecoveryCodeShaped((string)($input['code'] ?? ''))) {
			$session->save_message(new DisplayMessage(SealedBox::RECOVERY_CODE_SHAPE_MESSAGE, 'Recovery code check',
				'/\/profile\/security.*/', DisplayMessage::MESSAGE_WARNING,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
			return LogicResult::redirect('/profile/security');
		}
		$stepup = $session->require_recent_second_factor('/profile/security');
		if ($stepup !== null) {
			return $stepup;
		}
		require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
		require_once(PathHelper::getIncludePath('includes/RecoveryReadiness.php'));
		if (!RequestLogger::check_attempt_limit('recovery_readiness_verify', 10, 900, false)) {
			$outcome = array('ok' => false, 'message' => 'Too many verification attempts. Wait a few minutes and try again.');
		} elseif ($action === 'vault_code_check') {
			$outcome = RecoveryReadiness::verifyMemberVaultCode($session,
				(string)($input['scope'] ?? ''), (string)($input['code'] ?? ''));
		} else {
			$outcome = RecoveryReadiness::recordClientDryRun((int)$session->get_user_id(),
				(string)($input['scope'] ?? ''), ($input['passed'] ?? '') === '1', $session);
		}
		$message = new DisplayMessage(htmlspecialchars($outcome['message']),
			$outcome['ok'] ? 'Success' : 'Recovery code check',
			'/\/profile\/security.*/',
			$outcome['ok'] ? DisplayMessage::MESSAGE_ANNOUNCEMENT : DisplayMessage::MESSAGE_WARNING,
			DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'set_cadence') {
		// 2FA cadence (specs/mailbox_security_levels.md § 5.2). Changing it is a
		// sensitive action — re-confirm the second factor first.
		$stepup = $session->require_recent_second_factor('/profile/security');
		if ($stepup !== null) {
			return $stepup;
		}
		$brake = DnsRecovery::brakeMessage($user);
		if ($brake !== null) {
			$session->save_message(new DisplayMessage(htmlspecialchars($brake), 'Not changed', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
			return LogicResult::redirect('/profile/security');
		}
		$new_cadence = ($input['cadence'] ?? '') === 'sensitive_only' ? 'sensitive_only' : 'every_login';
		$user->set('usr_2fa_cadence', $new_cadence);
		$user->save();
		$page_vars['cadence'] = $new_cadence;
		$msgtxt = $new_cadence === 'sensitive_only'
			? 'Sign-in is now password-only. Your second factor is asked at sensitive actions. Note: a phished password can then see your Standard mail and mailbox metadata.'
			: 'Your second factor is now asked at every sign-in.';
		$message = new DisplayMessage($msgtxt, 'Second-factor cadence updated', '/\/profile\/security.*/',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'set_recovery_email') {
		// Setting an external recovery address adds a reset path
		// (specs/mailbox_security_levels.md § Password reset), so it is a
		// sensitive action — re-confirm the second factor first.
		$stepup = $session->require_recent_second_factor('/profile/security');
		if ($stepup !== null) {
			return $stepup;
		}
		$brake = DnsRecovery::brakeMessage($user);
		if ($brake !== null) {
			$session->save_message(new DisplayMessage(htmlspecialchars($brake), 'Not changed', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
			return LogicResult::redirect('/profile/security');
		}
		require_once(PathHelper::getIncludePath('includes/Activation.php'));
		$candidate = strtolower(trim((string)($input['recovery_email'] ?? '')));
		if ($candidate === '' || strlen($candidate) > 64 || !LibraryFunctions::IsValidEmail($candidate)) {
			$msgtxt = 'Please enter a valid email address (up to 64 characters) for account recovery.';
			$message = new DisplayMessage($msgtxt, 'Invalid address', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);
			return LogicResult::redirect('/profile/security');
		}
		if ($candidate === strtolower((string)$user->get('usr_email'))) {
			$msgtxt = 'Your recovery address must be different from your login email — the point is an inbox you can still reach if you are locked out.';
			$message = new DisplayMessage($msgtxt, 'Choose a different address', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);
			return LogicResult::redirect('/profile/security');
		}
		// A recovery address on a mailbox hosted HERE is circular — locked out of the
		// account, the user cannot read that inbox either. Same Population-2 guard the
		// register/account-email flows apply (specs/mailbox_security_levels.md).
		$domain_class = PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php');
		if (is_file($domain_class)) {
			require_once($domain_class);
			try {
				$candidate_is_hosted = class_exists('InboundEmailDomain')
					&& InboundEmailDomain::isHostedEmailAddress($candidate);
			} catch (\Throwable $e) {
				// Plugin files ship everywhere but its tables exist only where it
				// has been activated; a missing table means no hosted domains here.
				$candidate_is_hosted = false;
			}
			if ($candidate_is_hosted) {
				$msgtxt = 'Choose a recovery address on an outside provider (Gmail, Outlook, etc.). A mailbox hosted here would be unreachable when you are locked out — the very situation recovery exists to solve.';
				$message = new DisplayMessage($msgtxt, 'Use an outside address', '/\/profile\/security.*/',
					DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
				$session->save_message($message);
				return LogicResult::redirect('/profile/security');
			}
		}
		// Throttle sends — the confirmation email goes to an arbitrary external
		// address, so an authenticated account must not become a spam cannon.
		require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
		if (!RequestLogger::check_attempt_limit('recovery_verify_send', 5, 3600)) {
			$msgtxt = 'Too many confirmation emails sent recently. Please wait an hour and try again.';
			$message = new DisplayMessage($msgtxt, 'Please wait', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);
			return LogicResult::redirect('/profile/security');
		}
		RequestLogger::log('recovery_verify_send', 'send', true, ['user_id' => (int)$user->key]);
		// Any earlier confirmation links die now (defense in depth; the verify step
		// also reconciles against this candidate).
		Activation::deleteUserCodes($user->key, Activation::RECOVERY_VERIFY);
		// Store the candidate as unverified; the emailed link promotes it.
		$user->set('usr_recovery_email', $candidate);
		$user->set('usr_recovery_email_verified_time', null);
		$user->save();
		Activation::email_recovery_verify_send($user->key, $candidate);
		$msgtxt = 'A confirmation link was sent to ' . htmlspecialchars($candidate) . '. Open it from that inbox and press the button there to confirm. Until then it is not yet a reset path.';
		$message = new DisplayMessage($msgtxt, 'Confirm your recovery address', '/\/profile\/security.*/',
			DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'remove_recovery_email') {
		// Removing a reset path is also sensitive — re-confirm the second factor.
		$stepup = $session->require_recent_second_factor('/profile/security');
		if ($stepup !== null) {
			return $stepup;
		}
		$brake = DnsRecovery::brakeMessage($user);
		if ($brake !== null) {
			$session->save_message(new DisplayMessage(htmlspecialchars($brake), 'Not changed', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
			return LogicResult::redirect('/profile/security');
		}
		require_once(PathHelper::getIncludePath('includes/Activation.php'));
		// Kill any outstanding confirmation links so a removed address cannot be
		// resurrected by an old link.
		Activation::deleteUserCodes($user->key, Activation::RECOVERY_VERIFY);
		$user->set('usr_recovery_email', null);
		$user->set('usr_recovery_email_verified_time', null);
		$user->save();
		$msgtxt = 'Your recovery address has been removed.';
		$message = new DisplayMessage($msgtxt, 'Recovery address removed', '/\/profile\/security.*/',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::redirect('/profile/security');
	}

	// Adding an authenticator app to an account that already holds a second
	// factor (a passkey) asks for that factor first: a stolen session must not
	// be able to enroll a factor of its own and then confirm everything with
	// it. A no-op for an account with no factor. The confirm step allows 15
	// minutes, the time it takes to scan the code and type the first one.
	//
	// The one exception: the days after a DNS account recovery
	// (DnsRecovery::factorWaived()). The person may hold none of the
	// account's passkeys, and a new app is the factor the recovery leads to;
	// what a session with only that new app may not do is DnsRecovery's
	// 30-day brake. Registering a passkey is not excepted.
	//
	// An account whose keys can only be touched has no step-up to give. It
	// proves these two actions, and no other, with its password and a touch
	// (totp_setup_passkey_verify, PasskeyService::appSetupProven()).
	//
	// Nobody adds a factor to somebody else's account: an administrator in it
	// through Log in as user would hold the member's second factor.
	if (in_array($action, array('start_enable', 'confirm_enable'), true) && Access::person((int)$user->key) !== (int)$user->key) {
		$session->save_message(new DisplayMessage(
			'Only the person whose account this is can add an authenticator app to it. You are signed in as them through Log in as user.',
			'Not added', '/\/profile\/security.*/', DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
		return LogicResult::redirect('/profile/security');
	}
	$enrol_after_recovery = DnsRecovery::factorWaived($user);
	$app_setup_proven = !$page_vars['totp_enabled'] && in_array($action, array('start_enable', 'confirm_enable'), true)
		&& PasskeyService::appSetupProven($user);
	if ($action === 'start_enable' && !$page_vars['totp_enabled'] && !$enrol_after_recovery && !$app_setup_proven) {
		$stepup = $session->require_recent_second_factor('/profile/security');
		if ($stepup !== null) {
			return $stepup;
		}
	}
	if ($action === 'confirm_enable' && !$page_vars['totp_enabled'] && !$enrol_after_recovery && !$app_setup_proven) {
		$stepup = $session->require_recent_second_factor('/profile/security', 900);
		if ($stepup !== null) {
			return $stepup;
		}
	}

	if ($action === 'start_enable' && !$page_vars['totp_enabled']) {
		TotpSetup::begin($user);
		// Fall through to display the QR
	}

	if ($action === 'confirm_enable' && !$page_vars['totp_enabled']) {
		// Nothing to finish: the set-up's time is over, or the same request sent
		// twice (a double tap) has just finished it.
		$nothing_to_finish = function () use ($session, $user) {
			list($title, $msgtxt) = (new User($user->key, TRUE))->has_totp_enabled()
				? array('Already on', 'Your authenticator app was switched on a moment ago. If you did not see your backup codes, make new ones.')
				: array('Setup expired', 'Setup expired. Please start again.');
			if ($session->is_api_context()) {
				return LogicResult::error($msgtxt);
			}
			$session->save_message(new DisplayMessage($msgtxt, $title, '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
			return LogicResult::redirect('/profile/security');
		};
		$setup_secret = TotpSetup::pending($user);
		if ($setup_secret === null) {
			return $nothing_to_finish();
		}

		$submitted = isset($input['totp_code']) ? trim($input['totp_code']) : '';
		$canonical = preg_replace('/[\s-]+/', '', $submitted);
		if (!preg_match('/^\d{6}$/', $canonical)) {
			$msgtxt = 'Please enter the 6-digit code from your authenticator app.';
			$message = new DisplayMessage($msgtxt, 'Invalid code', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);

			$page_vars['setup_in_progress'] = true;
			$page_vars['secret'] = $setup_secret;
			$page_vars['provisioning_uri'] = _build_totp_uri($setup_secret, $user, $settings);
			$page_vars['qr_uri'] = _build_qr_data_uri($page_vars['provisioning_uri']);
			return LogicResult::render($page_vars);
		}

		$candidate_totp = \OTPHP\TOTP::createFromSecret($setup_secret);
		if (!$candidate_totp->verify($canonical, null, 1)) {
			$msgtxt = 'That code did not match. Please try again.';
			$message = new DisplayMessage($msgtxt, 'Invalid code', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);

			$page_vars['setup_in_progress'] = true;
			$page_vars['secret'] = $setup_secret;
			$page_vars['provisioning_uri'] = _build_totp_uri($setup_secret, $user, $settings);
			$page_vars['qr_uri'] = _build_qr_data_uri($page_vars['provisioning_uri']);
			return LogicResult::render($page_vars);
		}

		// Code valid — enable 2FA on the account, once: the same request sent
		// twice would replace the backup codes the first answer showed.
		if (!TotpSetup::finish($user, $setup_secret)) {
			return $nothing_to_finish();
		}
		$backup_codes = $user->generate_backup_codes();
		PasskeyService::endAppSetup();
		SecurityAlert::changed($user, 'An authenticator app was just added to your account.');

		$page_vars['totp_enabled'] = true;
		$page_vars['totp_enabled_time'] = $user->get('usr_totp_enabled_time');
		// This path renders in place, so the factor summary read before the
		// action must be refreshed or the panel says "Status: Off" beside
		// "Your authenticator app is set up".
		$page_vars['has_second_factor'] = $session->user_has_second_factor($user);
		$page_vars['factor_summary']['active'] = $page_vars['has_second_factor'];
		$page_vars['factor_summary']['totp'] = true;
		$page_vars['just_enabled'] = true;
		$page_vars['backup_codes'] = $backup_codes;
		return LogicResult::render($page_vars);
	}

	if ($action === 'cancel_enable') {
		TotpSetup::forget();
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'regenerate_backup_codes' && $page_vars['totp_enabled']) {
		// Sensitive action (specs/mailbox_security_levels.md § 5.5): new backup
		// codes are a persistence mechanism, so re-confirm the second factor first.
		$stepup = $session->require_recent_second_factor('/profile/security');
		if ($stepup !== null) {
			return $stepup;
		}
		$backup_codes = $user->generate_backup_codes();
		$page_vars['backup_codes'] = $backup_codes;
		$msgtxt = 'New backup codes have been generated. Your previous codes are no longer valid.';
		$message = new DisplayMessage($msgtxt, 'Backup codes regenerated', '/\/profile\/security.*/',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::render($page_vars);
	}

	if ($action === 'revoke_trusted_devices' && $page_vars['has_second_factor']) {
		$user->rotate_second_factor_hmac_key();
		$session->delete_trusted_device_cookie();
		$msgtxt = 'All trusted and remembered devices forgotten. Every device and every browser kept signed in will be asked for your second factor at its next sign-in.';
		$message = new DisplayMessage($msgtxt, 'Trusted and remembered devices forgotten', '/\/profile\/security.*/',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'disable' && $page_vars['totp_enabled']) {
		// Possession-factor invariant: an account holding a vault always keeps a
		// second way to sign in — TOTP or a live passkey. Turning TOTP off with no
		// live passkey would leave it signing in with a password alone. This
		// guards sign-in; no second factor ever opens the vault.
		// Where passkeys are switched off none of them is a way in.
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
		$vaults = new MultiUserEncryptionVault(['user_id' => $user->key]);
		$vaults->load();
		if ($vaults->count()) {
			if ($page_vars['factor_summary']['passkey_count'] === 0) {
				$msgtxt = 'An account with an encrypted vault needs a second way to sign in. '
					. ($settings->get_setting('passkeys_enabled')
						? 'Add a passkey first, then disable two-factor authentication.'
						: 'Passkeys are turned off on this site, so the authenticator app has to stay on.');
				$message = new DisplayMessage($msgtxt, 'Sign-in protection', '/\/profile\/security.*/',
					DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
				$session->save_message($message);
				return LogicResult::redirect('/profile/security');
			}
		}

		// An empty box is not a guess, so it is not counted as one.
		$confirmation = trim((string)($input['confirm_code'] ?? ''));
		$checked = $confirmation === '' ? array('ok' => false, 'reason' => 'format')
			: SecondFactorCode::check('turn_off', $user, $confirmation);

		if (!$checked['ok']) {
			$title = 'Too many attempts';
			if ($checked['reason'] === 'limited') {
				$msgtxt = 'Too many attempts. Please wait 5 minutes and try again.';
			} elseif ($checked['reason'] === 'limited_account') {
				$msgtxt = SecondFactorCode::ACCOUNT_LIMITED;
			} else {
				$title = 'Confirmation required';
				$msgtxt = 'Please confirm with a current 6-digit code or an 8-character backup code.';
			}
			$message = new DisplayMessage($msgtxt, $title, '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);
			return LogicResult::redirect('/profile/security');
		}

		// Counted again and turned off as one step: the last passkey may be going
		// at this same moment (VaultUnlock::holdUnlockers()).
		$turned_off = VaultUnlock::holdUnlockers((int)$user->key, function () use ($user, $vaults) {
			if ($vaults->count() && (new MultiPasskey(array('user_id' => (int)$user->key)))->count_all() === 0) {
				return false;
			}
			$user->disable_totp();
			return true;
		});
		if (!$turned_off) {
			$session->save_message(new DisplayMessage('An account with an encrypted vault needs a second way to sign in. '
				. 'Add a passkey first, then disable two-factor authentication.', 'Sign-in protection', '/\/profile\/security.*/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE));
			return LogicResult::redirect('/profile/security');
		}
		$session->delete_trusted_device_cookie();
		// Credential event (specs/mailbox_security_levels.md § 6.6): a 2FA method
		// change ends every vault window everywhere.
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		VaultUnlock::lockAll($user->key);
		SecurityAlert::changed($user, 'The authenticator app was just turned off on your account.');
		$page_vars['totp_enabled'] = false;
		$page_vars['totp_enabled_time'] = null;
		$msgtxt = 'The authenticator app has been turned off.';
		if ($page_vars['factor_summary']['passkey_count'] > 0) {
			$msgtxt .= ' Sign-ins will still ask for your passkey.';
		}
		$message = new DisplayMessage($msgtxt, 'Authenticator app turned off', '/\/profile\/security.*/',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'revoke_app_session') {
		$key_id = (int)($input['apk_api_key_id'] ?? 0);
		$api_key = $key_id ? new ApiKey($key_id, TRUE) : NULL;
		if ($api_key && $api_key->key && ($api_key->is_session() || $api_key->is_app_credential())
			&& $api_key->get('apk_usr_user_id') == $user->key
			&& !$api_key->get('apk_delete_time')) {
			$api_key->soft_delete();
			$message = new DisplayMessage('The app session has been signed out.', 'Session revoked',
				'/\/profile\/security.*/', DisplayMessage::MESSAGE_ANNOUNCEMENT,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);
		}
		return LogicResult::redirect('/profile/security');
	}

	// Sync devices. Unlinking must also revoke the credential, or the page would
	// be telling the user something untrue — the machine would vanish from the
	// list and carry on syncing.
	if ($action === 'revoke_sync_device' || $action === 'rename_sync_device') {
		require_once(PathHelper::getIncludePath('data/sync_devices_class.php'));
		$device_id = (int)($input['sde_sync_device_id'] ?? 0);
		$device = $device_id ? new SyncDevice($device_id, TRUE) : NULL;
		$owned = $device && $device->key
			&& (int)$device->get('sde_usr_user_id') === (int)$user->key
			&& !$device->get('sde_delete_time');

		if ($owned && $action === 'revoke_sync_device') {
			$key_id = (int)$device->get('sde_apk_api_key_id');
			if ($key_id > 0) {
				$device_key = new ApiKey($key_id, TRUE);
				if ($device_key->key && $device_key->get('apk_usr_user_id') == $user->key
					&& !$device_key->get('apk_delete_time')) {
					$device_key->soft_delete();
				}
			}
			// The key's revocation unlinks its device (ApiKey::soft_delete);
			// reload rather than save the copy read before it.
			$device = new SyncDevice((int)$device->key, TRUE);
			if ($device->key && !$device->get('sde_delete_time')) {
				$device->soft_delete();
			}
			$message = new DisplayMessage(
				htmlspecialchars($device->get('sde_device_name')) . ' is signed out and can no longer reach your account. Anything it already downloaded stays on it.',
				'Device unlinked',
				'/\/profile\/security.*/', DisplayMessage::MESSAGE_ANNOUNCEMENT,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
			$session->save_message($message);
		} elseif ($owned && $action === 'rename_sync_device') {
			$new_name = trim((string)($input['sde_device_name'] ?? ''));
			if ($new_name !== '') {
				$device->set('sde_device_name', mb_substr($new_name, 0, 64));
				$device->save();
			}
		}
		return LogicResult::redirect('/profile/security');
	}

	if ($action === 'revoke_all_app_sessions') {
		ApiKey::RevokeSessionKeysForUser($user->key);
		// Credential event (specs/mailbox_security_levels.md § 6.6): revoking app
		// sessions ends every vault window with them.
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		VaultUnlock::lockAll($user->key);
		$message = new DisplayMessage('All app sessions have been signed out.', 'Sessions revoked',
			'/\/profile\/security.*/', DisplayMessage::MESSAGE_ANNOUNCEMENT,
			DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'securitybox', TRUE);
		$session->save_message($message);
		return LogicResult::redirect('/profile/security');
	}

	// Keys that can only be touched: setting up the app starts with the
	// password and a touch ('key'), or needs the site's administrator where the
	// account has no password ('admin'). A set-up left until its proof ran out
	// starts again.
	$only_touch = $session->only_touch_factors($user);
	$page_vars['only_touch_factors'] = $only_touch;
	$page_vars['app_setup_asks'] = null;
	if ($only_touch && !$enrol_after_recovery && !$session->has_recent_second_factor()
			&& !PasskeyService::appSetupProven($user)) {
		$page_vars['app_setup_asks'] = (string)$user->get('usr_password') !== '' ? 'key' : 'admin';
	}

	// Default render — set up display state if a setup is currently in progress
	$setup_secret = !$page_vars['totp_enabled'] && $page_vars['app_setup_asks'] === null ? TotpSetup::pending($user) : null;
	if ($setup_secret !== null) {
		$page_vars['setup_in_progress'] = true;
		$page_vars['secret'] = $setup_secret;
		$page_vars['provisioning_uri'] = _build_totp_uri($setup_secret, $user, $settings);
		$page_vars['qr_uri'] = _build_qr_data_uri($page_vars['provisioning_uri']);
	}

	// Every credential a person's own device holds: signed-in apps (session
	// keys) and app credentials for one purpose (a mail app's app password).
	// Machine keys are an administrator's integrations, listed elsewhere.
	$app_sessions = array();
	foreach (new MultiApiKey(array(
		'user_id' => $user->key,
		'deleted' => false,
	), array('create_time' => 'DESC')) as $api_key) {
		if ($api_key->is_session() || $api_key->is_app_credential()) {
			$app_sessions[] = $api_key;
		}
	}
	$page_vars['app_sessions'] = $app_sessions;
	// Which of them open Private content with a key of their own: key id => name.
	$page_vars['phones'] = AppUnlock::phones((int)$user->key);

	// Recovery-code cards (specs/recovery_readiness.md): the user's own vault
	// scopes with unlocker counts, warnings, and the dry-run check.
	require_once(PathHelper::getIncludePath('includes/RecoveryReadiness.php'));
	try {
		$page_vars['recovery_items'] = RecoveryReadiness::memberVaultItems($session);
	} catch (Throwable $e) {
		$page_vars['recovery_items'] = array();
	}
	// Content vaults that open through the root have no recovery card; their
	// rotate controls are listed apart (specs/client_custody_mail.md WP6).
	try {
		$page_vars['through_root_vaults'] = VaultClientCustody::throughRootVaults((int)$user->key);
	} catch (Throwable $e) {
		$page_vars['through_root_vaults'] = array();
	}
	// Whether a confirmation is owed now, for the forms the page confirms in
	// place before they post (JoineryPasskeys.confirmForms).
	$page_vars['stepup'] = $session->form_stepup();

	// Linked sync devices. Listed separately from app sessions even though each
	// one owns a session key underneath: a computer that continuously syncs the
	// user's files is a different thing to reason about than a phone that has
	// signed in, and it carries facts (last check-in, feed position) that a bare
	// credential does not have.
	require_once(PathHelper::getIncludePath('data/sync_devices_class.php'));
	$sync_devices = new MultiSyncDevice(array(
		'user_id' => $user->key,
		'deleted' => false,
	), array('sde_create_time' => 'DESC'));
	$sync_devices->load();
	$page_vars['sync_devices'] = $sync_devices;
	// The api keys those devices own, so the App Sessions list below does not
	// show the same machine twice under a second name.
	$device_key_ids = array();
	foreach ($sync_devices as $sync_device) {
		$device_key_ids[(int)$sync_device->get('sde_apk_api_key_id')] = true;
	}
	$page_vars['sync_device_key_ids'] = $device_key_ids;


	return LogicResult::render($page_vars);
}

function _build_totp_uri($secret, $user, $settings) {
	$totp = \OTPHP\TOTP::createFromSecret($secret);
	$issuer = $settings->get_setting('totp_issuer_name');
	if (empty($issuer)) {
		$issuer = $settings->get_setting('site_name');
	}
	if (empty($issuer)) {
		$issuer = 'Joinery';
	}
	// The account as its owner signs in: the email, else the username.
	$totp->setLabel((string)($user->get('usr_email') ?: $user->get('usr_username')));
	$totp->setIssuer($issuer);
	return $totp->getProvisioningUri();
}

function _build_qr_data_uri($provisioning_uri) {
	$opts = new \chillerlan\QRCode\QROptions([
		'outputType' => \chillerlan\QRCode\QRCode::OUTPUT_MARKUP_SVG,
		'eccLevel'   => \chillerlan\QRCode\QRCode::ECC_M,
		'scale'      => 5,
	]);
	return (new \chillerlan\QRCode\QRCode($opts))->render($provisioning_uri);
}

function security_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Manage two-factor authentication settings. action=start_enable begins TOTP setup; confirm_enable confirms it; cancel_enable aborts pending setup; regenerate_backup_codes issues new codes; disable turns off TOTP.',
		'requires_session' => true,
		'mutates'          => true,
		'input'            => [
			'action' => ['type' => 'select', 'required' => true, 'label' => 'Action', 'options' => ['start_enable', 'confirm_enable', 'cancel_enable', 'regenerate_backup_codes', 'disable']],
			'totp_code' => ['type' => 'string', 'required' => false, 'label' => 'TOTP code (confirm_enable and disable)'],
			'confirm_code' => ['type' => 'string', 'required' => false, 'label' => 'Backup code (disable)'],
		],
	];
}
?>
