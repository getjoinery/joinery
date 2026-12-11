<?php
/** @joinery-admin class=keys */

require_once(PathHelper::getIncludePath('adm/logic/admin_api_keys_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

$page_vars = process_logic(admin_api_keys_logic(array_merge($_GET, $_POST)));

$session = $page_vars['session'];
$api_keys = $page_vars['api_keys'];
$type = $page_vars['type'];
$numrecords = $page_vars['numrecords'];
$numperpage = $page_vars['numperpage'];

$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> 'api_keys',
	'page_title' => 'Add User',
	'readable_title' => 'Add User',
	'breadcrumbs' => array(
		'ApiKeys'=>''
	),
	'session' => $session,
)
);

$headers = array("Name", "Public Key", 'Owner', 'Reach', "Start Time", "Expires Time", "Last Used", 'Status');
$altlinks = array();
$altlinks += array('Add API key'=> '/admin/admin_api_key_edit');
$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
$table_options = array(
	'altlinks' => $altlinks,
	'title' => 'ApiKeys',
	'filteroptions' => array(
		'Machine keys' => ApiKey::TYPE_MACHINE,
		'App session keys' => ApiKey::TYPE_SESSION,
	),
);
$page->tableheader($headers, $table_options, $pager);

foreach ($api_keys as $api_key){
	$owner = new User($api_key->get('apk_usr_user_id'), TRUE);
	$now_utc = gmdate('Y-m-d H:i:s');
	$rowvalues = array();

	array_push($rowvalues,  Markup::format(" <a href='/admin/admin_api_key?apk_api_key_id=%d'>%s</a>", (int)$api_key->key, $api_key->get('apk_name')));

	array_push($rowvalues, $api_key->get('apk_public_key'));
	array_push($rowvalues, $owner->display_name());
	array_push($rowvalues, $api_key->is_scoped() ? 'Limited' : 'Everything');

	array_push($rowvalues, LibraryFunctions::convert_time($api_key->get('apk_start_time'), "UTC", $session->get_timezone(), 'M j, Y'));
	array_push($rowvalues, LibraryFunctions::convert_time($api_key->get('apk_expires_time'), "UTC", $session->get_timezone(), 'M j, Y'));
	array_push($rowvalues, $api_key->get('apk_last_used_time')
		? LibraryFunctions::convert_time($api_key->get('apk_last_used_time'), "UTC", $session->get_timezone(), 'M j, Y g:i A')
		: 'Never');

	if($api_key->get('apk_delete_time')){
		array_push($rowvalues, Markup::of('<b>Deleted</b>'));
	}
	else if(!$api_key->get('apk_is_active')){
		array_push($rowvalues, Markup::of('<b>Inactive</b>'));
	}
	else if($api_key->get('apk_expires_time') && $api_key->get('apk_expires_time') < $now_utc){
		array_push($rowvalues, Markup::of('<b>Expired</b>'));
	}
	else if($api_key->get('apk_start_time') && $api_key->get('apk_start_time') > $now_utc){
		array_push($rowvalues, Markup::of('<b>Scheduled</b>'));
	}
	else{
		array_push($rowvalues, Markup::of('<b>Active</b>'));
	}

	$page->disprow($rowvalues);
}

$page->endtable($pager);
$page->admin_footer();
?>
