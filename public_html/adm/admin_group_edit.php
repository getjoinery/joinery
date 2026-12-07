<?php
/** @joinery-admin class=content */
	
	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/groups_class.php'));

	$session = SessionControl::get_instance();

	// CRITICAL: Check edit_primary_key_value (form submission) first, fallback to GET
	if (isset($_POST['edit_primary_key_value'])) {
		$group = new Group($_POST['edit_primary_key_value'], TRUE);
		$group->assert_found();
	} elseif (isset($_GET['grp_group_id'])) {
		$group = new Group($_GET['grp_group_id'], TRUE);
		$group->assert_found();
	} else {
		$group = new Group(NULL);
	}

	if($_POST){
		$name = strip_tags($_POST['grp_name']);
		if($group->key){
			// Renaming an existing group, under the rules add_group() holds a new one to.
			if(!$name){
				throw new GroupException('A group cannot be saved without a name.');
			}
			if(strlen($name) > 100){
				throw new GroupException('The group name "'.$name.'" is too long.');
			}
			$same_name = Group::get_by_name($name, $group->get('grp_category'));
			if($same_name && $same_name->key != $group->key){
				throw new GroupException('A group named "'.$name.'" already exists.');
			}
			$group->set('grp_name', $name);
			$group->prepare();
			$group->save();
		}
		else{
			Group::add_group($name, $session->get_user_id(), 'user');
		}

		LibraryFunctions::redirect('/admin/admin_groups');
		return;
	}

	$page = new AdminPage();
	$page->admin_header(	
	array(
		'menu-id'=> 'groups',
		'breadcrumbs' => array(
			'Groups'=>'/admin/admin_groups', 
			($group->key ? 'Edit Group' : 'New Group') => '',
		),
		'session' => $session,
	)
	);	

	$pageoptions['title'] = $group->key ? 'Edit Group' : 'New Group';
	$page->begin_box($pageoptions);

	// Editing an existing group
	$formwriter = $page->getFormWriter('form1', [
		'model' => $group,
		'edit_primary_key_value' => $group->key
	]);

	$formwriter->begin_form();

	$formwriter->textinput('grp_name', 'Group name', [
		'validation' => ['required' => true]
	]);

	$formwriter->submitbutton('btn_submit', 'Submit');
	$formwriter->end_form();

	$page->end_box();
	$page->admin_footer();

?>
