<?php

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
require_once(PathHelper::getIncludePath('plugins/dns_filtering/includes/ScrollDaddyHelper.php'));

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getThemeFilePath('scheduled_block_edit_logic.php', 'logic', 'system', null, 'dns_filtering'));

$page_vars = process_logic(scheduled_block_edit_logic(array_merge($_GET, $_POST, $params ?? [])));
	$device = $page_vars['device'];
	$block = $page_vars['block'];
	$filter_rules = $page_vars['filter_rules'];
	$service_rules = $page_vars['service_rules'];
	$domain_rules = $page_vars['domain_rules'] ?? array();
	$tier = $page_vars['tier'];
	$user = $page_vars['user'];
	$session = SessionControl::get_instance();
	// On a day this device's lock is closed, what the save would refuse is left out
	// or disabled here. DeviceLock answers both.
	$held = $page_vars['held'];
	$stored = $page_vars['stored'];
	$has_advanced = $page_vars['has_advanced'];

	$is_edit = $block->key ? true : false;
	$is_always_on = $is_edit && $block->get('sdb_is_always_on');
	$has_custom_rules = $tier ? $tier->getFeature('dns_filtering_scrolldaddy_custom_rules', false) : false;

	// Title/breadcrumb differs between always-on and scheduled
	if($is_always_on){
		$page_title = 'Always-On Rules';
		$save_label = 'Save Always-On Rules';
	}
	else{
		$page_title = ($is_edit ? 'Edit' : 'Add') . ' Scheduled Filter';
		$save_label = 'Save';
	}

	$page = new PublicPage();
	$hoptions = array(
		'is_valid_page' => $is_valid_page,
		'title' => $page_title,
		'breadcrumbs' => array (
			'My Profile' => '/profile',
			'Devices' => '/profile/dns_filtering/devices',
			$page_title => ''),
	);
	$page->public_header($hoptions,NULL);

	echo PublicPage::BeginPage($page_title, $hoptions);
	echo $page->render_messages();

	$name = 'New Device';
	if($device->get('sdd_device_name')){
		$name = $device->get_readable_name();
	}

	$formwriter = $page->getFormWriter('form1', [
		'action' => '/profile/dns_filtering/scheduled_block_edit'
	]);

	$formwriter->begin_form();
?>
	<div class="job-content">
		<div class="job-post_date">
			<h3><?php echo htmlspecialchars($name); ?></h3>
		</div>
	</div>
