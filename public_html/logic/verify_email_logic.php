<?php
/**
 * Activation confirm step. The activation link (activation_content, which
 * points at /login?act_code=; /login, /profile and the ScrollDaddy profile send
 * any act_code here) opens this page, which asks for one click: "Verify my
 * email". The click (a POST) verifies the address and continues as the link
 * used to: a signed-in member returns to where the link pointed. Anyone else is
 * signed in by it when the link was mailed within Activation::SIGN_IN_MINUTES
 * (the code is spent, and a second factor the account holds is still asked
 * for), and sent where they belong (Activation::landingFor(): a plugin's page
 * for its own members, else where a sign-in lands), or to choose a password
 * when they have none. An older link verifies and asks for a sign-in.
 *
 * Verifying an account works whether or not registration is open: an admin
 * adds members on a site that takes no sign-ups, and they verify here too. An
 * account nobody signed up with is verified and no more while it is closed
 * (User::waits_for_sign_ups()).
 *
 * Opening the link verifies nothing and does not spend the code, so a mail
 * scanner fetching it cannot verify the address, or confirm what verifying it
 * confirms (account.email_verified, method activation), on the person's behalf.
 *
 * @version 1.7 - an account nobody signed up with is not signed in while the site takes no sign-ups; a member with no
 *                password is signed in for as long as any other is, and by an older link sent to Forgot password
 * @version 1.6 - the button's form token is checked (another site's page cannot press it), and a member with no
 *                password is signed in once, from an address they allow, with the second factor they owe
 * @version 1.5 - with nowhere claimed, a member lands where RouteHelper::memberHomepage() says
 * @version 1.4 - a DNS account recovery's reset code is refused here (it opens the password page only)
 * @version 1.3 - the button's sign-in is Login2fa::signInVouched(), the step every vouched sign-in shares
 * @version 1.2 - A verified member lands on core pages, never a content page a site may not have (a fresh
 *                install has no /page/verify-email-confirm, and /page/ needs Pages on): signed in, their profile
 *                with "Your email address is verified."; not signed in, the sign-in page's email_verified line
 * @version 1.1 - a link mailed a short while ago signs the member in and lands them where they belong
 * @version 1.0
 */
function verify_email_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();
	$page_vars = array('session' => $session, 'settings' => $settings);

	$act_code = isset($input['act_code']) ? trim((string)$input['act_code']) : '';
	$then = (($input['then'] ?? '') === 'profile') ? 'profile' : '';
	$page_vars['act_code'] = $act_code;
	$page_vars['then'] = $then;

	// A DNS account recovery's reset code opens the password page and nothing
	// else: here it would sign its account in with the recovery never completed.
	if ($act_code === '' || !Activation::checkTempCode($act_code, Activation::EMAIL_VERIFY)
			|| DnsRecovery::waitForResetCode($act_code) !== null) {
		$page_vars['state'] = 'invalid';
		$page_vars['message'] = 'This link has expired or has already been used. Sign in to send yourself a new one. '
			. 'If you have not set a password yet, use "Forgot password" on the sign-in page.';
		return LogicResult::render($page_vars);
	}

	// The button can sign its visitor in, and a sign-in needs no cookie, so
	// SameSite cannot stop another site's page from pressing it with a code of
	// its own: the form's token must be one this session issued. One that is
	// not (an old tab) shows the button again.
	if (!LibraryFunctions::isFormSubmission() || !SessionControl::form_token_issued($input['_csrf_token'] ?? '')) {
		$page_vars['state'] = 'confirm';
		return LogicResult::render($page_vars);
	}

	$signed_in_id = $session->get_user_id();
	// Read before anything spends the code.
	$signs_in = Activation::codeSignsIn($act_code);

	// A signed-in member may only verify their own account with it.
	$activated_user = Activation::ActivateUser($act_code, $signed_in_id ? $signed_in_id : NULL, 'activation');
	if (!$activated_user) {
		return LogicResult::redirect('/login?msgtext=activate_other_user');
	}

	// Where this member belongs: a plugin that knows them says (a hosting
	// buyer's sites page); otherwise where a sign-in lands.
	$landing = Activation::landingFor($activated_user);

	if ($signed_in_id) {
		if (!$activated_user->get('usr_password')) {
			return LogicResult::redirect('/password-set');
		}
		if ($then !== 'profile' && $landing !== '') {
			return LogicResult::redirect($landing);
		}
		$session->save_message(new DisplayMessage('Your email address is verified.', 'Email verified', '/^\/profile/',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'profilebox', TRUE));
		return LogicResult::redirect('/profile');
	}

	// The address is confirmed, and there is nothing to sign in to yet. The
	// code is not spent: the site may take sign-ups while it still lives.
	if ($activated_user->waits_for_sign_ups()) {
		$page_vars['state'] = 'verified';
		$page_vars['message'] = 'Your email address is confirmed. ' . User::SIGN_UPS_CLOSED;
		return LogicResult::render($page_vars);
	}

	// Not signed in, on a link mailed a short while ago: the button signs them
	// in too. The code is spent by it, so the email is a sign-in once, and a
	// second factor the account holds is still asked for.
	if ($signs_in && Login2fa::mayBeVouched($activated_user)) {
		Activation::deleteTempCode($act_code);
		$dest = !$activated_user->get('usr_password') ? '/password-set'
			: ($then === 'profile' ? '/profile' : ($landing ?: RouteHelper::memberHomepage()));
		return LogicResult::redirect(Login2fa::signInVouched($activated_user, $dest, 'activation link'));
	}

	// An older link verifies and asks for a sign-in, which returns them to
	// where they belong; with nothing to sign in with yet, a password is
	// chosen first.
	if ($activated_user->never_signed_up()) {
		return LogicResult::redirect('/login?msgtext=email_verified_no_password');
	}
	if ($landing !== '') {
		return LogicResult::redirect('/login?msgtext=email_verified&return=' . rawurlencode($landing));
	}
	return LogicResult::redirect('/login?msgtext=email_verified');
}
?>
