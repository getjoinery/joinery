<?php
/**
 * API action: joinery_calls/call_start — start a call, or end one.
 *
 * POST /api/v1/action/joinery_calls/call_start (browser session, signed in).
 * Without `end`: makes a room and returns its link, shown once. With `end`
 * and `room_id`: ends a room the caller started, for everyone in it.
 *
 * Declared guest-reachable so the descriptor matches its siblings on the
 * call page; the logic refuses a guest itself.
 *
 * @version 1.0
 */

function call_start_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();
	try {
		if (!empty($input['end'])) {
			Calls::end($user_id, (int)($input['room_id'] ?? 0));
			return LogicResult::render(array('ended' => true, 'open_calls' => Calls::openRoomsOf($user_id)));
		}
		$room = Calls::start($user_id, (int)$session->get_permission());
		return LogicResult::render($room + array('open_calls' => Calls::openRoomsOf($user_id)));
	} catch (CallRefusal $e) {
		return LogicResult::error($e->getMessage());
	}
}

function call_start_logic_descriptor(): array {
	return array(
		'description'      => 'Start a browser call and get its link, or end a call the caller started.',
		'requires_session' => true,
		'requires_setting' => 'joinery_calls_active',
		'mutates'          => true,
		'auth'             => array(
			'min_user_permission'      => 0,
			'allow_guest'              => true,
			'requires_browser_session' => true,
		),
		'guest_rate_limit' => array(
			'requests_setting' => 'joinery_calls_guest_rate_limit_requests',
			'window_setting'   => 'joinery_calls_guest_rate_limit_window',
		),
		'input' => array(
			'end'     => array('type' => 'bool', 'required' => false, 'label' => 'End the call'),
			'room_id' => array('type' => 'int',  'required' => false, 'label' => 'Call to end'),
		),
	);
}
