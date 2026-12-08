<?php
/**
 * The member's Calls page, /profile/call (the home area): start a call, and
 * the calls they started that are still open. The call itself is /call#CODE
 * (call_page_logic), which guests open too.
 *
 * @version 1.0
 */

function calls_home_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	if (!$session->is_logged_in()) {
		$session->set_return(PluginAreas::pagePath('joinery_calls', 'home', 'home'));
		return LogicResult::redirect('/login');
	}
	$user_id = (int)$session->get_user_id();
	return LogicResult::render(array(
		'can_start'  => Calls::mayStart($session),
		'open_calls' => Calls::openRoomsOf($user_id),
		'max_people' => Calls::maxPeople(),
	));
}
