<?php
/**
 * The change-tier page and API action: a member moves their plan up or down,
 * cancels it, or takes a cancel back.
 *
 * @version 1.9 - a member whose plan's subscription PayPal suspended is told so (suspended_subscription)
 * @version 1.8 - an upgrade, or a downgrade at once, takes a waiting cancellation back and says so first; the page names
 *                both plans when the one held is not the one the subscription is for; after an action it shows the
 *                subscription as the action left it
 * @version 1.7 - the day a changed plan is paid to is stored in UTC whatever the site's time zone
 * @version 1.6 - a downgrade leaves the member the higher tier something else they bought grants, and says so
 * @version 1.5 - only a button on the page (a POST) acts; a link shows the page and changes nothing
 * @version 1.4 - a cancel at once is recorded by OrderItem::end_here_now(), which announces it
 * @version 1.3 - a cancel promises no refund: none is made
 * @version 1.2 - the cancel button and its question say when the plan ends: a PayPal plan ends at once; no button for
 *                a plan an app store bills, which it refused
 * @version 1.1 - a plan change is to the version its card showed (product_version_id); a cancel leaves the tier another
 *                current plan pays for; a plan bought for nothing cancels here; a later plan change keeps the other
 *                items on the subscription
 */

/**
 * To the chosen plan's product page, at the chosen version: a member with
 * nothing to re-price buys it.
 */
function _change_tier_buy(array $input): LogicResult {
    list($product, $version) = TierBilling::chosenPlan($input);
    return LogicResult::redirect($product->get_url() . '?product_version_id=' . (int)$version->key);
}

/** What the member's plan line is called: the tier its product grants, else the tier they hold. */
function _change_tier_plan_name($line, $current_tier): string {
    $tier = TierBilling::lineTier($line) ?: $current_tier;
    return $tier ? (string)$tier->get('sbt_display_name') : 'your plan';
}

/**
 * The member's plan subscription as the page shows it and acts on it:
 * current_subscription (the line, or null), has_active_subscription,
 * has_cancelled_subscription, is_expired, is_paypal, store_billed_source,
 * suspended_subscription (with no current one: whether PayPal suspended a plan's
 * subscription, which it can take up again and charge for), and
 * takes_back_cancel (a cancel is waiting that a change made here at once takes
 * back).
 */
function _change_tier_subscription(int $user_id): array {
    $state = array(
        'current_subscription' => null,
        'has_active_subscription' => false,
        'has_cancelled_subscription' => false,
        'is_expired' => false,
        'is_paypal' => false,
        'store_billed_source' => null,
        'suspended_subscription' => false,
        'takes_back_cancel' => false,
    );

    // Find the current tier subscription: active, or scheduled to cancel at a
    // future period end (still entitled, and the row reactivation acts on).
    // Only a line whose product grants a tier: the buyer's hosting or service
    // subscription is never re-priced or cancelled from this page.
    $line = (new MultiOrderItem(
        array('user_id' => $user_id, 'is_current_subscription' => true, 'grants_tier' => true),
        array('order_item_id' => 'DESC')
    ))->first();
    if (!$line) {
        $state['suspended_subscription'] = (new MultiOrderItem(
            array('user_id' => $user_id, 'odi_subscription_status' => 'suspended', 'odi_status' => OrderItem::STATUS_PAID, 'grants_tier' => true)
        ))->first() !== null;
        return $state;
    }
    $state['current_subscription'] = $line;

    // Check subscription status
    if ($line->check_subscription_status()) {
        $state['has_active_subscription'] = true;
    } else {
        $state['is_expired'] = true;
    }

    if ($line->get('odi_subscription_cancelled_time')) {
        $state['has_cancelled_subscription'] = true;
        $cancelled_time = strtotime($line->get('odi_subscription_cancelled_time'));
        if ($cancelled_time < time()) {
            $state['is_expired'] = true;
        }
    }

    // Detect PayPal provider
    if ($line->get('odi_paypal_subscription_id')) {
        $state['is_paypal'] = true;
    } elseif (!$line->is_free_subscription()) {
        // Also check the order's payment method
        $sub_order_id = $line->get('odi_ord_order_id');
        if ($sub_order_id) {
            $sub_order = new Order($sub_order_id, TRUE);
            if ($sub_order->key) {
                $payment_method = $sub_order->get('ord_payment_method');
                if ($payment_method === 'paypal' || $payment_method === 'venmo') {
                    $state['is_paypal'] = true;
                }
            }
        }
    }

    // Store-billed subscriptions (App Store / Google Play) are managed in
    // their store — source exclusivity means no web-side changes to them.
    if (in_array($line->get_payment_source(), array('app_store', 'play_store'))) {
        $state['store_billed_source'] = $line->get_payment_source();
    }

    $state['takes_back_cancel'] = $state['has_cancelled_subscription'] && !$line->subscription_has_ended()
        && !$state['is_paypal'] && (string)$line->get('odi_stripe_subscription_id') !== '';
    return $state;
}

