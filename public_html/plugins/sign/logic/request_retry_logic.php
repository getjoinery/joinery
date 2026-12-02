<?php
/**
 * API action: sign/request_retry - Let the finished PDF of a fully signed request be tried again after its automatic tries ran out.
 *
 * Needs an admin (level 8). Requests belong to the site: any admin can act
 * on any request.
 *
 * @version 1.0.0
 */

function request_retry_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		SignRequests::retryFinish(Sign::request($input['request_id'] ?? 0));
		return array('message' => 'It will be tried again within a minute.');
	});
}

function request_retry_logic_descriptor(): array {
	return array(
		'description'      => 'Let the finished PDF of a fully signed request be tried again after its automatic tries ran out.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
