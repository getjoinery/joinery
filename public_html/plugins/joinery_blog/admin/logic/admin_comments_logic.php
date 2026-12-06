<?php

function admin_comments_logic(array $input): LogicResult {

	$session = SessionControl::get_instance();
	$session->set_return();

	$numperpage = 30;
	$offset = LibraryFunctions::fetch_variable_local($input, 'offset', 0);
	$sort = LibraryFunctions::fetch_variable_local($input, 'sort', 'comment_id');
	$sdirection = LibraryFunctions::fetch_variable_local($input, 'sdirection', 'DESC');

	$search_criteria = array();
	if(!Access::permits(Comment::access_level('soft_delete'), $session)){
		$search_criteria['deleted'] = false;
	}

	$comments = new MultiComment($search_criteria, array($sort=>$sdirection), $numperpage, $offset);
	$numrecords = $comments->count_all();
	$comments->load();

	$page_vars = array();
	$page_vars['session'] = $session;
	$page_vars['comments'] = $comments;
	$page_vars['numrecords'] = $numrecords;
	$page_vars['numperpage'] = $numperpage;

	return LogicResult::render($page_vars);
}
?>
