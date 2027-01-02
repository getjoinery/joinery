<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

function admin_user_add_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('includes/Activation.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	$session = SessionControl::get_instance();

	if (LibraryFunctions::isFormSubmission()){

		// Added by staff, so let in: the person may choose a password whether or
		// not the site takes sign-ups.
		$user = User::CreateCompleteNew($input, !empty($input['send_activation_email']), false, false, true);
		SignupFieldRegistry::handle($user, $input, SignupFieldRegistry::CONTEXT_ADMIN_ADD);

		//NOW REDIRECT
		$session = SessionControl::get_instance();
		return LogicResult::redirect("/admin/admin_user?usr_user_id=$user->key");
	}

	return LogicResult::render(array());
}
?>
