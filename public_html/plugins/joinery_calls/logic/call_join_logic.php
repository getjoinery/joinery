<?php
/**
 * API action: joinery_calls/call_join — join the call a link opens.
 *
 * POST /api/v1/action/joinery_calls/call_join (browser session; guests too).
 * Takes the code from after the link's '#', and a name for a guest. Returns
 * the caller's participant id and token (kept by the tab, sent with every
 * poll), the STUN and TURN servers to use, and who is there.
 *
 * @version 1.0
 */

function call_join_logic(array $input): LogicResult {
	$user_id = (int)SessionControl::get_instance()->get_user_id();
	try {
		return LogicResult::render(Calls::join(
			(string)($input['code'] ?? ''),
			(string)($input['name'] ?? ''),
			$user_id));
	} catch (CallRefusal $e) {
		return LogicResult::error($e->getMessage());
	}
}

function call_join_logic_descriptor(): array {
	return array(
		'description'      => 'Join the browser call a link\'s code opens; returns this browser\'s token, the connection servers and who is there.',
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
			'code' => array('type' => 'string', 'required' => true,  'label' => 'Call code'),
			'name' => array('type' => 'string', 'required' => false, 'label' => 'Your name'),
		),
	);
}
