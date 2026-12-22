<?php
/** @joinery-admin class=restricted */

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/phone_numbers_class.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$numperpage = 30;
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$sort = LibraryFunctions::fetch_variable('sort', 'create_time', 0, '');
	$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');
	$searchterm = LibraryFunctions::fetch_variable('searchterm', '', 0, '');

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'errors',
		'page_title' => 'Errors',
		'readable_title' => 'Errors',
		'breadcrumbs' => NULL,
		'session' => $session,
	)
	);

	$headers = array("Error");
	$altlinks = array();
	$pager = new Pager(array('numrecords'=>0, 'numperpage'=> $numperpage));
	$table_options = array(
		//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
		'altlinks' => $altlinks,
		'title' => 'Errors',
		//'search_on' => TRUE
	);
	$page->tableheader($headers, $table_options, $pager);

	$error_log = ErrorLogParser::logPath();
	$log_problem = (new ErrorLogParser($error_log))->problem();
	if($log_problem === null){
		$lines = explode("\n", shell_exec("tail -n 500 " . escapeshellarg($error_log)));
		$lines = array_reverse($lines);

		$linenum = 1;
		foreach ($lines as $line) {
			if(trim($line) === '') continue;
			$rowvalues = array();
			if(preg_match('/PHP (?:Fatal|Parse|Recoverable fatal) error:/', $line)){
				array_push($rowvalues, Markup::format('<span style="color: #a80000">%s</span>', $line));
			}
			else{
				array_push($rowvalues, $line);
			}

			$page->disprow($rowvalues);
			$linenum++;
		}
	}
	else{
		echo htmlspecialchars($log_problem);
	}

	$page->endtable($pager);

	$page->admin_footer();
?>

