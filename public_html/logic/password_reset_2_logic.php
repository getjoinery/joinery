<?php
/**
 * @version 1.10 - a first password on an account nobody signed up with waits until the site takes sign-ups
 *                 (User::waits_for_sign_ups()); any other password is reset whether or not it does
 * @version 1.9 - a code mailed to a mailbox of this site sets no password for an account a touch alone signs in; one
 *                mailed to a recovery address elsewhere does
 * @version 1.8 - the two passwords are compared exactly: two number-like ones ('1e7', '10000000') are not the same
 * @version 1.7 - takes only a password reset code: a signup verification link sets no password
 * @version 1.6 - a reset code a DNS account recovery issued completes that recovery in the same save as the password
 * @version 1.5 - a reset code that does not open is logged, so the five-tries limit on this form counts something
 * @version 1.4 - refuses the password that crossed plain http as the new one (specs/plain_http_sign_in.md)
 * @version 1.2 - opened with no act_code, the page shows its form instead of warning on the missing key
 * @version 1.1 - the terms checkbox appears only for terms the person owes (TermsOwed); its links sit above
 *                 it, where they render, instead of inside the label FormWriter escapes
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function password_reset_2_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	// Opened without a code (a bookmark, a mistyped link): the form shows, and
	// a submit is refused as expired below.
	$act_code = (string)($input['act_code'] ?? '');
	$page_vars['act_code'] = $act_code;
	$page_vars['message'] = null;

	// Decide whether to render the terms checkbox. Show it when this code resolves
	// to a user who has never accepted terms (typically a recipient auto-create or
	// admin-add user using the reset link as activation).
	$page_vars['terms_already_accepted'] = true;
	if ($act_code) {
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		$pre_user_id = Activation::getIdFromTempCode($act_code, Activation::PASSWORD_RESET);
		if ($pre_user_id) {
			$pre_user = new User($pre_user_id, true);
			$page_vars['terms_already_accepted'] = TermsOwed::owed($pre_user) === null;
		}
	}

	if (!empty($_POST)) {

		if (!RequestLogger::check_attempt_limit('password_reset_complete', 5, 900, false)) {
			return LogicResult::error('Too many reset attempts. Please wait a few minutes and try again.');
		}

		$success = Activation::checkTempCode($act_code, Activation::PASSWORD_RESET);

		if(!$success){
			// The row the limit above counts: a code that does not open is a guess.
			RequestLogger::log('password_reset_complete', 'reset_code', false, ['note' => 'Reset code not accepted']);
			return LogicResult::error('Sorry, this code has expired.  Please <a href="/password-reset-1">click here</a> to send another password reset email.');
		}

		if(!isset($input['usr_password']) || !isset($input['usr_password_again'])){
			return LogicResult::error('The following required fields were not set: passwords');
		}

		if ($input['usr_password'] !== $input['usr_password_again']) {
			return LogicResult::error('Your password did not match in both fields.');
		}

		// A password that crossed plain http is not chosen again here, which
		// would clear the site's ask for a new one (User::save()). Asked before
		// the code is spent, so the person can try another.
		$reset_id = Activation::getIdFromTempCode((string)$act_code, Activation::PASSWORD_RESET);
		if ($reset_id) {
			$reset_user = new User($reset_id, TRUE);
			if ($reset_user->waits_for_sign_ups()) {
				return LogicResult::error(User::SIGN_UPS_CLOSED);
			}
			if ($reset_user->get('usr_password_exposed_time') !== NULL && !PlainHttpPassword::exposing_request()
					&& $reset_user->check_password($input['usr_password'])) {
				return LogicResult::error('Choose a password different from the one that crossed unprotected.');
			}
			// With no password on the account, whoever found its key is signed
			// in by a touch, and can read a code mailed to a mailbox here; one
			// mailed to a recovery address elsewhere stands. A DNS account
			// recovery's code was not mailed.
			$mailed_to = (string)Activation::getTempCodeInfo((string)$act_code, Activation::PASSWORD_RESET)->act_usr_email;
			if ((string)$reset_user->get('usr_password') === '' && $session->only_touch_factors($reset_user)
					&& class_exists('InboundEmailDomain') && InboundEmailDomain::isHostedEmailAddress($mailed_to)
					&& DnsRecovery::waitForResetCode((string)$act_code) === null) {
				return LogicResult::error('This code was sent to a mailbox on this site, and the key of this account can only confirm that you have it, not that it is you. '
					. Passkey::TOUCH_ONLY_ADMIN);
			}
		}

		// Attempt to activiate the user if they aren't already activated and get the user
		$user = Activation::ActivateUser($act_code, NULL, 'password_reset');

		if (!$user) {
			RequestLogger::log('password_reset_complete', 'reset_code', false, ['note' => 'Reset code not accepted']);
			return LogicResult::error('Sorry, this form has expired.  Please <a href="/password-reset-1">click here</a> to send another password reset email.');
		}

		if($user->get('usr_password_recovery_disabled')){
				return LogicResult::error('This feature is turned off for this user.  Please email us to recover your password.');
		}

		$terms_already_accepted = TermsOwed::owed($user) === null;
		if (!$terms_already_accepted && empty($input['accept_terms'])) {
			return LogicResult::error('Tick the box to agree to the terms before you continue.');
		}

		// A code a DNS account recovery's Finish issued completes that recovery
		// here, in the one save that sets the password: the account never sits
		// with its authenticator app removed and its old password still working.
		$recovery = DnsRecovery::waitForResetCode((string)$act_code);
		if ($recovery !== null && !DnsRecovery::mayComplete($recovery, $user)) {
			return LogicResult::error('This recovery was stopped, so the password was not changed.');
		}

		$user->set('usr_password', User::GeneratePassword($input['usr_password']));
		// The person has just chosen this password themselves: a one-time
		// password's demand for a new one is met.
		$user->set('usr_force_password_change', false);
		if (!$terms_already_accepted) {
			$user->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
		}
		if ($recovery !== null) {
			DnsRecovery::applyTo($recovery, $user);
		}
		// No one is signed in: the reset code proved above is the authority.
		$saved = DbConnector::transaction(function () use ($user, $recovery) {
			// The recovery and its reset code are single-use together: a
			// recovery stopped or finished a moment ago sets nothing.
			if ($recovery !== null && !DnsRecovery::claim($recovery)) {
				return false;
			}
			SystemBase::rule_checked_write(function () use ($user) { $user->save(); });
			return true;
		});
		if (!$saved) {
			return LogicResult::error('This recovery was stopped, so the password was not changed.');
		}
		if ($recovery !== null) {
			DnsRecovery::completed($recovery, $user);
		}

		// A password reset re-issues the SESSION, never the vault
		// (specs/mailbox_security_levels.md § Password reset): it is a credential
		// event, so every open unlock window everywhere ends and the account is
		// alerted. Sealed content still demands an unlocker ceremony the resetter
		// cannot fake — so reset stays humane, not a total-takeover event.
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		VaultUnlock::lockAll($user->key);
		try {
			require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
			$to = (string)$user->get('usr_email');
			if ($to !== '') {
				EmailSender::quickSend(
					$to,
					trim((string)$settings->get_setting('site_name') . ' security alert'),
					"Your account password was just reset. If this was you, no action is needed. "
					. "If this was NOT you, contact us immediately."
				);
			}
		} catch (\Throwable $e) {
			error_log('password_reset_2: alert email failed for user ' . $user->key . ': ' . $e->getMessage());
		}

		// Now delete the code
		Activation::deleteTempCode($act_code);
		$page_vars['message_type'] = 'success';
		$page_vars['message_title'] = 'Password reset';
		$page_vars['message'] = 'Your password has been reset. <a href="/login">Click here to log in</a>.';
	}

	return LogicResult::render($page_vars);
}

/**
 * Form builder — single source for the web set-new-password form and the JSON
 * form definition (GET /api/v1/form/password_reset_2?act_code=...). The terms
 * checkbox appears only when the code resolves to a user who has never
 * accepted terms (recipient auto-create / admin-add using the reset link as
 * activation).
 */
