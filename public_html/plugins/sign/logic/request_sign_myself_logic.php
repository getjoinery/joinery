<?php
/**
 * API action: sign/request_sign_myself - Make the signed-in admin a signing link, when a signer on the request has their email address and it is their turn.
 *
 * Needs an admin (level 8). Requests belong to the site: any admin can act
 * on any request.
 *
 * @version 1.0.0
 */

function request_sign_myself_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		return array('go_url' => SignRequests::linkForMyself(Sign::request($input['request_id'] ?? 0), (int)($input['signer'] ?? 0), $user_id));
	});
}

function request_sign_myself_logic_descriptor(): array {
	return array(
		'description'      => 'Make the signed-in admin a signing link, when a signer on the request has their email address and it is their turn.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
			'signer'     => array('type' => 'int', 'required' => true, 'label' => 'Signer'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
