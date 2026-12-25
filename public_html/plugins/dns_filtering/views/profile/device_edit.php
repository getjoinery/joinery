<?php

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getThemeFilePath('device_edit_logic.php', 'logic', 'system', null, 'dns_filtering'));

$page_vars = process_logic(device_edit_logic(array_merge($_GET, $_POST, $params ?? [])));
	$tier = $page_vars['tier'];
	$device = $page_vars['device'];
	$num_devices =  $page_vars['num_devices'];
	$user = $page_vars['user'];
	$held = $page_vars['held'];
	$session = SessionControl::get_instance();

	$page = new PublicPage();
	$hoptions = array(
		'is_valid_page' => $is_valid_page,
		'title' => 'Device Add/Edit',
		'breadcrumbs' => array (
			'My Profile' => '/profile',
			'Add/Edit Device' => ''),
	);
	$page->public_header($hoptions,NULL);

	echo PublicPage::BeginPage('Add/Edit Device', $hoptions);

	$name = 'New Device';
	if($device->get('sdd_device_name')){
		$name = $device->get_readable_name();
	}

	$formwriter = $page->getFormWriter('form1', [
		'action' => '/profile/dns_filtering/device_edit'
	]);

	// Note: FormWriter v2 handles validation differently - validation rules applied per-field
	// $validation_rules are no longer needed with set_validate()

	$formwriter->begin_form();
	if($device->key){
		?>
                    <div class="job-content">
                        <div class="job-post_date">
							<h3><?php echo htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8'); ?></h3>
                            <?php if(!$held){ ?><div class="icon"><a href="/profile/dns_filtering/device_delete?device_id=<?php echo $device->key; ?>"><svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="dnsf-icon"><polyline points="3,6 5,6 21,6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg> Delete</a></div><?php } ?>
                        </div>
                    </div>
	<?php

		if($held){
			echo '<div class="alert alert-warning" role="status">'.htmlspecialchars(DeviceLock::MESSAGE).'</div>';
		}
		$formwriter->hiddeninput('device_id', '', ['value' => $device->key]);
	}

	if($device->get('sdd_device_name')){
		$name = $device->get_readable_name();
	}
	else{
		$name = '';
	}

	$formwriter->textinput('device_name', 'Device name', [
		'value' => $name,
		'maxlength' => 255
	]);

	if(!$device->get('sdd_device_type')){
		$optionvals = [
			'Windows Computer' => 'desktop-windows',
			'Mac Computer' => 'desktop-mac',
			'Linux Computer' => 'desktop-linux',
			"Apple phone or Ipad" => 'mobile-ios',
			"Android phone or tablet" => 'mobile-android',
			"Router or other device" => 'other',
		];
		$formwriter->dropinput('device_type', 'Device type', [
			'options' => $optionvals
		]);
	}

	if(!$held){
		$optionvals = array(0=>"Only on Sundays", 1=>"Anytime");
		$formwriter->dropinput('sdd_allow_device_edits', 'I want to be able to edit my blocked sites', [
			'options' => $optionvals,
			'value' => $device->get('sdd_allow_device_edits')
		]);
	}

	$optionvals = Address::get_timezone_drop_array($device->get('sdd_timezone'));
	$formwriter->dropinput('sdd_timezone', 'Time zone for scheduling', [
		'options' => $optionvals,
		'value' => $device->get('sdd_timezone'),
		'disabled' => $held
	]);

	if ($device->key) {
		$can_log = $tier && $tier->getFeature('dns_filtering_scrolldaddy_query_logging', false);
		if ($can_log) {
			$formwriter->dropinput('sdd_log_queries', 'Query Logging', [
				'options' => array('0' => 'Off', '1' => 'On'),
				'value' => $device->get('sdd_log_queries') ? '1' : '0'
			]);
			echo '<p class="dnsf-help-tight">When on, your device\'s DNS queries are logged on the ScrollDaddy server. Logs include the domain name, query type (A/AAAA), result (blocked/allowed), and timestamp. No IP addresses are stored. You can view and clear your logs at any time.</p>';
		} else {
			echo '<p class="dnsf-help"><strong>Query Logging:</strong> Not available on your current plan.</p>';
		}
	}

	$formwriter->submitbutton('btn_submit', 'Submit', ['class' => 'btn btn-primary']);
	$formwriter->end_form();

	echo PublicPage::EndPage();
	$page->public_footer($foptions=array('track'=>TRUE, 'show_survey'=>TRUE));
?>
