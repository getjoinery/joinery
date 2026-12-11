<?php
/** @joinery-admin class=personal */
	
	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	$session = SessionControl::get_instance();
	//$session->set_return();

	$numperpage = 30;
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$sort = LibraryFunctions::fetch_variable('sort', 'email_id', 0, '');
	$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');

	$searchterm = LibraryFunctions::fetch_variable('searchterm', '', 0, '');

	$page = new AdminPage();
	$page->admin_header(	
	array(
		'menu-id'=> 'emails-list',
		'page_title' => 'Users',
		'readable_title' => 'Users',
		'breadcrumbs' => array(
			'Emails'=>'', 
		),
		'session' => $session,
	)
	);	
	
	$search_criteria = array();
	$search_criteria['status'] = Email::EMAIL_QUEUED;

	// Only the count of queued emails is wanted here, so no sort and no paging.
	$emails = new MultiEmail(
		$search_criteria,
		NULL,
		NULL,
		NULL);
	$numqueued = $emails->count_all();

	$search_criteria = array();
	//$search_criteria['email_like'] = $searchterm;

	//ONLY SHOW DELETED TO SUPER ADMINS
	if(!Access::permits(Email::access_level('soft_delete'), $session)){
		$search_criteria['deleted'] = false;
	}
	
	$emails = new MultiEmail(
		$search_criteria,
		array($sort=>$sdirection),
		$numperpage,
		$offset);
	$numrecords = $emails->count_all();
	$emails->load();	

	$headers = array('Email', 'Subject', 'Author', 'Status', 'Details');
	$altlinks = array('New Email'=>'/plugins/email_lists/admin/admin_email_edit');
	if($numqueued){
		$altlinks += array('Send Queued Emails'=> array('post' => '/plugins/email_lists/admin/admin_emails_send', 'requires' => 'page:/plugins/email_lists/admin/admin_emails_send', 'hidden' => array(),
			'confirm' => 'Send every queued email now?'));
	}
	if($searchterm){
		$title = 'Emails matching "'.$searchterm.'"';
	}
	else{
		$title = 'Emails';
	}
	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => $title,
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	foreach($emails as $email) {
		$author_user_id = $email->get('eml_usr_user_id');
		if ($author_user_id) {
			$user = new User($author_user_id, TRUE);
			$author_name = $user->display_name();
		} else {
			$author_name = '(System)';
		}

		$rowvalues = array();
		array_push($rowvalues, Markup::format('<a href="/plugins/email_lists/admin/admin_email?eml_email_id=%d">Email %d - %s</a>', $email->key, $email->key, (string)$email->get('eml_subject')));
		array_push($rowvalues, $email->get('eml_subject'));
		array_push($rowvalues, $author_name);
		
		if($email->get('eml_delete_time')) {
			$status = 'Deleted';
		} 
		else{
			$status = $email->get_status_text();
		}
		array_push($rowvalues, $status);
		
		$time= '';
		if($email->get('eml_status') == 10){
			$time = 'Sent: '. LibraryFunctions::convert_time($email->get('eml_sent_time'), "UTC", $session->get_timezone());
		}
		else if($email->get('eml_status') == 5){
			$time = 'Scheduled: '. LibraryFunctions::convert_time($email->get('eml_scheduled_time'), "UTC", $session->get_timezone());	
		}
		array_push($rowvalues, $time);		
	
		$page->disprow($rowvalues);
	}
		
	$page->endtable($pager);		

	$page->admin_footer();

?>
