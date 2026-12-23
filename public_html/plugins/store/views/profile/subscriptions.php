<?php
	// @version 1.14 - a subscription PayPal suspended is listed, with Cancel
	// @version 1.13 - a member with no subscription, and one with no order, is told so
	// @version 1.12 - Start a New Subscription only for a member who has none; an order's total is in the site's currency
	// @version 1.11 - a subscription bought for nothing has a Cancel button, and its question says it ends now
	// @version 1.10 - shown while the store is on; the change-tier link only while it sells tiers
	// @version 1.9 - the change-tier link is the account area's page
	// @version 1.8 - store page addresses come from the store's area words (StoreAddress), never written here
	// @version 1.7 - a subscription's state is said in words (OrderItem::subscription_state_words), not the provider's code
	// @version 1.6 - the cancel and undo questions name both buttons (Cancel subscription / Keep it)
	// @version 1.5 - Undo cancel for a cancel waiting for the period end; the cancel question adds the provider's own
	//                words on what happens to what the line pays for (hosting_after_purchase S2, S4)
	// @version 1.4 - the line's name is OrderItem::buyer_label(), shared with the payment-failed email
	// @version 1.3 - each subscription names its product and its first answer a buyer reads (the site, for a per-site product)
	// @version 1.2 - a subscription cancelled to end at the period end stays listed, 'Cancelled — active until <date>' (B91);
	//                the price shows the plan's own period and the site's currency, not '$X/month' (B92)
	// @version 1.1 - Cancel is a POST button with a confirm (it was a link any site could send a buyer to);
	//                an app-store subscription shows where its buyer cancels it

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('subscriptions_logic.php', 'logic', 'system', null, 'store', false));

	$page_vars = process_logic(subscriptions_logic(array_merge($_GET, $_POST, $params ?? [])));

	$currency = Globalvars::get_instance()->get_setting('site_currency');

	$page = new PublicPage();
	// One token for every Cancel button on the page (single-button action forms).
	$cancel_token = $page->getFormWriter('subscription_cancel')->getCSRFToken();
	$page->public_header([
		'is_valid_page' => $is_valid_page ?? false,
		'title' => 'My Subscriptions',
	]);
