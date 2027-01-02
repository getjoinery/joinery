<?php
/** @joinery-admin class=personal */
// @version 1.8 - an account nobody has signed up with says so, and a button lets its person sign in
// @version 1.7 - a passkey that may not work at this site's address says so
// @version 1.6 - a lost passkey that encrypted content needs: a button lets the password past it for a while
// @version 1.5 - the Subscription Tier card says when a tier was given by hand
// @version 1.4 - a passkey made for another domain says so on the Security card
// @version 1.3 - the last-factor removal warning names the cost as password-only sign-in, not a weaker vault
// @version 1.2 - the Security card's notes follow the vault alone: no mail protection level or add-on requires a second factor
// @version 1.1 - a Remove button only for a group with a membership row, read once by the logic (specs/post_release_fleet_defects.md B4.2)
// NO need to require PathHelper - admin pages are accessed through serve.php
// PathHelper, Globalvars, SessionControl, DbConnector, ThemeHelper, PluginHelper are ALWAYS available

// Include the logic file
require_once(PathHelper::getIncludePath('adm/logic/admin_user_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/Pager.php'));

// Process the logic and get page variables
$page_vars = process_logic(admin_user_logic(array_merge($_GET, $_POST)));

// Extract commonly used variables for convenience
$session = $page_vars['session'];
$settings = $page_vars['settings'];
$user = $page_vars['user'];
$show_all = $page_vars['show_all'];
$list_limit = $page_vars['list_limit'];
$phone_numbers = $page_vars['phone_numbers'];
$numphonerecords = $page_vars['numphonerecords'];
$addresses = $page_vars['addresses'];
$numaddressrecords = $page_vars['numaddressrecords'];
$logins = $page_vars['logins'];
$num_logins = $page_vars['num_logins'];
$dropdown_button = $page_vars['dropdown_button'];
$show_all_url = $page_vars['show_all_url'];
$user_tier = $page_vars['user_tier'];
$given_tier = $page_vars['given_tier'];
$tier_changes = $page_vars['tier_changes'];
$groups = $page_vars['groups'];
$group_member_ids = $page_vars['group_member_ids'] ?? array();
$num_groups = $page_vars['num_groups'];
$num_received_emails = $page_vars['num_received_emails'];
$num_sent_emails = $page_vars['num_sent_emails'];
$security = isset($page_vars['security']) ? $page_vars['security'] : null;

// Orders, subscriptions and event registrations are rendered by plugin-owned
// panels (AdminUserPanelRegistry) further down.
require_once(PathHelper::getIncludePath('includes/AdminUserPanelRegistry.php'));

// Create Pager objects for record count display
$groups_pager = new Pager(array('numrecords' => $num_groups, 'numperpage' => $list_limit ?: $num_groups));
$received_emails_pager = new Pager(array('numrecords' => $num_received_emails, 'numperpage' => $list_limit ?: $num_received_emails));
$sent_emails_pager = new Pager(array('numrecords' => $num_sent_emails, 'numperpage' => $list_limit ?: $num_sent_emails));
$logins_pager = new Pager(array('numrecords' => $num_logins, 'numperpage' => $list_limit ?: $num_logins));

// AdminPage setup (display only)
$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> 'users-list',
	'page_title' => 'User',
	'readable_title' => $user->display_name(),
	'breadcrumbs' => array(
		'Users'=>'/admin/admin_users',
		$user->display_name() => '',
	),
	'session' => $session,
	'no_page_card' => true,
	'header_action' => $dropdown_button,
)
);
?>

