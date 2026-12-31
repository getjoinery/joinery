<?php

/**
 * drive_device_link_info — what the browser shows before the user decides.
 *
 * The user is about to hand a machine standing access to their files, so they
 * are shown what is actually asking: the name it gave, what kind of computer it
 * says it is, and the address the request came from. If any of that is not the
 * laptop they just set up, the code did not come from them.
 *
 * This is the one place a link code can be probed from, so a run of wrong codes
 * from one address shuts that address out for a while.
 *
 * @version 1.4 - vault_scopes: the vaults this device uses, the only boxes the page shows; with Drive off a
 *   computer's own link is refused here, before anything is pressed
 * @version 1.3 - not gated on the Drive setting, so a site with end-to-end mail and Drive off can approve a phone
 * @version 1.2 - code_nonce: the browser checks the device's key against the code before sealing to it
 * @version 1.1 - bound ceremonies: only their own user sees or acts on them; open to anyone holding a content vault
 */

function drive_device_link_info_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/device_links_class.php'));

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user_id = (int)$session->get_user_id();
	if (!DeviceLink::linking_available($user_id)) {
		return LogicResult::error('There is nothing to hand a device: turn on Drive or set up an end-to-end vault first.');
	}

	$code = (string)($input['code'] ?? '');
	if (trim($code) === '') {
		return LogicResult::error('Enter the code shown on the device.');
	}

	if (DeviceLink::guessing_too_much()) {
		return LogicResult::error('Too many incorrect codes. Wait a few minutes and try again.');
	}

	$link = DeviceLink::load_open_by_code($code);
	if (!$link || !$link->actionable_by($user_id)) {
		DeviceLink::record_failed_guess();
		return LogicResult::error('That code is not valid, or it has expired. Codes last ten minutes — start again on the device for a fresh one.');
	}

	// With Drive off, a computer's own link (the Drive app) has nothing it can
	// be given: say so before the person presses anything.
	if (!$link->is_bound() && $link->purpose() === null && !Globalvars::get_instance()->get_setting('drive_active')) {
		return LogicResult::error('Drive is off on this site, so a computer cannot be linked to it.');
	}

	return LogicResult::render(array(
		'ok'           => true,
		'device_name'  => $link->get('dlk_device_name'),
		'platform'     => $link->get('dlk_platform'),
		'platform_label' => SyncDevice::platform_label((string)$link->get('dlk_platform')),
		// Opened by an app already signed in to this account: it keeps its own
		// credential and asks only for vault keys.
		'bound'        => $link->is_bound(),
		'request_ip'   => $link->get('dlk_request_ip'),
		'expires_time' => $link->get('dlk_expires_time'),
		// Whether this device can receive the encrypted-folder key at all. No
		// public key means it never asked for one, so the browser must not offer
		// to seal anything to it.
		'supports_vault' => ($link->get('dlk_device_pubkey') !== null && $link->get('dlk_device_pubkey') !== ''),
		'device_pubkey'  => $link->get('dlk_device_pubkey'),
		// With the key, what the code was made from: the browser works the code
		// out again and hands a vault only to a key whose code is the one typed.
		'code_nonce'     => $link->get('dlk_code_nonce'),
		// The vaults this device uses: the page shows a box for these alone.
		'vault_scopes'   => $link->vault_scopes_it_takes(),
	));
}

function drive_device_link_info_logic_descriptor(): array {
	return array(
		'description'      => 'Details of a pending device-link ceremony, looked up by its code, so the approval page can show the user what is asking for access.',
		'requires_session' => true,
		'mutates'          => false,
		'auth'             => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'input'            => array(
			'code' => array('type' => 'string', 'required' => true, 'max_length' => 32, 'label' => 'Link code'),
		),
	);
}
?>
