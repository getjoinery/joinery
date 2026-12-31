<?php
/**
 * Admin: the two lists single sign-on runs on (specs/single_sign_on.md).
 *
 *   vouch:  sites this site signs its own people in to;
 *   accept: sites this site accepts people from.
 *
 * Adding and removing are POSTs; each save is checked by SsoSite's class
 * (config). Adding one asks for a recent confirmation as well: a site accepted
 * here can sign in as any member who has no second factor.
 *
 * @version 1.1 - adding a site needs a recent confirmation
 * @version 1.0
 */
function admin_sso_sites_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();
	$here = '/plugins/joinery_sso/admin/admin_sso_sites';
	$page_regex = '~/plugins/joinery_sso/admin/~';

	if (LibraryFunctions::isFormSubmission() && isset($input['action'])) {
		$message = null;
		$kind = DisplayMessage::MESSAGE_ANNOUNCEMENT;
		try {
			if ($input['action'] === 'add') {
				$stepup = $session->require_recent_second_factor($here);
				if ($stepup !== null) {
					return $stepup;
				}
				$role = (string)($input['jss_role'] ?? '');
				$site = JoinerySso::addSite($role, (string)($input['address_' . $role] ?? ''));
				$message = $site->host() . ' added.';
			} elseif ($input['action'] === 'remove') {
				$site = new SsoSite((int)($input['jss_sso_site_id'] ?? 0), TRUE);
				if ($site->key) {
					$host = $site->host();
					$site->permanent_delete();
					$message = $host . ' removed.';
				}
			}
		} catch (JoinerySsoRefusal $e) {
			$message = $e->getMessage();
			$kind = DisplayMessage::MESSAGE_ERROR;
		}
		if ($message !== null) {
			$session->save_message(new DisplayMessage($message, $kind === DisplayMessage::MESSAGE_ERROR ? 'Not saved' : 'Saved',
				$page_regex, $kind, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		}
		return LogicResult::redirect($here);
	}

	$session->set_return();

	$arrived = array();
	foreach (new MultiSsoLink(array()) as $link) {
		$home = (string)$link->get('jsl_home_address');
		$arrived[$home] = ($arrived[$home] ?? 0) + 1;
	}

	return LogicResult::render(array(
		'session'     => $session,
		'settings'    => $settings,
		'own_address' => JoinerySso::ownAddress(),
		'vouch'       => JoinerySso::sites(SsoSite::ROLE_VOUCH),
		'accept'      => JoinerySso::sites(SsoSite::ROLE_ACCEPT),
		'arrived'     => $arrived,
	));
}
