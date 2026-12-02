<?php
/**
 * API action: sign/signer_open - The cover's button: a person opened the document. Logged once per link.
 *
 * A signer's call: no session, the link's token in the body is the
 * credential. Answers `state`, where the link stands now (SignSigning::state()).
 *
 * @version 1.0.0
 */

function signer_open_logic(array $input): LogicResult {
	return SignAction::signer($input, function (array $ctx) use ($input) {
		SignSigning::open($ctx);
		return null;
	});
}

function signer_open_logic_descriptor(): array {
	return array(
		'description'      => 'The cover\'s button: a person opened the document. Logged once per link.',
		'requires_session' => false,
		'requires_setting' => 'sign_active',
		'auth'             => array('min_user_permission' => 0),
		'mutates'          => true,
		'input'            => array(
			'token' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The link\'s token'),
		),
	);
}
