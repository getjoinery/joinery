<?php
/**
 * API action: sign/signer_state - Where a signer's link stands: the cover, the consent step, the document, or a plain status. Changes nothing.
 *
 * A signer's call: no session, the link's token in the body is the
 * credential. Answers `state`, where the link stands now (SignSigning::state()).
 *
 * @version 1.0.0
 */

function signer_state_logic(array $input): LogicResult {
	return SignAction::signer($input, function (array $ctx) use ($input) {
		return null;
	});
}

function signer_state_logic_descriptor(): array {
	return array(
		'description'      => 'Where a signer\'s link stands: the cover, the consent step, the document, or a plain status. Changes nothing.',
		'requires_session' => false,
		'requires_setting' => 'sign_active',
		'auth'             => array('min_user_permission' => 0),
		'mutates'          => false,
		'input'            => array(
			'token' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The link\'s token'),
		),
	);
}
