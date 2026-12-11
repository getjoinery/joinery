<?php
/** @joinery-admin class=content */

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('plugins/items/data/items_class.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$numperpage = 30;
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$sort = LibraryFunctions::fetch_variable('sort', 'item_id', 0, '');
	$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');
	$searchterm = LibraryFunctions::fetch_variable('searchterm', '', 0, '');

	$search_criteria = array();

	//ONLY SHOW DELETED TO WHO MAY UNDELETE
	if(!Access::permits(Item::access_level('soft_delete'))){
		$search_criteria['deleted'] = false;
	}
	
	$items = new MultiItem(
		$search_criteria,
		array($sort=>$sdirection),
		$numperpage,
		$offset);	
	$numrecords = $items->count_all();	
	$items->load();
	
	$page = new AdminPage();
	$page->admin_header(	
	array(
		'menu-id'=> 'blog-items',
		'breadcrumbs' => array(
			'Items'=>'', 
		),
		'session' => $session,
	)
	);	

	$headers = array("Item",  "Created", "Published", "By", "Item Status");
	$altlinks = array('New Item'=>'/plugins/items/admin/admin_item_edit');
	$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => 'Items',
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	foreach ($items as $item){
		
		$deleted = '';
		if($item->get('itm_delete_time')){
			$deleted = ' DELETED ';
		}
		
		$user = new User($item->get('itm_usr_user_id'), TRUE);
		
		$title = $item->get('itm_name');
		if(!$title){
			$title = 'Untitled';
		}
		
		$rowvalues = array();
		array_push($rowvalues, Markup::format("<a href='/plugins/items/admin/admin_item?itm_item_id=%s'>%s</a>%s", $item->key, $title, $deleted));	
		array_push($rowvalues, $item->get_local('itm_create_time'));
		array_push($rowvalues, $item->get_local('itm_published_time'));
		array_push($rowvalues, Markup::format('%s ', Markup::of(PublicPageBase::admin_user_link($user))));

		if($item->get('itm_delete_time')) {
			$status = 'Deleted';
		} else {
			$status = 'Active';
		}		
		array_push($rowvalues, $status);

		$page->disprow($rowvalues);
	}

	$page->endtable($pager);	
	$page->admin_footer();
?>

