<?php
function page_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));


	$session = SessionControl::get_instance();
	$page_vars = [];
	$page_vars['session'] = $session;


	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;
	if(!$settings->get_setting('page_contents_active')){
		return LogicResult::error('This feature is turned off');
	}

	$page = null;
	if (!empty($input['slug'])) {
		$page = Page::get_by_link($input['slug']);
	}
	if (!$page || !$page->key) {
		return LogicResult::not_found();
	}
	$page_vars['page'] = $page;

	// A published page, or one this person may read anyway (unpublished or deleted).
	if (!PublicRows::mayView($page, $session)) {
		return LogicResult::not_found();
	}


	return LogicResult::render($page_vars);
}
?>
