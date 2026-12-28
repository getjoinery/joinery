<?php
/**
 * Logic for the start page (/server_manager/start) — step 1 of a Managed site.
 *
 * A visitor who pressed "Set up your site" without a session used to be
 * handed the plain sign-in page, with nothing saying why. This page says why:
 * step 1 of three is an account, because that is where the site's first
 * password is shown to them and where they manage billing and the site later.
 * It shows one form: creating an account, with signing in offered under it as
 * a link (?signin=1) that shows the sign-in form in its place.
 *
 * Both forms post back here, and both are handled by the platform's own
 * sign-in and sign-up handlers — login_logic and register_logic — so every
 * gate they hold (the throttles, the activation rule, the second-factor
 * divert, the bot defences) holds here too. This page only keeps the visitor
 * on its own chrome when a handler refuses, and lets every success land on
 * the configure page, which both handlers do by reading the session's return
 * slot that this page sets.
 *
 * @version 1.5 - one form at a time: creating an account, or signing in when asked (shown)
 * @version 1.4 - a sign-in form gone out of date says so, instead of calling a right password incorrect
 * @version 1.3 - a sign-in refused for an unconfirmed email or too many attempts says so, instead of calling a right
 *               password incorrect (specs/hosting_purchase_walkthrough_test.md, finding 59)
 * @version 1.2 - a remembered sign-in waiting on its second factor proves it, coming back to the configure page,
 *               instead of being asked for a password (reviewer2 F1-1)
 * @version 1.1 - the lead names every plan on sale (plans_sentence), not Managed alone
 * @version 1.0 - specs/managed_hosting_phase1_purchase.md §4.1 (the account step)
 */

function start_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ManagedSiteDraft.php'));

	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();
	$next = ManagedSiteDraft::CONFIGURE_URL;

	// A member is past step 1.
	if ($session->get_user_id()) {
		return LogicResult::redirect($next);
	}
	// A remembered member who owes a code proves it, and comes back to step 2.
	if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
		$session->divert_to_pending_factor($next);
	}

	// Every way out of this page lands on the configure page: the sign-in and
	// the sign-up handlers both read this slot.
	$session->set_return($next);

	$is_post = (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST');
	$form = $is_post ? (string)($input['form'] ?? '') : '';
	$error = '';

	if ($form === 'login') {
		require_once(PathHelper::getThemeFilePath('login_logic.php', 'logic'));
		$result = login_logic($input);
		if ($result->redirect !== null && strpos($result->redirect, '/login') === 0) {
			// The handler's own refusals are a bounce back to the sign-in page
			// with the reason in the query; here the reason is shown in place.
			$error = start_logic_login_refusal($result->redirect);
		} elseif ($result->redirect !== null) {
			return LogicResult::redirect($result->redirect);   // the configure page, or the second-factor step
		} elseif ($result->error !== null) {
			$error = $result->error;
		}
	} elseif ($form === 'register') {
		require_once(PathHelper::getThemeFilePath('register_logic.php', 'logic'));
		$result = register_logic($input);
		if ($result->redirect !== null) {
			return LogicResult::redirect($result->redirect);
		}
		if ($result->error !== null) {
			$error = $result->error;
		}
	}

	// One form shows: creating an account, unless the visitor asked to sign
	// in, a sign-in was just refused, or this site takes no sign-ups.
	$register_active = (bool)$settings->get_setting('register_active');
	$asked_signin = !$is_post && (string)($input['signin'] ?? '') === '1';
	$shown = ($form === 'login' || $asked_signin || !$register_active) ? 'login' : 'register';

	return LogicResult::render(array(
		'session'          => $session,
		'settings'         => $settings,
		'next'             => $next,
		'form'             => $form,
		'error'            => $error,
		'values'           => $is_post ? $input : array(),
		'shown'            => $shown,
		'register_active'  => $register_active,
		'passkeys_enabled' => (bool)$settings->get_setting('passkeys_enabled'),
		'steps_html'       => ManagedSiteDraft::steps_html(1),
	));
}

/** The sentence behind a sign-in bounce (/login?retry=1..., ?ip_blocked=1&ip=...). */
function start_logic_login_refusal(string $redirect): string {
	$query = array();
	parse_str((string)parse_url($redirect, PHP_URL_QUERY), $query);
	// The right password can still be refused: say why, never "incorrect".
	$reason = (string)($query['msgtext'] ?? '');
	if ($reason === 'activation_sent') {
		$to = htmlspecialchars((string)($query['e'] ?? ''));
		return 'Your password is right, but this email address has not been confirmed yet. We have just sent a new confirmation link to '
			. ($to !== '' ? $to : 'your address') . '. Open it, then sign in here again; your site setup is saved.';
	}
	if ($reason === 'form_expired') {
		return 'That sign-in form had gone out of date, so nothing was checked. Please sign in again.';
	}
	if ($reason === 'too_many_attempts') {
		return 'Too many failed sign-in attempts. Please try again in 15 minutes, or '
			. '<a href="/password-reset-1">reset your password</a>.';
	}
	if (!empty($query['ip_blocked'])) {
		$ip = htmlspecialchars((string)($query['ip'] ?? 'unknown'));
		return 'Login from your IP address (' . $ip . ') is not permitted for this account. '
			. 'Please contact an administrator if you believe this is an error.';
	}
	return 'Your email or password was incorrect. Please try again, or create an account '
		. 'if you do not have one. If you forgot your password, <a href="/password-reset-1">click here</a> '
		. 'and we will send you a new one.';
}
