<?php
/**
 * /change-password-required: an account flagged to choose its own password does so here.
 *
 * @version 1.5 - an account whose keys can only be touched gives its current password too: a key alone may have opened
 *               this session, and must not choose the password that goes with it
 * @version 1.4 - afterwards only someone who may open the users page goes to it; anyone else goes home
 * @version 1.3 - also asks for a password that crossed plain http (usr_password_exposed_time), on HTTPS only,
 *               and says why
 * @version 1.2 - a hosted site whose included email is still being set up says that instead of pointing at a provider
 * @version 1.1 - the email setup line shows only while no mail provider is configured; the unused
 *               XMLHttpRequest branch is gone (the page is a plain form post)
 */
// PathHelper, Globalvars, SessionControl are pre-loaded - no need to require them

function change_password_required_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	// Must be logged in to access this page
	if (!$session->is_logged_in()) {
		return LogicResult::redirect('/login');
	}

	// Get current user
	$user = new User($session->get_user_id(), true);

	// Two reasons to be here: the account is flagged to choose its own
	// password, or its password crossed plain http and this connection is
	// secure (a new one typed on plain http would cross unprotected in turn).
	$forced = (bool)$user->get('usr_force_password_change');
	$exposed = $user->get('usr_password_exposed_time') !== NULL && LibraryFunctions::isSecure();
	// The users page is where a new site's owner starts. Anyone below its
	// level (a member an admin flagged) goes home instead.
	$done_to = ($forced && Access::permits('personal:read', $session)) ? '/admin/admin_users' : '/';
	if (!$forced && !$exposed) {
		// Clear the session cache to prevent redirect loops
		unset($_SESSION['force_password_change'], $_SESSION['password_exposed']);
		return LogicResult::redirect($done_to);
	}
	$page_vars['exposed_line'] = $exposed
		? 'You signed in before this site had a secure connection, so your password crossed the internet unprotected. Choose a new one.'
		: '';

	// Such an account's key signs in on a touch, and password plus touch set up
	// its authenticator app (PasskeyService::verifyAppSetup()). Whoever found
	// the key would hold both. It has no step-up to ask for instead.
	$page_vars['ask_current'] = $session->only_touch_factors($user);

	if (!empty($_POST)) {
		if ($page_vars['ask_current']) {
			$row = ['user_id' => (int)$user->key, 'key' => 'app_setup:' . (int)$user->key];
			list($max, $seconds) = SecondFactorCode::ACCOUNT;
			if (!RequestLogger::rate_limit_state('totp', $max, $seconds, false, null, $row['key'])['allowed']) {
				return LogicResult::error('Too many attempts. Please wait a few minutes and try again.');
			}
			$current = is_string($input['current_password'] ?? null) ? $input['current_password'] : '';
			if ($current === '' || (string)$user->get('usr_password') === '' || !$user->check_password($current)) {
				RequestLogger::log('totp', 'password_required', false, $row);
				return LogicResult::error('That is not your current password. If you do not know it, log out and use Forgot Password.');
			}
		}

		// Validate passwords
		if (empty($input['new_password'])) {
			return LogicResult::error('Please enter a new password.');
		}

		if ($input['new_password'] !== $input['confirm_password']) {
			return LogicResult::error('Passwords do not match.');
		}

		if (strlen($input['new_password']) < 8) {
			return LogicResult::error('Password must be at least 8 characters long.');
		}

		// The point of the plain-http ask is a password nobody could have read.
		if ($exposed && $user->check_password($input['new_password'])) {
			return LogicResult::error('Choose a password different from the one that crossed unprotected.');
		}

		// Update password and clear flag. Saved over HTTPS, the new password
		// also clears the plain-http mark (User::save()).
		$user->set('usr_password', User::GeneratePassword($input['new_password']));
		$user->set('usr_force_password_change', false);
		$user->save();

		// Clear the session cache so check_permission won't redirect anymore
		unset($_SESSION['force_password_change'], $_SESSION['password_exposed']);

		return LogicResult::redirect($done_to);
	}

	// A superadmin standing here is, on most sites, the owner of a deployment
	// that is minutes old — and the credential they are about to replace is the
	// one written to a file at install time. From here on the only way back into
	// the account is a password reset, which needs a mail provider that a fresh
	// site does not have. So this screen is where they are told.
	//
	// A link, not a redirect: someone who just chose a password is mid-task, and
	// being thrown into a settings form reads as a bug. Shown only while the
	// site has no working mail provider: a hosted site's mail is set up before
	// its owner first signs in, and telling them to set it up is untrue.
	$page_vars['show_email_setup_hint'] = Access::permits(10, $session)
		&& !change_password_required_mail_ready();
	// A hosted site's email is included and on its way: say that, never
	// "set up a mail provider".
	$page_vars['email_included_line'] = ($page_vars['show_email_setup_hint'] && HostedPlanNotice::includedMailPending())
		? HostedPlanNotice::includedMailPendingLine() : '';

	return LogicResult::render($page_vars);
}

function change_password_required_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Satisfy a forced password-change requirement for admin users.',
		'requires_session' => true,
		'mutates'          => true,
		'input'            => [
			'current_password' => ['type' => 'password', 'required' => false, 'label' => 'Current password (asked of an account whose only second factor is a key that can only be touched)'],
			'new_password' => ['type' => 'password', 'required' => true, 'label' => 'New password'],
			'confirm_password' => ['type' => 'password', 'required' => true, 'label' => 'Confirm password'],
		],
	];
}

/** Does the site have an outbound mail provider chosen and configured? */
function change_password_required_mail_ready(): bool {
	$provider = EmailSender::getActiveProvider();
	if ($provider === null) {
		return false;
	}
	$check = $provider::validateConfiguration();
	return !empty($check['valid']);
}
