<?php

function scheduled_block_edit_logic(array $input): LogicResult{

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/devices_class.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_blocks_class.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/includes/ScrollDaddyHelper.php'));

	$page_vars = array();

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;
	$session->check_permission(0);
	$session->set_return();

	$user = new User($session->get_user_id(), TRUE);
	$page_vars['user'] = $user;

	if(isset($_POST['action']) && $_POST['action'] == 'delete'){
		// DELETE A SCHEDULED BLOCK (always-on blocks can't be deleted from the UI)
		$block_id = LibraryFunctions::fetch_variable_local($input, 'block_id', NULL, 'required', 'Block id is required.', 'safemode', 'int');
		$block = new SdScheduledBlock($block_id, TRUE);
		$block->assert_found();
		$block->assert_can_write($session);

		if($block->get('sdb_is_always_on')){
			return LogicResult::error("The always-on block cannot be deleted.");
		}

		$device = new SdDevice($block->get('sdb_sdd_device_id'), TRUE);
		if(DeviceLock::refuses($device, $session, $block->lock_state(), array())){
			return LogicResult::error(DeviceLock::MESSAGE);
		}

		// assert_can_write() above: the device's owner removes their own block
		// for good, past an owner's level.
		SystemBase::rule_checked_write(function () use ($block) { $block->permanent_delete(); });

		return LogicResult::redirect('/profile/dns_filtering/devices');
	}

	$is_save = isset($_POST['action']) && $_POST['action'] == 'edit';
	$device_id = LibraryFunctions::fetch_variable_local($input, 'device_id', NULL, 'required', 'Device id is required.', 'safemode', 'int');
	$block_id = LibraryFunctions::fetch_variable_local($input, 'block_id', NULL, '', '', 'safemode', 'int');
	if($block_id){
		// Could be scheduled or always-on. Its device is the one it belongs to,
		// whatever device id came with it.
		$block = new SdScheduledBlock($block_id, TRUE);
		$device_id = $block->get('sdb_sdd_device_id');
	}
	else{
		// A new scheduled block; the always-on block is made with the device.
		$block = new SdScheduledBlock(NULL);
	}
	$device = new SdDevice($device_id, TRUE);
	foreach($block_id ? array($device, $block) : array($device) as $record){
		$record->assert_found();
		$is_save ? $record->assert_can_write($session) : $record->assert_can_read($session);
	}

	// A device follows its owner's plan, whoever is signed in.
	$owner_id = (int)$device->get('sdd_usr_user_id');
	$page_vars['tier'] = SubscriptionTier::GetUserTier($owner_id);
	$has_advanced = ScrollDaddyHelper::hasAdvancedFilters($owner_id);

	// A schedule may still hold another time zone than its device: the save moves its hours to the device's.
	$device_zone = array('timezone' => (string)$device->get('sdd_timezone'));
	$stored_zone = $block->get('sdb_is_always_on') ? '' : (string)$block->get('sdb_schedule_timezone');
	$stored = $block->lock_state() + ($stored_zone !== '' ? array('timezone' => $stored_zone) : $device_zone);
	$filter_and_service_rules = array('filters' => $block->get_filter_rules(), 'services' => $block->get_service_rules());
	$refused = '';

	if($is_save){
		if(!$block_id){
			// Check the limit against non-always-on blocks only.
			$max_blocks = SubscriptionTier::getUserFeature($owner_id, 'dns_filtering_scrolldaddy_max_scheduled_blocks', 1);
			$existing_blocks = new MultiSdScheduledBlock(['device_id' => $device->key, 'is_always_on' => false]);
			if($existing_blocks->count_all() >= $max_blocks){
				return LogicResult::error($owner_id === (int)$user->key
					? "Your plan allows {$max_blocks} scheduled filter(s) per device. Upgrade to add more."
					: "The member's plan allows {$max_blocks} scheduled filter(s) per device.");
			}

			$block->set('sdb_sdd_device_id', $device->key);
			$block->set('sdb_is_active', true);
			$block->set('sdb_is_always_on', false);
		}

		// Name and schedule: the always-on block keeps its fixed label and always runs
		if(!$block->get('sdb_is_always_on')){
			$name = LibraryFunctions::fetch_variable_local($input, 'sdb_name', '', '', '', 'safemode', NULL);
			$start_time = LibraryFunctions::fetch_variable_local($input, 'start_time', '', '', '', 'safemode', NULL);
			$end_time = LibraryFunctions::fetch_variable_local($input, 'end_time', '', '', '', 'safemode', NULL);
			$days_blocked = array_values(array_intersect(DeviceLock::DAYS, array_filter((array)($input['days_blocked'] ?? array()), 'is_string')));

			$block->set('sdb_name', $name);
			$block->set('sdb_schedule_start', $start_time);
			$block->set('sdb_schedule_end', $end_time);
			$block->set('sdb_schedule_days', json_encode($days_blocked));
			$block->set('sdb_schedule_timezone', $device->get('sdd_timezone'));

			if(!$days_blocked){
				$refused = 'Choose at least one day of the week. Nothing was saved.';
			}
			elseif(DeviceLock::minuteOfDay($start_time) === null || DeviceLock::minuteOfDay($end_time) === null){
				$refused = 'Choose a start time and an end time. Nothing was saved.';
			}
			elseif(DeviceLock::minuteOfDay($start_time) === DeviceLock::minuteOfDay($end_time)){
				// Here and on the DNS servers such a schedule runs for no time at all.
				$refused = 'A schedule that starts and ends at the same time never runs. For a whole day, choose 12:00 AM to 11:59 PM. Nothing was saved.';
			}
		}

		// The page draws controls only for the categories this member's plan has, and
		// what it does not draw is not sent. So a category that was not sent is
		// removed only where the page could have edited it, and any other keeps its
		// rule. Without advanced_filters, a restricted filter that was sent is not saved.
		$editable_keys = ScrollDaddyHelper::editorKeys('general');
		$skip_keys = array();
		if($has_advanced){
			$editable_keys = array_merge($editable_keys, ScrollDaddyHelper::editorKeys('advanced'));
		}
		else{
			// An advanced rule left from a plan that had them may still be removed:
			// its row in the editor has a working Remove button.
			$removed = array_intersect(ScrollDaddyHelper::editorKeys('advanced'), array_filter((array)($input['remove_advanced_keys'] ?? array()), 'is_string'));
			$skip_keys = array_diff(ScrollDaddyHelper::getRestrictedFilters(), $removed);
			foreach($removed as $key){
				$input['rule_' . $key] = '';
			}
		}
		$filter_and_service_rules = $block->rules_if_saved($input, $skip_keys, $editable_keys);

		if(DeviceLock::refuses($device, $session, $stored, $block->lock_state($filter_and_service_rules) + $device_zone)){
			return LogicResult::error(DeviceLock::MESSAGE);
		}

		if($refused === ''){
			$block->save();

			// The block's owner (assert_can_write() above); clearing a toggle removes
			// its row outright.
			SystemBase::rule_checked_write(function () use ($block, $filter_and_service_rules) {
				$block->save_rules($filter_and_service_rules);
			});

			return LogicResult::redirect('/profile/dns_filtering/devices');
		}
		if($session->is_api_context()){
			return LogicResult::error($refused);
		}
	}
	// API: clean JSON payload — full block contents (filters + services +
	// rules + schedule) instead of view-shaped objects
	elseif($session->is_api_context()){
		return LogicResult::render(array(
			'device_id' => $device->key,
			'block' => ScrollDaddyHelper::exportBlock($block, true),
		));
	}

	// THE PAGE: the block as it is stored, or what was typed when the save was refused
	$page_vars['device'] = $device;
	$page_vars['block'] = $block;
	$page_vars['stored'] = $stored;
	$page_vars['held'] = DeviceLock::holds($device, $session);
	$page_vars['has_advanced'] = $has_advanced;
	$page_vars['filter_rules'] = $filter_and_service_rules['filters'];
	$page_vars['service_rules'] = $filter_and_service_rules['services'];
	$page_vars['domain_rules'] = $block_id ? new MultiSdScheduledBlockRule(['block_id' => $block->key]) : array();

	return $refused !== '' ? LogicResult::error($refused, $page_vars) : LogicResult::render($page_vars);
}

function scheduled_block_edit_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => true,
		'description' => 'Read a device block (device_id, optional block_id) or save it (action=edit) / delete it (action=delete)',
		'input' => [
			'action' => ['type' => 'string', 'required' => false, 'label' => 'edit or delete; omit to read'],
			'device_id' => ['type' => 'int', 'required' => false, 'label' => 'Device ID'],
			'block_id' => ['type' => 'int', 'required' => false, 'label' => 'Block ID (omit to create)'],
			'sdb_name' => ['type' => 'string', 'required' => false, 'label' => 'Block name'],
			'start_time' => ['type' => 'string', 'required' => false, 'label' => 'Start time (HH:MM)'],
			'end_time' => ['type' => 'string', 'required' => false, 'label' => 'End time (HH:MM)'],
			'days_blocked' => ['type' => 'array', 'required' => false, 'items' => ['type' => 'string'], 'label' => 'Days of the week'],
			'remove_advanced_keys' => ['type' => 'array', 'required' => false, 'items' => ['type' => 'string'], 'label' => 'Advanced keys to remove'],
		],
	];
}

?>
