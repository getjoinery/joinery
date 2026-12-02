<?php
/**
 * API action: sign/request_create - make a draft from an uploaded PDF.
 *
 * The browser first sends the file over the chunked upload (upload_init and
 * upload_complete with purpose `sign_document`), then calls this with the
 * file id that upload answered. Returns the new request's id; the editor
 * opens it.
 *
 * Needs an admin (level 8).
 *
 * @version 1.0.0
 */

function request_create_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$request = SignRequests::createFromUpload((int)($input['file_id'] ?? 0), $user_id, (string)($input['title'] ?? ''));
		return array(
			'request_id' => (int)$request->key,
			'edit_url'   => '/plugins/sign/admin/admin_sign_edit?id=' . (int)$request->key,
		);
	});
}

function request_create_logic_descriptor(): array {
	return array(
		'description'      => 'Make a draft signing request from a PDF uploaded with purpose sign_document.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'file_id' => array('type' => 'int', 'required' => true, 'label' => 'The finished upload'),
			'title'   => array('type' => 'string', 'required' => false, 'max_length' => 200, 'label' => 'Title'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
