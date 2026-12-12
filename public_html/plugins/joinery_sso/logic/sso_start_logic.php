<?php
/**
 * /joinery_sso/start — begin a sign-in through a site on the accept list.
 *
 * Opening it changes nothing here but this browser's own session (a ticket
 * and a proof for the trip), so it is a link. `site` is a row of the accept
 * list; `return` a path on this site to land on, else the one the sign-in
 * form kept.
 *
 * @version 1.0
 */
function sso_start_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();

	$return = (string)($input['return'] ?? '');
	if (!SessionControl::is_safe_return($return)) {
		$return = (string)($session->get_return() ?: '');
	}

	if ($session->is_logged_in()) {
		return LogicResult::redirect($return !== '' ? $return : '/profile');
	}

	$site = (new MultiSsoSite(array('jss_sso_site_id' => (int)($input['site'] ?? 0), 'jss_role' => SsoSite::ROLE_ACCEPT)))->first();
	if ($site === null) {
		return LogicResult::render(array('refusal' => 'This site does not accept sign-ins from there.'));
	}

	try {
		return LogicResult::redirect(JoinerySso::beginArrival($site, $return));
	} catch (JoinerySsoRefusal $e) {
		return LogicResult::render(array('refusal' => $e->getMessage()));
	}
}
