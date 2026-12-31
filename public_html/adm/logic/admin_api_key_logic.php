<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

function admin_api_key_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->set_return();

	$api_key = new ApiKey($input['apk_api_key_id'] ?? null, TRUE);
	$api_key->assert_found();

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	$action = LibraryFunctions::isFormSubmission() ? (string)($input['action'] ?? '') : '';

	// A sandboxed plugin's credential is made and removed with the plugin.
	$sandbox_plugin = $api_key->sandbox_plugin();
	if ($sandbox_plugin !== null && in_array($action, array('soft_delete', 'undelete', 'permanent_delete', 'regenerate_secret'), true)) {
		return LogicResult::error('This key is the sandboxed plugin ' . $sandbox_plugin . "'s credential: it is made and removed with the plugin, on the Plugins page.");
	}

	// A new secret, or a deleted key brought back, is a key that works after this
	// session has ended: confirmed with the second factor, as making one is.
	// Taking a key away never waits for one.
	// A key of an account entered through Log in as user is not for the visitor.
	if (in_array($action, array('regenerate_secret', 'undelete'), true)) {
		$refusal = ApiKey::visitorRefusal((int)$api_key->get('apk_usr_user_id'));
		if ($refusal !== null) {
			return LogicResult::error($refusal);
		}
		$stepup = $session->require_recent_second_factor('/admin/admin_api_key?apk_api_key_id=' . (int)$api_key->key);
		if ($stepup !== null) {
			return $stepup;
		}
	}

	if($action == 'soft_delete'){
		$api_key->assert_can_write($session);
		$api_key->soft_delete();

		//$returnurl = $session->get_return();
		return LogicResult::redirect("/admin/admin_api_keys");
	}
	if($action == 'undelete'){
		$api_key->assert_can_write($session);
		$api_key->undelete();

		//$returnurl = $session->get_return();
		return LogicResult::redirect("/admin/admin_api_keys");
	}
	if($action == 'permanent_delete'){
		$api_key->assert_can_write($session);
		$api_key->permanent_delete();

		//$returnurl = $session->get_return();
		return LogicResult::redirect("/admin/admin_api_keys");
	}
	if($action == 'regenerate_secret'){
		$api_key->assert_can_write($session);

		// Generate new secret
		$new_secret = 'secret_'.LibraryFunctions::random_string(16);
		$api_key->set('apk_secret_key', ApiKey::GenerateKey($new_secret));
		$api_key->save();

		// Store in session for one-time display
		$_SESSION['new_api_secret'] = $new_secret;
		$_SESSION['new_api_key_id'] = $api_key->key;

		return LogicResult::redirect('/admin/admin_api_key?apk_api_key_id='.$api_key->key);
	}

	$owner = new User($api_key->get('apk_usr_user_id'), TRUE);
	$now_utc = gmdate('Y-m-d H:i:s');

	$page_vars = array(
		'session' => $session,
		'api_key' => $api_key,
		'owner' => $owner,
		'now_utc' => $now_utc,
		'sandbox_plugin' => $sandbox_plugin,
	);

	return LogicResult::render($page_vars);
}
