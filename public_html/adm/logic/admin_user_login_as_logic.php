<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

function admin_user_login_as_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$session = SessionControl::get_instance();

	// A button (POST): a link is a GET any other site can make the browser
	// follow, which would switch an admin into another account unasked.
	if (!LibraryFunctions::isFormSubmission()) {
		return LogicResult::error('Log in as a user with the Log in as user button on their page.');
	}

	// Validate user ID is a positive integer
	$usr_user_id = (int) LibraryFunctions::fetch_variable_local($input, 'usr_user_id', 0);
	if ($usr_user_id <= 0) {
		return LogicResult::error('Invalid user ID.');
	}

	// Validate target user exists and is not deleted
	if (!User::check_if_exists($usr_user_id)) {
		return LogicResult::error('User not found.');
	}
	$user = new User($usr_user_id, TRUE);
	if ($user->get('usr_delete_time')) {
		return LogicResult::error('Cannot log in as a deleted user.');
	}
	// Refused before the audit row: a machine account has no website session to switch into.
	if ($user->is_machine_account()) {
		return LogicResult::error('A machine account has no website sign-in.');
	}

	// Capture admin ID before switching session, and the person using it, who
	// may already be in another administrator's account.
	$admin_user_id = $session->get_user_id();
	$person_id = $session->get_user_id(TRUE);

	// An account recovered through DNS in the last 30 days acts as nobody
	// else: in another administrator's session none of its 30-day refusals
	// would apply (DnsRecovery::brakeMessage()).
	$brake = DnsRecovery::brakeMessage($admin_user_id ? new User($admin_user_id, TRUE) : null);
	if ($brake !== null) {
		return LogicResult::error($brake);
	}

	// Acting as somebody else is confirmed with the administrator's own second
	// factor. The confirmation comes back to that person's page, where the button
	// is pressed again. A no-op for an administrator who has none.
	$stepup = $session->require_recent_second_factor('/admin/admin_user?usr_user_id=' . $usr_user_id);
	if ($stepup !== null) {
		return $stepup;
	}

	// Audit log
	RequestLogger::log('admin', 'login_as', true, [
		'user_id' => $usr_user_id,
		'note'    => 'Admin #' . $person_id . ' logged in as user #' . $usr_user_id,
	]);

	// Switch session to target user (includes session_regenerate_id)
	$session->store_session_variables($user, true);

	// The person stays on the session: what is recorded from here names them
	// (get_user_id(TRUE)), and a problem report says an administrator is acting.
	$session->set_initial_user_id($person_id);

	return LogicResult::redirect('/');
}
?>
