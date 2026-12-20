<?php
/** @joinery-admin class=content */
	
	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/email_templates_class.php'));

	$session = SessionControl::get_instance();
	//$session->set_return();

	$numperpage = 30;
	// Three tables, each paged on its own: the outer and footer tables' pagers
	// carry their offset under a prefix.
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$outer_offset = LibraryFunctions::fetch_variable('outer_offset', 0, 0, '');
	$footer_offset = LibraryFunctions::fetch_variable('footer_offset', 0, 0, '');
	$sort = LibraryFunctions::fetch_variable('sort', 'email_template_id', 0, '');
	$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');
	$searchterm = LibraryFunctions::fetch_variable('searchterm', '', 0, '');

	$page = new AdminPage();
	$page->admin_header(	
	array(
		'menu-id'=> 'email-templates',
		'page_title' => 'Email Templates',
		'readable_title' => 'Email Templates',
		'breadcrumbs' => array(
			'EmailTemplates'=>'', 
		),
		'session' => $session,
	)
	);	
	
	$search_criteria = array();
	$search_criteria['template_type'] = EmailTemplate::TEMPLATE_TYPE_INNER;

	$email_templates = new MultiEmailTemplate(
		$search_criteria,
		array($sort=>$sdirection),
		$numperpage,
		$offset);
	$numrecords = $email_templates->count_all();
	$email_templates->load();	

	$headers = array('Email Template', 'Subject', 'Type');
	$altlinks = array('New Email Template'=>'/admin/admin_email_template_edit');
	$title = 'Email Content Templates'; 

	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));	
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => $title,
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	foreach($email_templates as $email_template) {
		
		$rowvalues = array();
		array_push($rowvalues, Markup::format('<a href="/admin/admin_email_template?emt_email_template_id=%d">%s</a>', (int)$email_template->key, $email_template->get('emt_name')));
		array_push($rowvalues, $email_template->get('emt_subject'));

		if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_OUTER){
			array_push($rowvalues, 'Outer template');
		}
		else if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_INNER){
			array_push($rowvalues, 'Inner template');
		} 	
		else if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_FOOTER){
			array_push($rowvalues, 'Footer template');
		}

		$page->disprow($rowvalues);
	}
		
	$page->endtable($pager);		

	$search_criteria = array();
	$search_criteria['template_type'] = EmailTemplate::TEMPLATE_TYPE_OUTER;

	$email_templates = new MultiEmailTemplate(
		$search_criteria,
		array($sort=>$sdirection),
		$numperpage,
		$outer_offset);
	$numrecords = $email_templates->count_all();
	$email_templates->load();	

	$headers = array('Email Template', 'Type');
	$altlinks = array('New Email Template'=>'/admin/admin_email_template_edit');
	$title = 'Email Outer Templates';

	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage), 'outer_');	
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => $title,
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	foreach($email_templates as $email_template) {
		
		$rowvalues = array();
		array_push($rowvalues, Markup::format('<a href="/admin/admin_email_template?emt_email_template_id=%d">%s</a>', (int)$email_template->key, $email_template->get('emt_name')));

		if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_OUTER){
			array_push($rowvalues, 'Outer template');
		}
		else if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_INNER){
			array_push($rowvalues, 'Inner template');
		} 	
		else if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_FOOTER){
			array_push($rowvalues, 'Footer template');
		}

		$page->disprow($rowvalues);
	}
		
	$page->endtable($pager);		

	$search_criteria = array();
	$search_criteria['template_type'] = EmailTemplate::TEMPLATE_TYPE_FOOTER;

	$email_templates = new MultiEmailTemplate(
		$search_criteria,
		array($sort=>$sdirection),
		$numperpage,
		$footer_offset);
	$numrecords = $email_templates->count_all();
	$email_templates->load();	

	$headers = array('Email Template', 'Type');
	$altlinks = array('New Email Template'=>'/admin/admin_email_template_edit');
	$title = 'Email Footer Templates';

	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage), 'footer_');	
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => $title,
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	foreach($email_templates as $email_template) {
		
		$rowvalues = array();
		array_push($rowvalues, Markup::format('<a href="/admin/admin_email_template?emt_email_template_id=%d">%s</a>', (int)$email_template->key, $email_template->get('emt_name')));

		if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_OUTER){
			array_push($rowvalues, 'Outer template');
		}
		else if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_INNER){
			array_push($rowvalues, 'Inner template');
		} 	
		else if($email_template->get('emt_type') == EmailTemplate::TEMPLATE_TYPE_FOOTER){
			array_push($rowvalues, 'Footer template');
		}

		$page->disprow($rowvalues);
	}
		
	$page->endtable($pager);		

	$page->admin_footer();

?>
