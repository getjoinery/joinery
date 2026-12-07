<?php
/**
 * API action: sign/signer_finish - Finish and sign: every value and the signature images in one call.
 *
 * A signer's call: no session, the link's token in the body is the
 * credential. Answers `state`, where the link stands now (SignSigning::state()).
 *
 * @version 1.1.0
 */

function signer_finish_logic(array $input): LogicResult {
	return SignAction::signer($input, function (array $ctx) use ($input) {
		return SignSigning::finish($ctx, $input);
	});
}

function signer_finish_logic_descriptor(): array {
	return array(
		'description'      => 'Finish and sign: every value and the signature images in one call.',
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
			'passkey'       => array('type' => 'string', 'required' => false, 'max_length' => 20000, 'label' => 'A passkey signer\'s assertion, as JSON (after sign/signer_passkey_options)'),
		),
	);
}
