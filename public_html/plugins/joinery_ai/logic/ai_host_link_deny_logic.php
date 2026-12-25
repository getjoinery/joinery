<?php
/**
 * joinery_ai/ai_host_link_deny — an admin refuses a computer asking to pair.
 * The app's next poll of the ceremony says so, and nothing is minted.
 *
 * @version 1.0.1 - asks for the level that may change keys (keys:write)
 * @version 1.0.0
 */

function ai_host_link_deny_logic(array $input): LogicResult {
	if (DeviceLink::guessing_too_much()) {
		return LogicResult::error('Too many incorrect codes. Wait a few minutes and try again.');
	}
	$link = DeviceLink::load_open_by_code((string)($input['code'] ?? ''), AiHost::PURPOSE);
	if (!$link) {
		DeviceLink::record_failed_guess();
		return LogicResult::error('That code is not valid, or it has expired.');
	}
	$link->set('dlk_status', DeviceLink::STATUS_DENIED);
	$link->save();
	return LogicResult::render(array('denied' => true));
}

function ai_host_link_deny_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'requires_setting' => 'joinery_ai_paired_hosts_enabled',
		'auth'             => array('min_user_permission' => 'keys:write', 'requires_browser_session' => true),
		'description'      => 'Refuse a computer asking to pair under a code',
		'input'            => array(
			'code' => array('type' => 'string', 'required' => true, 'label' => 'Code the app shows', 'max_length' => 16),
		),
	);
}
?>
