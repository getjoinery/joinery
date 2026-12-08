<?php
/**
 * The /call page: the call itself, drawn by assets/js/joinery-calls.js from
 * the code after '#'. The page needs only who is asking, and the address of
 * the member's Calls page for a visit with no code, and whether a guest may
 * join or is asked to sign in.
 *
 * @version 1.3 - guests_may_join and call_path, for asking a guest to sign in; relay_settings_url for an admin
 * @version 1.2 - the call only: starting a call and the open calls moved to /profile/call (calls_home_logic)
 * @version 1.1 - whether the member may start a call is asked of Access, not compared here
 * @version 1.0
 */

function call_page_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();
	return LogicResult::render(array(
		'user_id'         => $user_id,
		'home_url'        => PluginHelper::url('joinery_calls', 'home', 'home'),
		'call_path'       => PluginAreas::pagePath('joinery_calls', 'call', 'call'),
		'guests_may_join' => Calls::guestsMayJoin(),
		// An admin who could fix a call that will not connect is told where.
		'relay_settings_url' => Access::permits('config:write', $session) ? '/admin/admin_settings_plugins?plugin=joinery_calls' : null,
	));
}
