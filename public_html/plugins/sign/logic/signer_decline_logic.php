<?php
/**
 * API action: sign/signer_decline - Decline to sign, with a reason. Signing stops for everyone.
 *
 * A signer's call: no session, the link's token in the body is the
 * credential. Answers `state`, where the link stands now (SignSigning::state()).
 *
 * @version 1.0.0
 */

function signer_decline_logic(array $input): LogicResult {
	return SignAction::signer($input, function (array $ctx) use ($input) {
		SignSigning::decline($ctx, (string)($input['reason'] ?? ''));
		return null;
	});
}

function signer_decline_logic_descriptor(): array {
	return array(
		'description'      => 'Decline to sign, with a reason. Signing stops for everyone.',
		'requires_session' => false,
		'requires_setting' => 'sign_active',
		'auth'             => array('min_user_permission' => 0),
		'mutates'          => true,
		'input'            => array(
			'token' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The link\'s token'),
			'reason' => array('type' => 'text', 'required' => false, 'max_length' => 1000, 'label' => 'Reason'),
		),
	);
}
