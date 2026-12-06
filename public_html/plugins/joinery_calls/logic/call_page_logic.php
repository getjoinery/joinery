<?php
/**
 * The /call page: for a signed-in member with no call open in the tab, the
 * calls they started that are still open. The call itself is drawn by
 * assets/js/joinery-calls.js from the code after '#'.
 *
 * @version 1.1 - whether the member may start a call is asked of Access, not compared here
 * @version 1.0
 */

function call_page_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();
	$needed = (int)Globalvars::get_instance()->get_setting('joinery_calls_start_min_permission');
	return LogicResult::render(array(
		'user_id'    => $user_id,
		'can_start'  => $user_id > 0 && Access::permits($needed, $session),
		'open_calls' => $user_id > 0 ? Calls::openRoomsOf($user_id) : array(),
		'max_people' => Calls::maxPeople(),
	));
}
