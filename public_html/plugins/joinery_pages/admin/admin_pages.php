<?php
/** @joinery-admin class=content */

	require_once(PathHelper::getIncludePath('/includes/AdminPage.php'));
	require_once(PathHelper::getIncludePath('/includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('/data/users_class.php'));
	require_once(PathHelper::getIncludePath('plugins/joinery_pages/admin/logic/admin_pages_logic.php'));

	$page_vars = process_logic(admin_pages_logic(array_merge($_GET, $_POST)));
	extract($page_vars);

	$paget = new AdminPage();
	$paget->admin_header(
	array(
		'menu-id'=> 'pages',
		'breadcrumbs' => array(
			'Pages'=>'',
		),
		'session' => $session,
	)
	);

	$headers = array("Content", "URL", "Created", "Published", "By", "Status");
	$altlinks = array('New Page'=>'/plugins/joinery_pages/admin/admin_page_edit');
	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => 'Page',
		//'search_on' => TRUE
	);
	$paget->tableheader($headers, $table_options, $pager);

	foreach ($pages as $page){

		$deleted = '';
		if($page->get('pag_delete_time')){
			$deleted = ' DELETED ';
		}

		$title = $page->get('pag_title');
		if(!$title){
			$title = 'Untitled';
		}

		$rowvalues = array();
		array_push($rowvalues, Markup::format("<a href='/plugins/joinery_pages/admin/admin_page?pag_page_id=%d'>%s</a>%s", $page->key, $title, $deleted));
		array_push($rowvalues, $page->get('pag_link') ? (string)$page->get_url() : '—');
		array_push($rowvalues, $page->get_local('pag_create_time'));
		array_push($rowvalues, $page->get_local('pag_published_time'));

		$user_id = $page->get('pag_usr_user_id');
		if ($user_id) {
			$user = new User($user_id, TRUE);
			array_push($rowvalues, Markup::format('%s ', Markup::of(PublicPageBase::admin_user_link($user))));
		} else {
			array_push($rowvalues, '—');
		}

		if($page->get('pag_delete_time')) {
			$status = 'Deleted';
		}
		else {
			if($page->get('pag_published_time')) {
				$status = 'Published';
			}
			else{
				$status = 'Unpublished';
			}
		}
		array_push($rowvalues, $status);

		$paget->disprow($rowvalues);
	}

	$paget->endtable($pager);
	$paget->admin_footer();
?>
