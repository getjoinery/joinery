<?php

/**
 * What an account made at the checkout is mailed, once its order has gone through:
 * the link that proves its address and, for the buyer ($welcome), the welcome
 * before it. Never before the payment: anyone can type anyone's address into a
 * checkout, and a declined card would mail them.
 *
 * Asked of the account, not of whether this request made it: a second try with
 * another card, or the return from the buyer's bank, finds the account the first
 * try made. So the link goes to an address that is not proven and has no link
 * still good, and the welcome to an account that never had one and signed up
 * today or yesterday: an older member who never proved their address is no
 * newcomer. An account nobody can sign in to yet (a free order, where the site
 * takes no sign-ups) is mailed neither. One this order let in ($let_in) is
 * always mailed the welcome: it says how to choose a password, which the link
 * to confirm an address does not.
 *
 * Best-effort: without the mail the person gets in by the password reset.
 */
function _cart_charge_account_mail(User $user, bool $welcome = false, bool $let_in = false): void {
	try {
		if (!$user->key || !$user->get('usr_email') || $user->waits_for_sign_ups()) {
			return;
		}
		$link = !$user->get('usr_email_is_verified') && !Activation::CheckForActiveCode($user->key, Activation::EMAIL_VERIFY);
		$is_new = substr((string)$user->get('usr_signup_date'), 0, 10) >= gmdate('Y-m-d', time() - 86400);
		if ($let_in || ($link && $welcome && $is_new && !Activation::hasHadCode((int)$user->key, Activation::EMAIL_VERIFY))) {
			EmailSender::sendTemplate('new_account_content', $user->get('usr_email'),
				array('password_temporary' => true, 'recipient' => $user->export_as_array()));
		}
		if ($link) {
			Activation::email_activate_send($user);
		}
	}
	catch (Throwable $e) {
		error_log("Account mail after checkout failed for user {$user->key}: " . $e->getMessage());
	}
}

/**
 * Save a payment error to session and return a redirect to /cart.
 * This ensures all payment errors show on the checkout page instead of throwing exceptions.
 */
function _checkout_error($message) {
	$session = SessionControl::get_instance();
	// For the checkout page alone: it may carry text the buyer typed, and
	// checkout is the page that prints it escaped.
	$checkout = StoreAddress::get('cart', 'checkout');
	$session->save_message(new DisplayMessage($message, 'Payment Error', $checkout, DisplayMessage::MESSAGE_ERROR));
	return LogicResult::redirect($checkout);
}

/**
 * A gateway's return whose payment was taken but is not made into an order:
 * it matches no checkout in this session, or its checkout can no longer be
 * completed as recorded. The buyer has paid, so they land on /cart_confirm,
 * which offers no payment, told to contact the site; /checkout would offer the
 * same cart again and take a second payment. Nothing is written; the reason is
 * logged and emailed to the operator ($alert false for one already reported,
 * shown again on a reload).
 */
function _cart_charge_paid_not_completed(string $log_detail, ?string $buyer_message = null, bool $alert = true) {
	error_log('cart_charge: ' . $log_detail);
	if ($alert) {
		_cart_charge_alert_operator('A payment was received but not made into an order',
			$log_detail . "\n\nFind the payment at the gateway by the reference above, then complete the order by hand or refund it.");
	}
	$support_email = Globalvars::get_instance()->get_setting('defaultemail');
	$contact = 'Please contact us' . ($support_email ? ' at ' . $support_email : '') . ' so we can complete your order.';
	$message = ($buyer_message ?? 'Your payment was received, but we could not complete your order.') . ' ' . $contact;
	SessionControl::get_instance()->save_message(new DisplayMessage($message, 'Payment received', StoreAddress::get('cart', 'confirm'),
		DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, ShoppingCart::PAYMENT_NOT_COMPLETED));
	return LogicResult::redirect(StoreAddress::get('cart', 'confirm'));
}

/**
 * A card checkout waiting on the buyer's bank (3-D Secure): what it has made
 * so far, kept in this session while the checkout page runs the bank's
 * confirmation (StripeHelper::output_stripe_regular_form()). Null clears it.
 * Read back only within StripeHelper::CARD_PENDING_MAX_AGE: past that, what
 * it made has lapsed at Stripe (an authorization is released, an incomplete
 * subscription expires) and nothing was charged.
 */
function _cart_charge_card_pending(?array $pending = null, bool $read = false) {
	if ($read) {
		$kept = $_SESSION[StripeHelper::CARD_PENDING_KEY] ?? null;
		if (!is_array($kept) || (int)($kept['time'] ?? 0) <= time() - StripeHelper::CARD_PENDING_MAX_AGE) {
			return null;
		}
		return $kept;
	}
	if ($pending === null) {
		unset($_SESSION[StripeHelper::CARD_PENDING_KEY]);
	} else {
		$_SESSION[StripeHelper::CARD_PENDING_KEY] = $pending;
	}
	return null;
}

/**
 * Email the site's operator about an order that needs a person. Never throws:
 * it runs on paths that are already handling a failure.
 */
function _cart_charge_alert_operator(string $subject, string $body) {
	try {
		$settings = Globalvars::get_instance();
		$ops_email = $settings->get_setting('defaultemail');
		if ($ops_email) {
			EmailSender::sendTemplate($settings->get_setting('individual_email_inner_template'), $ops_email, array(
				'subject' => $subject,
				'body' => $body,
				'recipient' => array('display_name' => 'Operator'),
			));
		}
	}
	catch (Exception $ops_e) {
		error_log('Operator notification failed (' . $subject . '): ' . $ops_e->getMessage());
	}
}

/**
 * Take back what a refused card checkout made at Stripe, record why on its
 * order, and send the buyer to /checkout with the reason and what happened to
 * any money. Only "Nothing was charged" when that is known: a take-back that
 * fails ($undo_failures holds any already met) is reported to the operator.
 * $declined is false when no card was refused.
 */
function _cart_charge_take_back(Order $order, User $billing_user, $stripe_helper, $card_intent, array $subscriptions, string $currency_code, string $message, bool $declined, array $undo_failures = array()): LogicResult {
	$refunded_cents = 0;
	if($card_intent){
		try {
			$refunded_cents += $stripe_helper->undo_card_payment($card_intent);
		}
		catch (Exception $undo_e) {
			$undo_failures[] = $card_intent->id . ': ' . $undo_e->getMessage();
		}
	}
	foreach($subscriptions as $made_subscription){
		try {
			$refunded_cents += $stripe_helper->undo_regular_subscription($made_subscription);
		}
		catch (Exception $undo_e) {
			$undo_failures[] = $made_subscription->id . ': ' . $undo_e->getMessage();
		}
	}

	$order->set('ord_status', Order::STATUS_ERROR);
	$order->set('ord_error', mb_substr($message . ($undo_failures ? ' | NOT UNDONE: ' . implode('; ', $undo_failures) : ''), 0, 250));
	$order->save();
	if($undo_failures){
		error_log('cart_charge: order ' . $order->key . ' subscriptions not undone: ' . implode('; ', $undo_failures));
		_cart_charge_alert_operator('Order #' . $order->key . ': card payment not cancelled or refunded',
			"A card checkout failed after Stripe took or held a payment, and taking it back failed.\n\n"
			. 'Billing user: ' . $billing_user->get('usr_email') . "\n"
			. 'Why the checkout failed: ' . $message . "\n"
			. 'Not undone: ' . implode("\n", $undo_failures) . "\n\n"
			. 'Cancel and refund these in Stripe.');
	}

	if($declined){
		require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
		SignalBus::dispatch('payment.failed', array(
			'order_id'      => $order->key,
			'user_id'       => $billing_user->key,
			'error_message' => mb_substr($message, 0, 160),
		));
	}

	if($refunded_cents > 0){
		// The currency code, not the symbol: the symbol is HTML ('&euro;').
		$message .= ' A payment of ' . number_format($refunded_cents / 100, 2) . ' ' . strtoupper($currency_code)
			. ' was taken and has been refunded; it can take a few days to show on your statement.';
	}
	else if(!$undo_failures){
		$message .= ' Nothing was charged.';
	}
	return _checkout_error($message);
}

/**
 * The buyer is back from their bank's confirmation and the cart is no longer
 * the one it was for: changed, or emptied, in another tab. What the checkout
 * made is taken back from its own state and order; the live cart, which may
 * hold nothing, is not read. The caller holds the payment's lock, so the spent
 * record leaves Stripe's webhook nothing to complete.
 */
function _cart_charge_cart_changed(array $card_resume, Order $order, string $currency_code): LogicResult {
	_cart_charge_card_pending(null);
	$state = $card_resume['state'];
	$stripe_helper = _cart_charge_gateway('StripeHelper');
	$intent = null;
	$subscriptions = array();
	$unread = array();
	if(!empty($state['intent'])){
		try { $intent = $stripe_helper->get_card_payment($state['intent']); }
		catch (Exception $e) { $unread[] = $state['intent'] . ': ' . $e->getMessage(); }
	}
	foreach((array)($state['subscriptions'] ?? array()) as $subscription_id){
		try { $subscriptions[] = $stripe_helper->get_regular_subscription($subscription_id); }
		catch (Exception $e) { $unread[] = $subscription_id . ': ' . $e->getMessage(); }
	}
	$result = _cart_charge_take_back($order, new User((int)$order->get('ord_usr_user_id'), TRUE), $stripe_helper, $intent, $subscriptions,
		$currency_code, 'Your cart changed while your bank was confirming the payment. Please check out again.', false, $unread);
	if(!empty($state['awaiting'])){
		ShoppingCart::forget_payment((string)$state['awaiting'], $order->key, true);
	}
	return $result;
}

/**
 * The buyer's own browser, back for a payment already made into its order
 * (by the webhook, or an earlier return): it shows that order's receipt and
 * empties the cart of what was paid for. Another browser session is only
 * sent to the confirmation page.
 */
function _cart_charge_show_completed(string $ref): LogicResult {
	$row = GatewayPaymentRecord::GetByRef($ref);
	if (!$row) {
		return LogicResult::redirect(StoreAddress::get('cart', 'confirm'));
	}
	$data = $row->data();
	$receipts = (array)($data['receipts'] ?? array());
	if (!$row->started_in_this_session()) {
		_cart_charge_show_receipt_only($receipts);
		return LogicResult::redirect(StoreAddress::get('cart', 'confirm'));
	}
	_cart_charge_settle_live_cart($data, $receipts);

	// A guest whose order the webhook completed before they came back: the
	// account the checkout made for them is signed in here, as their return
	// would have done. Only the account this payment's completion made
	// (made_user_id), and only in the browser session that started it.
	$session = SessionControl::get_instance();
	if (empty($data['payer_user_id']) && !$session->get_user_id() && !empty($data['made_user_id'])) {
		$buyer = new User((int)$data['made_user_id'], TRUE);
		if ($buyer->key && !$buyer->waits_for_sign_ups()) {
			$session->store_session_variables($buyer);
		}
	}
	return LogicResult::redirect(StoreAddress::get('cart', 'confirm'));
}

/**
 * A browser session that did not start a payment, at its completed return
 * (a phone's in-app browser): the confirmation page shows the receipt; its
 * cart is left as it is.
 */
function _cart_charge_show_receipt_only(array $receipts) {
	$live_cart = ShoppingCart::current();
	$live_cart->set_receipt($receipts);
	$live_cart->persist();
}

