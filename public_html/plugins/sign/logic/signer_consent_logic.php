<?php
/**
 * API action: sign/signer_consent - The signer agrees to use electronic records and signatures. This link's consent; logged once.
 *
 * A signer's call: no session, the link's token in the body is the
 * credential. Answers `state`, where the link stands now (SignSigning::state()).
 *
 * @version 1.0.0
 */

function signer_consent_logic(array $input): LogicResult {
	return SignAction::signer($input, function (array $ctx) use ($input) {
		SignSigning::consent($ctx, !empty($input['agree']));
		return null;
	});
}

function signer_consent_logic_descriptor(): array {
	return array(
		'description'      => 'The signer agrees to use electronic records and signatures. This link\'s consent; logged once.',
		'requires_session' => false,
		'requires_setting' => 'sign_active',
		'auth'             => array('min_user_permission' => 0),
		'mutates'          => true,
		'input'            => array(
			'token' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The link\'s token'),
			'agree' => array('type' => 'bool', 'required' => false, 'label' => 'I agree to use electronic records and signatures'),
		),
	);
}
