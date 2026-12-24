<?php
/**
 * /joinery_sso/callback — the browser is back from the home site with a
 * one-time code. Redeems it, finds the local account, and signs the person
 * in.
 *
 * Nothing about an existing account changes until that account's own rules
 * are met: its standing and allowed addresses are checked before any write,
 * and when it owes a second factor the arrival waits in the session and is
 * finished at /joinery_sso/finish once the factor is proved. Linking an
 * existing account for the first time asks any factor it holds, whatever its
 * cadence: Forgot Password would.
 *
 * @param callable|null $redeemer In place of the call to the home site (tests)
 * @version 1.1 - with no page asked for, a member lands where RouteHelper::memberHomepage() says
 * @version 1.0
 */
function sso_callback_logic(array $input, ?callable $redeemer = null): LogicResult {
	$feature = JoinerySso::FEATURE . '_arrive';
	if (!RequestLogger::check_attempt_limit($feature, 30, 900, false)) {
		return LogicResult::render(array('refusal' => 'Too many sign-ins that did not finish from ' . lcfirst(RequestLogger::attempt_unit_label()) . '. Try again in 15 minutes.'));
	}
	unset($_SESSION[JoinerySso::PENDING_KEY]);

	try {
		$arrival = JoinerySso::finishArrival($input, $redeemer);
		$home = $arrival['home'];
		$plan = $arrival['plan'];
		$user = $plan['user'];
		$note = 'single sign-on from ' . JoinerySso::hostOf($home);
		$dest = $arrival['return'] !== '' ? $arrival['return'] : RouteHelper::memberHomepage();
		$cannot = 'Your account on this site cannot be signed in from here. Ask an admin of this site.';

		$email_follows = true;
		if ($user !== null) {
			if (!Login2fa::mayBeVouched($user)) {
				throw new JoinerySsoRefusal($cannot);
			}
			if (Login2fa::owesFactor($user, $plan['first'])) {
				$_SESSION[JoinerySso::PENDING_KEY] = array(
					'user_id'  => (int)$user->key,
					'home'     => $home,
					'identity' => $arrival['identity'],
					'return'   => $dest,
					'expires'  => time() + 600,
				);
				// signInVouched() changes the session id and keeps what it holds.
				return LogicResult::redirect(Login2fa::signInVouched($user, '/joinery_sso/finish', $note, $plan['first']));
			}
			// A factor the account holds that this arrival did not ask for
			// (the sensitive_only cadence): its email stays as it is here.
			$email_follows = !SessionControl::get_instance()->user_has_second_factor($user)
				|| $user->two_factor_cadence() === 'every_login';
		}

		$user = JoinerySso::completeArrival($home, $arrival['identity'], $user === null ? null : (int)$user->key, $email_follows);
		if (!Login2fa::mayBeVouched($user)) {
			throw new JoinerySsoRefusal($cannot);
		}
		return LogicResult::redirect(Login2fa::signInVouched($user, $dest, $note));
	} catch (JoinerySsoRefusal $e) {
		RequestLogger::log($feature, 'arrive', false, array('note' => substr($e->getMessage(), 0, 200)));
		return LogicResult::render(array('refusal' => $e->getMessage()));
	} catch (DisplayableUserException $e) {
		// The account could not be made or brought up to date (an address this
		// site's own rules refuse).
		RequestLogger::log($feature, 'arrive', false, array('note' => substr($e->getMessage(), 0, 200)));
		return LogicResult::render(array('refusal' => $e->getMessage()));
	}
}
