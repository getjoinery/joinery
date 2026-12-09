<?php
/**
 * API action: joinery_calls/call_poll — a browser's check-in during a call.
 *
 * POST /api/v1/action/joinery_calls/call_poll (browser session; guests too).
 * Carries the handshake messages the browser has queued (`signals`), and
 * returns who is there and the messages waiting for it, which are then
 * deleted. Every second while a handshake is under way, every four seconds
 * otherwise. With `leave`, marks the browser gone.
 *
 * @version 1.1 - guests are counted per person in the call (guest_rate_limit 'per')
 */

function call_poll_logic(array $input): LogicResult {
	$signals = $input['signals'] ?? array();
	try {
		return LogicResult::render(Calls::poll(
			(string)($input['token'] ?? ''),
			is_array($signals) ? $signals : array(),
			!empty($input['leave'])));
	} catch (CallRefusal $e) {
		return LogicResult::error($e->getMessage(), array('reason' => 'not_in_call'));
	}
}

function call_poll_logic_descriptor(): array {
	return array(
		'description'      => 'A browser\'s check-in during a call: sends its queued handshake messages, returns who is there and the messages waiting for it.',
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
			// Each person in a call is counted on their own, not by address.
			'per'              => 'Calls::budgetCaller',
		),
		'input' => array(
			'token'   => array('type' => 'string', 'required' => true,  'label' => 'This browser\'s token'),
			// Shape only: each message is then checked on its own (Calls::signalRefusal()),
			// so one bad message is refused without costing the others.
			'signals' => array('type' => 'array', 'required' => false, 'label' => 'Handshake messages to send',
				'max_items' => 200,
				'items' => array(
					'to'      => array('type' => 'int',    'required' => true, 'label' => 'Recipient'),
					'kind'    => array('type' => 'string', 'required' => true, 'label' => 'Kind'),
					'payload' => array('type' => 'text',   'required' => true, 'label' => 'Payload'),
				)),
			'leave'   => array('type' => 'bool',   'required' => false, 'label' => 'Leave the call'),
		),
	);
}
