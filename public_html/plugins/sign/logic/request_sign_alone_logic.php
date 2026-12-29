<?php
/**
 * API action: sign/request_sign_alone - Sign a draft whose only signer is the signed-in admin, and make the finished PDF.
 *
 * The signer's name and email come from the admin's account. `layout` is the
 * fingerprint the signing page was drawn from; a draft changed since then is
 * refused. With "Confirm with my passkey" on, `passkey` is the passkey's answer
 * to sign/request_passkey_options, given for the same body. Answers `view_url`, and, when the finished PDF was made at once,
 * `download` with its address and the name to save it under.
 *
 * Needs an admin (level 8).
 *
 * @version 1.1.0 - passkey
 */

function request_sign_alone_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$request = SignAlone::sign((int)Sign::request($input['request_id'] ?? 0)->key, $input, $user_id);
		$answer = array('view_url' => '/plugins/sign/admin/admin_sign_view?id=' . (int)$request->key);
		if ($request->status() === SignRequest::COMPLETED) {
			$answer['download'] = array(
				'url'  => (string)(new File((int)$request->get('snr_fil_file_id_final'), true))->get_url(),
				'name' => SignSigning::downloadName($request),
			);
		}
		return $answer;
	});
}

function request_sign_alone_logic_descriptor(): array {
	return array(
		'description'      => 'Sign a draft whose only signer is the signed-in admin, and make the finished PDF.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id'    => array('type' => 'int', 'required' => true, 'label' => 'Request'),
			'layout'        => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'Fingerprint of the layout that was shown'),
			'values'        => array('type' => 'object', 'required' => false, 'label' => 'Box id to value'),
			'signature_png' => array('type' => 'string', 'required' => false, 'label' => 'Signature, a 600 x 200 PNG as base64'),
			'initials_png'  => array('type' => 'string', 'required' => false, 'label' => 'Initials, a 300 x 200 PNG as base64'),
			'how'           => array('type' => 'string', 'required' => false, 'enum' => array('drawn', 'typed', 'uploaded'), 'label' => 'How the signature was made'),
			'passkey'       => array('type' => 'string', 'required' => false, 'max_length' => 20000, 'label' => 'The passkey\'s answer to sign/request_passkey_options, as JSON'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
