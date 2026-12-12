<?php
/**
 * API action: joinery_sso/redeem — a site on the vouch list redeems the
 * one-time code a person's browser carried to it, and is told who they are.
 *
 * POST /api/v1/action/joinery_sso/redeem with no credential: the code, good
 * once and for a minute, together with the proof only the browser session
 * that started holds, is the authority. Every refusal reads the same.
 *
 * @version 1.0
 */
function redeem_logic(array $input): LogicResult {
	$feature = JoinerySso::FEATURE . '_redeem';
	if (!RequestLogger::check_attempt_limit($feature, 60, 900, false)) {
		return LogicResult::error('Too many codes that were not good from ' . lcfirst(RequestLogger::attempt_unit_label()) . '. Try again later.');
	}
	try {
		return LogicResult::render(JoinerySso::redeem(
			(string)($input['code'] ?? ''), (string)($input['proof'] ?? ''), (string)($input['site'] ?? '')));
	} catch (JoinerySsoRefusal $e) {
		RequestLogger::log($feature, 'redeem', false);
		return LogicResult::error($e->getMessage());
	}
}

function redeem_logic_descriptor(): array {
	return array(
		'description'      => 'Redeem a single sign-on code issued for the calling site, and learn who signed in.',
		'requires_session' => false,
		'mutates'          => true,
		'auth'             => array('min_user_permission' => 0),
		'input'            => array(
			'code'  => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'One-time code'),
			'proof' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'Proof'),
			'site'  => array('type' => 'string', 'required' => true, 'max_length' => 255, 'label' => 'The calling site\'s address'),
		),
	);
}
