<?php
/**
 * @version 1.6 - an administrator in Log in as user does not choose the person's first password
 * @version 1.5 - an account with a second factor confirms it first, as on every other password form: a session opened by
 *   a key alone chooses no password
 * @version 1.4 - the page says the password was set, not that a code was sent
 * @version 1.3 - the two passwords are compared exactly: two number-like ones ('1e7', '10000000') are not the same
 * @version 1.1 - the terms checkbox appears only for terms the person owes (TermsOwed)
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function password_set_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	// Determine whether the consent checkbox should be shown.
	$page_vars['owed'] = null;
	if ($session->get_user_id()) {
		$account = new User($session->get_user_id(), TRUE);
		$page_vars['owed'] = TermsOwed::owed($account);

		// A session a key alone opened must not choose the password that goes
		// with it. Asked as the page opens too, before anything is typed. A
		// no-op for an account with no second factor.
		if ($account->get('usr_password') === NULL) {
			if (Access::person((int)$account->key) !== (int)$account->key) {
				return LogicResult::error('Only the person whose account this is can choose its first password. You are signed in as them through Log in as user.');
			}
			$stepup = $session->require_recent_second_factor('/password-set');
			if ($stepup !== null) {
				return $stepup;
			}
		}
	}

	if (!empty($_POST)) {

		if(!$session->get_user_id()){
			return LogicResult::error('You must be logged in to set a password.');
		}
		else{
			$user = new User($session->get_user_id(), TRUE);
		}

		if(!$user || $user->get('usr_password') !== NULL){
			return LogicResult::error('Sorry, your password is already set.  If you need to reset it, <a href="/password-reset-1">click here</a> to send a password reset email.');
		}

		if(!isset($input['usr_password']) || !isset($input['usr_password_again'])){
				return LogicResult::error('The following required fields were not set: passwords');
		}

		if ($input['usr_password'] !== $input['usr_password_again']) {
			return LogicResult::error('Your password did not match in both fields.');
		}

		$terms_already_accepted = TermsOwed::owed($user) === null;
		if (!$terms_already_accepted && empty($input['accept_terms'])) {
			return LogicResult::error('Tick the box to agree to the terms before you continue.');
		}

		$user->set('usr_password', User::GeneratePassword($input['usr_password']));
		// The person has just chosen this password themselves: a one-time
		// password's demand for a new one is met.
		$user->set('usr_force_password_change', false);
		if (!$terms_already_accepted) {
			$user->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
		}
		$user->save();

		$_SESSION['terms_accepted'] = true;

		$page_vars['message_type'] = 'success';
		$page_vars['message_title'] = 'Password set';
		$page_vars['message'] = 'Your password has been set. <a href="/login">Click here to log in</a>.';
	}
	return LogicResult::render($page_vars);
}

function password_set_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Set an initial password for an account that has none.',
		'requires_session' => true,
		'mutates'          => true,
		'input'            => [
			'usr_password' => ['type' => 'password', 'required' => true, 'label' => 'Password'],
			'usr_password_again' => ['type' => 'password', 'required' => true, 'label' => 'Confirm password'],
		],
	];
}
?>
