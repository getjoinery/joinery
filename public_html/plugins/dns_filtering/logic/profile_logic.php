<?php

function profile_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
	require_once(PathHelper::getIncludePath('includes/ErrorHandler.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
	require_once(PathHelper::getIncludePath('data/phone_numbers_class.php'));
	require_once(PathHelper::getIncludePath('data/messages_class.php'));
	require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));

	$page_vars = array();

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;
	require_once(PathHelper::getComposerAutoloadPath());

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	// An activation code verifies nothing on a page view; the Verify button does.
	$act_code = LibraryFunctions::fetch_variable('act_code', NULL);
	if ($act_code) {
		return LogicResult::redirect('/verify-email?act_code=' . rawurlencode((string)$act_code) . '&then=profile');
	}

	$session->check_permission(0);
	$session->set_return();


	$user = new User($session->get_user_id(), TRUE);
	$page_vars['user'] = $user;


	$tier = SubscriptionTier::GetUserTier($user->key);
	$page_vars['tier'] = $tier;

	// Changing plan starts on the plans page while it is shown, else on the
	// store's change-tier page.
	$page_vars['change_plan_url'] = TierOfferRegistry::plansUrl() ?? (string)PluginHelper::url('store', 'account', 'change_tier');

	$page_vars['tab_menus'] = array(
		'My Profile' => '/profile',
		'Devices' => '/profile/dns_filtering/devices',
		'Edit Account' => '/profile/account_edit',
		'Change Password' => '/profile/password_edit',
		'Edit Address' => '/profile/address_edit',
		'Edit Phone Number' => '/profile/phone_numbers_edit',
		'Change Contact Preferences' => '/profile/contact_preferences',
		'Change Tier' => $page_vars['change_plan_url'],
	);

	//ORDERS
	$numperpage = 5;
	$conoffset = LibraryFunctions::fetch_variable('conoffset', 0, 0, '');
	$consort = LibraryFunctions::fetch_variable('consort', 'ord_order_id', 0, '');
	$consdirection = LibraryFunctions::fetch_variable('consdirection', 'DESC', 0, '');
	$search_criteria = NULL;

	// No 'deleted' filter: an order is never soft-deleted. Order carries
	// ord_status and no delete-time column, so asking to exclude deleted orders
	// asks for a filter that cannot exist — and MultiOrder refuses the option
	// rather than silently returning every row.
	$search_criteria = array();
	$search_criteria['user_id'] = $session->get_user_id();

	$orders = new MultiOrder(
		$search_criteria,
		array($consort=>$consdirection),
		$numperpage,
		$conoffset);
	$numorders = $orders->count_all();
	$orders->load();
	$page_vars['numorders'] = $numorders;
	$page_vars['orders'] = $orders;


	//MESSAGES
	$messages = new MultiMessage(
	array('user_id_recipient' => $user->key, 'deleted' => false), //SEARCH CRITERIA
	array('message_id'=>'DESC'),  // SORT, SORT DIRECTION
	5, //NUMBER PER PAGE
	NULL //OFFSET
	);
	$messages->load();
	$page_vars['messages'] = $messages;

	//SUBSCRIPTIONS
	$subscriptions = new MultiOrderItem(
		array('user_id' => $session->get_user_id(), 'is_active_subscription' => true, 'grants_tier' => true),
		array('order_item_id' => 'DESC')
	);
	$subscriptions->load();

	if($subscriptions->count() > 0){
		$page_vars['active_subscription'] = $subscriptions->get(0);
	}
	else{
		$page_vars['active_subscription'] = NULL;
	}

	// Sections plugins add to the member's profile (the email_lists plugin's
	// mailing lists, for one), shown as rows of the About box.
	$page_vars['dashboard_sections'] = ProfileDashboardRegistry::sections($user);

	return LogicResult::render($page_vars);
}

?>