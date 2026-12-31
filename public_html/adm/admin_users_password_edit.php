<?php
/** @joinery-admin class=restricted */

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$session = SessionControl::get_instance();

	// Validate user ID is provided
	if (empty($_REQUEST['usr_user_id'])) {
		throw new SystemDisplayableError('User ID is required.');
	}

	$user = new User($_REQUEST['usr_user_id'], TRUE);

	// Validate user exists
	if (!$user->key) {
		throw new SystemDisplayableError('User not found.');
	}

	// Only a user above this one's level may change their password (10 excepted).
	$user->assert_can_write($session);

	// An account in the 30 days after a DNS recovery sets nobody else's
	// password: it would sign in as them (DnsRecovery::brakeMessage()).
	$acting = new User($session->get_user_id(), TRUE);
	$brake = (int)$acting->key !== (int)$user->key ? DnsRecovery::brakeMessage($acting) : null;
	if ($brake !== null) {
		throw new SystemDisplayableError($brake);
	}

	// Choosing a password, one's own too, is confirmed with the second factor,
	// as on the account's own page. Asked before the form, so nothing typed is
	// lost. A no-op for an administrator who has none.
	$stepup = $session->require_recent_second_factor('/admin/admin_users_password_edit?usr_user_id=' . (int)$user->key);
	if ($stepup !== null) {
		process_logic($stepup);
	}

	if(LibraryFunctions::isFormSubmission()){

		try {
			$user->set('usr_password', User::GeneratePassword($_POST['usr_password']));
			$user->save();
		} catch (UserException $e) {
			require_once(__DIR__ . '/../includes/Exceptions/ValidationException.php');
			throw new ValidationException($e->getMessage());
		}

	}

	$page = new AdminPage();

	$session = SessionControl::get_instance();

	$page->admin_header(
	array(
		'menu-id'=> 'users-list',
		'page_title' => 'Change Password',
		'readable_title' => 'Change Password',
		'breadcrumbs' => array(
			'Users'=>'/admin/admin_users',
			'User '.$user->display_name() => '/admin/admin_user?usr_user_id='.$user->key,
			'Change Password'=>'',
		),
		'session' => $session,
	)
	);

	$pageoptions['title'] = 'Change Password';
	$page->begin_box($pageoptions);

	$formwriter = $page->getFormWriter('form1');
	$formwriter->begin_form();
	$formwriter->hiddeninput('usr_user_id', '', ['value' => $user->key]);

	echo '<fieldset><h4>Change password for '.htmlspecialchars((string)$user->display_name(), ENT_QUOTES, 'UTF-8').'</h4>';
		echo '<div class="fields full">';

			if($_POST){
				echo 'password updated successfully';
			}
			else {
				$formwriter->textinput('usr_password', 'New Password', [
					'validation' => ['required' => true]
				]);

				$formwriter->submitbutton('submit_button', 'Submit');
			}
		echo '</div>';
	$formwriter->end_form();

	$page->end_box();

	$page->admin_footer();

?>