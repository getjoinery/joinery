<?php
/**
 * API action: server_manager/services_redeem — a site whose owner approved it
 * on /services/authorize collects its key.
 *
 * POST with no credential: the one-time code the owner's browser carried back,
 * together with the proof only the session that pressed Connect holds, is the
 * authority (ServicesConnect::redeemCode()). Every refusal reads the same.
 *
 * @version 1.0
 */
function services_redeem_logic(array $input): LogicResult {
	if (!RequestLogger::check_attempt_limit('services_redeem', 60, 900, false)) {
		return LogicResult::error('Too many codes that were not good from ' . lcfirst(RequestLogger::attempt_unit_label()) . '. Try again later.');
	}
	try {
		$minted = ServicesConnect::redeemCode((string)($input['code'] ?? ''), (string)($input['proof'] ?? ''), (string)($input['host'] ?? ''));
	} catch (ServicesConnectException $e) {
		RequestLogger::log('services_redeem', 'services_redeem', false);
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render(array('public_key' => $minted['public_key'], 'secret_key' => $minted['secret_key']));
}

function services_redeem_logic_descriptor(): array {
	return array(
		'auth'             => array('min_user_permission' => 0),
		'description'      => 'Collect the key of a site whose owner has just approved connecting it, with the one-time code from the return address.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => array(
			'code'  => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'One-time code'),
			'proof' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'Proof'),
			'host'  => array('type' => 'string', 'required' => true, 'max_length' => 255, 'label' => 'This site\'s hostname'),
		),
	);
}
