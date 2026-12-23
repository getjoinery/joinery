<?php

function scheduled_block_edit_logic(array $input): LogicResult{

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/devices_class.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_blocks_class.php'));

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

	if(isset($_POST['action']) && $_POST['action'] == 'delete'){
		// DELETE A SCHEDULED BLOCK (always-on blocks can't be deleted from the UI)
		$block_id = LibraryFunctions::fetch_variable_local($input, 'block_id', NULL, 'required', 'Block id is required.', 'safemode', 'int');
		$block = new SdScheduledBlock($block_id, TRUE);
		$block->assert_can_write($session);

		if($block->get('sdb_is_always_on')){
			return LogicResult::error("The always-on block cannot be deleted.");
		}

		// assert_can_write() above: the device's owner removes their own block
		// for good, past an owner's level.
		SystemBase::rule_checked_write(function () use ($block) { $block->permanent_delete(); });

		return LogicResult::redirect('/profile/dns_filtering/devices');
	}
	else if(isset($_POST['action']) && $_POST['action'] == 'edit'){
		// CREATE OR EDIT A BLOCK
		$device_id = LibraryFunctions::fetch_variable_local($input, 'device_id', NULL, 'required', 'Device id is required.', 'safemode', 'int');
		$device = new SdDevice($device_id, TRUE);
		$device->assert_can_write($session);

		$block_id = LibraryFunctions::fetch_variable_local($input, 'block_id', NULL, '', '', 'safemode', 'int');

		if($block_id){
			// Edit existing (could be scheduled or always-on)
			$block = new SdScheduledBlock($block_id, TRUE);
			$block->assert_can_write($session);
		}
		else{
			// Create new scheduled block — the always-on block is auto-created per device
			// so this path is exclusively for scheduled blocks. Check the limit against non-always-on blocks only.
			$max_blocks = SubscriptionTier::getUserFeature($user->key, 'dns_filtering_scrolldaddy_max_scheduled_blocks', 1);
			$existing_blocks = new MultiSdScheduledBlock(['device_id' => $device->key, 'is_always_on' => false]);
			if($existing_blocks->count_all() >= $max_blocks){
				return LogicResult::error("Your plan allows {$max_blocks} scheduled filter(s) per device. Upgrade to add more.");
			}

			$block = new SdScheduledBlock(NULL);
			$block->set('sdb_sdd_device_id', $device->key);
			$block->set('sdb_is_active', true);
			$block->set('sdb_is_always_on', false);
			$block->save();
			$block->load();
		}

		$is_always_on = (bool)$block->get('sdb_is_always_on');

		// Name: only editable for scheduled blocks; always-on block keeps its fixed label
		if(!$is_always_on){
			$name = LibraryFunctions::fetch_variable_local($input, 'sdb_name', '', '', '', 'safemode', NULL);
			$block->set('sdb_name', $name);
		}

		// Schedule: only applies to scheduled blocks
		if(!$is_always_on){
			$start_time = LibraryFunctions::fetch_variable_local($input, 'start_time', '', '', '', 'safemode', NULL);
			$end_time = LibraryFunctions::fetch_variable_local($input, 'end_time', '', '', '', 'safemode', NULL);
			$days_blocked = isset($input['days_blocked']) ? $input['days_blocked'] : array();

			if($start_time !== '' && $end_time !== '' && !empty($days_blocked)){
				$block->set('sdb_schedule_start', strip_tags($start_time));
				$block->set('sdb_schedule_end', strip_tags($end_time));
				$block->set('sdb_schedule_days', json_encode($days_blocked));
				$block->set('sdb_schedule_timezone', $device->get('sdd_timezone'));
			}
		}

		$block->save();

		// The page draws controls only for the categories this member may edit on
		// this device, and what it does not draw is not sent. So a category that was
		// not sent is removed only where the page could have edited it, and any
		// other keeps its rule.
		require_once(PathHelper::getIncludePath('plugins/dns_filtering/includes/ScrollDaddyHelper.php'));
		$editable_keys = array();
		$can_edit = ScrollDaddyHelper::editableSets($device, (int)$user->key);
		foreach($can_edit as $set => $can){
			if($can){
				$editable_keys = array_merge($editable_keys, ScrollDaddyHelper::editorKeys($set));
			}
		}

		// Without advanced_filters, a restricted filter that was sent is not saved.
		$skip_keys = array();
		if(!$can_edit['advanced']){
			$skip_keys = ScrollDaddyHelper::getRestrictedFilters();

			// Allow the user to delete an existing advanced override even without the
			// feature — the override row UI surfaces a working Remove button.
			if(isset($input['remove_advanced_keys']) && is_array($input['remove_advanced_keys'])){
				require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_block_filters_class.php'));
				foreach($input['remove_advanced_keys'] as $key){
					if(!in_array($key, ScrollDaddyHelper::editorKeys('advanced'), true)){
						continue; // only advanced keys may flow through this path
					}
					$existing = new MultiSdScheduledBlockFilter(['block_id' => $block->key, 'filter_key' => $key]);
					$existing->load();
					foreach($existing as $row){
						// The block's owner (assert_can_write() above).
						SystemBase::rule_checked_write(function () use ($row) { $row->permanent_delete(); });
					}
				}
			}
		}

		// Update filter and service rules
		// The block's owner (assert_can_write() above); clearing a toggle removes
		// its row outright.
		SystemBase::rule_checked_write(function () use ($block, $input, $skip_keys, $editable_keys) {
			$block->update_filters($input, $skip_keys, $editable_keys);
			$block->update_services($input, $skip_keys, $editable_keys);
		});

		return LogicResult::redirect('/profile/dns_filtering/devices');
	}
	else{
		// GET - LOAD FORM DATA
		$device_id = LibraryFunctions::fetch_variable_local($input, 'device_id', NULL, 'required', 'Device id is required.', 'safemode', 'int');
		$device = new SdDevice($device_id, TRUE);
		$device->assert_can_read($session);
		$page_vars['device'] = $device;

		$block_id = LibraryFunctions::fetch_variable_local($input, 'block_id', NULL, '', '', 'safemode', 'int');

		if($block_id){
			$block = new SdScheduledBlock($block_id, TRUE);
			$block->assert_can_read($session);
		}
		else{
			// New scheduled block — empty object
			$block = new SdScheduledBlock(NULL);
		}

		// API: clean JSON payload — full block contents (filters + services +
		// rules + schedule) instead of view-shaped objects
		if($session->is_api_context()){
			require_once(PathHelper::getIncludePath('plugins/dns_filtering/includes/ScrollDaddyHelper.php'));
			return LogicResult::render(array(
				'device_id' => $device->key,
				'block' => ScrollDaddyHelper::exportBlock($block, true),
			));
		}

		$page_vars['block'] = $block;

		// Load existing filter/service/domain rules for display
		require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_block_rules_class.php'));
		$page_vars['filter_rules'] = $block_id ? $block->get_filter_rules() : array();
		$page_vars['service_rules'] = $block_id ? $block->get_service_rules() : array();

		if($block_id){
			$domain_rules = new MultiSdScheduledBlockRule(['block_id' => $block->key]);
			$domain_rules->load();
			$page_vars['domain_rules'] = $domain_rules;
		}
		else{
			$page_vars['domain_rules'] = array();
		}
	}

	return LogicResult::render($page_vars);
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
