<?php
/**
 * API action: sign/request_void - Cancel a request that is out for signature, with a reason. Signing stops and everyone who was invited is told.
 *
 * Needs an admin (level 8). Requests belong to the site: any admin can act
 * on any request.
 *
 * @version 1.0.0
 */

function request_void_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		SignRequests::void(Sign::request($input['request_id'] ?? 0), (string)($input['reason'] ?? ''), $user_id);
		return array();
	});
}

function request_void_logic_descriptor(): array {
	return array(
		'description'      => 'Cancel a request that is out for signature, with a reason. Signing stops and everyone who was invited is told.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
			'reason'     => array('type' => 'text', 'required' => false, 'max_length' => 1000, 'label' => 'Reason'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
