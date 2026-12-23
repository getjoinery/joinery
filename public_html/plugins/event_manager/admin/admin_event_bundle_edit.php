<?php
/** @joinery-admin class=content */

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/groups_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));

	$session = SessionControl::get_instance();

	// CRITICAL: Check edit_primary_key_value (form submission) first, fallback to GET
	$group = NULL;
	if (isset($_POST['edit_primary_key_value'])) {
		$group = new Group($_POST['edit_primary_key_value'], TRUE);
		$group->assert_found();
	} elseif (isset($_GET['grp_group_id'])) {
		$group = new Group($_GET['grp_group_id'], TRUE);
		$group->assert_found();
	}

	if($_POST){

		// The name first: one that is refused leaves the bundle as it was.
		$name = strip_tags(trim($_POST['grp_name']));
		if ($group){
			$group->rename($name);
			$group->remove_all_members();
		}
		else{
			$group = Group::add_group($name, $session->get_user_id(), 'event');
		}

		foreach ((array)($_POST['event_list'] ?? array()) as $event_id){
			$group->add_member($event_id);
		}

		LibraryFunctions::redirect('/plugins/event_manager/admin/admin_event_bundle?grp_group_id='.$group->key);
		return;
	}

	if(!$group){
		$group = new Group(NULL);
	}

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'event-bundles',
		'breadcrumbs' => array(
			'Events'=>'/plugins/event_manager/admin/admin_events',
			'Event Bundles'=>'/plugins/event_manager/admin/admin_event_bundles',
			'Edit Bundle' => '',
		),
		'session' => $session,
	)
	);

	$pageoptions['title'] = "Edit Bundle";
	$page->begin_box($pageoptions);

	// FormWriter V2 with model and edit_primary_key_value
	$formwriter = $page->getFormWriter('form1', [
		'model' => $group,
		'edit_primary_key_value' => $group->key
	]);

	$formwriter->begin_form();

	$formwriter->textinput('grp_name', 'Bundle name', [
		'validation' => ['required' => true, 'maxlength' => 100]
	]);

	//GET ALL EVENTS
	$searches = array();
	$searches['status_not_cancelled'] = 1;
	$sort = LibraryFunctions::fetch_variable('sort', 'event_id', 0, '');
	$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');
	$events = new MultiEvent(
		$searches,
		array($sort=>$sdirection));
	$events->load();
	$optionvals = $events->get_dropdown_array();

	if ($group->key) {
		//FILL THE CHECKED VALUES
		$checkedvals = array();
		$group_members = $group->get_member_list();
		foreach ($group_members as $group_member){
			$checkedvals[] = $group_member->get('grm_foreign_key_id');
		}
	}
	else{
		$checkedvals = array();
	}

	$formwriter->checkboxList('event_list', 'Events to include in bundle', [
		'options' => $optionvals,
		'checked' => $checkedvals,
		'validation' => ['required' => true]
	]);

	$formwriter->submitbutton('btn_submit', 'Submit');
	$formwriter->end_form();

	$page->admin_footer();

?>
