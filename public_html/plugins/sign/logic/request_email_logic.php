<?php
/**
 * API action: sign/request_email - Correct the email of a signer who has not signed. Their earlier links stop working and the new address is invited.
 *
 * Needs an admin (level 8). Requests belong to the site: any admin can act
 * on any request.
 *
 * @version 1.0.0
 */

function request_email_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		SignRequests::correctEmail(Sign::request($input['request_id'] ?? 0), (int)($input['signer'] ?? 0), (string)($input['email'] ?? ''), $user_id);
		return array();
	});
}

function request_email_logic_descriptor(): array {
	return array(
		'description'      => 'Correct the email of a signer who has not signed. Their earlier links stop working and the new address is invited.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
			'signer'     => array('type' => 'int', 'required' => true, 'label' => 'Signer'),
			'email'      => array('type' => 'string', 'required' => true, 'max_length' => 254, 'label' => 'Email'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
