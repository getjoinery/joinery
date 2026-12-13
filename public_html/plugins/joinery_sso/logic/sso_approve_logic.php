<?php
/**
 * /joinery_sso/approve — the home site's half: a signed-in person agrees to
 * be signed in to a site on the vouch list, and is sent there with a one-time
 * code.
 *
 * The first time for a site, the page asks (Continue is a POST). After that
 * the approval is remembered and the page sends the browser straight on. A visitor
 * who is not signed in signs in first and comes back.
 *
 * The code goes to the listed site's own callback and nowhere else, so a
 * request for a site that is not on the list sends the browser nowhere.
 *
 * @version 1.1
 */
function sso_approve_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();

	try {
		$request = JoinerySso::readArrivalRequest($input);
	} catch (JoinerySsoRefusal $e) {
		return LogicResult::render(array('refusal' => $e->getMessage()));
	}
	$site = $request['site'];

	if (!LibraryFunctions::isSecure() || JoinerySso::ownAddress() === null) {
		return LogicResult::render(array('refusal' => 'Signing in to another site needs this site to be on https.'));
	}

	$user = $session->is_logged_in() ? $session->get_user() : null;
	if ($user === null) {
		$back = '/joinery_sso/approve?' . http_build_query(array(
			'site'      => $site->get('jss_address'),
			'ticket'    => $request['ticket'],
			'challenge' => $request['challenge'],
		));
		return LogicResult::redirect('/login?return=' . rawurlencode($back));
	}

	$refusal = JoinerySso::vouchRefusal($user);
	if ($refusal !== null) {
		return LogicResult::render(array('refusal' => $refusal));
	}

	if (LibraryFunctions::isFormSubmission() && !empty($input['approve'])) {
		JoinerySso::recordApproval($user, $site);
		return LogicResult::redirect(JoinerySso::issueCode($user, $site, $request['ticket'], $request['challenge']));
	}
	if (JoinerySso::hasApproved($user, $site)) {
		// Passing straight through is a page that sends the browser on, never
		// a redirect: the browser may have got here by a redirect from this
		// site's sign-in form, and it refuses a form's redirect chain that
		// leaves the site (the form-action policy of the page the form was on).
		return LogicResult::render(array(
			'refusal' => null,
			'site'    => $site,
			'forward' => JoinerySso::issueCode($user, $site, $request['ticket'], $request['challenge']),
		));
	}

	return LogicResult::render(array(
		'refusal'   => null,
		'site'      => $site,
		'user'      => $user,
		'ticket'    => $request['ticket'],
		'challenge' => $request['challenge'],
	));
}