/**
 * A gateway payment already refused after payment, shown again (a reload):
 * the buyer is told what they were told then, and nobody is emailed twice.
 * Null when $ref's record was not refused.
 */
function _cart_charge_show_refused(string $ref) {
	$row = GatewayPaymentRecord::GetByRef($ref);
	if (!$row || $row->get('gpr_state') !== GatewayPaymentRecord::STATE_REFUSED) {
		return null;
	}
	$data = $row->data();
	return _cart_charge_paid_not_completed('gateway payment ' . $ref . ' shown again; refused earlier into order #'
		. $row->get('gpr_ord_order_id'), $data['refused_message'] ?? null, false);
}

/**
 * The live cart after its payment completed: it carries the receipt, and is
 * emptied only if it still holds what was paid for (lines added since are not
 * paid for).
 */
function _cart_charge_settle_live_cart(array $record, array $receipts) {
	$live_cart = ShoppingCart::current();
	$live_cart->set_receipt($receipts);
	if ($live_cart->holds_lines_of($record)) {
		$live_cart->clear_cart();
	} else {
		$live_cart->persist();
	}
}

/**
 * A gateway payment that was taken but cannot be completed as recorded (the
 * billing email now belongs to another account, a coupon gone invalid, an
 * ownership clash): its order is kept, in error with the reason and the cart
 * it was for, its record marked refused, and the operator told
 * (_cart_charge_paid_not_completed()); the refund is theirs to decide.
 */
function _cart_charge_refused_after_payment(array $return, string $message, ?string $buyer_message) {
	$order = null;
	if ($return['service'] === 'stripe_checkout') {
		$order = Order::GetByStripeSession($return['ref']);
	} elseif ($return['service'] === 'stripe_regular') {
		// A card checkout carried on by the webhook: the order its first pass made.
		$made = new Order((int)($return['card']['order_id'] ?? 0), TRUE);
		$order = $made->key ? $made : null;
	} else {
		foreach (new MultiOrder(array('ord_paypal_order_id' => $return['lock_ref'])) as $used_order) {
			$order = $used_order;
		}
	}
	$order = $order ?: new Order(NULL);
	// Refused already (the return and the webhook both reached it): the
	// order and the operator have it once.
	$already_refused = strpos((string)$order->get('ord_error'), 'Paid but not completed') === 0;
	foreach ($return['order_fields'] as $order_column => $order_value) {
		if ($order_value !== null) {
			$order->set($order_column, $order_value);
		}
	}
	$record = $return['record'];
	if (!$order->key) {
		$order->set('ord_timestamp', 'now()');
	}
	if (!empty($record['payer_user_id'])) {
		$order->set('ord_usr_user_id', (int)$record['payer_user_id']);
	}
	if (StripeHelper::isTestMode()) {
		$order->set('ord_test_mode', true);
	}
	$order->set('ord_total_cost', $return['cart']->get_total());
	$order->set('ord_serialized_cart', serialize($return['cart']->get_items_generic()));
	$order->set('ord_status', Order::STATUS_ERROR);
	$order->set('ord_error', mb_substr('Paid but not completed: ' . $message, 0, 250));
	$order->prepare();
	$order->save();
	ShoppingCart::forget_payment($return['ref'], $order->key, true, array('refused_message' => $buyer_message));

	return _cart_charge_paid_not_completed('Order #' . $order->key . ': ' . $return['service'] . ' payment ' . $return['lock_ref']
		. ' (billing ' . ($record['billing_user']['billing_email'] ?? '?') . ') was taken but not completed: ' . $message,
		$buyer_message, !$already_refused);
}

/**
 * Resolve which template name to use for this product's per-product receipt email.
 * Falls back to $default_name when the product has no override or the override
 * points to a missing/soft-deleted template (best-effort, never load-bearing).
 */
function _resolve_receipt_template(Product $product, $default_name) {
	require_once(PathHelper::getIncludePath('data/email_templates_class.php'));
	$override_id = $product->get('pro_emt_email_template_id');
	if ($override_id) {
		$tpl = new EmailTemplate($override_id, TRUE);
		// SystemBase preserves $key even on failed load. Use emt_name as the
		// "row exists" signal — it's required, so null means the load missed.
		$tpl_name = $tpl->get('emt_name');
		if ($tpl_name && !$tpl->get('emt_delete_time')) {
			return $tpl_name;
		}
	}
	return $default_name;
}

/**
 * The captures of a PayPal order: each time money was taken for it, with its
 * own status and amount. A COMPLETED order says only that PayPal is done with
 * it: its money can be merely held (an authorization), declined or pending.
 */
function _cart_charge_paypal_captures($payment): array {
	$captures = array();
	foreach (is_array($payment['purchase_units'] ?? null) ? $payment['purchase_units'] : array() as $unit) {
		foreach (is_array($unit['payments']['captures'] ?? null) ? $unit['payments']['captures'] : array() as $capture) {
			$captures[] = is_array($capture) ? $capture : array();
		}
	}
	return $captures;
}

/**
 * What stops a PayPal order from being this cart's payment, or null. The page's
 * script asks PayPal for the order, so everything in it is the browser's word:
 * what was taken is compared with what the checkout would ask for this cart,
 * currency included, and it is one payment, since a second unit can be paid to
 * somebody else.
 */
function _cart_charge_paypal_order_mismatch($paypal, $payment, $cart): ?string {
	if (count($payment['purchase_units']) !== 1) {
		return 'the payment is split in ' . count($payment['purchase_units']) . ' parts';
	}
	$captures = _cart_charge_paypal_captures($payment);
	foreach ($captures as $capture) {
		if (($capture['status'] ?? '') !== 'COMPLETED') {
			return 'PayPal has not finished the payment (' . mb_substr((string)($capture['status'] ?? 'no status'), 0, 40) . ')';
		}
	}
	$expected = $paypal->build_item_array($cart->get_detailed_items());
	if (!$expected) {
		return 'the amount paid is not the recorded cart\'s';
	}
	$want_cents = 0;
	$want_currency = null;   // a capture must name the currency the cart expects
	foreach ($expected['purchase_units'] as $unit) {
		$want_cents += (int)round((float)$unit['amount']['value'] * 100);
		$want_currency = strtoupper((string)$unit['amount']['currency_code']);
	}
	$paid_cents = 0;
	foreach ($captures as $capture) {
		if (strtoupper((string)($capture['amount']['currency_code'] ?? '')) !== $want_currency) {
			return 'the amount paid is not the recorded cart\'s';
		}
		$paid_cents += (int)round((float)($capture['amount']['value'] ?? 0) * 100);
	}
	return $paid_cents === $want_cents ? null : 'the amount paid is not the recorded cart\'s';
}

/**
 * A PayPal subscription as PayPal describes it, or null when it cannot be read.
 * APPROVED is the buyer's word only: PayPal takes the first payment next, and says
 * ACTIVE once it has, most often within a second or two. So it is asked twice more.
 */
function _cart_charge_paypal_subscription($paypal, string $id): ?array {
	$payment = null;
	for ($asked = 0; $asked === 0 || ($asked < 3 && ($payment['status'] ?? '') === 'APPROVED'); $asked++) {
		if ($asked > 0) {
			$paypal->wait_to_ask_again();
		}
		try {
			$payment = $paypal->subDetails($id);
		} catch (PaypalHelperException $e) {
			error_log('cart_charge: ' . $e->getMessage());
		}
	}
	return $payment;
}

/**
 * What stops a PayPal subscription from being this cart's payment, or null.
 * The page's script makes it too, and PayPal lets it change the plan's price,
 * the quantity and the day the first payment is taken.
 */
function _cart_charge_paypal_subscription_mismatch($payment, $cart, $plan_id): ?string {
	if (($payment['status'] ?? '') !== 'ACTIVE') {
		return 'PayPal has not started the subscription (' . mb_substr((string)($payment['status'] ?? 'no status'), 0, 40) . ')';
	}
	$only_line = (count($cart->items) === 1) ? reset($cart->items) : null;
	if (!$only_line || (int)$only_line[0] !== 1 || !$only_line[5]->is_subscription()
		|| empty($plan_id) || (string)($payment['plan_id'] ?? '') !== (string)$plan_id) {
		return 'not the recorded cart\'s one subscription and plan';
	}
	if (!empty($payment['plan_overridden'])) {
		return 'the plan was changed for this subscription';
	}
	if ((string)($payment['quantity'] ?? '1') !== '1') {
		return 'the quantity is not one';
	}
	// PayPal starts it when it is made; ten minutes for clocks that differ.
	$start = trim((string)($payment['start_time'] ?? ''));
	if ($start !== '' && (strtotime($start) === false || strtotime($start) > time() + 600)) {
		return 'its payments start later, on ' . mb_substr($start, 0, 40);
	}
	return null;
}

/**
 * The gateway helper this request uses (StripeHelper, PaypalHelper), made once.
 * A suite stands one in by passing $stand_in, since the gateways' pages cannot
 * be paid from a script.
 */
function _cart_charge_gateway(string $class, $stand_in = null) {
	static $helpers = array();
	if ($stand_in !== null) {
		$helpers[$class] = $stand_in;
	}
	if (!isset($helpers[$class])) {
		$helpers[$class] = new $class();
	}
	return $helpers[$class];
}

/**
 * Verify a gateway's return with the gateway and find what it paid for,
 * writing nothing.
 *
 * What was paid for is the checkout's record of the payment, made when the
 * checkout page created it (ShoppingCart::record_payment()), never the live
 * cart: the cart can change in another tab between creating the payment and
 * following its return URL. The gateway's reference is what ties the two: a
 * Stripe Checkout session's id, or the custom_id a PayPal order or
 * subscription carries. The record's items, prices, coupons and billing
 * details are what the order is made from.
 *
 * Returns a LogicResult to answer with (an error, or the receipt of a
 * payment already completed into its order), or what the charge needs:
 *   service       'stripe_checkout' | 'paypal'
 *   ref           the gateway reference the record is kept under
 *   lock_ref      the payment reference its order is locked on
 *   record        the record
 *   cart          a ShoppingCart rebuilt from the record
 *   order_fields  what the gateway reported, for the order
 *   stripe_subscription_id / paypal_subscription_id  for a subscription line
 */
