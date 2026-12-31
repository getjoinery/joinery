<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

function admin_users_edit_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('/includes/Activation.php'));
	require_once(PathHelper::getIncludePath('/data/users_class.php'));

	$settings = Globalvars::get_instance();
	$session = SessionControl::get_instance();

	// Load or create user
	// CRITICAL: Check edit_primary_key_value (form submission) first, fallback to GET
	if (isset($input['edit_primary_key_value'])) {
		// Verify POST user ID matches GET parameter to prevent cross-user form submission
		if (isset($input['usr_user_id']) && (int)$input['edit_primary_key_value'] !== (int)$input['usr_user_id']) {
			return LogicResult::error('User ID mismatch.');
		}
		$user = new User($input['edit_primary_key_value'], TRUE);
		$user->assert_found();
	} elseif (isset($input['usr_user_id'])) {
		$user = new User($input['usr_user_id'], TRUE);
		$user->assert_found();
	} else {
		return LogicResult::error('User ID is required for editing');
	}

	// Only a user above this one's level may change them (10 excepted): the edit
	// page holds their email, allowed IPs and second factor.
	if ($user->key) {
		$user->assert_can_write($session);
	}

	// Process POST actions
	if (LibraryFunctions::isFormSubmission()) {

		// Admin 2FA reset — clears the user's TOTP state so they can re-enroll.
		// Logged via ChangeTracking so the action is auditable.
		if (isset($input['action']) && $input['action'] === 'reset_2fa') {
			// The same guard as every other administrative factor action: a
			// factor on the acting account, a recent step-up, and the days
			// after a DNS account recovery.
			require_once(PathHelper::getIncludePath('adm/logic/admin_user_logic.php'));
			$refused = admin_user_second_factor_gate($session, $user);
			if ($refused) {
				return $refused;
			}
			require_once(PathHelper::getIncludePath('data/change_tracking_class.php'));
			$previous_enabled_time = $user->get('usr_totp_enabled_time');
			$user->disable_totp();
			ChangeTracking::logChange(
				'user', $user->key, $user->key,
				'usr_totp_enabled_time',
				$previous_enabled_time, null,
				'admin_2fa_reset',
				'user', $session->get_user_id(),
				$session->get_user_id()
			);
			return LogicResult::redirect('/admin/admin_users_edit?usr_user_id=' . $user->key);
		}

		// Only what the form posted changes; a field left out keeps its value.
		foreach (array('usr_first_name', 'usr_last_name', 'usr_nickname', 'usr_organization_name') as $field) {
			if (array_key_exists($field, $input)) {
				$user->set($field, trim((string)$input[$field]));
			}
		}
		$user->set('usr_password_recovery_disabled', !empty($input['usr_password_recovery_disabled']));
		if (isset($input['usr_timezone']) && $input['usr_timezone'] !== '') {
			$user->set('usr_timezone', LibraryFunctions::time_zone_name($input['usr_timezone']) ?: $user->get('usr_timezone'));
		}

		// The username: blank removes it (the save refuses an account left with
		// neither a username nor an email).
		if (array_key_exists('usr_username', $input)) {
			$user->set('usr_username', trim((string)$input['usr_username']));
		}

		$new_email = strtolower(trim((string)($input['usr_email_new'] ?? '')));
		$current_email = strtolower((string)$user->get('usr_email'));

		// In the 30 days after a DNS account recovery, no address changes here
		// and no level is granted: not by the recovered account, and not to it
		// or about it by another administrator (DnsRecovery::brakeMessage()).
		$acting = new User($session->get_user_id(), TRUE);
		$acting_brake = DnsRecovery::brakeMessage($acting);
		$email_changes = isset($input['usr_email_new']) && $new_email !== $current_email;
		$level_changes = array_key_exists('usr_permission', $input)
			&& (string)$input['usr_permission'] !== (string)(int)$user->get('usr_permission');
		if ($email_changes || $level_changes) {
			if ($acting_brake !== null) {
				return LogicResult::error($acting_brake);
			}
			// An address is where a password reset goes, and a level is everything
			// that level may do: both confirmed with the second factor, as an
			// address is on the account's own page. A no-op without one.
			$stepup = $session->require_recent_second_factor('/admin/admin_users_edit?usr_user_id=' . (int)$user->key);
			if ($stepup !== null) {
				return $stepup;
			}
			if ($email_changes && (int)$user->key !== (int)$acting->key && DnsRecovery::recentlyRecovered($user)) {
				return LogicResult::error(DnsRecovery::brakeMessageAbout($user));
			}
		}
		if (isset($input['usr_email_new']) && $new_email === '' && $current_email !== '') {
			// A blank email removes it, for an account that signs in by username.
			$user->set('usr_email', NULL);
		}
		else if ($new_email !== '' && $new_email !== $current_email) {

			if (User::GetByEmail($new_email)) {
				return LogicResult::error('An account has already been registered with the email address '. htmlspecialchars($new_email) .'.');
			} else {
				if(!Access::permits(Access::staffLevel(), $session)){
					try {
						Activation::email_change_send($user->key, $new_email);
					} catch (DisplayableUserException $e) {
						return LogicResult::error($e->getMessage() . ' Nothing was saved.');
					}
				}
				else{
					// Nobody proved this address: it is not a confirmed one until
					// its owner confirms it, or an admin marks it verified on
					// purpose. Left confirmed, an address typed here would pass
					// as proved wherever a confirmed address is trusted.
					$user->set('usr_email', $new_email);
					$user->set('usr_is_activated', FALSE);
					$user->set('usr_email_is_verified', FALSE);
				}
			}
		}

		// Only a 10 changes a level here; anyone else asking to is refused, not ignored.
		if (array_key_exists('usr_permission', $input) && (string)$input['usr_permission'] !== (string)(int)$user->get('usr_permission')) {
			Access::demand(10, $session);
		}
		if(Access::permits(10, $session) && array_key_exists('usr_permission', $input)){
			// Only a level permissions.json names (docs/permissions.md); left out, it stays.
			$level = (string)$input['usr_permission'];
			if (!preg_match('/^\d+$/', $level) || !array_key_exists((int)$level, Access::levels())) {
				return LogicResult::error('Permission level ' . htmlspecialchars($level) . ' is not a level this site has.');
			}
			$user->set('usr_permission', (int)$level);
		}

		// Machine account (machine_accounts.md): only a 10 changes it, and
		// never on their own account, which it would sign out for good.
		if (array_key_exists('usr_is_machine', $input)) {
			$machine = !empty($input['usr_is_machine']);
			if ($machine !== $user->is_machine_account()) {
				Access::demand(10, $session);
				if ((int)$user->key === (int)$session->get_user_id()) {
					return LogicResult::error('You cannot make your own account a machine account.');
				}
				$user->set('usr_is_machine', $machine);
			}
		}

		// Handle allowed IPs - convert newline-separated list to JSON array
		if (isset($input['usr_allowed_ips'])) {
			$allowed_ips_input = trim($input['usr_allowed_ips']);
			if (empty($allowed_ips_input)) {
				$user->set('usr_allowed_ips', null);
			} else {
				// Split by newlines, commas, or spaces, then clean up
				$ips = preg_split('/[\r\n,\s]+/', $allowed_ips_input, -1, PREG_SPLIT_NO_EMPTY);
				$ips = array_map('trim', $ips);
				$ips = array_filter($ips); // Remove empty entries
				$ips = array_values($ips); // Re-index array
				// A typo here is a silent lockout at the next sign-in, so a bad
				// entry refuses the whole save and names itself.
				foreach ($ips as $entry) {
					if ($problem = IpAddress::entryProblem($entry)) {
						return LogicResult::error('Allowed Login IPs: ' . $problem . '. Nothing was saved.');
					}
				}
				$user->set('usr_allowed_ips', json_encode($ips));
			}
		}

		try {
			$user->prepare();
			$user->save();
		} catch (DisplayableUserException $e) {
			return LogicResult::error($e->getMessage() . ' Nothing was saved.');
		}

		//NOW REDIRECT
		return LogicResult::redirect("/admin/admin_user?usr_user_id=$user->key");
	}

	// Return page variables for rendering
	return LogicResult::render(array(
		'user' => $user,
		'session' => $session,
		'settings' => $settings,
	));
}

?>
