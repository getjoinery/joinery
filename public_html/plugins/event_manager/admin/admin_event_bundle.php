<?php
/** @joinery-admin class=content */

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
	require_once(PathHelper::getIncludePath('data/groups_class.php'));
	require_once(PathHelper::getIncludePath('data/group_members_class.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	if(($_POST['action'] ?? null) == 'remove'){
		$groupmember = new GroupMember($_POST['grm_group_member_id'], TRUE);
		$groupmember->assert_found();
		$groupmember->remove();
		header("Location: /plugins/event_manager/admin/admin_event_bundle?grp_group_id=".intval($_REQUEST['grp_group_id']));
		exit();
	}

	$grp_group_id = LibraryFunctions::fetch_variable('grp_group_id', 0, 0, '');
	$group = new Group($grp_group_id, TRUE);
	$group->assert_found();

	$numperpage = 30;
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$sort = LibraryFunctions::fetch_variable('sort', 'group_member_id', 0, '');
	$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');

	//$searchterm = LibraryFunctions::fetch_variable('searchterm', '', 0, '');

	$group_members = new MultiGroupMember(
		array('group_id' => $group->key),  //SEARCH CRITERIA
		array($sort=>$sdirection),  //SORT AND DIRECTION array($usrsort=>$usrsdirection)
		$numperpage,  //NUM PER PAGE
		$offset,  //OFFSET
		'AND'  //AND OR OR
	);
	$numrecords = $group_members->count_all();
	$group_members->load();

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'event-bundles',
		'page_title' => 'Event Bundle',
		'readable_title' => 'Event Bundle',
		'breadcrumbs' => array(
			'Events'=>'/plugins/event_manager/admin/admin_events',
			'Event Bundles'=>'/plugins/event_manager/admin/admin_event_bundles',
			'Events in bundle: '. $group->get('grp_name') => '',
		),
		'session' => $session,
	)
	);

	$headers = array('Event', 'Action');
	$altlinks = array();
	if(!$group->get('grp_delete_time')) {
		$altlinks +=  array('Edit bundle' => '/plugins/event_manager/admin/admin_event_bundle_edit?grp_group_id='.$group->key);
		//echo '<a class="dropdown-item" href="/admin/admin_users_message?evt_event_id='.$event->key.'">Send email to all</a>';
	}
	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => 'Users in '. $group->get('grp_name'),
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	foreach ($group_members as $group_member){
		$event = new Event($group_member->get('grm_foreign_key_id'), TRUE);

		$rowvalues = array();
		array_push($rowvalues, $event->get('evt_name'));

		$delform = Markup::of(AdminPage::action_button('Remove', '/plugins/event_manager/admin/admin_event_bundle', [
			'hidden'  => ['action' => 'remove', 'grm_group_member_id' => $group_member->key, 'grp_group_id' => $group->key],
			'confirm' => 'Remove this event from the bundle?',
			'model'   => $group_member, 'verb' => 'soft_delete',
		]));
		array_push($rowvalues, $delform);

		$page->disprow($rowvalues);
	}
	$page->endtable($pager);

	$page->admin_footer();
?>

