<?php
/** @joinery-admin class=money */

	require_once(PathHelper::getIncludePath('/includes/AdminPage.php'));
	require_once(PathHelper::getIncludePath('/data/users_class.php'));
	require_once(PathHelper::getIncludePath('/data/groups_class.php'));
	require_once(PathHelper::getIncludePath('/data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('/data/change_tracking_class.php'));

	$session = SessionControl::get_instance();

	// Get user ID from query string
	if (!isset($_GET['user_id']) || !is_numeric($_GET['user_id'])) {
		header("Location: /admin/admin_users");
		exit();
	}

	$user_id = intval($_GET['user_id']);
	$user = new User($user_id, TRUE);

	if (!$user->key) {
		header("Location: /admin/admin_users");
		exit();
	}

	// Handle form submission. A user's tier is money: changing it is money's
	// write level, asked first because the membership change removes rows directly.
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		Access::demand('money:write', $session);
		if (isset($_POST['tier_id'])) {
			try {
				// Get current tier before making changes
				$old_tier = SubscriptionTier::GetUserTier($user_id);
				$old_tier_id = $old_tier ? $old_tier->key : null;
				$old_tier_level = $old_tier ? $old_tier->get('sbt_tier_level') : null;

				// The tier's membership and its change record follow from the money
				// write asked above; the change log itself is restricted's level.
				SystemBase::rule_checked_write(function () use ($user_id, $old_tier, $old_tier_id, $old_tier_level, $session) {
					if ($_POST['tier_id'] === '0') {
						// Remove user from all tiers
						$tier_groups = new MultiGroup(['category' => 'subscription_tier']);
						$tier_groups->load();

						foreach ($tier_groups as $group) {
							$group->remove_member($user_id);
						}

						// Record the change in tracking
						if ($old_tier) {
							$change = new ChangeTracking(NULL);
							$change->set('cht_entity_type', 'subscription_tier');
							$change->set('cht_entity_id', $old_tier_id);
							$change->set('cht_usr_user_id', $user_id);
							$change->set('cht_field_name', 'tier_level');
							$change->set('cht_old_value', $old_tier_level);
							$change->set('cht_new_value', null);
							$change->set('cht_change_time', 'now()');
							$change->set('cht_change_reason', 'manual');
							$change->set('cht_reference_type', 'admin');
							$change->set('cht_changed_by_usr_user_id', $session->get_user_id());
							$change->save();
						}

					} else {
						// Add user to new tier
						$tier = new SubscriptionTier($_POST['tier_id'], TRUE);
						$tier->assert_found();
						$tier->giveByHand($user_id, $session->get_user_id());
					}
				});

				header("Location: /admin/admin_user?usr_user_id=" . $user_id);
				exit();

			} catch (Exception $e) {
				$error_message = 'Error updating tier: ' . $e->getMessage();
			}
		}
	}

	// Get current tier
	$current_tier = SubscriptionTier::GetUserTier($user_id);
	$current_tier_id = $current_tier ? $current_tier->key : 0;
	$given_tier = SubscriptionTier::GetGivenTier($user_id);
	$paid_tier = TierOfferRegistry::paidTier($user_id);

	// Get all available tiers
	$all_tiers = MultiSubscriptionTier::GetAllActive();

	$page = new AdminPage();
	$page->admin_header(array(
		'menu-id' => 'users-list',
		'title' => 'Change User Subscription Tier',
		'no_search' => 1
	));

	?>

	<?php
	$page->begin_box(array('title' => 'Change Subscription Tier'));
	echo Markup::format('<p>User: <strong>%s</strong> (%s)</p>', $user->display_name(), (string)$user->get('usr_email'));

	if ($given_tier) {
		echo Markup::format('<p>Given by hand: <strong>%s</strong></p>', $given_tier->get('sbt_display_name'));
	}

	if (isset($error_message)) {
		echo Markup::format('<div class="alert alert-danger">%s</div>', $error_message);
	}

	$tier_options = array('0' => 'Free (No tier)');
	foreach ($all_tiers as $tier) {
		$tier_options[(string)$tier->key] = $tier->get('sbt_display_name') . ' (Level ' . $tier->get('sbt_tier_level') . ')'
			. ($paid_tier && (int)$paid_tier->key === (int)$tier->key ? ', the plan they bought' : '');
	}

	$formwriter = $page->getFormWriter('form1', array('action' => '/admin/admin_tier_edit?user_id=' . $user_id));
	echo $formwriter->begin_form();
	$formwriter->dropinput('tier_id', 'Select Tier', array('options' => $tier_options, 'value' => (string)$current_tier_id,
		'helptext' => 'A tier chosen here is given by hand: the user keeps it when a plan they pay for ends.'
			. ($paid_tier ? ' Choose the plan they bought to take a given one away.' : '')));
	$formwriter->submitbutton('btn_submit', 'Update Tier');
	echo $formwriter->end_form();

	echo Markup::format('<p><a href="/admin/admin_user?usr_user_id=%d">Back to the user</a></p>', $user_id);
	$page->end_box();
	?>

	<?php
	$page->admin_footer();
?>