?>
<div class="jy-ui">
<section class="jy-content-section">
    <div class="jy-container">
        <div class="jy-narrow-lg">

            <div class="jy-page-header">
                <div class="jy-page-header-bar">
                    <div>
                        <h1>My Subscriptions</h1>
                        <span class="muted"><?php echo htmlspecialchars($page_vars['user']->display_name()); ?></span>
                    </div>
                    <nav class="jy-breadcrumbs" aria-label="breadcrumb">
                        <ol>
                            <li><a href="/">Home</a></li>
                            <li><a href="/profile">My Profile</a></li>
                            <li class="active">Subscriptions</li>
                        </ol>
                    </nav>
                </div>
            </div>

            <!-- User summary -->
            <div class="jy-panel jy-subs-summary">
                <div>
                    <h5 class="jy-subs-name"><?php echo htmlspecialchars($page_vars['user']->display_name()); ?></h5>
                    <p class="muted text-sm jy-tight"><?php echo htmlspecialchars($page_vars['user']->login_label()); ?></p>
                    <?php if($page_vars['user']->get('usr_timezone')): ?>
                    <p class="muted text-sm jy-tight"><?php echo htmlspecialchars($page_vars['user']->get('usr_timezone')); ?></p>
                    <?php endif; ?>
                </div>
                <a href="/profile/account_edit" class="btn btn-outline">Edit Profile</a>
            </div>

            <!-- Active Subscriptions -->
            <?php if($page_vars['settings']->get_setting('products_active')): ?>
            <div class="card">
                <div class="card-header">
                    <h5 class="jy-tight">Your Subscriptions</h5>
                </div>
                <div class="card-body">
                    <?php if(empty($page_vars['active_subscriptions']) || !count($page_vars['active_subscriptions'])): ?>
                        <p class="muted jy-tight">No active subscriptions.</p>
                    <?php else: ?>
                        <?php foreach($page_vars['active_subscriptions'] as $subscription): ?>
                        <?php
                        if($subscription->subscription_is_cancelled()){
                            // The time it ends: still to come for a cancel at period end.
                            $ends = (string)$subscription->get('odi_subscription_cancelled_time');
                            $status = (strtotime($ends . ' UTC') > time() ? 'Cancelled — active until ' : 'Canceled on ')
                                . LibraryFunctions::convert_time($ends, 'UTC', $page_vars['session']->get_timezone());
                            $action = '';
                            if ($subscription->can_resume()) {
                                // Taken back before the end of the paid period: billing carries on.
                                $action = '<form method="post" action="' . htmlspecialchars(StoreAddress::get('account', 'recurring_action'), ENT_QUOTES, 'UTF-8') . '" class="jy-inline"'
                                    . ' data-jy-confirm="' . htmlspecialchars('Undo the cancel? The subscription carries on and renews as before.', ENT_QUOTES) . '"'
                                    . ' data-jy-confirm-label="Keep my subscription" data-jy-confirm-style="primary" data-jy-cancel-label="Leave it cancelled">'
                                    . '<input type="hidden" name="order_item_id" value="' . (int)$subscription->key . '">'
                                    . '<input type="hidden" name="action" value="resume">'
                                    . '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars((string)$cancel_token) . '">'
                                    . '<button type="submit" class="btn btn-secondary btn-sm">Undo cancel</button>'
                                    . '</form>';
                            }
                        } else {
                            $status = $subscription->subscription_state_words();
                            $blocker = $subscription->subscription_cancel_blocker();
                            if ($blocker !== null) {
                                $action = '<span class="muted text-sm">' . htmlspecialchars($blocker) . '</span>';
                            } else {
                                // A POST, never a link: a link is a GET any site can send
                                // this browser to. The kit's confirm (base.js), which every
                                // theme loads.
                                $confirm = $subscription->get_payment_source() === 'paypal'
                                    ? 'Cancel this subscription? PayPal ends it now.'
                                    : ($subscription->is_free_subscription()
                                        ? 'Cancel this subscription? It ends now.'
                                        : 'Cancel this subscription? It stays active until the end of the period you have paid for.');
                                // What the subscription pays for may carry on, or end, on its
                                // own terms (a hosted site's grace): its provider says.
                                $notice = $subscription->cancel_notice();
                                if ($notice !== '') {
                                    $confirm .= ' ' . $notice;
                                }
                                $action = '<form method="post" action="' . htmlspecialchars(StoreAddress::get('account', 'recurring_action'), ENT_QUOTES, 'UTF-8') . '" class="jy-inline"'
                                    . ' data-jy-confirm="' . htmlspecialchars($confirm, ENT_QUOTES) . '"'
                                    . ' data-jy-confirm-label="Cancel subscription" data-jy-cancel-label="Keep it">'
                                    . '<input type="hidden" name="order_item_id" value="' . (int)$subscription->key . '">'
                                    . '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars((string)$cancel_token) . '">'
                                    . '<button type="submit" class="btn btn-ghost btn-sm jy-subs-cancel">Cancel</button>'
                                    . '</form>';
                            }
                        }
                        ?>
                        <div class="jy-subs-row">
                            <div>
                                <?php
                                // What the subscription is for: a buyer with two at the same
                                // price cannot otherwise tell which one to cancel.
                                $sub_label = $subscription->buyer_label();
                                ?>
                                <?php if($sub_label !== ''): ?>
                                <p class="jy-tight"><strong><?php echo htmlspecialchars($sub_label); ?></strong></p>
                                <?php endif; ?>
                                <p class="jy-subs-amt"><?php echo htmlspecialchars($subscription->subscription_price_label()); ?></p>
                                <p class="muted text-sm jy-tight"><?php echo htmlspecialchars($status); ?></p>
                            </div>
                            <?php if($action): ?>
                            <div><?php echo $action; ?></div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <?php
                    // A member with no subscription is offered the recurring
                    // donation, on a site that sells one.
                    $start_product = empty($page_vars['active_subscriptions']) || !count($page_vars['active_subscriptions']) ? Product::get_by_link('recurring-donation') : null;
                    if ($start_product && $start_product->get('pro_is_active') && ($start_url = $start_product->get_url())): ?>
                    <div class="jy-mt-5">
                        <a href="<?php echo htmlspecialchars($start_url, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">Start a New Subscription</a>
                    </div>
                    <?php endif; ?>

                    <div class="jy-subs-links">
                        <?php if (TierBilling::sellsTiers()): ?>
                        <a href="<?php echo htmlspecialchars(StoreAddress::get('account', 'change_tier'), ENT_QUOTES, 'UTF-8'); ?>" class="text-sm">Change Subscription Plan</a>
                        <?php endif; ?>
                        <a href="<?php echo htmlspecialchars(StoreAddress::get('account', 'billing'), ENT_QUOTES, 'UTF-8'); ?>" class="text-sm">Manage Payment Method</a>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Order History -->
            <?php if($page_vars['settings']->get_setting('products_active')): ?>
            <div class="card">
                <div class="card-header">
                    <h5 class="jy-tight">Your Orders</h5>
                </div>
                <div class="card-body">
                    <?php if(empty($page_vars['orders']) || !count($page_vars['orders'])): ?>
                        <p class="muted jy-tight">No orders found.</p>
                    <?php else: ?>
                        <?php foreach($page_vars['orders'] as $order): ?>
                        <div class="jy-subs-orderrow">
                            <p class="jy-subs-amt">Order #<?php echo htmlspecialchars($order->key); ?> &mdash; <?php echo CurrencyHelper::money($order->get('ord_total_cost'), $currency); ?></p>
                            <p class="muted text-sm jy-tight"><?php echo LibraryFunctions::convert_time($order->get('ord_timestamp'), 'UTC', $page_vars['session']->get_timezone(), 'M d, Y'); ?></p>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

        </div>
    </div>
</section>
</div>
<?php
$page->public_footer(['track' => TRUE, 'show_survey' => TRUE]);
?>
