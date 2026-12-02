<?php
/**
 * API action: sign/signer_download - A download address for the finished PDF, good for 15 minutes.
 *
 * A signer's call: no session, the link's token in the body is the
 * credential. Answers `state`, where the link stands now (SignSigning::state()).
 *
 * @version 1.0.0
 */

function signer_download_logic(array $input): LogicResult {
	return SignAction::signer($input, function (array $ctx) use ($input) {
		return array('download' => SignSigning::download($ctx));
	});
}

function signer_download_logic_descriptor(): array {
	return array(
		'description'      => 'A download address for the finished PDF, good for 15 minutes.',
		'requires_session' => false,
		'requires_setting' => 'sign_active',
		'auth'             => array('min_user_permission' => 0),
		'mutates'          => true,
		'input'            => array(
			'token' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The link\'s token'),
		),
	);
}
