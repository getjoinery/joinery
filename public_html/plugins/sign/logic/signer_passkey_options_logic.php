<?php
/**
 * API action: sign/signer_passkey_options - The first press of Finish by a signer who confirms with their passkey.
 *
 * A signer's call: no session, the link's token in the body is the
 * credential. Takes the same body as sign/signer_finish, checks it the same
 * way, keeps a fresh nonce on the link and answers `passkey_options`: the
 * WebAuthn request options whose challenge is the SHA-256 of the statement
 * the passkey signs (SignPasskey::statement()). The page then calls
 * sign/signer_finish with the same body and the passkey's answer.
 *
 * @version 1.0.0
 */

function signer_passkey_options_logic(array $input): LogicResult {
	return SignAction::signer($input, function (array $ctx) use ($input) {
		return SignSigning::passkeyOptions($ctx, $input);
	});
}

function signer_passkey_options_logic_descriptor(): array {
	return array(
		'description'      => 'The first press of Finish by a signer who confirms with their passkey: check what they sign and answer the options for it.',
		'requires_session' => false,
		'requires_setting' => 'sign_active',
		'auth'             => array('min_user_permission' => 0),
		'mutates'          => true,
		'input'            => array(
			'token' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The link\'s token'),
			'values'        => array('type' => 'object', 'required' => false, 'label' => 'Box id to value'),
			'signature_png' => array('type' => 'string', 'required' => false, 'label' => 'Signature, a 600 x 200 PNG as base64'),
			'initials_png'  => array('type' => 'string', 'required' => false, 'label' => 'Initials, a 300 x 200 PNG as base64'),
			'how'           => array('type' => 'string', 'required' => false, 'enum' => array('drawn', 'typed', 'uploaded'), 'label' => 'How the signature was made'),
		),
	);
}
