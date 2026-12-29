<?php

function test_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/devices_class.php'));

	$page_vars = array();

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	if (!$session->is_logged_in()) {
		return LogicResult::redirect('/login');
	}
	$session->check_permission(0);

	$device_id = isset($input['device_id']) ? (int)$input['device_id'] : 0;
	if (!$device_id) {
		return LogicResult::redirect('/profile/dns_filtering/devices');
	}

	try {
		$device = new SdDevice($device_id, TRUE);
		$device->assert_can_read($session);
	} catch (Exception $e) {
		return LogicResult::redirect('/profile/dns_filtering/devices');
	}

	if (!$device->key) {
		return LogicResult::redirect('/profile/dns_filtering/devices');
	}

	$page_vars['device'] = $device;

	// The device's owner's plan, whoever is signed in.
	$tier = SubscriptionTier::GetUserTier((int)$device->get('sdd_usr_user_id'));
	$page_vars['tier'] = $tier;
	$page_vars['can_add_rules'] = $tier
		&& $tier->getFeature('dns_filtering_scrolldaddy_custom_rules', false);
	$page_vars['held'] = DeviceLock::holds($device, $session);

	return LogicResult::render($page_vars);
}

?>