function password_reset_2_logic_form($formwriter, $user = null, $input = []) {
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$act_code = $input['act_code'] ?? '';
	$formwriter->hiddeninput('act_code', '', ['value' => $act_code]);

	$formwriter->passwordinput('usr_password', 'New Password:', [
		'required' => true,
		'autocomplete' => 'new-password',
	]);
	$formwriter->passwordinput('usr_password_again', 'Confirm Password:', [
		'required' => true,
		'autocomplete' => 'new-password',
	]);

	$owed = null;
	if ($act_code) {
		$pre_user_id = Activation::getIdFromTempCode($act_code, Activation::PASSWORD_RESET);
		if ($pre_user_id) {
			$owed = TermsOwed::owed(new User($pre_user_id, true));
		}
	}

	if ($owed !== null) {
		// A checkbox label is text (FormWriter escapes it), so the links go in a line above it.
		echo '<p class="jy-auth-note">Please read ' . TermsOwed::linksHtml($owed) . '.</p>';
		$formwriter->checkboxinput('accept_terms', TermsOwed::labelText($owed), [
			'required' => true,
		]);
	}

	$formwriter->submitbutton('btn_submit', 'Set Password');
}

function password_reset_2_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Set a new password using a one-time reset code.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => [
			'act_code' => ['type' => 'string', 'required' => true, 'label' => 'Reset code'],
			'usr_password' => ['type' => 'password', 'required' => true, 'label' => 'New password'],
			'usr_password_again' => ['type' => 'password', 'required' => true, 'label' => 'Confirm new password'],
		],
	];
}
?>
