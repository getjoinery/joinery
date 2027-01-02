<?php
// IMPORTANT: Logic files MUST require PathHelper because they are not accessed
// through serve.php's front controller. They are directly included by view files,
// so they don't get automatic PathHelper loading.
require_once(__DIR__ . '/../../includes/PathHelper.php');

/**
 * admin_user_logic — the user detail page.
 *
 * @version 1.12 - a removed passkey names the phones that no longer open Private content
 * @version 1.11 - Let this person sign in (let_in), for an account nobody has signed up with
 * @version 1.10 - a lost passkey that encrypted content still needs is kept, and the password can be let past it for a while
 * @version 1.9 - the tier given to the user by hand goes to the page
 * @version 1.8 - an administrator recovered through DNS in the last 30 days resets no one's factors, and no
 *   administrator resets those of an account in its own 30 days, or deletes it
 * @version 1.7 - each passkey on the Security card says whether it works on this domain
 * @version 1.6 - opened with no usr_user_id, the page loads an empty user without a warning
 * @version 1.5 - Undelete is a POST action here that clears the delete time; soft delete and undelete need 8
 * @version 1.4 - Resend activation email and Activate User are POST actions here (resend_activation, activate),
 *   not links to pages that sent mail or activated on GET
 * @version 1.3 - the Security card carries no mail fact: no mail protection level or
 *   add-on requires a second factor
 * @version 1.2 - the sign-in history reads through MultiLogin; the table is a model
 * @version 1.1 - group membership rows are read once and handed to the view with
 *                each group (specs/post_release_fleet_defects.md B4.2)
 */