<!-- Two Column Layout -->
<div class="row g-3 mb-3">
	<!-- LEFT COLUMN: Account Information -->
	<div class="col-xxl-6">
		<div class="card">
			<div class="card-header bg-body-tertiary">
				<h6 class="mb-0"><span class="fas fa-user me-2"></span>Account Information</h6>
			</div>
			<div class="card-body">
				<table class="table table-borderless fw-medium mb-0">
					<tbody>
						<tr>
							<td class="p-1" style="width: 35%;">Email:</td>
							<td class="p-1">
								<?php if(!$user->get('usr_email')): ?>
									<span class="text-600">None: signs in with a username</span>
								<?php else: ?>
								<a class="text-600 text-decoration-none" href="mailto:<?php echo htmlspecialchars($user->get('usr_email')); ?>">
									<?php echo htmlspecialchars($user->get('usr_email')); ?>
								</a>
								<?php endif; ?>
								<?php if(!$user->get('usr_email')): ?>
								<?php elseif($user->get('usr_email_is_verified')): ?>
									<span class="badge rounded-pill badge-subtle-success ms-2">
										<span>Verified</span><span class="fas fa-check ms-1" data-fa-transform="shrink-4"></span>
									</span>
								<?php else: ?>
									<span class="badge rounded-pill badge-subtle-warning ms-2">
										<span>Unverified</span><span class="fas fa-exclamation-triangle ms-1" data-fa-transform="shrink-4"></span>
									</span>
								<?php endif; ?>
							</td>
						</tr>
						<?php if($refused = RefusedAddress::of($user->get('usr_email'))): ?>
						<tr>
							<td class="p-1" style="width: 35%;">Mail delivery:</td>
							<td class="p-1">
								Not delivered since <?php echo htmlspecialchars($refused->get_local('rfa_refused_time', 'M j, Y') . ': ' . $refused->what_happened()
									. ($refused->get('rfa_detail') ? ' (' . $refused->get('rfa_detail') . ')' : '')); ?>
								<?php echo AdminPage::action_button('Try again', '/admin/admin_user', [
									'hidden' => ['action' => 'try_address_again', 'usr_user_id' => $user->key],
									'model'  => $user,
									'verb'   => 'write',
								]); ?>
							</td>
						</tr>
						<?php endif; ?>
						<?php if($user->get('usr_username')): ?>
						<tr>
							<td class="p-1" style="width: 35%;">Username:</td>
							<td class="p-1 text-600"><?php echo htmlspecialchars($user->get('usr_username')); ?></td>
						</tr>
						<?php endif; ?>
						<tr>
							<td class="p-1" style="width: 35%;">Signed Up:</td>
							<td class="p-1 text-600"><?php echo $user->get_local('usr_signup_date', 'M j, Y'); ?></td>
						</tr>
						<?php if($user->get('usr_delete_time')): ?>
						<tr>
							<td class="p-1" style="width: 35%;">Status:</td>
							<td class="p-1">
								<span class="badge badge-danger">Deleted at <?php echo $user->get_local('usr_delete_time'); ?></span>
							</td>
						</tr>
						<?php endif; ?>
						<?php if($user->get('usr_is_disabled')): ?>
						<tr>
							<td class="p-1" style="width: 35%;">Status:</td>
							<td class="p-1"><span class="badge badge-warning">Disabled</span></td>
						</tr>
						<?php endif; ?>
						<?php if($page_vars['never_signed_up']): ?>
						<tr>
							<td class="p-1" style="width: 35%;">Status:</td>
							<td class="p-1">
								<span class="badge badge-info">Has not signed up</span>
								No password yet.
								<?php if($user->waits_for_sign_ups()): ?>
									Can't sign in while this site takes no sign-ups.
								<?php else: ?>
									Can sign in after choosing one.
								<?php endif; ?>
								<?php if($page_vars['may_let_in']): ?>
									<?php echo AdminPage::action_button('Let this person sign in', '/admin/admin_user', array(
										'hidden'  => array('action' => 'let_in', 'usr_user_id' => $user->key),
										'confirm' => 'Let this person sign in? We send them a link to choose a password.',
									)); ?>
								<?php endif; ?>
							</td>
						</tr>
						<?php endif; ?>
						<?php if($user->is_machine_account()): ?>
						<tr>
							<td class="p-1" style="width: 35%;">Account type:</td>
							<td class="p-1"><span class="badge badge-info">Machine account</span> signs in only with its machine API keys</td>
						</tr>
						<?php endif; ?>
						<tr>
							<td class="p-1" style="width: 35%;">Phone:</td>
							<td class="p-1 text-600">
								<?php if($numphonerecords): ?>
									<?php foreach($phone_numbers as $phone_number): ?>
										<a href="tel:<?php echo htmlspecialchars($phone_number->get_phone_string()); ?>" class="text-600 text-decoration-none">
											<?php echo htmlspecialchars($phone_number->get_phone_string()); ?>
										</a>
										<a href="/admin/admin_phone_edit?phn_phone_number_id=<?php echo $phone_number->key; ?>&usr_user_id=<?php echo $user->key; ?>" class="fs-11 ms-2">[edit]</a>
										<br>
									<?php endforeach; ?>
								<?php else: ?>
									<a href="/admin/admin_phone_edit?usr_user_id=<?php echo $user->key; ?>" class="fs-11">[Add Phone Number]</a>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<td class="p-1" style="width: 35%;">Address:</td>
							<td class="p-1 text-600">
								<?php if($numaddressrecords): ?>
									<?php foreach($addresses as $address): ?>
										<?php echo htmlspecialchars($address->get_address_string(' ')); ?>
										<a href="/admin/admin_address_edit?usa_address_id=<?php echo $address->key; ?>" class="fs-11 ms-2">[edit]</a>
										<br>
									<?php endforeach; ?>
								<?php else: ?>
									<a href="/admin/admin_address_edit?usr_user_id=<?php echo $user->key; ?>" class="fs-11">[Add Address]</a>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<td class="p-1" style="width: 35%;">Timezone:</td>
							<td class="p-1 text-600">
								<?php echo htmlspecialchars($user->get('usr_timezone')); ?>
								<a href="/admin/admin_users_edit?usr_user_id=<?php echo $user->key; ?>" class="fs-11 ms-2">[edit]</a>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</div>

		<!-- Groups Card -->
		<div class="card mt-3">
			<div class="card-header bg-body-tertiary">
				<h6 class="mb-0"><span class="fas fa-users me-2"></span>Groups</h6>
			</div>
			<div class="card-body p-0">
				<div class="table-responsive">
					<table class="table mb-0">
						<thead>
							<tr>
								<th>Group</th>
								<th class="text-end">Action</th>
							</tr>
						</thead>
						<tbody>
							<?php
							require_once(PathHelper::getIncludePath('data/groups_class.php'));
							require_once(PathHelper::getIncludePath('data/group_members_class.php'));
							foreach($groups as $group): ?>
								<?php $groupmember_id = $group_member_ids[(int)$group->key] ?? 0; ?>
								<tr>
									<td><?php echo htmlspecialchars($group->get('grp_name')); ?></td>
									<td class="text-end">
										<?php if ($groupmember_id > 0): ?>
										<?php echo AdminPage::action_button('Remove', '/admin/admin_user', [
											'hidden'  => ['action' => 'remove_from_group', 'grm_group_member_id' => $groupmember_id, 'usr_user_id' => $user->key],
											'confirm' => 'Remove user from this group?',
											'model'   => new GroupMember($groupmember_id, TRUE), 'verb' => 'soft_delete',
										]); ?>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							<tr>
								<td colspan="2" class="pt-3">
									<?php
										$formwriter = $page->getFormWriter('form5', [
											'deferred_output' => true,
											'action' => '/admin/admin_user',
										]);
										$formwriter->begin_form();

										$group_drops = new MultiGroup(
											array('category'=>'user'),
											NULL,
											NULL,
											NULL);
										$group_drops->load();

										foreach($groups as $group) {
											if($group_drops->contains_key($group->key)){
												$group_drops->remove_by_key($group->key);
											}
										}

										$optionvals = $group_drops->get_dropdown_array();
										$formwriter->hiddeninput('action', '', ['value' => 'add_to_group']);
										$formwriter->hiddeninput('usr_user_id', '', ['value' => $user->key]);
										$formwriter->dropinput('grp_group_id', 'Add to group', [
											'options' => $optionvals,
											'validation' => ['required' => true]
										]);
										$formwriter->submitbutton('submit_button', 'Add');
										$formwriter->end_form();
										echo $formwriter->getFieldsHTML();
									?>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
				<?php echo $groups_pager->record_count_info(count($groups), array('show_all_url' => $show_all_url)); ?>
			</div>
		</div>

		<!-- Security Card (superadmin only) -->
		<?php if($security !== null): ?>
		<?php
			$live_passkeys = count($security['passkeys']);
			// A removal that would leave a vault holder with no possession
			// factor at all is confirmed by typed phrase, not by an OK button.
			$last_factor_passkey = $security['vault_count'] > 0 && !$security['totp_enabled'] && $live_passkeys === 1;
			$last_factor_totp    = $security['vault_count'] > 0 && $live_passkeys === 0;
			$zero_factor_message = 'This user holds an encrypted vault and will sign in with a password alone until they '
				. 'enroll a new factor. They will be required to enroll one at their next sign-in.';
		?>
		<div class="card mt-3">
			<div class="card-header bg-body-tertiary">
				<h6 class="mb-0"><span class="fas fa-shield-alt me-2"></span>Sign-in Security</h6>
			</div>
			<div class="card-body">
				<div class="fs-10 text-600 mb-3">
					<?php if($security['vault_count'] > 0): ?>
						<p class="mb-1">This user has an encrypted vault; <?php echo (int)$security['unused_recovery_codes']; ?> unused recovery code<?php echo $security['unused_recovery_codes'] == 1 ? '' : 's'; ?> remain<?php echo $security['unused_recovery_codes'] == 1 ? 's' : ''; ?>. Removing the last unlocker is refused outright - that would destroy their encrypted data.</p>
					<?php endif; ?>
					<?php if($security['vault_count'] == 0): ?>
						<p class="mb-1">No feature on this account requires a second factor.</p>
					<?php endif; ?>
				</div>

				<div class="table-responsive">
					<table class="table mb-0">
						<tbody>
							<tr>
								<td>
									<strong>Authenticator app</strong>
									<div class="fs-10 text-600">
										<?php if($security['totp_enabled']): ?>
											Enabled <?php echo $security['totp_enabled_time'] ? htmlspecialchars($security['totp_enabled_time']) : ''; ?>
											&middot; <?php echo (int)$security['backup_code_count']; ?> backup code<?php echo $security['backup_code_count'] == 1 ? '' : 's'; ?>
										<?php else: ?>
											Not enabled
										<?php endif; ?>
									</div>
								</td>
								<td class="text-end">
									<?php if($security['totp_enabled']): ?>
										<?php echo AdminPage::action_button('Disable', '/admin/admin_user', array_merge(
											array(
												'hidden'  => array('action' => 'admin_disable_totp', 'usr_user_id' => $user->key),
												'confirm' => $last_factor_totp ? $zero_factor_message : 'Disable this user\'s authenticator app? Their trusted devices are signed out too.',
											),
											$last_factor_totp ? array('confirm_typed' => 'RESET') : array()
										)); ?>
									<?php endif; ?>
								</td>
							</tr>
							<?php foreach($security['passkeys'] as $passkey): ?>
							<tr>
								<td>
									<strong><?php echo htmlspecialchars($passkey['label'] !== '' ? $passkey['label'] : 'Unnamed passkey'); ?></strong>
									<?php if (!$passkey['works_here']): ?>
									<span class="badge badge-danger">Doesn&rsquo;t work here</span>
									<?php elseif (!$passkey['address_known']): ?>
									<span class="badge badge-warning">May not work here</span>
									<?php endif; ?>
									<div class="fs-10 text-600">
										Added <?php echo htmlspecialchars($passkey['created'] ?: 'unknown'); ?>
										&middot; Last used <?php echo htmlspecialchars($passkey['last_used'] ?: 'never'); ?>
										&middot; Vault: <?php echo htmlspecialchars($passkey['vault_capability']); ?>
									</div>
									<?php if (!$passkey['works_here']): ?>
									<div class="fs-10 text-600">Made for <?php echo htmlspecialchars($passkey['rp_id']); ?>, which this site no longer uses. It is not counted.</div>
									<?php elseif (!$passkey['address_known']): ?>
									<div class="fs-10 text-600">It could be from an earlier address of this site: it has not been used since addresses were recorded.</div>
									<?php endif; ?>
								</td>
								<td class="text-end">
									<?php echo AdminPage::action_button('Remove', '/admin/admin_user', array_merge(
										array(
											'hidden'  => array(
												'action' => 'admin_remove_passkey',
												'pkc_passkey_credential_id' => $passkey['id'],
												'usr_user_id' => $user->key,
											),
											'confirm' => $last_factor_passkey ? $zero_factor_message : 'Remove this passkey from the user\'s account?',
										),
										$last_factor_passkey ? array('confirm_typed' => 'RESET') : array()
									)); ?>
								</td>
							</tr>
							<?php endforeach; ?>
							<?php if($security['waived_until'] !== ''): ?>
							<tr>
								<td colspan="2"><strong>Signs in without a second factor</strong><div class="fs-10 text-600">Until <?php echo htmlspecialchars($security['waived_until']); ?> the password is enough, and an authenticator app has to be set up first.</div></td>
							</tr>
							<?php elseif($security['can_waive_factor'] && !$security['is_self']): ?>
							<tr>
								<td>
									<strong>Lost passkey</strong>
									<div class="fs-10 text-600">Fewer than 3 recovery codes are left, so a passkey that opens their encrypted vault cannot be removed. This keeps it, and lets their password sign in without it for <?php echo DnsRecovery::WAIVER_DAYS; ?> days to set up an authenticator app.</div>
								</td>
								<td class="text-end">
									<?php echo AdminPage::action_button('Let them sign in without it', '/admin/admin_user', array(
										'hidden'  => array('action' => 'admin_waive_factor', 'usr_user_id' => $user->key),
										'confirm' => 'For ' . DnsRecovery::WAIVER_DAYS . ' days this account signs in with its password alone, until its owner sets up an authenticator app. Make sure you know who asked.',
										'confirm_typed' => 'RESET',
										'class'   => 'btn btn-soft-default btn-sm btn-wrap',
									)); ?>
								</td>
							</tr>
							<?php endif; ?>
							<?php if($live_passkeys === 0): ?>
							<tr>
								<td colspan="2"><strong>Passkeys</strong><div class="fs-10 text-600">None enrolled</div></td>
							</tr>
							<?php endif; ?>
							<tr>
								<td>
									<strong>Trusted devices</strong>
									<div class="fs-10 text-600">Browsers allowed to skip the second factor at sign-in.</div>
								</td>
								<td class="text-end">
									<?php echo AdminPage::action_button('Sign out trusted and remembered devices', '/admin/admin_user', array(
										'hidden'  => array('action' => 'admin_revoke_trusted_devices', 'usr_user_id' => $user->key),
										'confirm' => 'Sign out every trusted device on this account? Their enrolled factors are untouched.',
										'class'   => 'btn btn-soft-default btn-sm btn-wrap',
									)); ?>
								</td>
							</tr>
						</tbody>
					</table>
				</div>

				<?php if($security['is_self']): ?>
					<div class="fs-10 mt-3">
						<a href="/profile/security">Add a passkey or set up an authenticator app on your own account.</a>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>
	</div>

	<!-- RIGHT COLUMN: Subscription Status -->
	<div class="col-xxl-6">
		<!-- Subscription Tier Card -->
		<div class="card">
			<div class="card-header bg-body-tertiary">
				<h6 class="mb-0"><span class="fas fa-star me-2"></span>Subscription Tier</h6>
			</div>
			<div class="card-body">
				<table class="table table-borderless fw-medium mb-0">
					<tbody>
						<tr>
							<td class="p-1" style="width: 35%;">Current Tier:</td>
							<td class="p-1">
								<?php if($user_tier): ?>
									<strong><?php echo htmlspecialchars($user_tier->get('sbt_display_name')); ?></strong>
									(Level <?php echo $user_tier->get('sbt_tier_level'); ?>)<?php
									if ($given_tier) {
										echo (int)$given_tier->key === (int)$user_tier->key ? ', given by hand'
											: ', and ' . htmlspecialchars($given_tier->get('sbt_display_name')) . ' given by hand';
									}
									?>
								<?php else: ?>
									<strong>Free</strong> (No active tier)
								<?php endif; ?>
								<a href="/admin/admin_tier_edit?user_id=<?php echo $user->key; ?>" class="fs-11 ms-2">[change]</a>
							</td>
						</tr>
					</tbody>
				</table>

				<?php if($tier_changes->count_all() > 0): ?>
					<?php $tier_changes->load(); ?>
					<div class="border-top mt-3 pt-3">
						<h6 class="fs-10 mb-2">Tier Change History:</h6>
						<div class="fs-10 text-600">
							<?php
							require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
							foreach($tier_changes as $change): ?>
								<?php
									$change_time = $change->get_local('cht_change_time');
									$old_value = $change->get('cht_old_value') ? 'Level ' . htmlspecialchars((string)$change->get('cht_old_value'), ENT_QUOTES, 'UTF-8') : 'Free';
									$new_value = $change->get('cht_new_value') ? 'Level ' . htmlspecialchars((string)$change->get('cht_new_value'), ENT_QUOTES, 'UTF-8') : 'Free';
									$reason = $change->get('cht_change_reason');

									if ($change->get('cht_entity_id')) {
										try {
											$tier = new SubscriptionTier($change->get('cht_entity_id'), TRUE);
											$new_value = htmlspecialchars($tier->get('sbt_display_name')) . ' (' . $new_value . ')';
										} catch (Exception $e) { /* Tier may have been deleted */ }
									}
								?>
								<div class="mb-1">
									• <?php echo $change_time; ?>: <?php echo $old_value; ?> → <?php echo $new_value; ?>
									<?php if($reason): ?>
										(<?php echo htmlspecialchars($reason); ?>
										<?php if($reason === 'purchase' && $change->get('cht_reference_id') && PluginHelper::isPluginActive('store')): ?>
											- <a href="/plugins/store/admin/admin_order?ord_order_id=<?php echo $change->get('cht_reference_id'); ?>">Order #<?php echo $change->get('cht_reference_id'); ?></a>
										<?php elseif($reason === 'manual' && $change->get('cht_changed_by_usr_user_id')): ?>
											<?php
												try {
													require_once(PathHelper::getIncludePath('data/users_class.php'));
													$changed_by = new User($change->get('cht_changed_by_usr_user_id'), TRUE);
													echo ' by ' . htmlspecialchars($changed_by->display_name());
												} catch (Exception $e) { /* User may have been deleted */ }
											?>
										<?php endif; ?>)
									<?php endif; ?>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
			</div>
		</div>

	</div>
