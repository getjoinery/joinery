<?php

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getThemeFilePath('device_delete_logic.php', 'logic', 'system', null, 'dns_filtering'));

$page_vars = process_logic(device_delete_logic(array_merge($_GET, $_POST, $params ?? [])));
	$device = $page_vars['device'];
	$held = $page_vars['held'];
	$user = $page_vars['user'];
	$session = SessionControl::get_instance();
	$name = $device->get_readable_name();

	$page = new PublicPage();
	$hoptions = array(
		'is_valid_page' => $is_valid_page,
		'title' => 'Device Add/Edit',
		'breadcrumbs' => array (
			'My Profile' => '/profile',
			'Delete Device' => ''),
	);
	$page->public_header($hoptions,NULL);

	echo PublicPage::BeginPage('Delete Device', $hoptions);

	$formwriter = $page->getFormWriter('delete_form', ['action' => '/profile/dns_filtering/device_delete', 'method' => 'POST']);


	echo $formwriter->begin_form();

		?>
                    <div class="job-content">
                        <div class="job-post_date">
							<h3><?php echo htmlspecialchars($name); ?></h3>
                        </div>
                    </div>
	<?php

	$formwriter->hiddeninput('device_id', '', ['value' => $device->key]);

	if($held){
		echo '<div class="alert alert-warning" role="status">'.htmlspecialchars(DeviceLock::MESSAGE).'</div>';
	}
	else{
		echo '<p>You are about to delete this device. If you want to reactivate you will need to set up a new device.</p>';

		echo $formwriter->checkboxinput('confirm', 'Confirm deletion', ['value' => 1]);

		echo $formwriter->submitbutton('btn_submit', 'Delete', ['class' => 'btn btn-primary']);
	}
	echo $formwriter->end_form();

	echo PublicPage::EndPage();
	$page->public_footer($foptions=array('track'=>TRUE, 'show_survey'=>TRUE));
?>
