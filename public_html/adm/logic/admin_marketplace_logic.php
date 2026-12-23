<?php
/**
 * admin_marketplace_logic — the marketplace page: catalog, and installs by root request.
 *
 * @version 1.2 - Install is a POST only: a link to this page installs nothing
 * @version 1.1 - Install queues a root request and the page shows its transcript (specs/package_signing.md WP4)
 */
function admin_marketplace_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	$settings = Globalvars::get_instance();
	$session = SessionControl::get_instance();

	$session->set_return();

	// Process the install action before loading display data. It is a button
	// (POST): a link is a GET any other site can make the browser follow.
	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'install') {
		Access::demand(10, $session);   // installs code
		return admin_marketplace_handle_install($input, $session);
	}

	$page_vars = array();
	$page_vars['settings'] = $settings;
	$page_vars['session'] = $session;
	// An install is a root request; the page that queued one watches its
	// transcript here rather than claiming it is done.
	$page_vars['root_request_id'] = RootRequest::status((string)($input['request'] ?? ''))['state'] === 'unknown'
		? '' : (string)$input['request'];
	$page_vars['root_actor_notice'] = AdminPage::root_actor_notice();

	$upgrade_source = MarketplaceClient::source();
	if ($upgrade_source === null) {
		$page_vars['error'] = 'No upgrade source configured. Set the upgrade_source setting in Admin > Settings to use the marketplace.';
		$page_vars['themes'] = array();
		$page_vars['plugins'] = array();
		return LogicResult::render($page_vars);
	}

	$remote_themes = MarketplaceClient::fetch_catalog('themes');
	$remote_plugins = MarketplaceClient::fetch_catalog('plugins');

	$page_vars['themes'] = MarketplaceClient::enrich_with_local_status(
		$remote_themes, MarketplaceClient::local_names('theme'), 'theme');
	$page_vars['plugins'] = MarketplaceClient::enrich_with_local_status(
		$remote_plugins, MarketplaceClient::local_names('plugin'), 'plugin');
	$page_vars['upgrade_source'] = $upgrade_source;
	$page_vars['catalog_error'] = (empty($remote_themes) && empty($remote_plugins));

	return LogicResult::render($page_vars);
}

/**
 * Install action (POST). The install buttons are single-button action forms
 * sharing the marketplace_install FormWriter token the view emits.
 */
function admin_marketplace_handle_install(array $input, $session): LogicResult {
	$formwriter = new FormWriterV2HTML5('marketplace_install');
	if (!$formwriter->validateCSRF($input)) {
		$session->save_message(new DisplayMessage(
			'Invalid or expired request token. Please try again.',
			'Error',
			NULL,
			DisplayMessage::MESSAGE_ERROR
		));
		return LogicResult::redirect('/admin/admin_marketplace');
	}

	$type = ($input['type'] ?? '') === 'plugin' ? 'plugin' : 'theme';

	try {
		// Root fetches, verifies and installs; this page shows the transcript.
		$request_id = MarketplaceClient::install($type, $input['name'] ?? '', (int)$session->get_user_id());
		$session->save_message(new DisplayMessage(
			ucfirst($type) . " '" . htmlspecialchars(basename((string)($input['name'] ?? ''))) . "' is queued for installation. "
			. 'When the request below reads Done, activate it on the ' . ($type === 'plugin' ? 'Plugins' : 'Themes') . ' page.',
			'Queued',
			NULL,
			DisplayMessage::MESSAGE_ANNOUNCEMENT
		));
		return LogicResult::redirect('/admin/admin_marketplace?request=' . urlencode($request_id));
	} catch (Exception $e) {
		$session->save_message(new DisplayMessage(
			'Install failed: ' . htmlspecialchars($e->getMessage()),
			'Install Error',
			NULL,
			DisplayMessage::MESSAGE_ERROR
		));
	}

	return LogicResult::redirect('/admin/admin_marketplace');
}
?>
