<?php

function device_edit_logic(array $input): LogicResult{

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

	$device = null;
	if(!empty($input['device_id'])){
		$device = new SdDevice($input['device_id'], TRUE);
		$device->assert_can_read($session);
		$page_vars['device'] = $device;
	}

	// A device follows its owner's plan, whoever is signed in; a new one is
	// the signed-in user's.
	$owner_id = $device ? (int)$device->get('sdd_usr_user_id') : (int)$user->key;
	$tier = SubscriptionTier::GetUserTier($owner_id);
	if(!$tier){
		return LogicResult::error($owner_id === (int)$user->key
			? "You do not have an active subscription."
			: "The device's owner does not have an active subscription.");
	}
	$page_vars['tier'] = $tier;

	$devices = new MultiSdDevice(
		array(
		'user_id' => $user->key,
		'deleted' => false
		),
	);
	$num_devices = $devices->count_all();
	$page_vars['num_devices'] = $num_devices;

	if(isset($_POST['device_name'])){

		if($device){
			// Edit existing device
			$device_name = LibraryFunctions::fetch_variable_local($input, 'device_name', 0, 'required', 'Device name is required.', 'safemode', NULL);

			// Add user prefix if not already present
			if(!preg_match('/^user\d+-/', $device_name)){
				$device_name = 'user'.$owner_id . '-' . $device_name;
			}

			// What was not sent stays as it is: the form leaves out what the member
			// may not change today, and the app may send the name alone.
			$timezone = strip_tags((string)($_POST['sdd_timezone'] ?? ''));
			$stored = array('any_day' => $device->get('sdd_allow_device_edits'), 'timezone' => (string)$device->get('sdd_timezone'));
			if(DeviceLock::refuses($device, $session, $stored, array(
				'any_day' => $_POST['sdd_allow_device_edits'] ?? $stored['any_day'],
				'timezone' => $timezone !== '' ? $timezone : $stored['timezone'],
			))){
				return LogicResult::error(DeviceLock::MESSAGE);
			}

			$device->set('sdd_device_name', $device_name);
			if($timezone !== ''){
				$device->set('sdd_timezone', $timezone);
			}
			if(isset($_POST['sdd_allow_device_edits'])){
				$device->set('sdd_allow_device_edits', $_POST['sdd_allow_device_edits']);
			}
			if(!SubscriptionTier::getUserFeature($owner_id, 'dns_filtering_scrolldaddy_query_logging', false)){
				$device->set('sdd_log_queries', false);
			}
			elseif(isset($_POST['sdd_log_queries'])){
				$device->set('sdd_log_queries', (string)$_POST['sdd_log_queries'] === '1');
			}
			$device->prepare();
			$device->save();

			return LogicResult::redirect('/profile/dns_filtering/devices');
		}
		else{
			// Create new device — check device limit
			$max_devices = SubscriptionTier::getUserFeature($user->key, 'dns_filtering_scrolldaddy_max_devices', 0);
			$current_devices = new MultiSdDevice([
				'user_id' => $user->key,
				'deleted' => false
			]);
			if($current_devices->count_all() >= $max_devices){
				return LogicResult::error("You have reached your device limit of {$max_devices}.");
			}

			// One save, with the owner already set: a member may write only a
			// device that is theirs, so a row saved before it has an owner is refused.
			$device = SdDevice::createDevice(new SdDevice(NULL), $user, $_POST);

			// A native app creates a device to apply configuration to the phone
			// it runs on. The web redirect gives it no way to learn which row it
			// just made, so in API context return the new device directly —
			// device_id and the DoH/DoT endpoints the app needs to activate.
			if($session->is_api_context()){
				require_once(PathHelper::getIncludePath('plugins/dns_filtering/includes/ScrollDaddyHelper.php'));
				return LogicResult::render(ScrollDaddyHelper::exportDevice($device, $settings));
			}
		}

		return LogicResult::redirect('/profile/dns_filtering/devices');
	}
	else{

		if(!$device){
			$device = new SdDevice(NULL);
			$device->set('sdd_timezone', 'America/New_York');
			$page_vars['device'] = $device;
		}
		$page_vars['held'] = DeviceLock::holds($device, $session);

	}

	return LogicResult::render($page_vars);
}

function device_edit_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => true,
		'description' => 'Create a DNS-filtering device (omit device_id) or rename/edit one (pass device_id)',
		'input' => [
			'device_id' => ['type' => 'int', 'required' => false, 'label' => 'Device ID (omit to create)'],
			'device_name' => ['type' => 'string', 'required' => false, 'label' => 'Device name'],
			'sdd_timezone' => ['type' => 'string', 'required' => false, 'label' => 'Timezone'],
			'sdd_allow_device_edits' => ['type' => 'string', 'required' => false, 'label' => 'Allow edits from the device (1 or 0)'],
			'sdd_log_queries' => ['type' => 'string', 'required' => false, 'label' => 'Log DNS queries (1 or 0)'],
		],
	];
}

?>