function _cart_charge_verify_return($settings) {
	$unmatched = function ($what, $detail) {
		return _cart_charge_paid_not_completed($what . ' ' . $detail . ' paid but not completed',
			'Your payment was received, but we could not match it to your checkout.');
	};
	// The order is made from the record's lines: a line whose product or
	// version no longer loads would leave it short of what was paid for.
	$hydrate_whole = function (array $record) {
		$cart = ShoppingCart::hydrate($record);
		$recorded = is_array($record['items'] ?? null) ? count($record['items']) : 0;
		return ($recorded > 0 && count($cart->items) === $recorded) ? $cart : null;
	};

	// --- Stripe Checkout: ?session_id= -------------------------------------
	if ($settings->get_setting('checkout_type') == 'stripe_checkout' && !empty($_GET['session_id'])) {
		$stripe_helper = _cart_charge_gateway('StripeHelper');
		try {
			$stripe_session = $stripe_helper->validate_session_id((string)$_GET['session_id']);
		} catch (StripeHelperException $e) {
			error_log("Stripe session validation failed: " . $e->getMessage());
			return _checkout_error("Your payment session has expired or is invalid. Please try again.");
		}
		$session_id = (string)$stripe_session->id;

		// A return followed again (a reload, the back button) shows the receipt,
		// or what it was told when the payment was refused or matched nothing.
		$existing = Order::GetByStripeSession($session_id);
		if ($existing && $existing->is_fulfilled()) {
			return _cart_charge_show_completed($session_id);
		}
		if (($shown = _cart_charge_show_refused($session_id)) !== null) {
			return $shown;
		}
		if ($existing && strpos((string)$existing->get('ord_error'), 'Paid at Stripe Checkout') === 0) {
			return _cart_charge_paid_not_completed('Stripe Checkout session ' . $session_id . ' shown again; reported as order #' . $existing->key,
				'Your payment was received, but we could not match it to your checkout.', false);
		}

		return _cart_charge_stripe_checkout_return($stripe_session, $unmatched);
	}

	// --- PayPal: ?id= (an order) or ?subscription=1&paypal_subscription_id= --
	if ($settings->get_setting('use_paypal_checkout') && (!empty($_GET['id']) || !empty($_GET['subscription']))) {
		$paypal = _cart_charge_gateway('PaypalHelper');
		$is_subscription = !empty($_GET['subscription']);
		$paypal_id = trim((string)($is_subscription ? ($_GET['paypal_subscription_id'] ?? '') : ($_GET['id'] ?? '')));
		if (!preg_match('/^[A-Za-z0-9-]{5,64}$/', $paypal_id)) {
			return _checkout_error($is_subscription
				? 'PayPal subscription could not be verified. Please try again.'
				: 'Your PayPal payment could not be verified. Please try again or use a different payment method.');
		}

		$payment = $is_subscription ? _cart_charge_paypal_subscription($paypal, $paypal_id) : $paypal->validatePayment($paypal_id);
		$custom_id = (string)($is_subscription ? ($payment['custom_id'] ?? '') : ($payment['purchase_units'][0]['custom_id'] ?? ''));

		// A PayPal payment pays for one order, however often its URL is
		// followed: once that order has its lines, the return shows its
		// receipt, whatever became of the payment since (a refund, a cancelled
		// subscription). An order the first attempt saved but did not complete
		// is completed, as a Stripe Checkout session's is.
		foreach (new MultiOrder(array('ord_paypal_order_id' => $paypal_id)) as $used_order) {
			if ($used_order->is_fulfilled()) {
				return _cart_charge_show_completed($custom_id);
			}
		}

		// Money was taken, or is on its way: an order whose money is only held,
		// or was declined or given back, is one nobody has paid.
		if ($is_subscription) {
			if (!in_array($payment['status'] ?? '', array('ACTIVE', 'APPROVED'), true)) {
				return _checkout_error('PayPal subscription could not be verified. Please try again.');
			}
		}
		elseif (($payment['status'] ?? '') !== 'COMPLETED' || ($payment['intent'] ?? '') !== 'CAPTURE'
				|| !array_intersect(array('COMPLETED', 'PENDING'), array_column(_cart_charge_paypal_captures($payment), 'status'))) {
			return _checkout_error("Your PayPal payment could not be verified. Please try again or use a different payment method.");
		}

		if (($shown = _cart_charge_show_refused($custom_id)) !== null) {
			return $shown;
		}
		$what = 'PayPal ' . ($is_subscription ? 'subscription' : 'order');
		$record = ShoppingCart::recorded_payment($custom_id);
		if (!$record || ($record['gateway'] ?? '') !== 'paypal') {
			return $unmatched($what, $paypal_id . ' (matches no open checkout record)');
		}
		$record_cart = $hydrate_whole($record);
		if (!$record_cart) {
			return $unmatched($what, $paypal_id . ' (a recorded line no longer loads)');
		}

		$funding_source = isset($_GET['funding']) ? $_GET['funding'] : 'paypal';
		$payment_method = in_array($funding_source, array('paypal', 'venmo', 'card', 'paylater'), true) ? $funding_source : 'paypal';

		$paypal_return = array(
			'service'      => 'paypal',
			'ref'          => $custom_id,
			'lock_ref'     => $paypal_id,
			'record'       => $record,
			'cart'         => $record_cart,
			'order_fields' => array(
				'ord_paypal_order_id' => $paypal_id,
				'ord_payment_method'  => $payment_method,
				'ord_raw_response'    => json_encode($payment),
			),
			'paypal_subscription_id' => $is_subscription ? $paypal_id : null,
			'paypal_subscription_state' => $is_subscription ? PaypalHelper::line_state($payment) : null,
		);

		// What PayPal took must be what the record asks: it is whatever the
		// page's script asked PayPal for. A subscription pays for its one
		// line only (the checkout offers it for a cart of one subscription,
		// quantity one); in a cart with other lines it would leave them unpaid.
		// A payment that does not match is kept as an order in error.
		$mismatch = $is_subscription
			? _cart_charge_paypal_subscription_mismatch($payment, $record_cart, $record['plan_id'] ?? null)
			: _cart_charge_paypal_order_mismatch($paypal, $payment, $record_cart);
		if ($mismatch !== null) {
			$pending = $is_subscription ? $payment['status'] === 'APPROVED'
				: in_array('PENDING', array_column(_cart_charge_paypal_captures($payment), 'status'), true);
			return Order::with_payment_lock($paypal_id, function () use ($paypal_return, $mismatch, $pending) {
				return _cart_charge_refused_after_payment($paypal_return, $mismatch,
					$pending ? 'PayPal is still processing your payment, so your order is not complete yet.' : null);
			});
		}
		return $paypal_return;
	}

	return _checkout_error("We couldn't process your payment. Please try again or contact support.");
}

/**
 * What a paid Stripe Checkout session completes, from its record
 * (GatewayPaymentRecord), for the buyer's return and for the webhook alike: the
 * array _cart_charge_run() takes, or what $unmatched answers when the session
 * matches no open record, was made for someone else, or names a line that no
 * longer loads. $stripe_session is verified already (the return asked Stripe;
 * the webhook's signature was checked).
 */
function _cart_charge_stripe_checkout_return($stripe_session, callable $unmatched) {
	$session_id = (string)$stripe_session->id;
	$record = ShoppingCart::recorded_payment($session_id);
	if (!$record || ($record['gateway'] ?? '') !== 'stripe_checkout') {
		return $unmatched('Stripe Checkout session', $session_id . ' (matches no open checkout record)');
	}
	// The session was made for whoever was signed in then; Stripe says so too.
	$reference_user = (string)($stripe_session->client_reference_id ?? '');
	if ($reference_user !== (string)($record['payer_user_id'] ?? '')) {
		return $unmatched('Stripe Checkout session', $session_id . ' (client_reference_id differs from the record)');
	}
	$record_cart = ShoppingCart::hydrate($record);
	$recorded = is_array($record['items'] ?? null) ? count($record['items']) : 0;
	if ($recorded === 0 || count($record_cart->items) !== $recorded) {
		return $unmatched('Stripe Checkout session', $session_id . ' (a recorded line no longer loads)');
	}
	return array(
		'service'      => 'stripe_checkout',
		'ref'          => $session_id,
		'lock_ref'     => $session_id,
		'record'       => $record,
		'cart'         => $record_cart,
		'order_fields' => array(
			'ord_stripe_session_id'        => $session_id,
			'ord_stripe_payment_intent_id' => $stripe_session->payment_intent ?? null,
			'ord_payment_method'           => 'stripe_checkout',
		),
		'stripe_subscription_id' => $stripe_session->subscription ?? null,
		'stripe_customer'        => $stripe_session->customer ?? null,
	);
}

/**
 * Complete a paid Stripe Checkout session from Stripe's webhook, for a buyer
 * who has not come back (or before they do). Runs under the session's payment
 * lock, which the return shares. A session it cannot complete is left to the
 * caller, which reports its payment.
 *
 * @return string|null null when completion was run, else why it could not be
 */
function cart_charge_complete_from_webhook($stripe_session): ?string {
	$row = GatewayPaymentRecord::GetByRef((string)$stripe_session->id);
	if ($row && $row->get('gpr_state') === GatewayPaymentRecord::STATE_REFUSED) {
		return 'refused after payment already';
	}
	$why = null;
	$return = _cart_charge_stripe_checkout_return($stripe_session, function ($what, $detail) use (&$why) {
		$why = $detail;
		return null;
	});
	if ($why !== null || !is_array($return)) {
		return $why ?? 'no checkout record';
	}
	$return['background'] = true;
	_cart_charge_run(array(), $return);
	return null;
}

/**
 * The buyer's browser, back at the cart or the checkout after a card payment
 * their bank confirmed was completed without it (by the webhook): the cart is
 * emptied of what was paid for and the confirmation shown, as their own
 * return would have done. Null when there is nothing of the kind.
 */
function cart_charge_settle_completed_card(): ?LogicResult {
	$pending = _cart_charge_card_pending(null, true);
	if (!$pending) {
		return null;
	}
	$ref = (string)($pending['state']['awaiting'] ?? '');
	$order = new Order((int)($pending['order_id'] ?? 0), TRUE);
	if ($ref === '' || !$order->key || !$order->is_fulfilled()) {
		return null;
	}
	_cart_charge_card_pending(null);
	return _cart_charge_show_completed($ref);
}

/**
 * Complete a card checkout (the on-page form) from Stripe's webhook: the buyer
 * confirmed the payment with their bank, Stripe charged the subscription's
 * first invoice, and the browser has not posted back. $ref is what the bank
 * was asked to confirm (the subscription's id), the key the stop for the bank
 * recorded the cart under. Runs under that payment's lock, which the buyer's
 * own return shares, so one of the two completes the order.
 *
 * @return string|null null when completion was run, else why there was nothing to complete
 */
function cart_charge_complete_card_from_webhook(string $ref): ?string {
	$record = ShoppingCart::recorded_payment($ref);
	if (!$record || ($record['gateway'] ?? '') !== 'stripe_regular' || !is_array($record['card'] ?? null)) {
		return 'no open card checkout record';
	}
	$record_cart = ShoppingCart::hydrate($record);
	$recorded = is_array($record['items'] ?? null) ? count($record['items']) : 0;
	if ($recorded === 0 || count($record_cart->items) !== $recorded) {
		return 'a recorded line no longer loads';
	}
	return Order::with_payment_lock($ref, function () use ($ref, $record, $record_cart) {
		// Read again under the lock: the buyer's return may have spent it.
		if (ShoppingCart::recorded_payment($ref) === null) {
			return 'completed by the buyer\'s return';
		}
		_cart_charge_run(array(), array(
			'service'      => 'stripe_regular',
			'ref'          => $ref,
			'lock_ref'     => $ref,
			'record'       => $record,
			'cart'         => $record_cart,
			'card'         => $record['card'],
			'order_fields' => array(),
			'background'   => true,
		));
		return null;
	});
}

/**
 * Start a hosted Stripe Checkout payment, from its button's POST: the cart is
 * checked as the checkout page checked it, the session made at Stripe and
 * recorded (ShoppingCart::record_payment()), and the buyer sent to Stripe's
 * page. A cart changed since the page was shown is shown again instead.
 */