<?php
	if($held){
		echo '<div class="alert alert-warning" role="status">'.htmlspecialchars(DeviceLock::MESSAGE).'</div>';
	}

	$formwriter->hiddeninput('device_id', '', ['value' => $device->key]);
	$formwriter->hiddeninput('action', '', ['value' => 'edit']);
	if($is_edit){
		$formwriter->hiddeninput('block_id', '', ['value' => $block->key]);
	}

	// LABEL — only for scheduled filters. Always-on filter name is fixed.
	if(!$is_always_on){
		$formwriter->textinput('sdb_name', 'Label', [
			'value' => $block->get('sdb_name') ?: '',
			'placeholder' => 'e.g. Bedtime, School Hours, Weekend Fun',
			'maxlength' => 64
		]);
	}

	// SCHEDULE — only for scheduled blocks. Always-on is active 24/7 by definition.
	if(!$is_always_on){
		echo '<h5>Schedule</h5>';

		$time_options = [
			"00:00" => "12:00 AM", "01:00" => "1:00 AM", "02:00" => "2:00 AM", "03:00" => "3:00 AM",
			"04:00" => "4:00 AM", "05:00" => "5:00 AM", "06:00" => "6:00 AM", "07:00" => "7:00 AM",
			"08:00" => "8:00 AM", "09:00" => "9:00 AM", "10:00" => "10:00 AM", "11:00" => "11:00 AM",
			"12:00" => "12:00 PM", "13:00" => "1:00 PM", "14:00" => "2:00 PM", "15:00" => "3:00 PM",
			"16:00" => "4:00 PM", "17:00" => "5:00 PM", "18:00" => "6:00 PM", "19:00" => "7:00 PM",
			"20:00" => "8:00 PM", "21:00" => "9:00 PM", "22:00" => "10:00 PM", "23:00" => "11:00 PM"
		];
		$start = (string)$block->get('sdb_schedule_start');
		$end = (string)$block->get('sdb_schedule_end');
		foreach(array($start, $end) as $time){
			if(DeviceLock::minuteOfDay($time) !== null && !isset($time_options[$time])){
				$time_options[$time] = date('g:i A', strtotime($time)); // set through the API
			}
		}
		ksort($time_options);

		// Whether the stored schedule may be given this day, start or end today
		$may_become = function(array $change) use ($device, $session, $stored) {
			return !DeviceLock::refuses($device, $session, $stored, array('schedule' => $change + $stored['schedule']) + $stored);
		};

		echo '<div class="row">';
		echo '<div class="col-md-6">';
		$formwriter->dropinput('start_time', 'Start Time', [
			'options' => array_filter($time_options, function($time) use ($may_become) { return $may_become(['start' => $time]); }, ARRAY_FILTER_USE_KEY),
			'empty_option' => $start === '' ? 'Choose a time' : false,
			'value' => $start
		]);
		echo '</div>';
		echo '<div class="col-md-6">';
		$formwriter->dropinput('end_time', 'End Time', [
			'options' => array_filter($time_options + ['23:59' => '11:59 PM'], function($time) use ($may_become) { return $may_become(['end' => $time]); }, ARRAY_FILTER_USE_KEY),
			'empty_option' => $end === '' ? 'Choose a time' : false,
			'value' => $end
		]);
		echo '</div>';
		echo '</div>';

		echo '<p class="text-muted" id="overnight-hint" hidden><em>This schedule spans overnight (crosses midnight)</em></p>';

		$day_options = array(
			'mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday',
			'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday',
		);
		$checked_days = $block->get('sdb_schedule_days') ? json_decode($block->get('sdb_schedule_days'), true) : array();
		$fixed_days = array(); // ticked days that stay ticked, and others that stay off
		foreach(array_keys($day_options) as $day){
			$with_or_without = in_array($day, $stored['schedule']['days'], true)
				? array_values(array_diff($stored['schedule']['days'], array($day)))
				: array_merge($stored['schedule']['days'], array($day));
			if(!$may_become(['days' => $with_or_without])){
				$fixed_days[] = $day;
			}
		}
		$formwriter->checkboxList('days_blocked', 'Days of the week', [
			'options' => $day_options,
			'checked' => $checked_days,
			'disabled' => $fixed_days
		]);
		foreach(array_intersect($checked_days, $fixed_days) as $day){
			// A disabled box is not sent, and a day that is not sent is taken off
			echo '<input type="hidden" name="days_blocked[]" value="'.htmlspecialchars($day).'">';
		}

		echo '<p>';
		echo '<a href="#" data-sd-days="mon,tue,wed,thu,fri">Weekdays</a>';
		echo ' &nbsp;|&nbsp; ';
		echo '<a href="#" data-sd-days="mon,tue,wed,thu,fri,sat,sun">Every day</a>';
		echo '</p>';
	}

	// CATEGORY RULES — split rendering by always-on vs scheduled.
	// Always-on uses a binary Block | Allow segmented radio per category. "Allow" submits
	// the empty string so update_filters() / update_services() delete any existing row —
	// this matters because the resolver merge unions all AllowKeys across active blocks
	// to delete categories from effectiveCategories, so an explicit allow row on the
	// always-on baseline would silently erase any "Block" override on a scheduled block.
	// Scheduled blocks are an overrides list — only the rows the user has chosen to
	// override against the always-on baseline are shown; "Add override" appends new rows.
	// Which categories there are comes from ScrollDaddyHelper, as it does for the save
	// (scheduled_block_edit_logic). On a locked day a category that is blocked stays
	// blocked, and none can be set to Allow.
	$general_groups = ScrollDaddyHelper::$editor_groups['general'];
	$advanced_groups = ScrollDaddyHelper::$editor_groups['advanced'];

	// Flatten metadata for quick lookup by key
	$category_meta = [];
	foreach($general_groups as $gname => $items){
		foreach($items as $k => $v){ $category_meta[$k] = $v + ['advanced' => false, 'group' => $gname]; }
	}
	foreach($advanced_groups as $gname => $items){
		foreach($items as $k => $v){ $category_meta[$k] = $v + ['advanced' => true, 'group' => $gname]; }
	}

	$lookup_action = function($key, $type) use ($filter_rules, $service_rules) {
		if($type === 'filter'){ return isset($filter_rules[$key]) ? (string)$filter_rules[$key] : null; }
		return isset($service_rules[$key]) ? (string)$service_rules[$key] : null;
	};

	// Renders a Block | Allow segmented radio. $allow_submit_value differs by mode:
	//   always-on -> '' (so submitting "Allow" deletes the row, see resolver-merge note above)
	//   scheduled -> '1' (explicit allow row, intentionally overrides always-on Block)
	$render_segmented = function($key, $current_action, $allow_submit_value, $disabled = false) use ($held) {
		$name = 'rule_' . $key;
		$id_block = $name . '_block';
		$id_allow = $name . '_allow';
		$is_block = ((string)$current_action === '0');
		$is_allow = !$is_block && $current_action !== null;
		// No existing row -> default Allow (no row in DB == not blocked at the resolver)
		if(!$is_block && !$is_allow){ $is_allow = true; }
		$dis = $disabled ? ' disabled' : '';
		$allow_dis = ($disabled || ($held && $is_block)) ? ' disabled' : '';
		$h  = '<div class="sd-segmented" role="radiogroup">';
		$h .= '<input type="radio" name="'.htmlspecialchars($name).'" id="'.htmlspecialchars($id_block).'" value="0"'.($is_block?' checked':'').$dis.'>';
		$h .= '<label for="'.htmlspecialchars($id_block).'">Block</label>';
		$h .= '<input type="radio" name="'.htmlspecialchars($name).'" id="'.htmlspecialchars($id_allow).'" value="'.htmlspecialchars((string)$allow_submit_value).'"'.($is_allow?' checked':'').$allow_dis.'>';
		$h .= '<label for="'.htmlspecialchars($id_allow).'">Allow</label>';
		$h .= '</div>';
		return $h;
	};

	if($is_always_on){
		// ===== ALWAYS-ON: BASELINE EDITOR (binary Block | Allow per category) =====
		foreach($general_groups + ($has_advanced ? $advanced_groups : array()) as $group_name => $items){
			echo '<h5>'.htmlspecialchars($group_name).'</h5>';
			echo '<div class="sd-rule-section">';
			foreach($items as $key => $meta){
				$cur = $lookup_action($key, $meta['type']);
				echo '<div class="sd-rule-row sd-auto-save" data-key="'.htmlspecialchars($key).'" data-type="'.htmlspecialchars($meta['type']).'">';
				echo '<span class="sd-rule-label">'.htmlspecialchars($meta['label']).'</span>';
				echo $render_segmented($key, $cur, '');
				echo '</div>';
			}
			echo '</div>';
		}
		echo '<p id="sd-filter-error" class="text-danger" role="alert" hidden></p>';
	}
	else{
		// ===== SCHEDULED: FILTERS LIST =====
		echo '<h5>Filters</h5>';

		// Build the list of currently-overridden categories from the loaded rules.
		$overrides = [];
		foreach($filter_rules as $k => $action){
			if(isset($category_meta[$k]) && $category_meta[$k]['type'] === 'filter'){
				$overrides[$k] = (string)$action;
			}
		}
		foreach($service_rules as $k => $action){
			if(isset($category_meta[$k]) && $category_meta[$k]['type'] === 'service'){
				$overrides[$k] = (string)$action;
			}
		}

		echo '<div id="sd-overrides-list" class="sd-rule-section">';
		if(empty($overrides)){
			echo '<div id="sd-overrides-empty" class="sd-empty-state">No filters yet — this schedule uses your always-on rules.</div>';
		}
		foreach($overrides as $key => $action){
			$meta = $category_meta[$key];
			$is_advanced = !empty($meta['advanced']);
			$editable = !$is_advanced || $has_advanced;
			echo '<div class="sd-rule-row sd-override-row" data-key="'.htmlspecialchars($key).'" data-advanced="'.($is_advanced?'1':'0').'">';
			echo '<span class="sd-rule-label">'.htmlspecialchars($meta['label']).'</span>';
			echo '<div class="sd-rule-controls">';
			echo $render_segmented($key, $action, '1', !$editable);
			if(!$held || $action !== '0'){
				// For downgraded users, remove on advanced is the option-C escape hatch
				// (visible + removable, not editable).
				echo '<button type="button" class="btn-remove-override" aria-label="Remove filter">&times;</button>';
			}
			echo '</div>';
			echo '</div>';
		}
		echo '</div>';

		// Add picker — selecting a category auto-adds it (default action: Block).
		// Categories already in the list are filtered out client-side.
		echo '<div id="sd-add-override" class="sd-add-override">';
		echo '<select id="sd-add-category" aria-label="Add a filter">';
		echo '<option value="">Add a filter…</option>';
		$render_optgroup = function($groups, $is_advanced_group) use ($overrides){
			foreach($groups as $group_name => $items){
				$g_html = '';
				foreach($items as $k => $meta){
					if(isset($overrides[$k])) continue; // already in list
					$g_html .= '<option value="'.htmlspecialchars($k).'" data-type="'.htmlspecialchars($meta['type']).'" data-advanced="'.($is_advanced_group?'1':'0').'">'.htmlspecialchars($meta['label']).'</option>';
				}
				if($g_html !== ''){
					echo '<optgroup label="'.htmlspecialchars($group_name).'">'.$g_html.'</optgroup>';
				}
			}
		};
		$render_optgroup($general_groups, false);
		if($has_advanced){
			$render_optgroup($advanced_groups, true);
		}
		echo '</select>';
		echo '</div>';
	}

	// Always-on edits save-on-change via AJAX, so the explicit submit button is unnecessary.
	if(!$is_always_on){
		$formwriter->submitbutton('btn_submit', $save_label, ['class' => 'btn btn-primary']);
	}
	$formwriter->end_form();

	// CUSTOM DOMAIN RULES — rendered outside the main form; uses inline AJAX for add/delete
	if($is_edit){
		echo '<hr>';
		echo '<h5>Custom Domain Rules</h5>';

		if($has_custom_rules){
			echo '<p class="text-muted">Block or allow specific hostnames — for example <code>youtube.com</code> or <code>reddit.com</code>.</p>';
			echo '<table class="sd-table dnsf-w-full" id="domain-rules-table"><thead><tr><th>Hostname</th><th>Action</th><th></th></tr></thead><tbody id="domain-rules-rows">';
			foreach($domain_rules as $rule){
				$rid = (int)$rule->key;
				$host = htmlspecialchars($rule->get('sbr_hostname'));
				$is_allow_rule = $rule->get('sbr_action') == 1;
				$delete_button = ($held && !$is_allow_rule) ? '' : '<button type="button" class="th-btn style5 sd-rule-delete dnsf-btn-danger" data-rule-id="'.$rid.'">Delete</button>';
				echo '<tr data-rule-id="'.$rid.'"><td>'.$host.'</td><td>'.($is_allow_rule ? 'Allow' : 'Block').'</td><td>'.$delete_button.'</td></tr>';
			}
			if(count($domain_rules) == 0){
				echo '<tr id="domain-rules-empty"><td colspan="3" class="text-muted">No custom rules yet.</td></tr>';
			}
			echo '</tbody></table>';

			echo '<div id="domain-rules-add" class="dnsf-rules-add">';
			echo '<input type="text" id="sd-new-hostname" class="form-control dnsf-flex1" placeholder="example.com">';
			echo '<select id="sd-new-action" class="form-control dnsf-w-auto"><option value="0">Block</option>'.($held ? '' : '<option value="1">Allow</option>').'</select>';
			echo '<button type="button" class="th-btn" id="sd-add-rule">Add</button>';
			echo '</div>';
			echo '<p id="sd-rule-error" class="text-danger dnsf-mt8" hidden></p>';
			?>
			<?php
		}
		else{
			echo '<div class="alert alert-info dnsf-mt8" role="alert">';
			echo '<strong>Custom domain rules</strong> <em>(Premium & Pro)</em><br>';
			echo 'Block or allow specific websites by domain — like <code>youtube.com</code> or <code>reddit.com</code>.<br>';
			echo '<a class="th-btn dnsf-mt8" href="/pricing">Upgrade</a>';
			echo '</div>';
		}
	}

	echo PublicPage::EndPage();
	$page->public_footer($foptions=array('track'=>TRUE, 'show_survey'=>TRUE));
?>

<?php echo PageScript::json('sd-block-config', array(
	'block_id'      => (int)$block->key,
	'always_on'     => (bool)$is_always_on,
	'category_meta' => (object)($category_meta ?? array()),
	'held'          => $held,
	'has_advanced'  => $has_advanced,
)), PageScript::src('plugins/dns_filtering/assets/js/scheduled-block-edit.js'); ?>
