<?php
/**
 * API action: sign/request_passkey_options - An only signer's first press of Finish, when their passkey confirms it.
 *
 * Takes the same body as sign/request_sign_alone, checks it the same way,
 * keeps a fresh nonce on the signer and answers `passkey_options`: the
 * WebAuthn request options whose challenge is the SHA-256 of the statement
 * the passkey signs (SignPasskey::statement()). The page then calls
 * sign/request_sign_alone with the same body and the passkey's answer. The
 * draft stays a draft.
 *
 * Needs an admin (level 8).
 *
 * @version 1.0.0
 */

function request_passkey_options_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		return SignAlone::passkeyOptions((int)Sign::request($input['request_id'] ?? 0)->key, $input, $user_id);
	});
}

function request_passkey_options_logic_descriptor(): array {
	return array(
		'description'      => 'Check what the only signer is about to sign and answer the options for their passkey.',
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
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