</div>

<?php
// ---- Plugin-contributed panels: Orders, Subscriptions (store), Events (event_manager), Mailing Lists (email_lists) ----
// Each panel renders its own section and loads its own data; absent when the
// owning plugin is inactive.
foreach (AdminUserPanelRegistry::panels() as $panel) {
	echo $panel->render($user, $page, array(
		'show_all'     => $show_all,
		'list_limit'   => $list_limit,
		'show_all_url' => $page_vars['show_all_url'],
	));
}
?>

<!-- Email and Login Activity Side by Side -->
<div class="row g-3 mb-3">
	<!-- Received Emails Column -->
	<div class="col-lg-6">
		<div class="card">
			<div class="card-header bg-body-tertiary">
				<h6 class="mb-0"><span class="fas fa-inbox me-2"></span>Messages Received</h6>
			</div>
			<div class="card-body p-0">
				<div class="table-responsive">
					<table class="table mb-0">
						<thead>
							<tr>
								<th>Subject</th>
								<th class="text-center">Status</th>
								<th class="text-center">Sent Date</th>
							</tr>
						</thead>
						<tbody>
							<?php
								$received_emails = new MultiDirectMessageRecipient(
									array('dmr_usr_user_id' => $user->key, 'live_messages' => true),
									array('dmr_direct_message_recipient_id' => 'DESC'),
									$list_limit,
									0);

								foreach ($received_emails as $received_email):
									$email = new DirectMessage($received_email->get('dmr_dmg_direct_message_id'), TRUE);
							?>
								<tr>
									<td>
										<a href="/admin/admin_direct_message?dmg_direct_message_id=<?php echo (int)$email->key; ?>">
											<?php echo htmlspecialchars((string)$email->get('dmg_subject')); ?>
										</a>
									</td>
									<td class="text-center fs-11"><?php echo htmlspecialchars($received_email->get_status_text()); ?></td>
									<td class="text-center fs-11"><?php echo $received_email->get('dmr_sent_time') ? LibraryFunctions::convert_time($received_email->get('dmr_sent_time'), "UTC", $session->get_timezone(), 'M j') : ''; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php echo $received_emails_pager->record_count_info($received_emails->count(), array('show_all_url' => $show_all_url)); ?>
			</div>
		</div>

		<?php if(Access::allows(Access::staffLevel(), (int)$user->get('usr_permission'))): ?>
		<!-- Sent Emails -->
		<div class="card mt-3">
			<div class="card-header bg-body-tertiary">
				<h6 class="mb-0"><span class="fas fa-paper-plane me-2"></span>Messages Sent</h6>
			</div>
			<div class="card-body p-0">
				<div class="table-responsive">
					<table class="table mb-0">
						<thead>
							<tr>
								<th>Subject</th>
								<th class="text-center">Status</th>
								<th class="text-center">Sent Date</th>
							</tr>
						</thead>
						<tbody>
							<?php
								$emails = new MultiDirectMessage(
									array('dmg_usr_user_id_sender' => $user->key, 'deleted' => false),
									array('dmg_direct_message_id' => 'DESC'),
									$list_limit,
									0);

								foreach ($emails as $email):
							?>
								<tr>
									<td><a href="/admin/admin_direct_message?dmg_direct_message_id=<?php echo (int)$email->key; ?>"><?php echo htmlspecialchars((string)$email->get('dmg_subject')); ?></a></td>
									<td class="text-center fs-11"><?php echo htmlspecialchars($email->get_status_text()); ?></td>
									<td class="text-center fs-11"><?php echo LibraryFunctions::convert_time($email->get('dmg_sent_time') ?: $email->get('dmg_create_time'), "UTC", $session->get_timezone(), 'M j'); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php echo $sent_emails_pager->record_count_info($emails->count(), array('show_all_url' => $show_all_url)); ?>
			</div>
		</div>
		<?php endif; ?>
	</div>

	<!-- Right Column: Logins -->
	<div class="col-lg-6">
		<!-- Recent Logins -->
		<div class="card">
			<div class="card-header bg-body-tertiary">
				<h6 class="mb-0"><span class="fas fa-sign-in-alt me-2"></span>Recent Logins</h6>
			</div>
			<div class="card-body p-0">
				<div class="table-responsive">
					<table class="table mb-0">
						<thead>
							<tr>
								<th>Time</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($logins as $login): ?>
								<tr>
									<td><?php echo LibraryFunctions::convert_time($login->get('log_login_time'), "UTC", $session->get_timezone()); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php echo $logins_pager->record_count_info($logins->count(), array('show_all_url' => $show_all_url)); ?>
			</div>
		</div>
	</div>
</div>

<?php
$page->admin_footer();
?>