function _cart_charge_start_hosted_checkout(): LogicResult {
	$cart = ShoppingCart::current();
	if ((string)($_POST['cart_cs'] ?? '') !== $cart->get_hash()) {
		return _checkout_error('Your cart changed since this page was shown. Please review it and pay again.');
	}
	if (($refusal = $cart->payment_start_refusal()) !== null) {
		return _checkout_error($refusal);
	}
	$stripe_helper = _cart_charge_gateway('StripeHelper');
	$session = SessionControl::get_instance();
	try {
		$create_list = $stripe_helper->build_checkout_item_array($cart,
			$session->get_user_id() ? new User($session->get_user_id(), TRUE) : NULL);
		$stripe_session = $stripe_helper->create_stripe_checkout_session($create_list);
	} catch (Exception $e) {
		error_log('cart_charge: starting a Stripe Checkout session failed: ' . $e->getMessage());
		return _checkout_error("We couldn't start the payment. Please try again.");
	}
	$cart->record_payment((string)$stripe_session->id, 'stripe_checkout');
	return LogicResult::redirect((string)$stripe_session->url);
}

/**
 * Whether this request is a payment gateway sending the buyer back: Stripe
 * Checkout's success_url (?session_id=) or PayPal's return (?id= for an order,
 * ?subscription= for a subscription). The handler verifies each with the
 * gateway before it persists anything.
 */
function _cart_charge_is_gateway_return(): bool {
	$settings = Globalvars::get_instance();
	if ($settings->get_setting('checkout_type') == 'stripe_checkout' && !empty($_GET['session_id'])) {
		return true;
	}
	if ($settings->get_setting('use_paypal_checkout') && (!empty($_GET['id']) || !empty($_GET['subscription']))) {
		return true;
	}
	return false;
}

/**
 * Who is behind the checkout's writes, and so which marker they run under.
 *
 * None of them can be checked as the buyer. A guest buyer has no session
 * identity at all (the account is made here, from the billing email); a gift's
 * order line, registration and tier belong to the recipient; and what a
 * purchase grants (a tier, an ownership, an event seat, a coupon use, a
 * product's remaining count, the version's Stripe price) is the payment's to
 * grant, not something a member's level lets them write. The authority is the
 * checkout's own rules (the cart is this session's; coupons, ownership,
 * availability and the recipients checked before any money moves) and the
 * payment itself, verified with the gateway or charged here.
 *
 *  - The gateway's return (a GET the gateway's redirect makes) persists the
 *    gateway's verified result: server_initiated_write().
 *  - The buyer's own POST (a card charge, or a free order from the billing
 *    form) runs inside rule_checked_write(), which keeps the page-view guard.
 *  - Any other GET is a link, not a checkout, and persists nothing.
 */
function cart_charge_logic(array $input): LogicResult{
	$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
	$page_view = ($method === 'GET' || $method === 'HEAD');
	$run = function () use ($input) { return _cart_charge_run($input); };

	if (_cart_charge_is_gateway_return()) {
		return SystemBase::server_initiated_write($run);
	}
	if ($page_view) {
		return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
	}
	return SystemBase::rule_checked_write($run);
}

/**
 * The charge. $return is a gateway return already verified by
 * _cart_charge_verify_return(); the run for it holds that payment's lock
 * (Order::with_payment_lock()), so the return and the gateway's webhook, or
 * the same return followed twice, make and complete one order.
 */
