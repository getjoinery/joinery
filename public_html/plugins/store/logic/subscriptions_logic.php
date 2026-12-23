<?php

function subscriptions_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
	require_once(PathHelper::getIncludePath('data/phone_numbers_class.php'));
	require_once(PathHelper::getIncludePath('data/messages_class.php'));

	$page_vars = array();

	//require_once(PathHelper::getIncludePath('includes/stripe-php/init.php'));
	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;
	require_once(PathHelper::getComposerAutoloadPath());

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;
	$session->check_permission(0);
	$session->set_return();

	if (!$settings->get_setting('products_active')) {
		return LogicResult::redirect('/profile');
	}

	$user = new User($session->get_user_id(), TRUE);
	$page_vars['user'] = $user;

	// Subscriptions the buyer still has: active, or cancelled to end at a
	// period end still to come (billed through it, and shown with that date),
	// or suspended by PayPal, which can take it up again until it is cancelled.
	$active_subscriptions = new MultiOrderItem(
	array('user_id' => $user->key, 'is_current_subscription' => true, 'with_suspended' => true), //SEARCH CRITERIA
	array('order_item_id' => 'DESC'),  // SORT, SORT DIRECTION
	15, //NUMBER PER PAGE
	NULL //OFFSET
	);
	$active_subscriptions->load();
	$page_vars['active_subscriptions'] = $active_subscriptions;

	//SUBSCRIPTIONS
	$cancelled_subscriptions = new MultiOrderItem(
	array('user_id' => $user->key, 'is_cancelled_subscription' => true), //SEARCH CRITERIA
	array('order_item_id' => 'DESC'),  // SORT, SORT DIRECTION
	15, //NUMBER PER PAGE
	NULL //OFFSET
	);
	$cancelled_subscriptions->load();
	$page_vars['cancelled_subscriptions'] = $cancelled_subscriptions;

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
	// Orders that were paid. A declined card leaves an attempt on record for
	// the store's own pages; to the buyer it is not an order they made.
	$search_criteria['paid'] = true;

	$orders = new MultiOrder(
		$search_criteria,
		array($consort=>$consdirection),
		$numperpage,
		$conoffset);
	$numorders = $orders->count_all();
	$orders->load();
	$page_vars['numorders'] = $numorders;
	$page_vars['orders'] = $orders;


	return LogicResult::render($page_vars);
}

?>
