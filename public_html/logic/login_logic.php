<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function login_logic(array $input): LogicResult{

	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/logins_class.php'));

	// The activation link (activation_content) opens /login?act_code=. Opening
	// it verifies nothing: the Verify button on /verify-email does, by POST.
	if (!empty($input['act_code'])) {
		return LogicResult::redirect('/verify-email?act_code=' . rawurlencode((string)$input['act_code']));
	}

	//NOW PROCESS REGULAR LOGIN

	$page_vars = array();
	// Check if the page was requested with jQuery, if so, we should process this page differently
	$ajax = !(empty($_SERVER['HTTP_X_REQUESTED_WITH']) || $_SERVER['HTTP_X_REQUESTED_WITH'] != 'XMLHttpRequest');

	// AJAX requests will be handled by the new ErrorManager system

	if (!empty($_POST)) {
		// Too many failed sign-ins, counted three ways, each 10 in 15 minutes:
		// from the caller's network (an IPv6 caller's whole /64); for the email
		// or username typed, so a caller with many networks cannot aim them all
		// at one account; and for the account it names, so typing its email and
		// its username does not buy two allowances. The typed text's count is
		// kept whether or not an account has it, and every refusal reads the
		// same, so the limit says nothing about which accounts exist. Passkey
		// sign-in keeps its own count (passkey_login).
		$too_many_attempts = function () use ($ajax) {
			if ($ajax) {
				require_once(__DIR__ . '/../includes/Exceptions/AuthenticationException.php');
				throw new AuthenticationException('Too many failed login attempts. Please try again in 15 minutes.');
			}
			return LogicResult::redirect('/login?msgtext=too_many_attempts');
		};
		if (!RequestLogger::check_attempt_limit('login', 10, 900, false)) {
			return $too_many_attempts();
		}

		// A sign-in needs no cookie, so SameSite cannot stop another site's form
		// from signing a visitor into an account it controls: the form's token
		// must be one this session issued.
		// One that is not (an old tab, or a page opened since that issued its
		// form a new token) is sent back to a fresh form with a message saying
		// so: nothing was checked, so it is not a failed sign-in.
		if (!SessionControl::form_token_issued($input['_csrf_token'] ?? '')) {
			if ($ajax) {
				throw new AuthenticationException('This sign-in form had gone out of date. Reload the page and sign in again.');
			}
			return LogicResult::redirect('/login?msgtext=form_expired');
		}

		if ((empty($input['email']) && empty($input['lbx_email'])) ||
			(empty($input['password']) && empty($input['lbx_password']))) {
			if ($ajax) {
				require_once(__DIR__ . '/../includes/Exceptions/ValidationException.php');
				throw new ValidationException('Please enter both your email or username and a password to login.', [
					'email' => 'Email or username is required',
					'password' => 'Password is required'
				]);
			} else {
				return LogicResult::redirect('/login?retry=1');
			}
		}

		$email = empty($input['email']) ? $input['lbx_email'] : $input['email'];
		$password = empty($input['password']) ? $input['lbx_password'] : $input['password'];
		$account_key = RequestLogger::username_key((string)$email);
		$user = User::GetByLogin($email);
		// A browser that has signed in to this account before is counted on its
		// own: a stranger's wrong guesses at the username fill the account's
		// count, and would otherwise lock the owner out for as long as the
		// stranger keeps guessing. Guessing stays capped either way, at 10 per
		// 15 minutes on each count, and per network above.
		$known_device = $user && SessionControl::get_instance()->has_known_device_cookie($user);
		if ($known_device) {
			if (!RequestLogger::rate_limit_state('login', 10, 900, false, null, RequestLogger::known_device_key($user->key))['allowed']) {
				return $too_many_attempts();
			}
		} elseif (!RequestLogger::rate_limit_state('login', 10, 900, false, null, $account_key)['allowed']
				|| ($user && !RequestLogger::rate_limit_state('login', 10, 900, false, $user->key)['allowed'])) {
			return $too_many_attempts();
		}
		if (!$user) {
			User::spend_password_check($password);
		}

		if (!$user || !$user->check_password($password)) {
			// Email/username or password was incorrect. One row carries both
			// counts: the text typed, and the account when there is one.
			$failure = array(
				'note' => 'Failed login for: ' . $email,
				'key'  => $account_key,
			);
			if ($known_device) {
				// On the known browsers' count, and on neither of a stranger's.
				$failure['key'] = RequestLogger::known_device_key($user->key);
			} elseif ($user) {
				$failure['user_id'] = $user->key;
			}
			RequestLogger::log('login', 'login_attempt', false, $failure);
			if ($ajax) {
				require_once(__DIR__ . '/../includes/Exceptions/AuthenticationException.php');
				throw new AuthenticationException('Your username or password was incorrect. Please try again, or sign up if you don\'t have an account.');
			} else {
				// The typed address waits in the session for the retry form,
				// never in the URL (history, access logs, referers).
				$_SESSION['login_retry_email'] = (string)$email;
				return LogicResult::redirect('/login?retry=1');
			}
		}

		// Check IP restriction (if configured for this user): the same
		// auth-grade address the API key restriction reads.
		$client_ip = (string)SessionControl::get_client_ip(true);
		if (!$user->is_ip_allowed($client_ip)) {
			if ($ajax) {
				require_once(__DIR__ . '/../includes/Exceptions/AuthenticationException.php');
				throw new AuthenticationException('Login from this IP address (' . $client_ip . ') is not permitted for this account.');
			} else {
				$_SESSION['login_retry_email'] = (string)$email;
				return LogicResult::redirect("/login?retry=1&ip_blocked=1&ip=" . rawurlencode($client_ip));
			}
		}

		// Here we know the user/password was good and IP is allowed
		$session = SessionControl::get_instance();
		$page_vars['session'] = $session;
		$settings = Globalvars::get_instance();
		$page_vars['settings'] = $settings;

		// Right password, unactivated account: send the activation email again
		// and say so on the form. A refusal here is a message on the login page,
		// never a thrown error — process_logic turns an error with no page data
		// into the exception page.
		// An account with no email has no address to prove, so it is never held here.
		if($settings->get_setting('activation_required_login') && $user->get('usr_email')){
			if(!$user->get('usr_is_activated')){
				Activation::email_activate_send($user);
				if ($ajax) {
					require_once(__DIR__ . '/../includes/Exceptions/AuthenticationException.php');
					throw new AuthenticationException('This account requires email activation before signing in. An activation email has been sent to ' . $user->get('usr_email') . ' — click the link inside to activate.');
				}
				return LogicResult::redirect('/login?msgtext=activation_sent&e=' . rawurlencode($user->get('usr_email')));
			}
		}

		// 2FA check: if the user holds ANY second factor (TOTP or a step-up-capable
		// passkey) and has no valid trusted-device cookie, stash a pending state and
		// redirect to /verify-totp instead of completing login. Keying on
		// user_has_second_factor (not has_totp_enabled) closes the quirk where a
		// passkey-only user was never asked a second factor at sign-in
		// (specs/mailbox_security_levels.md § 5.4). The 2FA cadence (§ 5.2) decides
		// whether the factor is asked at sign-in: 'every_login' asks it here;
		// 'sensitive_only' signs in password-only and defers the factor to sensitive
		// actions (step-up). That is sound because every escalation from a bare
		// session — password/email change, 2FA changes, protected-mail routing,
		// sealed content (a vault unlocker) — is independently gated; a phished
		// password on 'sensitive_only' sees the mailbox's shape and opens nothing.
		// An account just recovered through DNS may hold a passkey its person
		// has lost: for a few days the password signs in without it, to a
		// session held to enrolling a new factor (DnsRecovery::factorWaived()).
		if ($session->user_has_second_factor($user) && $user->two_factor_cadence() === 'every_login'
				&& !DnsRecovery::factorWaived($user)
				&& !$session->has_valid_trusted_device_cookie($user)) {
			SessionGuard::rotate();
			$_SESSION['totp_pending_user_id']  = $user->key;
			$_SESSION['totp_pending_remember'] = !empty($input['setcookie']) || !empty($input['lbx_setcookie']);
			$_SESSION['totp_pending_return']   = $session->get_return();
			$_SESSION['totp_pending_expires']  = time() + 600;
			unset($_SESSION['totp_pending_from_cookie']);

			if ($ajax) {
				return LogicResult::redirect('/verify-totp');
			}
			return LogicResult::redirect('/verify-totp');
		}

		// Log successful login
		RequestLogger::log('login', 'login_attempt', true, [
			'user_id' => $user->key,
		]);

		// Save their session
		$session->store_session_variables($user);
		$session->mark_known_device($user);
		Login::record($user->key, Login::LOGIN_FORM);

		// Potentially save a cookie if they set "Remember Me"
		if (!empty($input['setcookie']) || !empty($input['lbx_setcookie'])) {
			$session->save_user_to_cookie();
		}

		if (isset($_SESSION['forcelogin'])) {
			$_SESSION['forcelogin'] = FALSE;
		}

		$returnurl = $session->get_return();
		$session->clear_return();

		// Only a local path may be followed — no scheme, no protocol-relative
		// '//host'. The slot is written from a ?return= a page handed the
		// sign-in form as well as by server-side bounces, so this is what
		// keeps the redirect from becoming an open redirect. '/login' itself
		// is never a destination.
		if ($returnurl && !SessionControl::is_safe_return($returnurl)) {
			$returnurl = FALSE;
		}

		if ($returnurl) {
			return LogicResult::redirect($returnurl);
		} else {
			$alternate_homepage = $settings->get_setting('alternate_loggedin_homepage');
			return LogicResult::redirect($alternate_homepage ?: '/profile');
		}
	}

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;
	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	// A page that needs a member sends a visitor here with the page in
	// ?return=. It is kept in the session, where a successful sign-in — or a
	// registration, which reads the same slot — sends them back to it. Only
	// a local path is kept; anything else is dropped here, not later.
	$handed_return = SessionControl::is_safe_return($input['return'] ?? '') ? (string)$input['return'] : '';
	if ($handed_return !== '') {
		$session->set_return($handed_return);
	}

	// A member who is already signed in has nothing to do on the sign-in
	// form. Send them where the page that brought them wanted, else where a
	// successful login would have. The site root falls back to the public
	// homepage when the signed-in one is blank, and the factory public
	// homepage is this page, so without this a member with that setting
	// cleared would land on a login form while logged in.
	if ($session->is_logged_in()) {
		if ($handed_return !== '') {
			$session->clear_return();
			return LogicResult::redirect($handed_return);
		}
		$alternate_homepage = $settings->get_setting('alternate_loggedin_homepage');
		return LogicResult::redirect($alternate_homepage ?: '/profile');
	}

	// A remembered sign-in waiting on its second factor: the form would ask
	// for a password they already gave once; the factor page finishes it.
	if (empty($_POST)) {
		$session->divert_to_pending_factor($session->get_return() ?: null);
	}

	$email = '';
	$retry_email = null;
	if (isset($input['retry']) && isset($_SESSION['login_retry_email'])) {
		$retry_email = (string)$_SESSION['login_retry_email'];
	}
	unset($_SESSION['login_retry_email']);
	if ($retry_email !== null) {
		// What this browser typed a moment ago: an email or a username.
		$page_vars['email'] = mb_substr($retry_email, 0, 255);
		$email = LibraryFunctions::IsValidEmail($retry_email) ? $retry_email : '';
	}
	else if (isset($input['e'])) {
		$e = rawurldecode($input['e']);
		if (LibraryFunctions::IsValidEmail($e)) {
			$page_vars['email'] = $e;
			$email = $e;
		}
	}

	$login_messages = array(
		'email_verified'=>'Your email is confirmed. Sign in to continue.',
		'email_not_verified'=>'Your email address was unable to be verified because of an incorrect or expired verification code.  Please log in to resend your verification code',
		'login_to_email_verify'=>'Please log in to verify your email address.',
		'activation_sent'=>'This site requires email activation before you can log in. An activation email has been sent to ' . ($email !== '' ? $email : 'your address') . ' — click the link inside to activate, then log in again.',
		'too_many_attempts'=>'Too many failed login attempts. Please try again in 15 minutes.',
		'form_expired'=>'That sign-in form had gone out of date, so nothing was checked. Please sign in again.',
		'activate_other_user'=>'You cannot activate a user while being logged in as another user.',
	);

	if(isset($input['msgtext'])){
		if (array_key_exists($input['msgtext'], $login_messages)) {
			// A confirmed email is good news, so it is not headed as a warning.
			$confirmed = ($input['msgtext'] === 'email_verified');
			$message = new DisplayMessage(htmlspecialchars($login_messages[$input['msgtext']]), $confirmed ? 'Email confirmed' : 'Login warning', '/\/login.*/', $confirmed ? DisplayMessage::MESSAGE_ANNOUNCEMENT : DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, "loginbox", TRUE);
			$session->save_message($message);
		}
	}
	if(isset($input['retry'])){
		if(isset($input['ip_blocked'])){
			$blocked_ip = isset($input['ip']) ? htmlspecialchars($input['ip']) : 'unknown';
			$message = new DisplayMessage('Login from your IP address (' . $blocked_ip . ') is not permitted for this account. Please contact an administrator if you believe this is an error.', 'Login blocked', '/\/login.*/', DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, "loginbox", TRUE);
		} else {
			// Password reset is a mail; a site that cannot send one yet (a fresh
			// install before its email step) does not offer it.
			require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
			$reset_line = EmailSender::canSendMail()
				? '  If you forgot your password, <a href="/password-reset-1">click here</a> and we\'ll send you a new one.'
				: '  This site cannot send email yet, so password reset is not available.';
			$message = new DisplayMessage('Your username or password was incorrect.  Please try again below, or sign up if you don\'t have an account.' . $reset_line, 'Login warning', '/\/login.*/', DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, "loginbox", TRUE);
		}
		$session->save_message($message);
	}

	return LogicResult::render($page_vars);
}
?>