function _cart_charge_run(array $input, ?array $return = null): LogicResult{

	require_once(PathHelper::getIncludePath('plugins/store/includes/ShoppingCart.php'));
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/EmailTemplateRenderer.php'));
	require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
	require_once(PathHelper::getIncludePath('data/groups_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
	require_once(PathHelper::getIncludePath('data/phone_numbers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/coupon_codes_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/coupon_code_uses_class.php'));
	require_once(PathHelper::getIncludePath('data/notifications_class.php'));
	
			
	$page_vars = array();

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;

	// Set once the charge is under way; the catch below reads them to take
	// back what a failed checkout had started.
	$payment_refused = null;
	$stripe_subscriptions = array();
	$card_intent = null;

  try {

	if(!$settings->get_setting('products_active')){
		return _checkout_error('Purchasing is currently unavailable. Please try again later.');
	}

	// The checkout page asks a signed-in buyer with no email to add one; this holds
	// the same rule for a charge that reaches here another way. A gateway's
	// return is for the payer of record, whoever this browser is signed in as.
	if($return === null && !_cart_charge_is_gateway_return()
		&& $session->get_user_id() && !(new User($session->get_user_id(), TRUE))->get('usr_email')){
		return User::add_email_first(User::CHECKOUT_NEEDS_EMAIL);
	}
	
	$currency_code = $settings->get_setting('site_currency');
	$page_vars['currency_code'] = $currency_code;
	$currency_symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));
	$page_vars['currency_symbol'] = $currency_symbol;

	


	// A gateway's return completes the payment the checkout page recorded,
	// from that record: verified with the gateway first, writing nothing, and
	// then under the payment's lock.
	if($return === null && _cart_charge_is_gateway_return()){
		$verified = _cart_charge_verify_return($settings);
		if($verified instanceof LogicResult){
			return $verified;
		}
		return Order::with_payment_lock($verified['lock_ref'], function () use ($input, $verified) {
			return _cart_charge_run($input, $verified);
		});
	}

	if($return === null && !empty($_POST['start_hosted_checkout']) && $settings->get_setting('checkout_type') == 'stripe_checkout'){
		return _cart_charge_start_hosted_checkout();
	}

	// Who the completion is for. The buyer's own POST, or a gateway's return
	// in the browser session that started the payment, acts in that session:
	// a new account is signed in, the live cart emptied. A return that lands in
	// another browser session, or the gateway's webhook, completes the order
	// for the payer of record and touches no session.
	$in_buyers_session = ($return === null)
		|| (empty($return['background']) && !empty($return['record']['row']) && $return['record']['row']->started_in_this_session());

	$existing_order = null;
	// A card checkout the buyer's bank asked to confirm comes back here once
	// the checkout page has run that step; it carries on with the order and
	// the Stripe objects it already made.
	$card_resume = null;
	$card_background = ($return !== null && $return['service'] === 'stripe_regular');
	if($return === null && !empty($_POST['card_payment_confirm'])){
		$card_resume = _cart_charge_card_pending(null, true);
		if(!$card_resume){
			return _checkout_error('That payment confirmation is no longer open. Nothing was charged; please try again.');
		}
		// The payment's lock, which Stripe's webhook shares: whichever of the
		// buyer's return and the webhook arrives second finds the order made.
		$card_lock_ref = (string)($card_resume['state']['awaiting'] ?? '');
		if($card_lock_ref !== '' && empty($input['_card_locked'])){
			return Order::with_payment_lock($card_lock_ref, function () use ($input) {
				return _cart_charge_run($input + array('_card_locked' => 1));
			});
		}
		$existing_order = new Order((int)$card_resume['order_id'], TRUE);
		if(!$existing_order->key || $existing_order->is_fulfilled()){
			_cart_charge_card_pending(null);
			// Completed already (the webhook got here first): its receipt is shown.
			return $card_lock_ref !== '' ? _cart_charge_show_completed($card_lock_ref) : LogicResult::redirect(StoreAddress::get('cart', 'confirm'));
		}
	}
	if($card_background){
		// Stripe's webhook, for a card payment whose buyer confirmed with their
		// bank and has not come back (cart_charge_complete_card_from_webhook()):
		// it carries on exactly as the buyer's return would, from the record.
		$card_resume = $return['card'];
		$existing_order = new Order((int)$card_resume['order_id'], TRUE);
		if(!$existing_order->key || $existing_order->is_fulfilled()){
			return LogicResult::redirect(StoreAddress::get('cart', 'confirm'));
		}
		$cart = $return['cart'];
	}
	else if($return !== null){
		// Under the lock: a return that got here first has completed it.
		if($return['service'] === 'stripe_checkout'){
			$existing_order = Order::GetByStripeSession($return['ref']);
			if($existing_order && $existing_order->is_fulfilled()){
				return _cart_charge_show_completed($return['ref']);
			}
		}
		else{
			foreach(new MultiOrder(array('ord_paypal_order_id' => $return['lock_ref'])) as $used_order){
				if($used_order->is_fulfilled()){
					return _cart_charge_show_completed($return['ref']);
				}
				$existing_order = $used_order;
			}
		}
		$cart = $return['cart'];
	}
	else{
		$cart = ShoppingCart::current();
		// Before anything reads the cart: one emptied meanwhile has no lines,
		// total or billing details to carry the payment on with.
		if($card_resume && $card_resume['cart_hash'] !== $cart->get_hash()){
			return _cart_charge_cart_changed($card_resume, $existing_order, (string)$currency_code);
		}
	}
	$page_vars['cart'] = $cart;
	$charge_total = $cart->get_total();

	// On a gateway's return the buyer has already paid: a refusal from here
	// on lands where no second payment is offered.
	$refuse = function (string $message, ?string $buyer_message = null) use ($return) {
		if($return === null){
			return _checkout_error($message);
		}
		return _cart_charge_refused_after_payment($return, $message, $buyer_message);
	};

	// A free order completes from the checkout's billing form, posted here
	// with the billing details. Only a cart with nothing to pay completes so.
	if($return === null && !empty($_POST['complete_order'])){
		if($charge_total > 0){
			return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
		}
		if(!empty($_POST['billing_email'])){
			$cart->determine_billing_user($_POST, false);
		}
	}
	


	$stripe_helper = null;
	$stripe_customer_id = null;
	if($charge_total){
		if($settings->get_setting('use_paypal_checkout')){
			$paypal = _cart_charge_gateway('PaypalHelper');
			$page_vars['paypal_helper'] = $paypal;
		}
		if($settings->get_setting('checkout_type') != 'none'){
			$stripe_helper = _cart_charge_gateway('StripeHelper');
		}
	}

	$receipts = array();
	$line_summaries = array();
	$applied_coupon_codes = array();
	
	
	if(!$cart->items){
		// A second press of Pay finds the cart its first press paid for: the
		// receipt answers it. With no receipt, or one from before this cart was
		// filled, the cart was emptied elsewhere. A gateway's return has paid.
		if($return === null && (!$cart->last_receipt || $cart->filled_since_receipt)){
			return _checkout_error('Your cart was emptied before you paid, perhaps in another tab. You have not been charged. Add your items again to buy them.');
		}
		return LogicResult::redirect(StoreAddress::get('cart', 'confirm'));
	}
	
	//DEBUG
	/*
	foreach($cart->get_items() as $key => $cart_item) {
		print_r($cart_item);
	}
	*/


	//HANDLE THE BILLING USER
	// On a gateway's return, the billing details are the ones the payment was
	// recorded with, and "who was signed in" is who was when it was made.
	$billing_details = ($return !== null) ? (array)($return['record']['billing_user'] ?? array()) : (array)$cart->billing_user;
	$payer_session_user = ($return !== null) ? ($return['record']['payer_user_id'] ?? null) : $session->get_user_id();
	$billing_user = User::GetByEmail($billing_details['billing_email'] ?? '');
	if ($billing_user && $billing_user->get('usr_delete_time')) {
		return $refuse(User::CLOSED_ACCOUNT_MESSAGE);
	}
	// Paying as an account that already exists needs that account's sign-in,
	// as the checkout page says: the charge, its Stripe customer and the order
	// are written to that account. A guest's checkout makes a new one. The
	// checkout page offers no payment until then, so a gateway's record that
	// names another account than the one signed in when it was made (an
	// account made from that email since) is not completed: the buyer has
	// paid, so they are told to contact the site, and it is logged.
	if($billing_user && $billing_user->needs_sign_in_by($payer_session_user)){
		if($return !== null){
			return $refuse('records billing as account ' . $billing_user->key . ' but was made by '
				. ($payer_session_user ? 'account ' . $payer_session_user : 'a guest'),
				'Your payment was received, but ' . $billing_user->get('usr_email')
				. ' belongs to an account you were not logged in to when you paid.');
		}
		return _checkout_error('An account already uses ' . $billing_user->get('usr_email')
			. '. Log in to check out with it.');
	}
	// Before any account is made: for how many people the order is, or makes
	// an account that no payment has been taken for yet.
	$unpaid = ($return === null && $card_resume === null && $charge_total > 0);
	if($unpaid && ($too_many = $cart->unpaid_account_refusal()) !== null){
		return _checkout_error($too_many);
	}
	if($return === null && $card_resume === null && !($charge_total > 0)){
		// Only a proven address is the buyer's own: a guest's checkout signs them
		// in as whatever address they typed.
		$buyer = $session->get_user_id() ? new User($session->get_user_id(), TRUE) : null;
		$own_email = $buyer && $buyer->get('usr_email_is_verified') ? (string)$buyer->get('usr_email') : '';
		if(($too_many = $cart->free_order_refusal($own_email)) !== null){
			return _checkout_error($too_many);
		}
	}
	if(!$billing_user){
		$user_data = array(
			'usr_first_name' => $billing_details['billing_first_name'] ?? '',
			'usr_last_name' => $billing_details['billing_last_name'] ?? '',
			'usr_email' => $billing_details['billing_email'] ?? '',
		);
		if($unpaid && ($too_many = ShoppingCart::unpaid_accounts_refusal(1)) !== null){
			return _checkout_error($too_many);
		}
		// Without mail: that goes when the order has gone through
		// (_cart_charge_account_mail()). Nor is the browser signed in yet where
		// the site takes no sign-ups: paying is what lets this person in, below.
		$billing_user = User::CreateCompleteNew($user_data, false, $in_buyers_session, false);
		$made_billing_user = true;
		if(!$billing_user){
			return $refuse("We couldn't create your account. Please check your information and try again.");
		}
		if($unpaid){
			ShoppingCart::count_unpaid_account($billing_user);
		}
		// Implicit consent was shown under the Continue button on the cart billing form.
		$billing_user->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
		$billing_user->save();
		if($in_buyers_session && !$billing_user->waits_for_sign_ups()){
			$_SESSION['terms_accepted'] = true;
		}
	}
	
	// A free cart with no subscription never reaches a gateway, so it makes no
	// Stripe customer either, and completes where Stripe is not set up.
	if(($settings->get_setting('checkout_type') == 'stripe_regular' || $settings->get_setting('checkout_type') == 'stripe_checkout')
			&& ($charge_total > 0 || $cart->get_num_recurring() > 0)){
		$stripe_helper = _cart_charge_gateway('StripeHelper');
		if(!empty($return['stripe_customer'])){
			$stripe_helper->record_checkout_customer($billing_user, $return['stripe_customer']);
		}
		$stripe_customer_id = $stripe_helper->get_or_create_stripe_customer($billing_user);
	}

	
	//A card checkout carrying on after the bank's confirmation passed every
	//check below on its first pass, for this same cart (its hash is checked
	//against the one it paid for); money may have moved since, so a refusal
	//here would turn the buyer away without taking it back.
	$resuming_card = ($card_resume !== null);

	//CHECK THE COUPON CODES BEFORE WE CHARGE
	foreach(($resuming_card ? array() : $cart->coupon_codes) as $coupon_code_name){
		$coupon_code_test = CouponCode::GetByColumn('ccd_code', trim($coupon_code_name));
		// A code deleted since it went into the cart finds no coupon at all.
		if(!$coupon_code_test || !$coupon_code_test->is_valid()){
			return $refuse("One of your coupon codes is no longer valid. Please remove it and try again.");
		}

	}

	//PHASE 1 of cart_charge_atomicity: pre-charge user resolution.
	//Resolve every per-line recipient user *before* the charge so any user-
	//creation validation error surfaces to /cart without touching the customer's
	//card. send_emails=false here leaves the activation email to the post-charge
	//work, sent with the receipts (_cart_charge_account_mail()), so a declined or abandoned
	//checkout never emails the recipient.
	$resolved_users = array();
	foreach($cart->items as $key => $cart_item) {
		list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
		if(!empty($data['email'])){
			$existing_user = User::GetByEmail($data['email']);
			if ($existing_user && $existing_user->get('usr_delete_time')) {
				return $refuse($data['email'] . ': ' . User::CLOSED_ACCOUNT_MESSAGE);
			}
			if($existing_user){
				$resolved_users[$key] = $existing_user;
			}
			else {
				if($unpaid && ($too_many = ShoppingCart::unpaid_accounts_refusal(1)) !== null){
					return _checkout_error($too_many);
				}
				try {
					$user_data = array(
						'usr_first_name' => $data['full_name_first'],
						'usr_last_name' => $data['full_name_last'],
						'usr_email' => $data['email'],
					);
					$resolved_users[$key] = User::CreateCompleteNew($user_data, false, false, false);
					if($unpaid){
						ShoppingCart::count_unpaid_account($resolved_users[$key]);
					}
				}
				catch (Exception $e) {
					error_log("Pre-charge user resolution failed for cart line {$key} ({$data['email']}): " . $e->getMessage());
					return $refuse("We couldn't create an account for " . $data['email'] . ". Please check the recipient details and try again.");
				}
			}
		}
		else {
			$resolved_users[$key] = $billing_user;
		}
	}

	//Source exclusivity, pre-charge: a recipient whose active tier subscription
	//is billed through the App Store or Google Play can't start a web-billed
	//tier — they must cancel in the store first. A subscription that grants no
	//tier (hosting, our services) is not part of the rule. Surfaces before any
	//card charge.
	require_once(PathHelper::getIncludePath('plugins/store/includes/TierBilling.php'));
	foreach(($resuming_card ? array() : $cart->items) as $key => $cart_item) {
		list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
		if($product_version->is_subscription() && $product->get('pro_sbt_subscription_tier_id')){
			$conflict = TierBilling::sourceConflict($resolved_users[$key]->key, 'stripe');
			if ($conflict !== null && in_array($conflict, array('app_store', 'play_store'))) {
				return $refuse('This subscription is billed through ' . TierBilling::sourceLabel($conflict)
					. '. Cancel it in the app or your store account settings before subscribing here.');
			}
		}
	}

	//Fulfillment availability, pre-charge: anything with a finite supply gets to
	//refuse while the purchase can still be declined for free. fulfill() runs
	//only after payment succeeds, so a refusal there would mean the buyer has
	//already been charged for something that cannot be delivered. What the cart
	//takes of a limited supply (an event's places) is held from here until its
	//lines are written, so another buyer paying now does not take it too
	//(LimitedSupply); every way out of this function lets it go.
	//
	//Asked only while declining IS free. On a gateway's return (a hosted Stripe
	//Checkout session, a captured PayPal order or subscription) the buyer has
	//already paid; a refusal here would send them back to /checkout with an
	//error and leave a paid order with no items and nobody told. The checkout
	//page asked before it offered that payment; a line that went bad in
	//between is fulfill()'s to report ('problem').
	$money_moved = ($return !== null || $resuming_card);
	if(!$money_moved){
		$unavailable = LimitedSupply::hold($cart);
		if($unavailable !== null){
			return _checkout_error($unavailable);
		}
		if(($card_refusal = $cart->card_checkout_refusal()) !== null){
			return _checkout_error($card_refusal);
		}
	}

	//Ownership, pre-charge: the store will not charge an account for something
	//it already owns. This is the authoritative guard — the product page and
	//the cart refuse earlier for a better experience, but a replayed URL or a
	//guest who resolves to an existing account mid-checkout is caught here,
	//before any payment call. Checked against the user the payment-time
	//recorder would credit, so a gift to an owner is refused too.
	//
	//A refusal is a refusal, never a discount: no branch below reprices.
	foreach(($resuming_card ? array() : $cart->items) as $key => $cart_item) {
		list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
		$ownership_tag = trim((string)$product->get('pro_ownership_tag'));
		if($ownership_tag === '' || $product_version->is_subscription() || Ownership::is_each_tag($ownership_tag)){
			continue;
		}
		$ownership_candidate = $resolved_users[$key];
		if(Ownership::user_owns($ownership_candidate->key, $ownership_tag)){
			return $refuse('"' . $product->get('pro_name') . '" is already owned by '
				. $ownership_candidate->get('usr_email')
				. '. Remove it from your cart to continue.');
		}
	}

	//THE ORDER, made once every check before the charge has passed. A
	//payment's order may already exist: the Stripe webhook makes it (PAID,
	//no lines) when Stripe reports the session complete, and a return that
	//saved its order but stopped before its lines left one. The return
	//completes that order rather than making another.
	$order = $existing_order ?: new Order(NULL);
	if(StripeHelper::isTestMode()){
		$order->set('ord_test_mode', true);
	}
	$order->set('ord_usr_user_id', $billing_user->key);
	$order->set('ord_total_cost', $cart->get_total());
	if(!$order->key){
		$order->set('ord_timestamp', 'now()');
	}
	$order->set('ord_raw_cart', print_r($cart, true));
	$order->set('ord_serialized_cart', serialize($cart->get_items_generic()));
	if(!$order->key){
		$order->set('ord_status', Order::STATUS_UNPAID);
	}
	$order->prepare();
	$order->save();
	$order->load();

	//A card payment refused before the checkout completed: the order records
	//why, any subscription already made for it is taken back, and the buyer
	//is sent back to /checkout with the reason and what happened to any money
	//taken. A take-back that fails leaves money with us, so the operator is
	//told. $declined is false when no card was tried (Stripe out of reach):
	//that is not reported as a failed payment.
	$stripe_subscriptions = array();
	$card_intent = null;
	$payment_refused = function (string $message, bool $declined = true) use ($order, $billing_user, &$stripe_subscriptions, &$card_intent, &$stripe_helper, $currency_code) {
		_cart_charge_card_pending(null);
		$intent = $card_intent;
		$made = $stripe_subscriptions;
		$card_intent = null;
		$stripe_subscriptions = array();
		return _cart_charge_take_back($order, $billing_user, $stripe_helper, $intent, $made, (string)$currency_code, $message, $declined);
	};

	$payment_service = '';
	$payment_method_id = null;
	if($charge_total > 0){
		if($return !== null && !$card_background){
			// Verified with the gateway before anything was written
			// (_cart_charge_verify_return()); its amount is the record's.
			foreach($return['order_fields'] as $order_column => $order_value){
				if($order_value !== null){
					$order->set($order_column, $order_value);
				}
			}
			$order->set('ord_status', Order::STATUS_PAID);
			$order->save();
			$payment_service = $return['service'];
		}
		else if($card_background || $settings->get_setting('checkout_type') == 'stripe_regular'){

			//THE CARD. The form posts a PaymentMethod (stripePaymentMethod);
			//a token (stripeToken) still arrives from a page loaded before the
			//form changed, and is made into one. A checkout carrying on after
			//the bank's confirmation already saved its card.
			if(!$card_resume){
				$payment_method_id = trim((string)($_POST['stripePaymentMethod'] ?? ''));
				try {
					if($payment_method_id === '' && !empty($_REQUEST['stripeToken'])){
						$payment_method_id = $stripe_helper->payment_method_from_token((string)$_REQUEST['stripeToken']);
					}
					if($payment_method_id === ''){
						$order->set('ord_status', Order::STATUS_ERROR);
						$order->set('ord_error', 'No card was submitted (the browser ran no JavaScript, or the page was not https).');
						$order->save();
						return _checkout_error("Your credit card information could not be submitted. Please make sure you are using a secure connection (https) and that JavaScript is enabled.");
					}
					$payment_method_id = $stripe_helper->attach_card($payment_method_id, $stripe_customer_id);
				}
				catch (SystemDisplayableError $e) {
					return $payment_refused($e->getMessage());
				}
				catch (StripeHelperException $e) {
					return $payment_refused("We couldn't reach our card processor. Please try again in a few minutes.", false);
				}
			}
			$order->set('ord_payment_method', 'stripe');
			$order->save();
			$payment_service = 'stripe_regular';
		}
		else{		
			return _checkout_error("We couldn't process your payment. Please try again or contact support.");
		}
	}
	else{
		
		$order->set('ord_status', Order::STATUS_PAID);
		$order->set('ord_payment_method', 'free');
		$order->save();
		$payment_service = 'none';
	}
	
	//REFRESH THE ORDER 
	$order->load();

	//THE CARD PAYMENT (stripe_regular), one sequence that can stop for the
	//buyer's bank and carry on:
	//  1. the one-time lines are AUTHORIZED, not charged; with a subscription
	//     to follow, the bank's confirmation also covers charging the card
	//     again without the buyer;
	//  2. the subscription is made (off-session after step 1), and kept only
	//     when live: Stripe answers a declined first invoice with an
	//     'incomplete' subscription, not an error;
	//  3. the authorization is CAPTURED, last, so nothing is taken for the
	//     one-time lines unless the subscription went through.
	//Where the bank asks the buyer to confirm (3-D Secure), what was made is
	//kept in the session (_cart_charge_card_pending()) and the buyer goes back
	//to /checkout, where Stripe.js runs the step and posts back to carry on.
	//A buyer who never comes back is charged nothing: an authorization never
	//captured lapses and an incomplete subscription expires. Every refusal
	//takes back what was made ($payment_refused).
	if($payment_service == 'stripe_regular'){
		$card_state = array('intent' => null, 'subscriptions' => array(), 'awaiting' => null);
		try {
			if($card_resume){
				$card_state = $card_resume['state'];
				if($card_state['intent']){
					$card_intent = $stripe_helper->get_card_payment($card_state['intent']);
				}
				foreach($card_state['subscriptions'] as $key => $subscription_id){
					$stripe_subscriptions[$key] = $stripe_helper->get_regular_subscription($subscription_id);
				}
				if(!$card_background){
					_cart_charge_card_pending(null);
				}
			}

			// What the bank was asked to confirm last time, if it still asks.
			$stop_for_bank = function ($object_id, $client_secret) use (&$card_state, $order, $cart, $card_resume, $payment_refused) {
				if($card_resume && $card_state['awaiting'] === $object_id){
					return $payment_refused('Your bank did not confirm the payment. Please try again or use another card.');
				}
				$card_state['awaiting'] = $object_id;
				_cart_charge_card_pending(array(
					'order_id'      => $order->key,
					'cart_hash'     => $cart->get_hash(),
					'state'         => $card_state,
					'client_secret' => $client_secret,
					'time'          => time(),
				));
				// And outside the session (never the client secret): a buyer who
				// confirms with their bank and whose browser never posts back is
				// charged by Stripe all the same, so the webhook completes the
				// order from this record (cart_charge_complete_card_from_webhook()).
				$cart->record_payment((string)$object_id, 'stripe_regular', array('card' => array(
					'order_id'  => (int)$order->key,
					'cart_hash' => $cart->get_hash(),
					'state'     => $card_state,
				)));
				return LogicResult::redirect(StoreAddress::get('cart', 'checkout'));
			};

			// 1. The one-time lines, authorized. Their names, not a
			// subscription's, go on the statement.
			$one_time_total = $cart->get_non_recurring_total();
			if($one_time_total > 0){
				if(!$card_intent){
					$stripe_item_list = array();
					foreach($cart->items as $key => $cart_item) {
						list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
						if(!$product_version->is_subscription()){
							$stripe_item_list[] = mb_substr($product->get('pro_name').' '.$product_version->get('prv_version_name'), 0, 40) .' ('.$quantity.') - '. ($price - $discount);
						}
					}
					$card_intent = $stripe_helper->authorize_card_payment($one_time_total, $stripe_customer_id, $payment_method_id,
						implode(', ', $stripe_item_list), $order, $billing_user, (bool)$cart->get_num_recurring());
					$card_state['intent'] = $card_intent->id;
				}
				if($card_intent->status === 'requires_action'){
					return $stop_for_bank($card_intent->id, $card_intent->client_secret);
				}
				if(!in_array($card_intent->status, array('requires_capture', 'succeeded'), true)){
					return $payment_refused(StripeHelper::card_payment_refusal($card_intent));
				}
				// Back from the bank. Nothing was held while the buyer was there,
				// and nothing is charged until the capture (or a subscription) below:
				// asked again, while declining is still free.
				if($resuming_card && !$stripe_subscriptions && $card_intent->status === 'requires_capture'
					&& ($unavailable = LimitedSupply::hold($cart)) !== null){
					return $payment_refused($unavailable, false);
				}
			}

			// 2. The subscription.
			foreach($cart->items as $key => $cart_item) {
				list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
				if(!$product_version->is_subscription()){
					continue;
				}
				if(!isset($stripe_subscriptions[$key])){
					// A discounted line is billed at a Stripe price of its own;
					// the version's stored price stays its own amount.
					$stripe_price = $stripe_helper->get_or_create_price($product_version, $price - $discount);
					$stripe_subscriptions[$key] = $stripe_helper->create_regular_subscription($stripe_price, $product_version, $order,
						$billing_user, $stripe_customer_id, $one_time_total > 0);
					$card_state['subscriptions'][$key] = $stripe_subscriptions[$key]->id;
				}
				$made_subscription = $stripe_subscriptions[$key];
				$first_intent = StripeHelper::regular_subscription_intent($made_subscription);
				if(!in_array($made_subscription->status, array('active', 'trialing'), true)
					&& $first_intent && $first_intent->status === 'succeeded'){
					// Paid at the bank a moment ago; Stripe moves it to active
					// as the invoice settles. Read it again once.
					$stripe_subscriptions[$key] = $made_subscription = $stripe_helper->get_regular_subscription($made_subscription->id);
				}
				if(in_array($made_subscription->status, array('active', 'trialing'), true)
					|| ($first_intent && $first_intent->status === 'succeeded')){
					continue;
				}
				if($first_intent && $first_intent->status === 'requires_action'){
					return $stop_for_bank($made_subscription->id, $first_intent->client_secret);
				}
				return $payment_refused(StripeHelper::regular_subscription_refusal($made_subscription));
			}

			// 3. The one-time lines, captured.
			if($card_intent && $card_intent->status === 'requires_capture'){
				$card_intent = $stripe_helper->capture_card_payment($card_intent->id);
			}
		}
		catch (SystemBaseException $e) {
			// A declined authorization or capture, a refused subscription, a
			// price that could not be found or made.
			return $payment_refused($e->getMessage());
		}
		catch (StripeHelperException $e) {
			error_log("Stripe configuration error during payment: " . $e->getMessage());
			$support_email = $settings->get_setting('defaultemail');
			return $payment_refused("Your payment could not be processed. Please try again or contact support" . ($support_email ? " at $support_email" : "") . ".", false);
		}

		//PAID. Phase 2 of cart_charge_atomicity: marked PAID the moment the
		//money is taken, before any line is written.
		if($card_intent){
			$order->set('ord_stripe_payment_intent_id', $card_intent->id);
			if(!empty($card_intent->latest_charge)){
				$order->set('ord_stripe_charge_id', $card_intent->latest_charge);
			}
		}
		$order->set('ord_status', Order::STATUS_PAID);
		$order->save();
	}




	// =========================================================================
	// PHASE 3 of cart_charge_atomicity: post-charge work as a two-pass restructure.
	//   Pass 1: data persistence (must succeed for the line to be "real")
	//   R1/R2/R3: send receipts referencing pass-1 data
	//   Pass 2: best-effort side effects (failure does not block receipts)
	// All wrapped in an inner try/catch. On exception: log to ord_error, notify
	// ops, render the success page anyway. Order is already PAID (Phase 2)
	// before we enter this block, so a partial failure leaves the customer with
	// a confirmed payment and the operator with a worklist via /plugins/store/admin/admin_orders.
	// =========================================================================
	$r1_already_sent = false;
	$confirmation_surveys = array();
	$problems = array();   // sentences for the operator about what was delivered

	// Paying lets its people sign in, whether or not the site takes sign-ups:
	// the buyer, and each person a line that cost money is for. Here and not
	// where the accounts are made, which is before the card is charged; and
	// never for what was free, which anyone can order.
	$let_in = array();   // the accounts that could not be signed in to until now
	if($payment_service !== 'none'){
		$paid_for = array($billing_user);
		foreach($cart->items as $key => $cart_item){
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			if($price - $discount > 0){
				$paid_for[] = $resolved_users[$key];
			}
		}
		try {
			foreach($paid_for as $person){
				$waited = $person->waits_for_sign_ups();
				if($person->let_in() && $waited){
					$let_in[(int)$person->key] = true;
				}
			}
			// The account this checkout made, as one made on a site that takes
			// sign-ups was signed in when it was made.
			if(!empty($made_billing_user) && $in_buyers_session && !$session->get_user_id()){
				$session->store_session_variables($billing_user);
			}
		}
		catch (Throwable $let_in_e) {
			error_log("Order {$order->key}: the people it is for could not be let in: " . $let_in_e->getMessage());
			$problems[] = 'The people this order is for may not be able to sign in. Their user pages say so, and have a button for it.';
		}
	}

	$send_r1_r2_r3 = function() use (&$line_summaries, &$applied_coupon_codes, &$billing_user, &$order, &$currency_symbol, $resolved_users, $let_in) {
		$applied_coupon_codes_list = array_keys($applied_coupon_codes);

		// Before the receipts, the accounts this checkout made: the buyer's, and
		// that of each person a line is for. Here and not earlier, because a mail
		// server that does not answer must not keep a paid order from its lines.
		ShoppingCart::accounts_paid_for(array_merge(array($billing_user), $resolved_users));
		_cart_charge_account_mail($billing_user, true, isset($let_in[(int)$billing_user->key]));
		unset($let_in[(int)$billing_user->key]);
		foreach ($resolved_users as $line_user) {
			_cart_charge_account_mail($line_user, false, isset($let_in[(int)$line_user->key]));
			unset($let_in[(int)$line_user->key]);
		}

		$build_line_for_template = function($summary, $for_billing_view) {
			$line = array(
				'product_name' => $summary['product_name'],
				'quantity' => $summary['quantity'],
				'outcome' => $summary['outcome'],
				'is_gift_to' => null,
				'event_name' => $summary['event_name'],
				'digital_link' => $summary['digital_link'],
				'event_list' => is_array($summary['event_list']) ? implode('<br>', $summary['event_list']) : null,
				'subscription_active' => ($summary['outcome'] === 'subscription'),
			);
			if ($for_billing_view) {
				$line['price'] = $summary['price'];
				if ($summary['is_gift']) {
					$line['is_gift_to'] = $summary['recipient_email'];
				}
			}
			return $line;
		};

		// --- R1: default order receipt to billing user ----------------------
		if (!empty($line_summaries)) {
			$billing_lines = array();
			foreach ($line_summaries as $summary) {
				$billing_lines[] = $build_line_for_template($summary, true);
			}
			$billing_fill = array(
				'recipient' => $billing_user->export_as_array(),
				'is_billing' => true,
				'order' => $order->export_as_array(),
				'order_total' => $order->get('ord_total_cost'),
				'currency_symbol' => $currency_symbol,
				'line_items' => $billing_lines,
				'coupon_codes_used' => $applied_coupon_codes_list,
			);
			try {
				EmailSender::sendTemplate('purchase_receipt_default', $billing_user->get('usr_email'), $billing_fill);
			} catch (Exception $e) {
				error_log('purchase_receipt_default send to billing user failed: ' . $e->getMessage());
			}
		}

		// --- R2: per-registrant activation for event/bundle gift recipients -
		$registrant_groups = array();
		foreach ($line_summaries as $summary) {
			if (!$summary['is_gift']) continue;
			if (!in_array($summary['outcome'], array('event', 'bundle'), true)) continue;
			$registrant_groups[$summary['recipient_email']][] = $summary;
		}
		foreach ($registrant_groups as $recipient_email => $summaries) {
			$registrant_lines = array();
			foreach ($summaries as $summary) {
				$registrant_lines[] = $build_line_for_template($summary, false);
			}
			$registrant_user = $summaries[0]['recipient_user'];
			$registrant_fill = array(
				'recipient' => $registrant_user->export_as_array(),
				'is_billing' => false,
				'order' => $order->export_as_array(),
				'currency_symbol' => $currency_symbol,
				'line_items' => $registrant_lines,
			);
			try {
				EmailSender::sendTemplate('purchase_receipt_default', $recipient_email, $registrant_fill);
			} catch (Exception $e) {
				error_log('purchase_receipt_default registrant send failed: ' . $e->getMessage());
			}
		}

		// --- R3: per-product additional email to billing user (deduped) ----
		$seen_product_ids = array();
		foreach ($line_summaries as $summary) {
			$r3_product = $summary['product'];
			if (isset($seen_product_ids[$r3_product->key])) continue;
			$r3_message = (string)($summary['after_purchase_message'] ?? $r3_product->get('pro_after_purchase_message'));
			$has_msg = trim($r3_message) !== '';
			$has_override = (bool)$r3_product->get('pro_emt_email_template_id');
			if (!$has_msg && !$has_override) continue;
			$seen_product_ids[$r3_product->key] = true;

			$tpl_name = _resolve_receipt_template($r3_product, 'purchase_receipt_product_default');
			$product_fill = array(
				'recipient' => $billing_user->export_as_array(),
				'product_name' => $summary['product_name'],
				'after_purchase_message' => $r3_message,
				'order_item' => $summary['order_item']->export_as_array(),
				'order' => $order->export_as_array(),
			);
			try {
				EmailSender::sendTemplate($tpl_name, $billing_user->get('usr_email'), $product_fill);
			} catch (Exception $e) {
				error_log("Per-product receipt send ({$tpl_name}) failed: " . $e->getMessage());
			}
		}
	};

	try {

		// ----- PASS 1: data persistence -----
		// Must succeed for the line to be "real". If anything throws here, the
		// outer catch handler records ord_error, fires a best-effort R1 with
		// whatever has accumulated in $line_summaries, and notifies ops.
		foreach($cart->items as $key => $cart_item) {
			$email_fill = array();
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			$product_name = $product->get('pro_name').' '.$product_version->get('prv_version_name');
			$email_fill['purchase_amount'] = $price - $discount;

			//User was resolved pre-charge (Phase 1). Pulling from the parallel
			//array means user-creation validation errors have already surfaced
			//to /cart with no Stripe activity.
			$user = $resolved_users[$key];

			//CREATE THE ORDER ITEM
			$order_item = new OrderItem(NULL);
			$order_item->set('odi_ord_order_id', $order->key);
			$order_item->set('odi_pro_product_id', $product->key);
			$order_item->set('odi_usr_user_id', $user->key);
			$order_item->set('odi_product_info', base64_encode(serialize($data)));
			$order_item->set('odi_price', $price - $discount);
			$order_item->set('odi_prv_product_version_id', $product_version->key);

			if($product_version->is_subscription()){
				$order_item->set('odi_is_subscription', true);
			}
			else{
				$order_item->set('odi_is_subscription', false);
			}

			//STORE COMMENT IF ENTERED (legacy — now handled via QuestionRequirement)
			if(isset($data['comment']) && !is_array($data['comment'])){
				$order_item->set('odi_comment', $data['comment']);
			}

			$order_item->set('odi_prv_product_version_id', $product_version->key);
			$order_item->set('odi_status', OrderItem::STATUS_UNPAID);
			$order_item->set('odi_status_change_time', 'now()');

			$order_item->save();
			$order_item->load();

			//SAVE THE EXTRA INFO THE USER ENTERED.
			$order_item->save_cart_data($data);

			//STORE ANY USED COUPONS, ONE ENTRY IN THE COUPON CODES USE TABLE, FK IN ORDER ITEMS
			foreach($cart->coupon_codes as $coupon_code_name){
				if($valid_coupons = $product->get_valid_coupons($product_version)){
					foreach($valid_coupons as $valid_coupon){
						if($coupon_code_name == $valid_coupon->get('ccd_code')){
							$coupon_code_use = new CouponCodeUse(NULL);
							$coupon_code_use->set('ccu_odi_order_item_id', $order_item->key);
							$coupon_code_use->set('ccu_ccd_coupon_code_id', $valid_coupon->key);
							$coupon_code_use->set('ccu_amount_discount', $valid_coupon->get('ccd_amount_discount'));
							$coupon_code_use->set('ccu_percent_discount', $valid_coupon->get('ccd_percent_discount'));
							$coupon_code_use->prepare();
							$coupon_code_use->save();
							$applied_coupon_codes[$valid_coupon->get('ccd_code')] = true;
						}
					}
				}
			}

			//HANDLE SUBSCRIPTIONS — data persistence only; notifications run in pass 2.
			$subscription_result = null;
			if($product_version->is_subscription()){
				if($payment_service == 'stripe_regular'){
					//MADE, AND CONFIRMED LIVE, IN THE CARD PAYMENT ABOVE
					$subscription_result = $stripe_subscriptions[$key];
					$stripe_helper->record_regular_subscription($order_item, $subscription_result);
				}
				else if($payment_service == 'stripe_checkout'){
					$order_item->set('odi_status', OrderItem::STATUS_PAID);
					//THE SUBSCRIPTION STRIPE MADE FOR THIS SESSION
					$order_item->set('odi_stripe_subscription_id', $return['stripe_subscription_id'] ?: $order->get('ord_stripe_subscription_id_temp'));
					$order_item->set('odi_payment_source', 'stripe');
					$order_item->save();
					$order->set('ord_stripe_subscription_id_temp', NULL);
					$order->save();
				}
				else if($payment_service == 'paypal' && !empty($return['paypal_subscription_id'])){
					$order_item->set('odi_status', OrderItem::STATUS_PAID);
					$order_item->set('odi_paypal_subscription_id', $return['paypal_subscription_id']);
					$order_item->set('odi_payment_source', 'paypal');
					$order_item->set('odi_subscription_status', $return['paypal_subscription_state']);
					$order_item->save();
				}
				if($order_item->is_free_subscription()){
					//BOUGHT FOR NOTHING (a coupon took the whole price) and made at no
					//payment provider: nothing will ever report on it, so it is paid
					//and active from here, until it is cancelled.
					$order_item->set('odi_status', OrderItem::STATUS_PAID);
					$order_item->set('odi_subscription_status', 'active');
					$order_item->save();
				}
			}
			else{
				//NON-SUBSCRIPTION: paid above
				$order_item->set('odi_status', OrderItem::STATUS_PAID);
				$order_item->save();
			}

			//FULFILL THE PRODUCT — data persistence (R2 receipt depends on the
			//returned reference id) plus the provider's own best-effort side
			//effects (notifications, signals). The provider owns everything
			//kind-specific about what a purchase grants; the store just invokes it.
			$event_registrant_id = null;
			$event_name = null;
			$event_list = null;
			$fulfillment_result = null;
			if($product->get('pro_fulfillment_provider')){
				require_once(PathHelper::getIncludePath('plugins/store/includes/FulfillmentRegistry.php'));
				$fulfillment_provider = FulfillmentRegistry::get($product->get('pro_fulfillment_provider'));
				if($fulfillment_provider){
					$fulfillment_result = $fulfillment_provider->fulfill($user, $product, $order_item, $order, (int)$product->get('pro_fulfillment_ref'));
					$event_registrant_id = $fulfillment_result['ref_id'] ?? null;
					$event_name = $fulfillment_result['label'] ?? null;
					$event_list = $fulfillment_result['labels'] ?? null;
					if(!empty($fulfillment_result['confirmation_survey'])){
						$confirmation_surveys[] = $fulfillment_result['confirmation_survey'];
					}
					if(!empty($fulfillment_result['problem'])){
						$problems[] = $fulfillment_result['problem'];
					}
				}
				else{
					//A product declares a fulfillment provider but its key resolves
					//to nothing (plugin deactivated, typo, not yet registered). That
					//is an error, not an ungated product: the buyer paid but nothing
					//was granted. Complete the charge, but log it and stamp ord_error
					//so it surfaces in /plugins/store/admin/admin_orders for manual follow-up.
					$fulfillment_error = 'Unregistered fulfillment provider "'
						. $product->get('pro_fulfillment_provider')
						. '" on product #' . $product->key . ' — purchase completed without fulfillment.';
					error_log('cart_charge_logic: ' . $fulfillment_error . ' (order #' . $order->key . ')');
					$order->set('ord_error', mb_substr($fulfillment_error, 0, 250));
					$order->save();
				}
			}

			//Outcome category (mirrors template body conditionals). The fulfilled
			//cases are driven by the provider's result shape, not by any product
			//column the store would have to interpret.
			$named_outcomes = array('bundle', 'event', 'subscription', 'digital', 'plain');
			if ($fulfillment_result && in_array($fulfillment_result['outcome'] ?? null, $named_outcomes, true)) {
				$outcome = $fulfillment_result['outcome'];
			} else if ($fulfillment_result && !empty($fulfillment_result['labels'])) {
				$outcome = 'bundle';
			} else if ($fulfillment_result && !empty($fulfillment_result['ref_id'])) {
				$outcome = 'event';
			} else if ($product_version->is_subscription()) {
				$outcome = 'subscription';
			} else if ($product->get('pro_digital_link')) {
				$outcome = 'digital';
			} else {
				$outcome = 'plain';
			}

			//Canonicalize emails to decide is_gift. Empty data['email'] already
			//collapsed to billing user during pre-charge resolution.
			$billing_email_canon = strtolower(trim($billing_user->get('usr_email')));
			$line_email_canon = strtolower(trim($user->get('usr_email')));
			$is_gift = ($line_email_canon !== $billing_email_canon);

			// What the buyer is told about this line. The product carries one
			// fixed message; a fulfilment provider that knows more about this
			// particular purchase (what the buyer must do next, what was set
			// up for them) says its own in fulfill()'s 'after_purchase_message'.
			$line_after_purchase_message = (is_array($fulfillment_result) && isset($fulfillment_result['after_purchase_message'])
					&& trim((string)$fulfillment_result['after_purchase_message']) !== '')
				? (string)$fulfillment_result['after_purchase_message']
				: (string)$product->get('pro_after_purchase_message');

			$line_summaries[$key] = array(
				'after_purchase_message' => $line_after_purchase_message,
				'order_item' => $order_item,
				'product' => $product,
				'product_version' => $product_version,
				'cart_data' => $data,
				'product_name' => $product_name,
				'quantity' => $quantity,
				'price' => $price - $discount,
				'recipient_email' => $line_email_canon,
				'recipient_user' => $user,
				'is_gift' => $is_gift,
				'outcome' => $outcome,
				'event_registrant_id' => $event_registrant_id,
				'event_name' => $event_name,
				'event_list' => $event_list,                       // array of names, or null
				'digital_link' => $product->get('pro_digital_link'),
				'subscription_result' => $subscription_result,     // for pass-2 ops notification
			);

			//Legacy receipts array for $cart->last_receipt (used by older display paths).
			if($product_version->get('prv_trial_period_days')){
				$trial = ' (' . $product_version->get('prv_trial_period_days') . ' day free trial)';
			}
			else{
				$trial = '';
			}

			$receipts[$key+1]['pname'] = $product_name . $trial;
			$receipts[$key+1]['name'] = trim(($data['full_name_first'] ?? '') . ' ' . ($data['full_name_last'] ?? ''));
			$receipts[$key+1]['price'] = $price - $discount;
			$receipts[$key+1]['after_purchase_message'] = $line_after_purchase_message;
			if($product->get('pro_digital_link')){
				$receipts[$key+1]['link'] = $product->get('pro_digital_link');
			}
		}

		//The lines are written: what they took is counted as sold from here.
		LimitedSupply::release();

		//Delivered, but somebody has to look at it: an event or a product sold,
		//or a code used, past its limit, by a payment made after the last one was
		//asked about. The buyer has paid and keeps it. One report for the order.
		$problems = array_merge($problems, $cart->sold_past_limit(array_map('strval', array_keys($applied_coupon_codes))));
		if($problems){
			//After what a line without its provider wrote there, which has no email.
			$order->set('ord_error', mb_substr(trim($order->get('ord_error') . ' ' . implode(' ', $problems)), 0, 250));
			$order->save();
			_cart_charge_alert_operator('Order #' . $order->key . ' needs a look',
				implode("\n", $problems) . "\n\n"
				. 'Order #' . $order->key . ' is paid, and ' . $billing_user->get('usr_email') . " keeps what was bought.\n\n"
				. 'Nothing was refunded. If it cannot stand, refund the order at /plugins/store/admin/admin_order?ord_order_id=' . $order->key
				. ' and tell the buyer.');
		}

		// =========================================================================
		// BUILD AND SEND RECEIPT EMAILS (between passes — receipts reference
		// fully-persisted pass-1 data; pass-2 plugin failures cannot strand them).
		// Routing rules per specs/receipts_refactor.md §6.1:
		//   R1 — one default order receipt to the billing user, always
		//   R2 — per-registrant activation email for event/bundle gift recipients
		//   R3 — per-product additional email (opt-in) to the billing user, deduped
		// =========================================================================
		$send_r1_r2_r3();
		$r1_already_sent = true;

		// ----- PASS 2: best-effort side effects -----
		// Failures here do NOT block receipts (already sent above). Each block
		// is individually try/wrapped so one failing extension point does not
		// skip later blocks for the same line. The outer pass-2 try/catch (the
		// inner try/catch of the whole post-charge block) catches anything
		// truly unexpected and routes it to ord_error + ops notification.
		foreach($cart->items as $key => $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			if (!isset($line_summaries[$key])) continue;
			$user = $resolved_users[$key];
			$summary = $line_summaries[$key];
			$order_item = $summary['order_item'];

			//Ownership. A tagged product makes its buyer an owner the moment
			//the item is paid for — this is core's job, not a script's. It runs
			//before the product scripts so a fulfillment script (a key mailer,
			//say) finds the row it decorates already there.
			try {
				Ownership::record_purchase($product, $product_version, $user, $order_item, $order);
			}
			catch (Exception $e) {
				error_log("Ownership recording failed for product {$product->key} (order {$order->key}): " . $e->getMessage());
			}

			//Plugin product scripts.
			try {
				$product->run_product_scripts($user, $order_item, $order);
			}
			catch (Exception $e) {
				error_log("run_product_scripts failed for product {$product->key} (order {$order->key}): " . $e->getMessage());
			}

			//Requirement post_purchase hooks: the product's own requirements and
			//those its fulfillment provider asked beside them (an event's survey).
			try {
				foreach ($product->get_product_requirements() as $requirement) {
					$requirement->post_purchase($data, $order_item, $user, $order);
				}
			}
			catch (Exception $e) {
				error_log("Requirement post_purchase failed for product {$product->key} (order {$order->key}): " . $e->getMessage());
			}

			//Subscription tier assignment — only if payment was successful.
			if($order_item->get('odi_status') == OrderItem::STATUS_PAID) {
				try {
					require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/TierBilling.php'));
					TierBilling::handleProductPurchase($user, $product, $order_item, $order);
				}
				catch (Exception $e) {
					error_log("TierBilling::handleProductPurchase failed for product {$product->key} (order {$order->key}): " . $e->getMessage());
				}
			}

			//Refresh cached remaining-count for capacity-limited products.
			if($product->get('pro_max_purchase_count') > 0){
				try {
					$product->set('pro_num_remaining_calc', $product->number_left());
					$product->save();
				}
				catch (Exception $e) {
					error_log("pro_num_remaining_calc refresh failed for product {$product->key}: " . $e->getMessage());
				}
			}

			//Event-registration notification + admin signal are owned by the
			//fulfillment provider (fired during fulfill() in pass 1).

			if($product_version->is_subscription()){
				//In-app notification: subscription confirmed.
				try {
					Notification::create_notification(
						$user->key,
						'subscription',
						'Your ' . $product->get('pro_name') . ' subscription is active',
						'Order #' . $order->key,
						'/profile#orders',
						null
					);
				} catch (Exception $e) { /* notification system not available */ }

				//Admin alert: new subscription.
				require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
				SignalBus::dispatch('subscription.started', array(
					'order_id'       => $order->key,
					'order_item_id'  => $order_item->key,
					'user_id'        => $user->key,
					'source_user_id' => $user->key,
					'product_id'     => $product->key,
					'product_name'   => $product->get('pro_name'),
					'buyer_name'     => $billing_user->display_name(),
					'buyer_email'    => $billing_user->get('usr_email'),
				));
			}
			else{
				//In-app notification: purchase confirmed.
				try {
					Notification::create_notification(
						$user->key,
						'order',
						'Your purchase is confirmed: ' . $product->get('pro_name'),
						'Order #' . $order->key,
						'/profile#orders',
						null
					);
				} catch (Exception $e) { /* notification system not available */ }

				//Admin alert: completed sale.
				require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
				SignalBus::dispatch('purchase.completed', array(
					'order_id'       => $order->key,
					'user_id'        => $user->key,
					'source_user_id' => $user->key,
					'product_id'     => $product->key,
					'product_name'   => $product->get('pro_name'),
					'buyer_name'     => $billing_user->display_name(),
					'buyer_email'    => $billing_user->get('usr_email'),
					'amount'         => (string)$order->get('ord_total_cost'),
					'currency'       => $currency_code,
				));
			}
		}

		// Record PURCHASE conversion event — canonical attribution signal for
		// revenue-by-channel. UTM is carried automatically from the session.
		require_once(PathHelper::getIncludePath('data/visitor_events_class.php'));
		if($in_buyers_session){
			$session->save_visitor_event(VisitorEvent::TYPE_PURCHASE, FALSE, 'order', $order->key);
			unset($_SESSION['checkout_started']);
		}

		// Optional post-purchase surveys for confirmation page display are
		// collected during fulfillment (the provider returns them per line).
		$session->save_session_item('confirmation_surveys', $confirmation_surveys);

	}
	catch (Exception $post_charge_e) {
		// Phase 3 lite safety net: post-charge work threw, but order is already
		// PAID (Phase 2). Record the error, page the operator, render the
		// success page anyway so the customer doesn't see a generic error after
		// being charged.
		error_log("Post-charge work failed for order {$order->key}: " . $post_charge_e->getMessage() . " in " . $post_charge_e->getFile() . ":" . $post_charge_e->getLine());

		try {
			$order->set('ord_error', mb_substr($post_charge_e->getMessage(), 0, 250));
			$order->save();
		}
		catch (Exception $inner_e) {
			error_log("Failed to write ord_error for order {$order->key}: " . $inner_e->getMessage());
		}

		// Best-effort R1 send if pass 1 threw before reaching the receipt block.
		if (!$r1_already_sent) {
			try {
				$send_r1_r2_r3();
			}
			catch (Exception $r1_e) {
				error_log("Best-effort R1 send failed for order {$order->key}: " . $r1_e->getMessage());
			}
		}

		// Operator notification — paged the instant it happens.
		_cart_charge_alert_operator('Order #'.$order->key.' post-charge failure',
			"Post-charge work failed for order #{$order->key}.\n\n".
			"Billing user: ".$billing_user->get('usr_email')."\n".
			"Error: ".$post_charge_e->getMessage()."\n".
			"Location: ".$post_charge_e->getFile().":".$post_charge_e->getLine()."\n\n".
			($problems ? implode("\n", $problems)."\n\n" : "").
			"Order is PAID; manual fix-up via /plugins/store/admin/admin_orders.");
	}

	// Always run — order is PAID (Phase 2), errors recorded on ord_error for
	// operator follow-up, customer sees the success page.
	if($return !== null){
		// The payment's record is spent, and keeps the receipt for a return
		// that arrives after the webhook completed it.
		ShoppingCart::forget_payment($return['ref'], $order->key, false, array_filter(array(
			'receipts' => $receipts,
			'made_user_id' => !empty($made_billing_user) && $billing_user ? (int)$billing_user->key : null,
		), function ($kept) { return $kept !== null; }));
		if($in_buyers_session){
			_cart_charge_settle_live_cart($return['record'], $receipts);
		}
		else if(empty($return['background'])){
			_cart_charge_show_receipt_only($receipts);
		}
	}
	else{
		if($card_resume && !empty($card_resume['state']['awaiting'])){
			// The record the stop for the bank left: spent, so the webhook
			// that follows finds nothing to complete.
			ShoppingCart::forget_payment((string)$card_resume['state']['awaiting'], $order->key);
		}
		$cart->set_receipt($receipts);
		$cart->clear_cart();
	}

	return LogicResult::render($page_vars);

  } catch (Exception $e) {
	error_log("Checkout error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
	// Subscriptions started for a checkout that never got paid are taken back.
	if((!empty($stripe_subscriptions) || !empty($card_intent)) && $payment_refused !== null && isset($order) && (int)$order->get('ord_status') !== Order::STATUS_PAID){
		return $payment_refused("Something went wrong processing your order. Please try again.", false);
	}
	if($return !== null){
		return _cart_charge_paid_not_completed('gateway return ' . $return['lock_ref'] . ' threw before it completed: '
			. $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
	}
	$support_email = $settings->get_setting('defaultemail');
	return _checkout_error("Something went wrong processing your order. Please try again" . ($support_email ? " or contact us at $support_email" : "") . ".");
  } finally {
	LimitedSupply::release();
  }
}

?>