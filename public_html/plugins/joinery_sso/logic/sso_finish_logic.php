<?php
/**
 * /joinery_sso/finish — where the factor page sends a person whose arrival
 * waited on the local account's second factor. The factor is proved and the
 * session is theirs; the link to their home site is made and the account is
 * brought up to date, then they go where they were headed.
 *
 * The arrival waits in this browser's session only, for ten minutes, and is
 * used once. Without one, the page sends a signed-in member on and anyone
 * else to the sign-in page.
 *
 * Signing in by some other way meanwhile (the sign-in page, where an account
 * may be set not to ask its factor) is not that proof: the factor is asked
 * here, and the arrival waits for it.
 *
 * @version 1.2 - asks for the factor when the sign-in did not
 * @version 1.1 - with no page asked for, a member lands where RouteHelper::memberHomepage() says
 * @version 1.0
 */
function sso_finish_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$pending = $_SESSION[JoinerySso::PENDING_KEY] ?? null;
	unset($_SESSION[JoinerySso::PENDING_KEY]);

	if (!$session->is_logged_in()) {
		return LogicResult::redirect('/login');
	}
	$fallback = RouteHelper::memberHomepage();
	if (!is_array($pending) || (int)($pending['expires'] ?? 0) < time()
			|| (int)($pending['user_id'] ?? 0) !== (int)$session->get_user_id()) {
		return LogicResult::redirect($fallback);
	}

	if (!Login2fa::provedAtSignIn((int)$session->get_user_id(), 600)) {
		$ask = $session->require_recent_second_factor('/joinery_sso/finish', 600);
		if ($ask !== null) {
			$_SESSION[JoinerySso::PENDING_KEY] = $pending;
			return $ask;
		}
	}

	try {
		JoinerySso::completeArrival((string)$pending['home'], (array)$pending['identity'], (int)$pending['user_id'], true);
	} catch (JoinerySsoRefusal $e) {
		return LogicResult::render(array('refusal' => $e->getMessage() . ' You are signed in; your account was not joined to ' . JoinerySso::hostOf((string)$pending['home']) . '.'));
	} catch (DisplayableUserException $e) {
		return LogicResult::render(array('refusal' => $e->getMessage()));
	}
	$dest = (string)($pending['return'] ?? '');
	return LogicResult::redirect(SessionControl::is_safe_return($dest) ? $dest : $fallback);
}
