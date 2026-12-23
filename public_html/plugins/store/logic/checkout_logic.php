<?php

function checkout_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/ShoppingCart.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));

	require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/coupon_codes_class.php'));

	$page_vars = array();

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	// Set return URL so login redirects back to checkout
	if (!$session->get_user_id()) {
		$session->set_return(StoreAddress::get('cart', 'checkout'));
	}

	$cart = ShoppingCart::current();

	// Back after a card payment the webhook completed while this browser was
	// away: the paid lines leave the cart and the confirmation is shown.
	if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
		require_once(PathHelper::getIncludePath('plugins/store/logic/cart_charge_logic.php'));
		require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
		$settled = cart_charge_settle_completed_card();
		if ($settled !== null) {
			return $settled;
		}
	}

	// Handle item removal
	// A POST, never a link: a link is a GET any site can send this browser to,
	// and it would take a line out of the cart.
	$cart_is_post = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
	if ($cart_is_post && isset($_POST['r']) && is_numeric($_POST['r'])) {
		// With the lines it brought with it, as on the cart page.
		$cart->remove_item_with_companions(intval($_POST['r']));
		return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
	}

	// Handle coupon removal
	if ($cart_is_post && isset($_POST['rc'])) {
		$cart->remove_coupon((string)$_POST['rc']);
		return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
	}

	$currency_code = $settings->get_setting('site_currency');
	$page_vars['currency_code'] = $currency_code;
	$currency_symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));
	$page_vars['currency_symbol'] = $currency_symbol;

	// Coupon handling (GET-based for non-AJAX fallback)
	if ($settings->get_setting('coupons_active')) {
		if (StripeHelper::isTestMode() && Access::permits(CouponCode::access_level('read'), $session)) {
			$coupon_codes = new MultiCouponCode(array());
			$coupon_codes->load();
			$page_vars['all_coupons'] = $coupon_codes;
		}

		if ($cart_is_post && isset($input['clear_coupon_code'])) {
			$cart->remove_coupon((string)$input['clear_coupon_code']);
			return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
		}
		else if (isset($_GET['coupon_code']) && $_GET['coupon_code']) {
			$result = $cart->add_coupon($_GET['coupon_code']);
			if ($result != 1) {
				$page_vars['coupon_error'] = $result;
			}
		}
	}

	// A signed-in buyer with no email adds one to their account first: the receipt
	// and what they buy are sent there, and the purchase is theirs, not a new
	// account made from an address typed here.
	if ($session->is_logged_in() && !(new User($session->get_user_id(), TRUE))->get('usr_email')) {
		return User::add_email_first(User::CHECKOUT_NEEDS_EMAIL);
	}

	// Billing user handling: changing whom the order bills is a button (POST), as removing a line is.
	if ($cart_is_post && ($input['use_current_user'] ?? 0) == 1 && $session->is_logged_in()) {
		$user = new User($session->get_user_id(), TRUE);
		$cart->billing_user = array(
			'billing_first_name' => $user->get('usr_first_name'),
			'billing_last_name' => $user->get('usr_last_name'),
			'billing_email' => $user->get('usr_email')
		);
		$cart->persist();
		return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
	}
	else if ($cart_is_post && ($input['newbilling'] ?? 0) == 1) {
		$cart->billing_user = NULL;
		$cart->persist();
	}
	else if (isset($_POST['billing_email']) && $_POST['billing_email']) {
		// Implicit consent via the action-button copy replaces the explicit
		// privacy checkbox. Password is auto-generated downstream by
		// User::CreateNew when one is not supplied.
		// A free order's billing form posts straight to /cart_charge, which
		// completes it; this is the billing step alone.
		$cart->determine_billing_user($_POST, false);
		return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
	}
	else {
		$cart->determine_billing_user($_POST, false);
	}

	// For logged-in users, auto-populate billing from their account if not already set.
	// This auto-completes the contact section so they don't have to click through it.
	if ($session->is_logged_in() && empty($cart->billing_user['billing_email'])) {
		$logged_in_user = new User($session->get_user_id(), TRUE);
		$cart->billing_user = array(
			'billing_first_name' => $logged_in_user->get('usr_first_name'),
			'billing_last_name'  => $logged_in_user->get('usr_last_name'),
			'billing_email'      => $logged_in_user->get('usr_email'),
		);
		$cart->persist();
	}
	// Pre-fill contact email from cart items if not already set (guest checkout)
	else if (empty($cart->billing_user['billing_email'])) {
		$cart->billing_user_prefill_from_items();
	}

	// Build sections array for the accordion
	$sections = array();

	// Get pre-fill name from cart items (for guest checkout pre-population)
	$prefill_name = array('first' => '', 'last' => '');
	foreach ($cart->items as $cart_item) {
		list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
		if (!empty($data['full_name_first'])) {
			$prefill_name['first'] = $data['full_name_first'];
			$prefill_name['last'] = $data['full_name_last'];
			break;
		}
	}
	$page_vars['prefill_name'] = $prefill_name;
	$has_name_from_cart = !empty($prefill_name['first']);
	$page_vars['has_name_from_cart'] = $has_name_from_cart;

	// Section 1: Billing User - always shown
	$billing_state = $cart->is_billing_user_complete() ? 'completed' : 'active';
	$billing_summary = '';
	if (!empty($cart->billing_user['billing_first_name'])) {
		$billing_summary = htmlspecialchars($cart->billing_user['billing_first_name'] . ' ' . $cart->billing_user['billing_last_name'], ENT_QUOTES, 'UTF-8');
		$billing_summary .= ' (' . htmlspecialchars($cart->billing_user['billing_email'], ENT_QUOTES, 'UTF-8') . ')';
	} else if (!empty($cart->billing_user['billing_email'])) {
		$billing_summary = htmlspecialchars($cart->billing_user['billing_email'], ENT_QUOTES, 'UTF-8');
	}
	$sections['billing'] = array(
		'title'   => 'Billing User',
		'state'   => $billing_state,
		'number'  => count($sections) + 1,
		'summary' => $billing_summary,
	);

	// Section 2: Payment - shown if total > 0
	if ($cart->get_total() > 0) {
		$payment_state = ($billing_state == 'completed') ? 'active' : 'pending';
		$sections['payment'] = array(
			'title' => 'Payment',
			'state' => $payment_state,
			'number' => count($sections) + 1,
			'summary' => '',
		);
	}

	// Determine the first active section (for progressive disclosure)
	$found_active = false;
	foreach ($sections as $key => &$section) {
		if ($section['state'] == 'completed') {
			continue;
		}
		if (!$found_active) {
			$section['state'] = 'active';
			$found_active = true;
		} else {
			$section['state'] = 'pending';
		}
	}
	unset($section);

	// Free orders with all sections completed: re-open billing so user can click "Complete Order"
	if (!$found_active && $cart->get_total() <= 0 && !isset($sections['payment'])) {
		$sections['billing']['state'] = 'active';
	}

	$page_vars['sections'] = $sections;

	// stripe_regular only needs the helper object (no API call); initialize whenever total > 0
	// so the payment section can always render its form (even before billing is filled in).
	if ($cart->get_total() > 0 && $settings->get_setting('checkout_type') == 'stripe_regular') {
		$stripe_helper = new StripeHelper();
		$page_vars['stripe_helper'] = $stripe_helper;
	}

	// Before any payment step exists, a limited product may have sold out and
	// every line's fulfilment provider gets to refuse — an event with no seats
	// left, a hosted site whose setup changed after it was added. A hosted Stripe Checkout session charges the card
	// before the buyer is back here, so the question has to be asked before
	// the session is created; a refusal replaces the payment forms with the
	// sentence, and no session, plan or order is made.
	$page_vars['payment_refusal'] = ($cart->get_total() > 0) ? $cart->supply_refusal() : null;
	// The card form takes one subscription per checkout (cart_charge_logic).
	if ($page_vars['payment_refusal'] === null && $cart->get_total() > 0) {
		$page_vars['payment_refusal'] = $cart->card_checkout_refusal();
	}

	// Paying as an account that already exists needs that account's sign-in:
	// the order, its charge and what it grants are written to that account. A
	// guest's checkout makes a new one. No payment is offered until then.
	$require_login = 0;
	if (!empty($cart->billing_user['billing_email'])) {
		$billing_account = User::GetByEmail($cart->billing_user['billing_email']);
		if ($billing_account && (int)$billing_account->key !== (int)$session->get_user_id()) {
			$require_login = 1;
		}
	}

	// The payment forms. Nothing is created or recorded here, on a page view:
	// the hosted Stripe page's session is made when its button posts to
	// /cart_charge, and a PayPal payment is recorded by the PayPal button
	// (store/checkout_record_paypal), each against the cart as it is then
	// (ShoppingCart::record_payment()).
	if ($cart->get_total() > 0 && !empty($cart->billing_user['billing_email']) && !$require_login && $page_vars['payment_refusal'] === null) {

		if ($settings->get_setting('use_paypal_checkout')) {
			$paypal = new PaypalHelper();
			$page_vars['paypal_helper'] = $paypal;
			$page_vars['paypal_item_list'] = $paypal->build_item_array($cart->get_detailed_items());
		}

		if ($settings->get_setting('checkout_type') == 'stripe_checkout') {
			$page_vars['stripe_helper'] = new StripeHelper();
		}
	}

	$page_vars['require_login'] = $require_login;

	$page_vars['cart'] = $cart;

	$page_vars['purchase_path_headings'] = $cart->purchase_path_headings();
	// The store's page addresses, for theme copies of this view, which name no store page.
	$page_vars['store_urls'] = StoreAddress::all();
	return LogicResult::render($page_vars);
}

function checkout_logic_descriptor() {
    return [
        'auth' => ['min_user_permission' => 0],
        'requires_session' => true,
        'description' => 'Add item to cart',
        'input' => [
            'coupon_code' => ['type' => 'string', 'required' => false, 'label' => 'Coupon code to apply'],
            'clear_coupon_code' => ['type' => 'string', 'required' => false, 'label' => 'Coupon code to remove'],
            'use_current_user' => ['type' => 'int', 'required' => false, 'label' => '1 to bill the signed-in user'],
            'newbilling' => ['type' => 'int', 'required' => false, 'label' => '1 to enter new billing details'],
            'billing_email' => ['type' => 'string', 'required' => false, 'label' => 'Billing email'],
        ],
    ];
}
?>