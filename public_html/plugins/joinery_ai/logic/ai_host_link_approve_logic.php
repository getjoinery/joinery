<?php
/**
 * joinery_ai/ai_host_link_approve — an admin approves a computer that asked to
 * pair with this site (the Joinery Local AI app showed them a code).
 *
 * Approving mints an app credential of purpose `ai_host` for the admin
 * (ApiKey::CreateAppPassword), records the computer (AiHost), and parks the
 * credential on the ceremony for the app to collect once. The credential
 * reaches only the computer-facing actions (AiHostAction), and acts as this
 * admin. Same bar as linking any device: a browser session and a fresh
 * confirmation that it is them.
 *
 * Only a ceremony opened for `ai_host` is found by its code here
 * (DeviceLink::load_open_by_code with the purpose); the Drive page cannot see
 * it, nor this page a Drive one.
 *
 * @version 1.0.2 - the admin gets a mail when a computer is added
 * @version 1.0.1 - asks for the level that may change keys (keys:write)
 * @version 1.0.0
 */

function ai_host_link_approve_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();

	$code = trim((string)($input['code'] ?? ''));
	if ($code === '') {
		return LogicResult::error('Enter the code the app shows.');
	}
	if ($session->step_up_outstanding(null, 300)) {
		return LogicResult::error('Confirm it is you before adding a computer.', array('requires_stepup' => true));
	}
	if (DeviceLink::guessing_too_much()) {
		return LogicResult::error('Too many incorrect codes. Wait a few minutes and try again.');
	}
	$link = DeviceLink::load_open_by_code($code, AiHost::PURPOSE);
	if (!$link) {
		DeviceLink::record_failed_guess();
		return LogicResult::error('That code is not valid, or it has expired. Codes last ten minutes; the app makes a fresh one if you start again.');
	}

	$name = trim((string)($input['name'] ?? '')) !== '' ? trim((string)$input['name']) : (string)$link->get('dlk_device_name');
	try {
		$minted = ApiKey::CreateAppPassword($user_id, AiHost::PURPOSE, $name);
	} catch (ApiKeyException $e) {
		return LogicResult::error($e->getMessage());
	}
	$api_key = $minted['api_key'];

	$host = new AiHost(NULL);
	$host->set('aih_name', mb_substr($name, 0, 64));
	$host->set('aih_apk_api_key_id', (int)$api_key->key);
	$host->set('aih_usr_user_id', $user_id);
	$host->set('aih_platform', (string)$link->get('dlk_platform'));
	$host->set('aih_state', AiHost::STATE_PREPARING);
	$host->save();

	$link->set('dlk_usr_user_id', $user_id);
	$link->set('dlk_apk_api_key_id', (int)$api_key->key);
	$link->set('dlk_status', DeviceLink::STATUS_APPROVED);
	$link->seal_secret($minted['password']);
	// The code proved this ceremony is the one the admin was shown; this save
	// binds it to them and parks the credential for the app to collect once.
	SystemBase::rule_checked_write(function () use ($link) { $link->save(); });

	SecurityAlert::changed(new User($user_id, TRUE), 'A computer was just added to run this site\'s AI. It is sent what people here '
		. 'ask the AI and what the AI reads for them. You can remove it under Joinery AI, Your Computers.');

	return LogicResult::render(array(
		'approved' => true,
		'host_id'  => (int)$host->key,
		'name'     => (string)$host->get('aih_name'),
	));
}

function ai_host_link_approve_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'requires_setting' => 'joinery_ai_paired_hosts_enabled',
		'auth'             => array('min_user_permission' => 'keys:write', 'requires_browser_session' => true),
		'description'      => 'Approve a computer asking to pair with this site for AI work: mints its ai_host app credential (collected once by the app) and records the computer. Needs a recent confirmation (requires_stepup).',
		'input'            => array(
			'code' => array('type' => 'string', 'required' => true, 'label' => 'Code the app shows', 'max_length' => 16),
			'name' => array('type' => 'string', 'required' => false, 'label' => 'Name for the computer', 'max_length' => 64),
		),
	);
}
?>
