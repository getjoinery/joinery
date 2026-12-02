<?php
/**
 * API action: sign/request_copy - start a fresh draft from a request's layout.
 *
 * The same document, people and boxes, with nothing signed and nothing sent.
 * Works from a request in any state. Needs an admin (level 8).
 *
 * @version 1.0.0
 */

function request_copy_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$copy = SignRequests::copyAsDraft(Sign::request($input['request_id'] ?? 0), $user_id);
		return array(
			'request_id' => (int)$copy->key,
			'edit_url'   => '/plugins/sign/admin/admin_sign_edit?id=' . (int)$copy->key,
			'go_url'     => '/plugins/sign/admin/admin_sign_edit?id=' . (int)$copy->key,
		);
	});
}

function request_copy_logic_descriptor(): array {
	return array(
		'description'      => 'Copy a signing request as a new draft with the same document, signers and boxes.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
