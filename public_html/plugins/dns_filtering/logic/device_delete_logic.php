<?php

function device_delete_logic(array $input): LogicResult{

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/devices_class.php'));

	$page_vars = array();

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;
	$session->check_permission(0);
	$session->set_return();

	$user = new User($session->get_user_id(), TRUE);
	$page_vars['user'] = $user;

	$tier = SubscriptionTier::GetUserTier($user->key);
	$page_vars['tier'] = $tier;

	if(empty($input['device_id'])){
		return LogicResult::error('device_id is required.');
	}

	$device = new SdDevice($input['device_id'], TRUE);
	if(!$device->key && !$session->is_api_context()){
		return LogicResult::redirect('/profile/dns_filtering/devices');   // deleted already
	}
	$device->assert_found();
	$device->assert_can_write($session);
	$page_vars['device'] = $device;

	// Without the device there is nothing left to filter with.
	$page_vars['held'] = DeviceLock::refuses($device, $session, array('active' => true), array('active' => false));

	if(isset($_POST['confirm'])){
		if($page_vars['held']){
			return LogicResult::error(DeviceLock::MESSAGE);
		}
		// assert_can_write() above: the owner removes their own device and its
		// blocks for good, past an owner's level.
		SystemBase::rule_checked_write(function () use ($device) { $device->permanent_delete(); });

		return LogicResult::redirect('/profile/dns_filtering/devices');
	}

	return LogicResult::render($page_vars);
}

function device_delete_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => true,
		'description' => 'Permanently delete a DNS-filtering device (pass device_id and confirm=1)',
		'input' => [
			'device_id' => ['type' => 'int', 'required' => true, 'label' => 'Device ID'],
			'confirm' => ['type' => 'bool', 'required' => false, 'label' => 'Confirm permanent deletion'],
		],
	];
}

?>
