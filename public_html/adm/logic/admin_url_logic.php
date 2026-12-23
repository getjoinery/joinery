<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/urls_class.php'));

function admin_url_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->set_return();

	$url = new Url($input['url_url_id'] ?? null, TRUE);
	$url->assert_found();

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	$action = LibraryFunctions::isFormSubmission() ? (string)($input['action'] ?? '') : '';
	if($action == 'soft_delete'){
		$url->assert_can_write($session);
		$url->soft_delete();

		//$returnurl = $session->get_return();
		return LogicResult::redirect("/admin/admin_urls");
	}
	if($action == 'undelete'){
		$url->assert_can_write($session);
		$url->undelete();

		//$returnurl = $session->get_return();
		return LogicResult::redirect("/admin/admin_urls");
	}
	if($action == 'permanent_delete'){
		$url->assert_can_write($session);
		$url->permanent_delete();

		//$returnurl = $session->get_return();
		return LogicResult::redirect("/admin/admin_urls");
	}

	$page_vars = array(
		'session' => $session,
		'url' => $url,
	);

	return LogicResult::render($page_vars);
}