function admin_user_logic(array $input): LogicResult {
	// Required includes (PathHelper is now available from the require above)
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/Pager.php'));
	require_once(PathHelper::getIncludePath('includes/Activation.php'));

	// Data class includes
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/phone_numbers_class.php'));
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
	require_once(PathHelper::getIncludePath('data/log_form_errors_class.php'));
	// Orders, subscriptions and event registrations are rendered by plugin-owned
	// panels (AdminUserPanelRegistry) that load their own data — this page needs
	// no store/event class here and renders on a store-less, event-less install.
	require_once(PathHelper::getIncludePath('data/groups_class.php'));
	require_once(PathHelper::getIncludePath('data/group_members_class.php'));
	require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('data/change_tracking_class.php'));

	// Get singletons (NO require needed - these are always pre-loaded)
	$settings = Globalvars::get_instance();
	require_once(PathHelper::getComposerAutoloadPath());

	$session = SessionControl::get_instance();

	// Permission check
	$session->set_return();

	// Initialize page variables
	$page_vars = array();
	$page_vars['settings'] = $settings;
	$page_vars['session'] = $session;

	// Check if "show all" is enabled
	$show_all = isset($input['show_all']) && $input['show_all'] == '1';
	$list_limit = $show_all ? NULL : 10;

	// Get user
	$user = new User($input['usr_user_id'] ?? null, TRUE);
	$user->assert_found();

	// Process actions
	$action = $input['action'] ?? null;

	// Delete and undelete are buttons (POST): a link is a GET any site can make
	// the browser follow.
	if(LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') == 'delete'){
		$user->assert_can_write($session);
		// Not in the 30 days after a DNS account recovery, of the acting
		// account or of this one.
		$refusal = DnsRecovery::deleteRefusal(new User($session->get_user_id(), TRUE), $user);
		if ($refusal !== null) {
			admin_user_say($session, $refusal, FALSE);
			return LogicResult::redirect('/admin/admin_user?usr_user_id=' . $user->key);
		}
		$user->soft_delete();
		return LogicResult::redirect('/admin/admin_users');
	}
	else if(LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') == 'undelete'){
		$user->assert_can_write($session);
		$user->undelete();
		return LogicResult::redirect('/admin/admin_user?usr_user_id='.$user->key);
	}

	// Handle POST actions
	if(LibraryFunctions::isFormSubmission()){

		if($action == 'add_to_group'){
			//ADD THE USER TO A GROUP
			$group = new Group($input['grp_group_id'], TRUE);
			$group->assert_found();
			$groupmember = $group->add_member($user->key);
			return LogicResult::redirect('/admin/admin_user?usr_user_id='.$user->key);
		}
		else if($action == 'remove_from_group'){
			$groupmember = new GroupMember($input['grm_group_member_id'], TRUE);
			$groupmember->assert_found();
			$groupmember->remove();
			return LogicResult::redirect('/admin/admin_user?usr_user_id='.$user->key);
		}
		else if($action == 'activate'){
			// Activating vouches for an address nobody confirmed.
			Access::demand('restricted:write', $session);
			$user->assert_can_write($session);
			$act_code = Activation::getTempCode($user->key, '30 day', Activation::EMAIL_VERIFY, NULL, NULL);
			if (Activation::ActivateUser($act_code, NULL, 'admin', $session->get_user_id())) {
				admin_user_say($session, 'User activated.', true);
			} else {
				admin_user_say($session, 'Unable to activate user.', false);
			}
			return LogicResult::redirect('/admin/admin_user?usr_user_id='.$user->key);
		}
		else if($action == 'resend_activation'){
			// A POST: it sends mail, and a link would send it whenever anything
			// fetched the URL.
			Access::demand('personal:write', $session);
			if (!$user->get('usr_email')) {
				admin_user_say($session, 'This user has no email address to verify.', false);
			} else if ($user->get('usr_email_is_verified')) {
				admin_user_say($session, 'This user is already verified.', false);
			} else {
				Activation::email_activate_send($user);
				admin_user_say($session, 'Activation email sent to ' . $user->get('usr_email') . '.', true);
			}
			return LogicResult::redirect('/admin/admin_user?usr_user_id='.$user->key);
		}

		else if($action == 'let_in'){
			// What adding a person does for a new account (admin_user_add_logic).
			// They choose the password: the link goes to their own address.
			Access::demand('personal:write', $session);
			$user->assert_can_write($session);
			if (!$user->let_in()) {
				admin_user_say($session, 'This person can sign in already.', true);
			} else if (Activation::email_forgotpw_send($user)) {
				admin_user_say($session, 'This person can sign in now. We sent ' . $user->get('usr_email') . ' a link to choose a password. It works for 24 hours; after that they can use Forgot password.', true);
			} else {
				admin_user_say($session, 'This person can sign in now, but the link to choose a password could not be sent. They can use Forgot password on the sign-in page.', false);
			}
			return LogicResult::redirect('/admin/admin_user?usr_user_id='.$user->key);
		}
		else if($action == 'try_address_again'){
			Access::demand('personal:write', $session);
			$address = (string)$user->get('usr_email');
			$still = RefusedAddresses::try_again($address);
			if ($still) {
				admin_user_say($session, implode(' and ', $still) . ' still refuses ' . $address . '. Take it off the list of blocked or suppressed addresses there; until then nothing sent to it arrives.', false);
			} else {
				admin_user_say($session, 'Mail goes to ' . $address . ' again. If it bounces once more, this page will say so.', true);
			}
			return LogicResult::redirect('/admin/admin_user?usr_user_id='.$user->key);
		}

		// ---- Administrative second-factor reset (specs/admin_second_factor_management.md) ----
		// A superadmin's recovery lever for a user who lost a factor. Every one
		// of these is an action_button POST: the sanctioned tokenless
		// single-button form, gated by a fresh step-up rather than a token.
		else if(in_array($input['action'] ?? '', array('admin_remove_passkey', 'admin_disable_totp', 'admin_waive_factor', 'admin_revoke_trusted_devices'), TRUE)){
			$gate = admin_user_second_factor_gate($session, $user);
			if ($gate) {
				return $gate;
			}
			$acting = new User($session->get_user_id(), TRUE);
			$back = '/admin/admin_user?usr_user_id=' . $user->key;

			if($input['action'] == 'admin_remove_passkey'){
				$credential_id = (int)($input['pkc_passkey_credential_id'] ?? 0);

				// The vault's unlocker floor vetoes a revocation that would
				// strand an encrypted vault, and cleans up the dead wrapping
				// afterwards. The floor is absolute even here.
				VaultUnlock::registerRevocationHooks();
				$phones = AppUnlock::phones((int)$user->key);
				try {
					$service = new PasskeyService();
					$service->adminRevoke($credential_id, $user, $acting);
				}
				catch (PasskeyRevocationVetoException $e) {
					error_log('[ADMIN_2FA_RESET] action=admin_remove_passkey admin=' . (int)$acting->key
						. ' target=' . (int)$user->key . ' credential=' . $credential_id . ' result=vetoed');
					admin_user_say($session,
						$e->getMessage() . ' This would permanently strand the user\'s encrypted data. There is no override.'
							. (admin_user_can_waive_factor($user) ? ' If the passkey is lost, use "Let them sign in without it".' : ''),
						FALSE);
					return LogicResult::redirect($back);
				}
				catch (Exception $e) {
					error_log('[ADMIN_2FA_RESET] action=admin_remove_passkey admin=' . (int)$acting->key
						. ' target=' . (int)$user->key . ' credential=' . $credential_id . ' result=error');
					admin_user_say($session, $e->getMessage(), FALSE);
					return LogicResult::redirect($back);
				}

				// A credential event ends every unlock window this user holds
				// anywhere, and every trusted-device grant with it.
				VaultUnlock::lockAll($user->key);
				$user->rotate_second_factor_hmac_key();
				// The phones this passkey had let open Private content stop with it.
				$phones = AppUnlock::phonesGone((int)$user->key, $phones);
				$stopped = $phones ? ' ' . (count($phones) === 1 ? 'This phone' : 'These phones') . ' can no longer open Private content: '
					. implode(', ', $phones) . '. Set ' . (count($phones) === 1 ? 'it' : 'them') . ' up again in the app.' : '';
				admin_user_second_factor_alert($user, 'A site administrator removed a passkey from your account.' . $stopped);
				admin_user_say($session, 'Passkey removed.' . $stopped, TRUE);
				return LogicResult::redirect($back);
			}
			else if($input['action'] == 'admin_disable_totp'){
				if(!$user->has_totp_enabled()){
					admin_user_say($session, 'This user does not have an authenticator app enabled.', FALSE);
					return LogicResult::redirect($back);
				}
				// No confirmation code is asked for - the user lost it, which is
				// the point. The acting admin's step-up stands in its place.
				$user->disable_totp();
				VaultUnlock::lockAll($user->key);
				error_log('[ADMIN_2FA_RESET] action=admin_disable_totp admin=' . (int)$acting->key
					. ' target=' . (int)$user->key . ' credential=- result=done');
				admin_user_second_factor_alert($user, 'A site administrator disabled two-factor authentication on your account.');
				admin_user_say($session, 'Two-factor authentication disabled.', TRUE);
				return LogicResult::redirect($back);
			}
			else if($input['action'] == 'admin_waive_factor'){
				// The vault keeps a lost passkey from being removed; this lets its
				// owner in all the same, held to setting up an authenticator app.
				if(!admin_user_can_waive_factor($user)){
					admin_user_say($session, 'Nothing here needs this: remove the lost passkey or disable the authenticator app instead.', FALSE);
					return LogicResult::redirect($back);
				}
				DnsRecovery::waiveFactor($user);
				$user->rotate_second_factor_hmac_key();
				VaultUnlock::lockAll($user->key);
				error_log('[ADMIN_2FA_RESET] action=admin_waive_factor admin=' . (int)$acting->key
					. ' target=' . (int)$user->key . ' credential=- result=done');
				admin_user_second_factor_alert($user, 'A site administrator let your password sign you in without your passkey for '
					. DnsRecovery::WAIVER_DAYS . ' days.');
				admin_user_say($session, 'For ' . DnsRecovery::WAIVER_DAYS . ' days their password signs them in without a passkey. '
					. 'They are asked to set up an authenticator app first.', TRUE);
				return LogicResult::redirect($back);
			}
			else {
				// admin_revoke_trusted_devices - factors untouched, so no lockAll.
				$user->rotate_second_factor_hmac_key();
				error_log('[ADMIN_2FA_RESET] action=admin_revoke_trusted_devices admin=' . (int)$acting->key
					. ' target=' . (int)$user->key . ' credential=- result=done');
				admin_user_second_factor_alert($user, 'A site administrator signed out your trusted and remembered devices: each will ask for your second factor at its next sign-in.');
				admin_user_say($session, 'Trusted devices signed out.', TRUE);
				return LogicResult::redirect($back);
			}
		}

		// Plugin-contributed panels (orders, subscriptions, events) own their POST
		// actions — dispatch through the registry before falling through.
		require_once(PathHelper::getIncludePath('includes/AdminUserPanelRegistry.php'));
		$panel_result = AdminUserPanelRegistry::handlePost($user, $input);
		if ($panel_result) {
			return $panel_result;
		}
	}

	// Load phone numbers
	$phone_numbers = new MultiPhoneNumber(
		array('user_id'=>$user->key),
		NULL,
		30,
		0);
	$phone_numbers->load();
	$numphonerecords = $phone_numbers->count_all();

	// Load addresses
	$addresses = new MultiAddress(
		array('user_id'=>$user->key),
		NULL,
		30,
		0);
	$numaddressrecords = $addresses->count_all();
	$addresses->load();

	// Sign-in history, newest first: the last ten, or all of it on request.
	$all_logins = new MultiLogin(['user_id' => $user->key]);
	$num_logins = $all_logins->count_all();
	$logins = new MultiLogin(['user_id' => $user->key], ['log_login_time' => 'DESC'], $show_all ? NULL : 10);

	$webDir = $settings->get_setting('webDir');

	// Build altlinks array
	$options = array();
	$options['altlinks'] = array();

	if(!$user->get('usr_delete_time')) {
		if($user->can_write($session)){
			$options['altlinks']['Edit User'] = '/admin/admin_users_edit?usr_user_id='.$user->key;
			if(PluginHelper::isPluginActive('store') && $settings->get_setting('checkout_type')){
				$options['altlinks']['Payment Methods'] = '/plugins/store/admin/admin_user_payment_methods?usr_user_id='.$user->key;
			}
			if($user->get('usr_email') && !$user->get('usr_email_is_verified')){
				$options['altlinks']['Resend activation email'] = array('post' => '/admin/admin_user', 'hidden' => array('action' => 'resend_activation', 'usr_user_id' => $user->key));
			}
			if($user->get('usr_email')){
				$options['altlinks']['Send email to user'] = '/admin/admin_users_message?usr_user_id='.$user->key;
			}

			$options['altlinks']['Change password'] = '/admin/admin_users_password_edit?usr_user_id='.$user->key;
			if($user->can_delete($session)) {
				$options['altlinks']['Soft Delete'] = array('post' => '/admin/admin_user', 'hidden' => array('action' => 'delete', 'usr_user_id' => $user->key));
			}

			if(!$user->get('usr_is_activated')) {
				$options['altlinks']['Activate User'] = array('post' => '/admin/admin_user', 'hidden' => array('action' => 'activate', 'usr_user_id' => $user->key));
			}
			if (Access::permits(10, $session) && !$user->is_machine_account()) {
				$options['altlinks']['Log in as user'] = array('post' => '/admin/admin_user_login_as', 'hidden' => array('usr_user_id' => $user->key));
			}
		}
	}
	else if($user->can_delete($session)){
		$options['altlinks']['Undelete'] = array('post' => '/admin/admin_user', 'hidden' => array('action' => 'undelete', 'usr_user_id' => $user->key));
	}
	if ($user->can_delete($session, true)) {
		$options['altlinks']['Permanent Delete'] = '/admin/admin_users_permanent_delete?usr_user_id='.$user->key;
	}

	// Build show all URL for card footers
	$show_all_url = !$show_all ? '/admin/admin_user?usr_user_id=' . $user->key . '&show_all=1' : null;

	// Build dropdown button from altlinks
	$dropdown_button = '';
	if (!empty($options['altlinks'])) {
		$dropdown_button = '<div class="dropdown">';
		$dropdown_button .= '<button class="btn btn-soft-default btn-sm dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">Actions</button>';
		$dropdown_button .= '<div class="dropdown-menu dropdown-menu-end py-0">';
		foreach ($options['altlinks'] as $label => $entry) {
			$dropdown_button .= AdminPage::renderActionEntry($label, $entry, 'dropdown-item');
		}
		$dropdown_button .= '</div>';
		$dropdown_button .= '</div>';
	}

	// Get tier info
	$user_tier = SubscriptionTier::GetUserTier($user->key);
	$given_tier = SubscriptionTier::GetGivenTier($user->key);

	// Get tier change history
	$tier_changes = new MultiChangeTracking([
		'cht_entity_type' => 'subscription_tier',
		'cht_usr_user_id' => $user->key
	], ['cht_change_time' => 'DESC'], $list_limit);

	// The user's groups, and the membership row behind each one, read ONCE.
	// The view used to re-query membership per group and could disagree with
	// the list it had just been given (a row removed in between), emitting a
	// Remove button with no member id (specs/post_release_fleet_defects.md B4.2).
	$groups = Group::get_groups_for_member($user->key, 'user', false, 'objects');
	$num_groups = count($groups);
	$group_member_ids = Group::get_member_ids_for_member($user->key);

	// Direct messages this member was sent, and ones they sent.
	$num_received_emails = (new MultiDirectMessageRecipient(array('dmr_usr_user_id' => $user->key, 'live_messages' => true)))->count_all();
	$num_sent_emails = (new MultiDirectMessage(array('dmg_usr_user_id_sender' => $user->key, 'deleted' => false)))->count_all();

	// ---- Security posture card (superadmin only) ----
	// specs/admin_second_factor_management.md § step 5. Left unset for anyone
	// below permission 10, and the view renders nothing.
	if (Access::permits(10, $session)) {
		$page_vars['security'] = admin_user_security_facts($user, $session);
	}

	// Prepare all data for view
	$page_vars['user'] = $user;
	$page_vars['never_signed_up'] = $user->key && !$user->get('usr_delete_time') && (string)$user->get('usr_email') !== '' && $user->never_signed_up();
	$page_vars['may_let_in'] = $page_vars['never_signed_up'] && $user->waits_for_sign_ups() && $user->can_write($session);
	$page_vars['show_all'] = $show_all;
	$page_vars['list_limit'] = $list_limit;
	$page_vars['phone_numbers'] = $phone_numbers;
	$page_vars['numphonerecords'] = $numphonerecords;
	$page_vars['addresses'] = $addresses;
	$page_vars['numaddressrecords'] = $numaddressrecords;
	$page_vars['logins'] = $logins;
	$page_vars['num_logins'] = $num_logins;
	$page_vars['dropdown_button'] = $dropdown_button;
	$page_vars['show_all_url'] = $show_all_url;
	$page_vars['user_tier'] = $user_tier;
	$page_vars['given_tier'] = $given_tier;
	$page_vars['tier_changes'] = $tier_changes;
	$page_vars['groups'] = $groups;
	$page_vars['group_member_ids'] = $group_member_ids;
	$page_vars['num_groups'] = $num_groups;
	$page_vars['num_received_emails'] = $num_received_emails;
	$page_vars['num_sent_emails'] = $num_sent_emails;

	// Return data for rendering
	return LogicResult::render($page_vars);
}