function change_tier_logic(array $input): LogicResult {
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
    require_once(PathHelper::getIncludePath('data/users_class.php'));
    require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/TierBilling.php'));
    require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
    require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
    require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
    require_once(PathHelper::getIncludePath('data/change_tracking_class.php'));
    require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

    $page_vars = array();
    $settings = Globalvars::get_instance();
    $session = SessionControl::get_instance();

    // Check if user is logged in
    if (!$session->is_logged_in()) {
        return LogicResult::redirect('/login?return=' . urlencode(StoreAddress::get('account', 'change_tier')));
    }

    if (!$settings->get_setting('products_active') || !$settings->get_setting('subscriptions_active')) {
        return LogicResult::redirect('/profile');
    }

    // Get period filter from GET parameter (default to 'month')
    $period_filter = isset($input['period']) ? $input['period'] : 'month';
    $page_vars['period_filter'] = $period_filter;

    $user_id = $session->get_user_id();
    $user = new User($user_id, TRUE);
    $page_vars['user'] = $user;

    // Get subscription management settings
    $page_vars['settings'] = array(
        'subscription_downgrades_enabled' => $settings->get_setting('subscription_downgrades_enabled') == '1',
        'subscription_downgrade_timing' => $settings->get_setting('subscription_downgrade_timing') ?? 'end_of_period',
        'subscription_cancellation_enabled' => $settings->get_setting('subscription_cancellation_enabled') == '1',
        'subscription_cancellation_timing' => $settings->get_setting('subscription_cancellation_timing') ?? 'end_of_period',
        'subscription_reactivation_enabled' => $settings->get_setting('subscription_reactivation_enabled') == '1'
    );

    // Get user's current tier
    $current_tier = SubscriptionTier::GetUserTier($user_id);
    $page_vars['current_tier'] = $current_tier;
    $current_tier_level = $current_tier ? $current_tier->get('sbt_tier_level') : 0;

    // Get user's current subscription
    $page_vars = _change_tier_subscription($user_id) + $page_vars;
    $current_subscription = $page_vars['current_subscription'];
    $is_expired = $page_vars['is_expired'];
    $is_paypal = $page_vars['is_paypal'];
    $store_billed_source = $page_vars['store_billed_source'];

    // Handle POST actions: a link is a GET any other site can make the browser follow.
    if (LibraryFunctions::isFormSubmission() && isset($input['action'])) {

        if ($store_billed_source !== null) {
            require_once(PathHelper::getIncludePath('plugins/store/includes/TierBilling.php'));
            $page_vars['error_message'] = 'Your subscription is billed through '
                . TierBilling::sourceLabel($store_billed_source)
                . '. Manage it in the app or your store account settings.';
            return LogicResult::render($page_vars);
        }

        // Check if user has an active subscription
        if (!$current_subscription) {
            // For upgrade action with no active subscription, redirect to product page (new purchase / reactivation)
            if ($input['action'] === 'upgrade' && (!empty($input['product_id']) || !empty($input['product_version_id']))) {
                try {
                    return _change_tier_buy($input);
                } catch (Exception $e) {
                    $page_vars['error_message'] = $e->getMessage();
                    return LogicResult::render($page_vars);
                }
            }
            $page_vars['error_message'] = 'No active subscription found. Please purchase a subscription first.';
            return LogicResult::render($page_vars);
        }

        $cancel_taken_back = $page_vars['takes_back_cancel']
            ? '. Your cancellation was taken back: the plan renews until you cancel it.' : '';
        $stripe_helper = new StripeHelper();
        $result = null;
        $error = null;

        try {
            switch ($input['action']) {
                case 'upgrade':
                    // Block upgrade for PayPal subscribers
                    if ($is_paypal) {
                        throw new Exception('PayPal subscriptions cannot be upgraded directly. Please cancel your current subscription and subscribe to a new plan.');
                    }

                    // The price the member chose: the email, the order, its line and
                    // the subscription all come from this version.
                    list($product, $product_version) = TierBilling::chosenPlan($input);

                    if (!$product->get('pro_sbt_subscription_tier_id')) {
                        throw new Exception('The selected product is not associated with a subscription tier. Please contact support.');
                    }

                    // Validate tier exists
                    $new_tier = new SubscriptionTier($product->get('pro_sbt_subscription_tier_id'), TRUE);
                    if (!$new_tier->key) {
                        throw new Exception('The subscription tier for this product could not be found. Please contact support.');
                    }

                    // Verify it's actually an upgrade
                    $current_tier_name = $current_tier ? $current_tier->get('sbt_display_name') : 'Free';
                    $new_tier_name = $new_tier->get('sbt_display_name');

                    if ($new_tier->get('sbt_tier_level') <= $current_tier_level) {
                        throw new Exception("Cannot upgrade from {$current_tier_name} to {$new_tier_name}. The selected plan is not a higher tier than your current plan.");
                    }

                    // A plan bought for nothing has no subscription to re-price:
                    // the new plan is bought, and its tier takes over.
                    if ($current_subscription->is_free_subscription()) {
                        return _change_tier_buy($input);
                    }

                    // The version's own price, looked up rather than read from the
                    // stored id: an id stored before 10-26 may be a coupon's
                    // discounted price, and the lookup replaces it.
                    $new_price_id = $stripe_helper->get_or_create_price($product_version)->id;

                    // Validate subscription ID exists
                    $subscription_id = $current_subscription->get('odi_stripe_subscription_id');
                    if (!$subscription_id) {
                        throw new Exception('Your current subscription is not linked to a payment processor. Please contact support.');
                    }

                    // Get subscription from Stripe to get the item ID
                    try {
                        $subscription = $stripe_helper->get_stripe_client()->subscriptions->retrieve($subscription_id);
                    } catch (Exception $e) {
                        throw new Exception('Unable to retrieve your subscription from the payment processor: ' . $e->getMessage());
                    }

                    if (empty($subscription->items->data)) {
                        throw new Exception('Your subscription has no active items. Please contact support.');
                    }

                    // The item that bills the tier line: one subscription may pay
                    // for several lines (a tier and hosting bought together).
                    try {
                        $item_id = $stripe_helper->subscription_item_for_line($subscription, $current_subscription)->id;
                    } catch (Exception $e) {
                        throw new Exception('Unable to find your plan on your subscription: ' . $e->getMessage());
                    }


                    // Update subscription with Stripe. A cancel that waits is taken
                    // back in the same request: the new plan carries on.
                    try {
                        $updated_subscription = $stripe_helper->change_subscription($subscription_id, $item_id, $new_price_id, true);
                    } catch (Exception $e) {
                        throw new Exception('Failed to update your subscription with the payment processor: ' . $e->getMessage());
                    }

                    // Subscription updated successfully

                    // Create new order for the upgrade
                    $order = new Order(NULL);
                    $order->set('ord_usr_user_id', $user_id);
                    $order->set('ord_status', Order::STATUS_PAID);
                    $order->set('ord_total_cost', $product_version->get('prv_version_price'));
                    $order->set('ord_test_mode', (bool)$stripe_helper->test_mode);
                    $order->save();

                    // Mark old order item as cancelled: it ended with the change, the new line carries the subscription on
                    $current_subscription->set('odi_subscription_cancelled_time', 'now()');
                    $current_subscription->set('odi_subscription_status', 'canceled');
                    $current_subscription->save();

                    // Create new order item
                    $new_order_item = new OrderItem(NULL);
                    $new_order_item->set('odi_ord_order_id', $order->key);
                    $new_order_item->set('odi_usr_user_id', $user_id);
                    $new_order_item->set('odi_pro_product_id', $product->key);
                    $new_order_item->set('odi_prv_product_version_id', $product_version->key);
                    $new_order_item->set('odi_price', $product_version->get('prv_version_price'));
                    $new_order_item->set('odi_status', OrderItem::STATUS_PAID);
                    $new_order_item->set('odi_is_subscription', true);
                    $new_order_item->set('odi_stripe_subscription_id', $subscription_id);
                    $new_order_item->set('odi_payment_source', 'stripe');
                    $new_order_item->set('odi_subscription_status', 'active');
                    $new_order_item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', $updated_subscription->current_period_end));
                    $new_order_item->save();

                    // Update user's tier. The tier group membership and its change
                    // log have no owner; the right is this request's own: the
                    // subscription is the signed-in member's (loaded by their user id
                    // above) and the payment processor accepted the change.
                    $tier_result = SystemBase::rule_checked_write(function () use ($user, $product, $new_order_item, $order) {
                        return TierBilling::handleProductPurchase($user, $product, $new_order_item, $order);
                    });

                    // Send upgrade email
                    try {
                        $current_tier_display = $current_tier ? $current_tier->get('sbt_display_name') : 'Free';
                        EmailSender::sendTemplate('subscription_upgraded', $user->get('usr_email'), [
                            'recipient' => $user->export_as_array(),
                            'tier_name' => $new_tier->get('sbt_display_name'),
                            'previous_tier_name' => $current_tier_display,
                            'next_billing_date' => date('F j, Y', $updated_subscription->current_period_end),
                        ]);
                    } catch (Exception $e) {
                        error_log('Subscription upgrade email failed: ' . $e->getMessage());
                    }

                    // Success message
                    $page_vars['success_message'] = 'Successfully upgraded to ' . $new_tier->get('sbt_display_name') . $cancel_taken_back;
                    break;

                case 'downgrade':
                    // Block downgrade for PayPal subscribers
                    if ($is_paypal) {
                        throw new Exception('PayPal subscriptions cannot be downgraded directly. Please cancel your current subscription and subscribe to a new plan.');
                    }

                    // Check if downgrades are enabled
                    if (!$page_vars['settings']['subscription_downgrades_enabled']) {
                        throw new Exception('Plan downgrades are not currently available. Please contact support for assistance.');
                    }

                    // The price the member chose: the email, the order, its line and
                    // the subscription all come from this version.
                    list($product, $product_version) = TierBilling::chosenPlan($input);

                    if (!$product->get('pro_sbt_subscription_tier_id')) {
                        throw new Exception('The selected product is not associated with a subscription tier. Please contact support.');
                    }

                    // Validate tier exists
                    $new_tier = new SubscriptionTier($product->get('pro_sbt_subscription_tier_id'), TRUE);
                    if (!$new_tier->key) {
                        throw new Exception('The subscription tier for this product could not be found. Please contact support.');
                    }

                    // Verify it's actually a downgrade
                    $current_tier_name = $current_tier ? $current_tier->get('sbt_display_name') : 'Free';
                    $new_tier_name = $new_tier->get('sbt_display_name');

                    if ($new_tier->get('sbt_tier_level') >= $current_tier_level) {
                        throw new Exception("Cannot downgrade from {$current_tier_name} to {$new_tier_name}. The selected plan is not a lower tier than your current plan.");
                    }

                    if ($current_subscription->is_free_subscription()) {
                        throw new Exception('Your plan costs nothing, so there is no payment to lower. To move to '
                            . $new_tier_name . ', cancel this plan and then buy that one.');
                    }

                    // The version's own price, looked up rather than read from the
                    // stored id: an id stored before 10-26 may be a coupon's
                    // discounted price, and the lookup replaces it.
                    $new_price_id = $stripe_helper->get_or_create_price($product_version)->id;

                    // Validate subscription ID exists
                    $subscription_id = $current_subscription->get('odi_stripe_subscription_id');
                    if (!$subscription_id) {
                        throw new Exception('Your current subscription is not linked to a payment processor. Please contact support.');
                    }

                    // Get subscription from Stripe to get the item ID
                    try {
                        $subscription = $stripe_helper->get_stripe_client()->subscriptions->retrieve($subscription_id);
                    } catch (Exception $e) {
                        throw new Exception('Unable to retrieve your subscription from the payment processor: ' . $e->getMessage());
                    }

                    if (empty($subscription->items->data)) {
                        throw new Exception('Your subscription has no active items. Please contact support.');
                    }

                    // The item that bills the tier line: one subscription may pay
                    // for several lines (a tier and hosting bought together).
                    try {
                        $plan_item = $stripe_helper->subscription_item_for_line($subscription, $current_subscription);
                        $item_id = $plan_item->id;
                    } catch (Exception $e) {
                        throw new Exception('Unable to find your plan on your subscription: ' . $e->getMessage());
                    }

                    // Honor the configured timing. An end-of-period downgrade must
                    // leave the subscriber on the tier they already paid for until
                    // the period ends — applying it now would strip paid-for access
                    // early, and the button they clicked told them otherwise.
                    if (strtolower($page_vars['settings']['subscription_downgrade_timing']) != 'immediate') {
                        try {
                            $schedule = $stripe_helper->schedule_subscription_change($subscription_id, $plan_item->price->id, $new_price_id);
                        } catch (Exception $e) {
                            throw new Exception('Failed to schedule your plan change with the payment processor: ' . $e->getMessage());
                        }

                        if (!$schedule) {
                            throw new Exception('Unable to schedule your plan change. Please try again or contact support.');
                        }

                        // No local tier or order-item change yet: Stripe swaps the
                        // price at period end and the customer.subscription.updated
                        // webhook re-points the order item and tier at that moment.
                        $effective_date = date('F j, Y', strtotime($current_subscription->get('odi_subscription_period_end')));

                        try {
                            EmailSender::sendTemplate('subscription_downgraded', $user->get('usr_email'), [
                                'recipient' => $user->export_as_array(),
                                'tier_name' => $new_tier->get('sbt_display_name'),
                                'previous_tier_name' => _change_tier_plan_name($current_subscription, $current_tier),
                                'effective_date' => $effective_date,
                            ]);
                        } catch (Exception $e) {
                            error_log('Subscription downgrade email failed: ' . $e->getMessage());
                        }

                        $page_vars['success_message'] = 'Your plan will change to ' . $new_tier->get('sbt_display_name')
                            . " on {$effective_date}. You keep your current plan until then.";
                        break;
                    }

                    // Update subscription with Stripe. A cancel that waits is taken
                    // back in the same request: the new plan carries on.
                    try {
                        $updated_subscription = $stripe_helper->change_subscription($subscription_id, $item_id, $new_price_id, true);
                    } catch (Exception $e) {
                        throw new Exception('Failed to update your subscription with the payment processor: ' . $e->getMessage());
                    }

                    // Downgrade successful

                    // Create new order
                    $order = new Order(NULL);
                    $order->set('ord_usr_user_id', $user_id);
                    $order->set('ord_status', Order::STATUS_PAID);
                    $order->set('ord_total_cost', 0); // Credit applied, no charge
                    $order->set('ord_test_mode', (bool)$stripe_helper->test_mode);
                    $order->save();

                    // Mark old order item as cancelled: it ended with the change, the new line carries the subscription on
                    $current_subscription->set('odi_subscription_cancelled_time', 'now()');
                    $current_subscription->set('odi_subscription_status', 'canceled');
                    $current_subscription->save();

                    // Create new order item
                    $new_order_item = new OrderItem(NULL);
                    $new_order_item->set('odi_ord_order_id', $order->key);
                    $new_order_item->set('odi_usr_user_id', $user_id);
                    $new_order_item->set('odi_pro_product_id', $product->key);
                    $new_order_item->set('odi_prv_product_version_id', $product_version->key);
                    $new_order_item->set('odi_price', $product_version->get('prv_version_price'));
                    $new_order_item->set('odi_status', OrderItem::STATUS_PAID);
                    $new_order_item->set('odi_is_subscription', true);
                    $new_order_item->set('odi_stripe_subscription_id', $subscription_id);
                    $new_order_item->set('odi_payment_source', 'stripe');
                    $new_order_item->set('odi_subscription_status', 'active');
                    $new_order_item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', $updated_subscription->current_period_end));
                    $new_order_item->save();

                    // The member's own subscription, changed at the processor above.
                    $tier_held = TierBilling::settlePlanChange($user_id, $new_order_item, $new_tier, 'order', $order->key);

                    // Send downgrade email
                    try {
                        EmailSender::sendTemplate('subscription_downgraded', $user->get('usr_email'), [
                            'recipient' => $user->export_as_array(),
                            'tier_name' => $new_tier->get('sbt_display_name'),
                            'previous_tier_name' => _change_tier_plan_name($current_subscription, $current_tier),
                            'effective_date' => 'Immediately',
                        ]);
                    } catch (Exception $e) {
                        error_log('Subscription downgrade email failed: ' . $e->getMessage());
                    }

                    // Success message
                    $page_vars['success_message'] = 'Successfully downgraded to ' . $new_tier->get('sbt_display_name') . $cancel_taken_back;
                    if ((int)$tier_held->key !== (int)$new_tier->key) {
                        $given = SubscriptionTier::GetGivenTier($user_id);
                        $page_vars['success_message'] = rtrim($page_vars['success_message'], '.') . '. You keep ' . $tier_held->get('sbt_display_name')
                            . ($given && (int)$given->key === (int)$tier_held->key ? ', which was given to you.' : ', which you also bought.');
                    }
                    break;

                case 'cancel':
                    // Check if cancellation is enabled
                    if (!$page_vars['settings']['subscription_cancellation_enabled']) {
                        throw new Exception('Subscription cancellation is not currently available. Please contact support for assistance.');
                    }

                    // Bought for nothing: no processor bills it, so it ends here.
                    if ($current_subscription->is_free_subscription()) {
                        $current_subscription->end_here_now();
                        SubscriptionEmails::cancel_confirmed($current_subscription);
                        $page_vars['success_message'] = 'Your subscription has been cancelled successfully.';
                        break;
                    }

                    // Determine payment system and validate subscription ID
                    $paypal_sub_id = $current_subscription->get('odi_paypal_subscription_id');
                    $stripe_sub_id = $current_subscription->get('odi_stripe_subscription_id');

                    if (!$paypal_sub_id && !$stripe_sub_id) {
                        throw new Exception('Your subscription is not linked to a payment processor. Please contact support.');
                    }

                    if ($paypal_sub_id) {
                        // PayPal cancellation — always immediate (PayPal doesn't support end-of-period via API)
                        require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));
                        $paypal = new PaypalHelper();
                        $result = $paypal->cancel_subscription($paypal_sub_id);

                        if ($result) {
                            // The tier stays when another plan of theirs pays for it.
                            $current_subscription->end_here_now();

                            // Send cancellation email
                            try {
                                $tier_display = _change_tier_plan_name($current_subscription, $current_tier);
                                EmailSender::sendTemplate('subscription_cancelled', $user->get('usr_email'), [
                                    'recipient' => $user->export_as_array(),
                                    'tier_name' => $tier_display,
                                    'access_end_date' => 'Immediately',
                                ]);
                            } catch (Exception $e) {
                                error_log('Subscription cancel email failed: ' . $e->getMessage());
                            }

                            $page_vars['success_message'] = 'Your subscription has been cancelled successfully.';
                        } else {
                            throw new Exception('Unable to cancel your PayPal subscription. Please try again or cancel directly at paypal.com.');
                        }
                    } else if (strtolower($page_vars['settings']['subscription_cancellation_timing']) == 'immediate') {
                        // Stripe immediate cancellation
                        try {
                            $result = $stripe_helper->cancel_subscription($stripe_sub_id, 'immediate');
                        } catch (Exception $e) {
                            throw new Exception('Failed to cancel your subscription with the payment processor: ' . $e->getMessage());
                        }

                        if ($result) {
                            // The tier stays when another plan of theirs pays for it.
                            $current_subscription->end_here_now();

                            // Send cancellation email
                            try {
                                $tier_display = _change_tier_plan_name($current_subscription, $current_tier);
                                EmailSender::sendTemplate('subscription_cancelled', $user->get('usr_email'), [
                                    'recipient' => $user->export_as_array(),
                                    'tier_name' => $tier_display,
                                    'access_end_date' => 'Immediately',
                                ]);
                            } catch (Exception $e) {
                                error_log('Subscription cancel email failed: ' . $e->getMessage());
                            }

                            $page_vars['success_message'] = 'Your subscription has been cancelled successfully.';
                        } else {
                            throw new Exception('Unable to cancel your subscription. Please try again or contact support.');
                        }
                    } else {
                        // Stripe end-of-period cancellation
                        try {
                            $result = $stripe_helper->cancel_subscription($stripe_sub_id, 'period_end');
                        } catch (Exception $e) {
                            throw new Exception('Failed to schedule subscription cancellation with the payment processor: ' . $e->getMessage());
                        }

                        if ($result) {
                            $current_subscription->set('odi_subscription_cancel_at_period_end', true);
                            $current_subscription->set('odi_subscription_cancelled_time', $current_subscription->get('odi_subscription_period_end'));
                            $current_subscription->save();

                            $cancellation_date = date('F j, Y', strtotime($current_subscription->get('odi_subscription_period_end')));

                            // Send cancellation email
                            try {
                                $tier_display = _change_tier_plan_name($current_subscription, $current_tier);
                                EmailSender::sendTemplate('subscription_cancelled', $user->get('usr_email'), [
                                    'recipient' => $user->export_as_array(),
                                    'tier_name' => $tier_display,
                                    'access_end_date' => $cancellation_date,
                                ]);
                            } catch (Exception $e) {
                                error_log('Subscription cancel email failed: ' . $e->getMessage());
                            }

                            $page_vars['success_message'] = "Your subscription will be cancelled on {$cancellation_date}. You will retain access until then.";
                        } else {
                            throw new Exception('Unable to schedule your subscription cancellation. Please try again or contact support.');
                        }
                    }
                    break;

                case 'reactivate':
                    // Check if reactivation is enabled
                    if (!$page_vars['settings']['subscription_reactivation_enabled']) {
                        throw new Exception('Subscription reactivation is not currently available. Please contact support for assistance.');
                    }

                    // Can only reactivate if not expired
                    if ($is_expired) {
                        throw new Exception('Your subscription has expired and cannot be reactivated. Please purchase a new subscription.');
                    }

                    // Determine payment system
                    $paypal_sub_id = $current_subscription->get('odi_paypal_subscription_id');
                    $stripe_sub_id = $current_subscription->get('odi_stripe_subscription_id');

                    if (!$paypal_sub_id && !$stripe_sub_id) {
                        throw new Exception('Your subscription is not linked to a payment processor. Please contact support.');
                    }

                    if ($paypal_sub_id) {
                        require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));
                        $paypal = new PaypalHelper();
                        $result = $paypal->activate_subscription($paypal_sub_id);

                        if ($result) {
                            $current_subscription->set('odi_subscription_cancel_at_period_end', false);
                            $current_subscription->set('odi_subscription_cancelled_time', null);
                            $current_subscription->set('odi_subscription_status', 'active');
                            $current_subscription->save();

                            // Send reactivation email
                            try {
                                $tier_display = _change_tier_plan_name($current_subscription, $current_tier);
                                $period_end = $current_subscription->get('odi_subscription_period_end');
                                EmailSender::sendTemplate('subscription_reactivated', $user->get('usr_email'), [
                                    'recipient' => $user->export_as_array(),
                                    'tier_name' => $tier_display,
                                    'next_billing_date' => $period_end ? date('F j, Y', strtotime($period_end)) : '',
                                ]);
                            } catch (Exception $e) {
                                error_log('Subscription reactivate email failed: ' . $e->getMessage());
                            }

                            $page_vars['success_message'] = 'Your subscription has been reactivated successfully.';
                        } else {
                            throw new Exception('Unable to reactivate your PayPal subscription. Please try again or contact support.');
                        }
                    } else {
                        try {
                            $subscription = $stripe_helper->reactivate_subscription($stripe_sub_id);
                        } catch (Exception $e) {
                            throw new Exception('Failed to reactivate your subscription with the payment processor: ' . $e->getMessage());
                        }

                        if ($subscription) {
                            // Reverse every field the end-of-period cancellation set,
                            // not just the flag: a lingering cancelled_time keeps the
                            // subscription out of the active-subscription filter, so
                            // the reactivated subscriber would still read as lapsed.
                            $current_subscription->set('odi_subscription_cancel_at_period_end', false);
                            $current_subscription->set('odi_subscription_cancelled_time', null);
                            $current_subscription->set('odi_subscription_status', 'active');
                            $current_subscription->save();

                            // Send reactivation email
                            try {
                                $tier_display = _change_tier_plan_name($current_subscription, $current_tier);
                                $period_end = $current_subscription->get('odi_subscription_period_end');
                                EmailSender::sendTemplate('subscription_reactivated', $user->get('usr_email'), [
                                    'recipient' => $user->export_as_array(),
                                    'tier_name' => $tier_display,
                                    'next_billing_date' => $period_end ? date('F j, Y', strtotime($period_end)) : '',
                                ]);
                            } catch (Exception $e) {
                                error_log('Subscription reactivate email failed: ' . $e->getMessage());
                            }

                            $page_vars['success_message'] = 'Your subscription has been reactivated successfully. Billing will continue as normal.';
                        } else {
                            throw new Exception('Unable to reactivate your subscription. Please try again or contact support.');
                        }
                    }
                    break;

                default:
                    throw new Exception('Invalid subscription action requested. Please try again or contact support.');
            }
        } catch (Exception $e) {
            $page_vars['error_message'] = $e->getMessage();
            error_log('Subscription change error: ' . $e->getMessage());
        }

        // Reload data after changes
        $current_tier = SubscriptionTier::GetUserTier($user_id);
        $page_vars['current_tier'] = $current_tier;
        $current_tier_level = $current_tier ? $current_tier->get('sbt_tier_level') : 0;
        $page_vars = _change_tier_subscription($user_id) + $page_vars;
        $current_subscription = $page_vars['current_subscription'];
    }

    // The plan the subscription is for, when it is not the one the member has
    // (they were given a higher one, or bought it another way).
    $paid_tier = $current_subscription ? TierBilling::lineTier($current_subscription) : null;
    if (!$current_tier || !$paid_tier || (int)$paid_tier->key === (int)$current_tier->key) {
        $paid_tier = null;
    }
    $page_vars['paid_tier'] = $paid_tier;

    // Get all available tiers
    $all_tiers = MultiSubscriptionTier::GetAllActive();
    $page_vars['available_tiers'] = $all_tiers;

    // Prepare tier display data for the view
    $page_vars['tier_display_data'] = array();

    foreach ($all_tiers as $tier) {
        $tier_data = array(
            'tier' => $tier,
            'products' => array(),
            'is_current' => false,
            'is_paid_for' => $paid_tier && (int)$tier->key === (int)$paid_tier->key,
            'action_type' => null,
            'button_text' => '',
            'button_enabled' => false,
            'message' => ''
        );

        // Get products for this tier
        $tier_products = new MultiProduct([
            'pro_sbt_subscription_tier_id' => $tier->key,
            'is_active' => true,
            'deleted' => false
        ]);
        $tier_products->load();

        foreach ($tier_products as $product) {
            $versions = $product->get_product_versions();

            // Filter product versions by period
            foreach ($versions as $product_version) {
                $version_period = $product_version->is_subscription();

                // Only include products matching the selected period filter
                if ($version_period == $period_filter) {
                    $tier_data['products'][] = array(
                        'id' => $product->key,
                        'version_id' => $product_version->key,
                        'name' => $product->get('pro_name'),
                        'price' => $product_version->get('prv_version_price'),
                        'period' => $version_period
                    );
                    break; // Only add one matching version per product
                }
            }
        }

        $tier_level = $tier->get('sbt_tier_level');

        if ($current_tier && $tier->key == $current_tier->key) {
            // Current tier
            $tier_data['is_current'] = true;
            $tier_data['action_type'] = 'current';
            $tier_data['button_text'] = 'Current Plan';
        } elseif ($tier_level > $current_tier_level) {
            // Upgrade - always allowed
            $tier_data['action_type'] = 'upgrade';
            $tier_data['button_text'] = 'Upgrade Now';
            $tier_data['button_enabled'] = true;
        } elseif ($tier_level <= $current_tier_level && $tier_data['is_paid_for']) {
            // Nothing to move: the subscription is for this plan already.
            $tier_data['action_type'] = 'paid_for';
            $tier_data['button_text'] = 'Your Subscription';
        } elseif ($tier_level < $current_tier_level) {
            // Downgrade - check settings
            if (!$page_vars['settings']['subscription_downgrades_enabled']) {
                $tier_data['action_type'] = 'downgrade_disabled';
                $tier_data['button_text'] = 'Contact Support';
                $tier_data['message'] = 'Downgrades require support assistance';
            } else {
                $tier_data['action_type'] = 'downgrade';
                $tier_data['button_text'] = (strtolower($page_vars['settings']['subscription_downgrade_timing']) == 'immediate')
                    ? 'Downgrade Now'
                    : 'Downgrade at Period End';
                $tier_data['button_enabled'] = true;
            }
        }

        // Said before the button is pressed. A downgrade at the period's end
        // changes nothing at once and takes no cancel back.
        if ($page_vars['takes_back_cancel'] && $tier_data['button_enabled'] && ($tier_data['action_type'] === 'upgrade'
                || strtolower($page_vars['settings']['subscription_downgrade_timing']) == 'immediate')) {
            $tier_data['message'] = 'Choosing this plan takes back your cancellation. It renews until you cancel it.';
        }

        $page_vars['tier_display_data'][] = $tier_data;
    }

    // Prepare cancellation button data
    $page_vars['show_cancel_button'] = false;
    $page_vars['cancel_button_text'] = '';
    $page_vars['cancel_confirm_text'] = '';

    if ($page_vars['has_active_subscription'] && !$page_vars['has_cancelled_subscription']) {
        // No button for a plan an app store bills: the page says where that is cancelled.
        $page_vars['show_cancel_button'] = $page_vars['settings']['subscription_cancellation_enabled']
            && $current_subscription->subscription_cancel_blocker() === null;
        // As the cancel above does it: PayPal ends a plan at once whatever the
        // timing setting says, and so does a plan that costs nothing.
        $by_paypal = (bool)$current_subscription->get('odi_paypal_subscription_id');
        $ends_now = $by_paypal || $current_subscription->is_free_subscription()
            || strtolower($page_vars['settings']['subscription_cancellation_timing']) == 'immediate';
        $page_vars['cancel_button_text'] = $ends_now ? 'Cancel Immediately' : 'Cancel at Period End';
        $page_vars['cancel_confirm_text'] = 'Cancel your subscription? ' . ($by_paypal ? 'PayPal ends it now.'
            : ($ends_now ? 'It ends now.' : 'It stays active until the end of the period you have paid for.'));
    }

    // Prepare reactivation button data
    $page_vars['show_reactivate_button'] = false;

    if ($page_vars['has_cancelled_subscription'] && !$page_vars['is_expired']) {
        $page_vars['show_reactivate_button'] = $page_vars['settings']['subscription_reactivation_enabled'];
    }

    return LogicResult::render($page_vars);
}

function change_tier_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Change the current user\'s subscription tier. action=upgrade or downgrade requires product_id, and product_version_id when the plan is sold at more than one price; cancel and reactivate need neither. An upgrade, or a downgrade that takes effect at once, takes back a cancellation that is waiting for the end of the period.',
		'requires_session' => true,
		'mutates'          => true,
		'ai_agent'         => 'confirm',
		'input'            => [
			'action' => ['type' => 'select', 'required' => true, 'label' => 'Action', 'options' => ['upgrade', 'downgrade', 'cancel', 'reactivate']],
			'product_id' => ['type' => 'int', 'required' => false, 'label' => 'Product ID (upgrade / downgrade)'],
			'product_version_id' => ['type' => 'int', 'required' => false, 'label' => 'Price of the product (upgrade / downgrade)'],
		],
	];
}
?>
