<?php
function location_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('plugins/event_manager/data/locations_class.php'));

	$session = SessionControl::get_instance();
	$page_vars = [];
	$page_vars['session'] = $session;


	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	$location = null;
	if (!empty($input['slug'])) {
		$location = Location::get_by_link($input['slug']);
	}
	if (!$location || !$location->key) {
		require_once(LibraryFunctions::display_404_page());
	}
	$page_vars['location'] = $location;

	// A published location, or one this person may read anyway (unpublished or deleted).
	if (!PublicRows::mayView($location, $session)) {
		require_once(LibraryFunctions::display_404_page());
	}
	
	
	return LogicResult::render($page_vars);
}
?>