/**
 * Everything the Security card renders: the account's enrolled factors and the
 * posture facts that decide how loudly a removal must be confirmed
 * (specs/admin_second_factor_management.md § step 5).
 */
function admin_user_security_facts($user, $session) {
	$facts = array(
		'totp_enabled'          => $user->has_totp_enabled(),
		'totp_enabled_time'     => $user->get_local('usr_totp_enabled_time'),
		'backup_code_count'     => 0,
		'passkeys'              => array(),
		'is_self'               => (int)$session->get_user_id() === (int)$user->key,
		'vault_count'           => 0,
		'unused_recovery_codes' => 0,
		'can_waive_factor'      => admin_user_can_waive_factor($user),
		'waived_until'          => DnsRecovery::factorWaived($user) ? $user->get_local('usr_factor_recovery_until', 'M j, Y') : '',
	);

	$codes = json_decode((string)($user->get('usr_totp_backup_codes') ?? '[]'), true);
	$facts['backup_code_count'] = is_array($codes) ? count($codes) : 0;

	$service = new PasskeyService();
	foreach ($service->listCredentials($user) as $passkey) {
		$facts['passkeys'][] = array(
			'id'               => (int)$passkey->key,
			'label'            => (string)$passkey->get('pkc_label'),
			'created'          => $passkey->get_local('pkc_create_time', 'M j, Y'),
			'last_used'        => $passkey->get_local('pkc_last_used_time', 'M j, Y'),
			'vault_capability' => $passkey->vault_capability(),
			'works_here'       => $passkey->works_here(),
			'address_known'    => $passkey->address_known(),
			'rp_id'            => (string)$passkey->get('pkc_rp_id'),
		);
	}

	// Vault posture: the unused recovery codes over every vault the user holds.
	// One code holds a wrapping on the account vault and one on the root, both
	// carrying its set and index, so the pair counts once.
	try {
		$vaults = new MultiUserEncryptionVault(array('user_id' => (int)$user->key));
		$facts['vault_count'] = $vaults->count();
		$unused = array();
		foreach ($vaults as $vault) {
			$wrappings = new MultiUserEncryptionWrapping(array('vault_id' => (int)$vault->key));
			foreach ($wrappings as $wrapping) {
				if ($wrapping->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_RECOVERY
						&& !$wrapping->get('uew_is_used')) {
					$set = (string)$wrapping->get('uew_code_set');
					$unused[$set === '' ? 'row:' . (int)$wrapping->key : $set . ':' . (int)$wrapping->get('uew_code_index')] = true;
				}
			}
		}
		$facts['unused_recovery_codes'] = count($unused);
	} catch (\Throwable $e) {
		$facts['vault_count'] = 0;
		$facts['unused_recovery_codes'] = 0;
	}

	return $facts;
}

