<?php
/** @joinery-admin class=config */

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('data/urls_class.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$numperpage = 30;
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$sort = LibraryFunctions::fetch_variable('sort', 'url_url_id', 0, '');
	$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');

	$search_criteria = array();
	//$search_criteria['source'] = $url_source;

	//SHOW DELETED ONLY TO THOSE WHO MAY UNDELETE
	if(!Access::permits(Url::access_level('soft_delete'), $session)){
		$search_criteria['deleted'] = false;
	}

	$urls = new MultiUrl(
		$search_criteria,
		array($sort=>$sdirection),
		$numperpage,
		$offset);
	$numrecords = $urls->count_all();
	$urls->load();

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'urls',
		'page_title' => 'Urls',
		'readable_title' => 'Urls',
		'breadcrumbs' => array(
			'Urls'=>'',
		),
		'session' => $session,
	)
	);

	$headers = array("Url",  "Redirect", "Type");
	$altlinks = array('Add Url'=>'/admin/admin_url_edit');

	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => 'Urls',
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	foreach ($urls as $url){

		$deleted = '';
		if($url->get('url_delete_time')){
			$deleted = 'DELETED';
		}

		$rowvalues = array();
		array_push($rowvalues, Markup::format("<a href='/admin/admin_url?url_url_id=%d'>%s</a>%s", $url->key, $url->get('url_incoming'), $deleted));
		if($url->get('url_redirect_url')){
			array_push($rowvalues, $url->get('url_redirect_url'));
		}
		else{
			array_push($rowvalues, $url->get('url_redirect_file'));
		}

		if($url->get('url_type') == 301){
			array_push($rowvalues, 'Permanent');
		}
		else if($url->get('url_type') == 302){
			array_push($rowvalues, 'Temporary');
		}

		$page->disprow($rowvalues);
	}

	$page->endtable($pager);
	$page->admin_footer();
?>

