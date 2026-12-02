<?php
/**
 * API action: sign/request_remind - Email a fresh link to everyone whose turn it is. At most once an hour per request; a signer is reminded five times at most.
 *
 * Needs an admin (level 8). Requests belong to the site: any admin can act
 * on any request.
 *
 * @version 1.0.0
 */

function request_remind_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$count = SignRequests::remind(Sign::request($input['request_id'] ?? 0), $user_id);
		return array('reminded' => $count, 'message' => $count === 1 ? 'One reminder was sent.' : $count . ' reminders were sent.');
	});
}

function request_remind_logic_descriptor(): array {
	return array(
		'description'      => 'Email a fresh link to everyone whose turn it is. At most once an hour per request; a signer is reminded five times at most.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
