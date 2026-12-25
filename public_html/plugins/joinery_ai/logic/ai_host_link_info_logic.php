<?php
/**
 * joinery_ai/ai_host_link_info — what is asking to pair, for the approval
 * page: the name the app gave, its kind, and the address it asked from.
 * Only a ceremony opened for `ai_host` is found. A wrong code counts toward
 * the same per-address limit the approval does.
 *
 * @version 1.0.1 - asks for the level that may change keys (keys:write)
 * @version 1.0.0
 */

function ai_host_link_info_logic(array $input): LogicResult {
	if (DeviceLink::guessing_too_much()) {
		return LogicResult::error('Too many incorrect codes. Wait a few minutes and try again.');
	}
	$link = DeviceLink::load_open_by_code((string)($input['code'] ?? ''), AiHost::PURPOSE);
	if (!$link) {
		DeviceLink::record_failed_guess();
		return LogicResult::error('That code is not valid, or it has expired. Codes last ten minutes; the app makes a fresh one if you start again.');
	}
	return LogicResult::render(array(
		'name'       => (string)$link->get('dlk_device_name'),
		'platform'   => (string)$link->get('dlk_platform'),
		'request_ip' => (string)$link->get('dlk_request_ip'),
		'expires'    => (string)$link->get('dlk_expires_time'),
	));
}

function ai_host_link_info_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'requires_setting' => 'joinery_ai_paired_hosts_enabled',
		'mutates'          => false,
		'auth'             => array('min_user_permission' => 'keys:write', 'requires_browser_session' => true),
		'description'      => 'Describe the computer asking to pair under a code: its name, kind and the address it asked from',
		'input'            => array(
			'code' => array('type' => 'string', 'required' => true, 'label' => 'Code the app shows', 'max_length' => 16),
		),
	);
}
?>