/**
 * Whether the account can be shut out by a lost passkey that nobody may remove:
 * its encrypted content needs the passkey (VaultUnlock::passkeysToKeep()), and
 * there is no authenticator app to sign in with. That account's password may be
 * let past the passkey for a while (DnsRecovery::waiveFactor()).
 */
function admin_user_can_waive_factor($user): bool {
	return $user->key && !$user->has_totp_enabled() && VaultUnlock::passkeysToKeep((int)$user->key) !== array();
}

/**
 * The shared guard on every administrative second-factor action
 * (specs/admin_second_factor_management.md § step 4). Returns a LogicResult to
 * bubble up when the action must not proceed, or NULL to continue.
 *
 * The own-factor refusal is not redundant with the step-up:
 * require_recent_second_factor() is a deliberate no-op for an account with no
 * second factor, so without it an admin who enrolled nothing could strip
 * everyone else's factors with a stolen session cookie alone.
 */
function admin_user_second_factor_gate($session, $user) {
	Access::demand('keys:write', $session);

	$back = '/admin/admin_user?usr_user_id=' . $user->key;

	$acting = new User($session->get_user_id(), TRUE);
	if (!$session->user_has_second_factor($acting)) {
		admin_user_say($session,
			'Enroll a second factor on your own account before resetting anyone else\'s.', FALSE);
		return LogicResult::redirect($back);
	}

	$stepup = $session->require_recent_second_factor($back);
	if ($stepup) {
		return $stepup;
	}

	// An administrator whose own account was recovered through DNS in the
	// last 30 days removes no one's factors until a passkey from before the
	// recovery confirms (DnsRecovery::brakeMessage()).
	$brake = DnsRecovery::brakeMessage($acting);
	if ($brake !== null) {
		admin_user_say($session, $brake, FALSE);
		return LogicResult::redirect($back);
	}
	// Nor does any administrator remove the factors of an account that was
	// itself recovered in the last 30 days: whoever recovered it could
	// otherwise have a second administrator account do it for them.
	if ((int)$user->key !== (int)$acting->key && DnsRecovery::recentlyRecovered($user)) {
		admin_user_say($session, DnsRecovery::brakeMessageAbout($user), FALSE);
		return LogicResult::redirect($back);
	}

	if ($user->get('usr_delete_time')) {
		admin_user_say($session,
			'This user is deleted. Undelete the account before changing its sign-in factors.', FALSE);
		return LogicResult::redirect($back);
	}

	return NULL;
}

/** Save a success/error message scoped to the admin user page. */
function admin_user_say($session, $message, $ok) {
	$session->save_message(new DisplayMessage(
		$message,
		$ok ? 'Success' : 'Error',
		'/\/admin\/admin_user/',
		$ok ? DisplayMessage::MESSAGE_ANNOUNCEMENT : DisplayMessage::MESSAGE_ERROR,
		DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
	));
}

/**
 * Tell the account holder what was done to their sign-in factors. Sent
 * unconditionally and best-effort: in the compromised-admin scenario this
 * email is the victim's only signal, so a delivery failure is logged and never
 * blocks the action.
 */
function admin_user_second_factor_alert($user, $what_happened) {
	try {
		$to = trim((string)$user->get('usr_email'));
		if ($to === '') {
			return;
		}
		$settings = Globalvars::get_instance();
		// Plain text: a phone's own name may stand in it.
		EmailSender::sendText(
			$to,
			trim((string)$settings->get_setting('site_name') . ' security alert'),
			$what_happened . ' If you did not request this, contact us and change your password immediately.'
		);
	}
	catch (\Throwable $e) {
		error_log('admin_user_second_factor_alert: alert email failed for user ' . $user->key . ': ' . $e->getMessage());
	}
}
?>
