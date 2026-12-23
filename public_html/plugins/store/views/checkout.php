<?php
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('checkout_logic.php', 'logic', 'system', null, 'store', false));

    $page_vars = process_logic(checkout_logic(array_merge($_GET, $_POST, $params ?? [])));
    $cart            = $page_vars['cart'];
    $currency_symbol = $page_vars['currency_symbol'];
    $currency_code   = $page_vars['currency_code'];
    $settings        = Globalvars::get_instance();
    $session         = $page_vars['session'];
    $require_login   = $page_vars['require_login'];
    $sections        = $page_vars['sections'];
    $prefill_name    = $page_vars['prefill_name'];
    $has_name_from_cart = $page_vars['has_name_from_cart'];

    $page = new PublicPage();
    $page->public_header([
        'is_valid_page' => $is_valid_page,
        'title'         => 'Checkout',
        'noheader'      => true,
    ]);
?>
<div class="jy-ui">

<?php if (StripeHelper::isTestMode()): ?>
<div class="jy-checkout-testbar">
    <strong>Test Mode</strong> — Checkout type: <?php echo htmlspecialchars($settings->get_setting('checkout_type'), ENT_QUOTES, 'UTF-8'); ?>
</div>
<?php endif; ?>

<section class="jy-checkout-wrap" data-co-checkout-url="<?php echo htmlspecialchars(StoreAddress::get('cart', 'checkout'), ENT_QUOTES, 'UTF-8'); ?>" data-co-charge-url="<?php echo htmlspecialchars(StoreAddress::get('cart', 'charge'), ENT_QUOTES, 'UTF-8'); ?>">
<?php // Removing a line or a coupon is a POST: one empty form, and each Remove is a button that sends through it (no nested forms). ?>
<form id="jy-cart-act" method="post" action="<?php echo htmlspecialchars(StoreAddress::get('cart', 'checkout'), ENT_QUOTES, 'UTF-8'); ?>"></form>

    <div class="jy-container">

    <?php
    // Display session messages (payment errors, etc.)
    $checkout_messages = $session->get_messages(StoreAddress::get('cart', 'checkout'));
    $session->mark_shown($checkout_messages);
    if (!empty($checkout_messages)):
        foreach ($checkout_messages as $msg):
            $is_error_msg = ($msg->get_message_class() === 'error');
    ?>
    <div class="jy-checkout-msg <?php echo $is_error_msg ? 'is-error' : 'is-info'; ?>" role="alert">
        <span class="jy-checkout-msg-icon"><?php echo $is_error_msg ? '&#9888;' : '&#8505;'; ?></span>
        <div>
            <?php if ($msg->message_title): ?><strong><?php echo htmlspecialchars($msg->message_title, ENT_QUOTES, 'UTF-8'); ?>:</strong> <?php endif; ?>
            <?php echo htmlspecialchars($msg->message, ENT_QUOTES, 'UTF-8'); ?>
            <?php echo $msg->report_link_html(); ?>
        </div>
    </div>
    <?php
        endforeach;
    endif;
    ?>

    <?php
    // Campaign coupon flash — shown once when a valid ?coupon= URL lands the visitor here
    $coupon_flash = ShoppingCart::pending_coupon_flash();
    if ($coupon_flash):
    ?>
    <div class="jy-checkout-flash" role="status">
        <?php echo $coupon_flash; ?>
    </div>
    <?php endif; ?>

    <?php if (empty($cart->items)): ?>
        <div class="jy-checkout-empty">
            <div class="jy-checkout-empty-icon">&#128722;</div>
            <h2 class="jy-checkout-empty-h">Your cart is empty</h2>
            <p class="jy-checkout-empty-p">Add some items to get started.</p>
            <?php if ($settings->get_setting('products_list_items_active')): ?>
            <a href="<?php echo htmlspecialchars(StoreAddress::get('products', 'products'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">Browse Products</a>
            <?php endif; ?>
        </div>
    <?php else:
        // CHECKOUT_START conversion event — fires once per cart cycle when the visitor
        // reaches the checkout page with items in cart. Flag cleared on PURCHASE and on cart emptied.
        if (empty($_SESSION['checkout_started'])) {
            require_once(PathHelper::getIncludePath('data/visitor_events_class.php'));
            $session->save_visitor_event(VisitorEvent::TYPE_CHECKOUT_START);
            $_SESSION['checkout_started'] = true;
        }
    ?>

        <?php
        // A line bought at the end of a longer path shows that path's own
        // steps; checkout's sections then go by name, not by a second count.
        $purchase_path_headings = $page_vars['purchase_path_headings'];
        foreach ($purchase_path_headings as $heading) { echo $heading; }
        ?>

        <!-- Progress Indicator -->
        <?php
        $total_sections = count($sections);
        $completed_count = 0;
        $active_number = 1;
        $active_title = '';
        foreach ($sections as $sk => $sv) {
            if ($sv['state'] == 'completed') $completed_count++;
            if ($sv['state'] == 'active') { $active_number = $sv['number']; $active_title = $sv['title']; }
        }
        $step_label = (!empty($purchase_path_headings) && $active_title !== '')
            ? $active_title
            : 'Step ' . $active_number . ' of ' . $total_sections;
        $progress_pct = ($total_sections > 0) ? round(($completed_count / $total_sections) * 100) : 0;
        ?>
        <div class="jy-checkout-progress">
            <div class="jy-checkout-progress-head">
                <span class="jy-checkout-step-label" aria-current="step"><?php echo htmlspecialchars($step_label); ?></span>
            </div>
            <div class="jy-checkout-track">
                <div id="progress-bar" class="jy-checkout-bar" style="--jy-checkout-progress: <?php echo $progress_pct; ?>%;"></div>
            </div>
        </div>

        <?php $total_discount = 0; ?>

        <!-- Mobile Order Summary (shown on desktop via media query) -->
        <div id="mobile-order-summary" class="jy-checkout-mobilesummary">
            <div class="jy-checkout-mobilecard" data-co-toggle>
                <div class="jy-checkout-mobilerow">
                    <span class="jy-fw-600">Order: <?php
                        $first_item = reset($cart->items);
                        echo htmlspecialchars($first_item[1]->get('pro_name'), ENT_QUOTES, 'UTF-8');
                    ?></span>
                    <span class="jy-checkout-mobile-price">
                        <strong class="jy-checkout-mobile-total"><?php echo $currency_symbol . number_format($cart->get_total() - $total_discount, 2, '.', ','); ?></strong>
                        <span class="jy-checkout-chevron">&#9660;</span>
                    </span>
                </div>
                <div class="jy-checkout-mobiledetail">
                    <?php foreach ($cart->items as $key => $cart_item):
                        list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
                    ?>
                    <div class="jy-checkout-mobile-itemrow">
                        <span><?php echo htmlspecialchars($product->get('pro_name'), ENT_QUOTES, 'UTF-8'); ?></span>
                        <span><?php echo $currency_symbol . number_format($price, 2, '.', ',') . htmlspecialchars($product_version->price_period_suffix(), ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="jy-checkout-layout">

            <!-- Accordion (left) -->
            <div class="jy-checkout-accordion" id="checkout-accordion">
            <div aria-live="polite" id="checkout-status" class="jy-sr-only"></div>
            <?php foreach ($sections as $section_key => $section): ?>
                <fieldset class="checkout-section" data-section="<?php echo $section_key; ?>" data-state="<?php echo $section['state']; ?>">
                    <legend class="jy-sr-only"><?php echo htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8'); ?></legend>

                    <!-- Section Header -->
                    <div class="section-header" role="button" tabindex="0"
                        id="header-<?php echo $section_key; ?>"
                        aria-expanded="<?php echo ($section['state'] == 'active') ? 'true' : 'false'; ?>"
                        aria-controls="body-<?php echo $section_key; ?>"
                        data-co-open="<?php echo htmlspecialchars($section_key); ?>">
                        <div class="jy-checkout-headleft">
                            <span aria-hidden="true" class="section-badge">
                                <?php if ($section['state'] == 'completed'): ?>&#10003;<?php else: echo $section['number']; endif; ?>
                            </span>
                            <strong class="jy-checkout-sectitle"><?php echo htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        </div>
                        <?php if ($section['state'] == 'completed' && $section['summary']): ?>
                        <div class="section-summary">
                            <span class="jy-checkout-sumtext"><?php echo $section['summary']; ?></span>
                            <span class="jy-checkout-sumedit">Edit</span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Section Body -->
                    <div class="section-body" id="body-<?php echo $section_key; ?>"
                         role="region" aria-labelledby="header-<?php echo $section_key; ?>">

                    <?php if ($section_key == 'billing'): ?>
                        <!-- BILLING USER SECTION -->
                        <?php
                        $is_logged_in = $session->is_logged_in();
                        if (!isset($user)) {
                            $user = $is_logged_in ? new User($session->get_user_id(), TRUE) : null;
                        }
                        // Logged-in users with a complete profile see read-only summary.
                        // Logged-in users with missing first/last names see editable name fields with email read-only.
                        $logged_in_complete = $is_logged_in
                            && trim((string)$user->get('usr_first_name')) !== ''
                            && trim((string)$user->get('usr_last_name')) !== '';
                        ?>
                        <?php if ($logged_in_complete):
                            $display_name = trim($user->get('usr_first_name') . ' ' . $user->get('usr_last_name'));
                        ?>
                            <div class="jy-checkout-userbox">
                                <div>
                                    <div class="jy-checkout-username"><?php echo htmlspecialchars($display_name, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="jy-checkout-useremail"><?php echo htmlspecialchars($user->get('usr_email'), ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>
                                <a href="<?php echo htmlspecialchars('/logout?redirect=' . rawurlencode(StoreAddress::get('cart', 'cart')), ENT_QUOTES, 'UTF-8'); ?>" class="jy-checkout-notyou">Not you?</a>
                            </div>
                            <input type="hidden" id="contact_email" value="<?php echo htmlspecialchars($user->get('usr_email'), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" id="billing_first_name" value="<?php echo htmlspecialchars($user->get('usr_first_name'), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" id="billing_last_name" value="<?php echo htmlspecialchars($user->get('usr_last_name'), ENT_QUOTES, 'UTF-8'); ?>">
                        <?php elseif ($is_logged_in): ?>
                            <div class="jy-checkout-signedin">
                                Signed in as <strong><?php echo htmlspecialchars($user->get('usr_email'), ENT_QUOTES, 'UTF-8'); ?></strong>. Please confirm your name to continue.
                            </div>
                            <input type="hidden" id="contact_email" value="<?php echo htmlspecialchars($user->get('usr_email'), ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="jy-checkout-namegrid">
                                <div>
                                    <label for="billing_first_name" class="jy-checkout-label">First Name <span class="jy-checkout-req">*</span></label>
                                    <input type="text" id="billing_first_name" name="billing_first_name" maxlength="64"
                                           value="<?php echo htmlspecialchars($cart->billing_user['billing_first_name'] ?? $user->get('usr_first_name') ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                           class="jy-checkout-input"
                                           required autocomplete="given-name">
                                </div>
                                <div>
                                    <label for="billing_last_name" class="jy-checkout-label">Last Name <span class="jy-checkout-req">*</span></label>
                                    <input type="text" id="billing_last_name" name="billing_last_name" maxlength="64"
                                           value="<?php echo htmlspecialchars($cart->billing_user['billing_last_name'] ?? $user->get('usr_last_name') ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                           class="jy-checkout-input"
                                           required autocomplete="family-name">
                                </div>
                            </div>
                        <?php else: ?>
                            <!-- Email -->
                            <div class="jy-checkout-field">
                                <label for="contact_email" class="jy-checkout-label">Email Address <span class="jy-checkout-req">*</span></label>
                                <input type="email" id="contact_email" name="billing_email" maxlength="64"
                                       value="<?php echo htmlspecialchars($cart->billing_user['billing_email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                       class="jy-checkout-input"
                                       required autocomplete="email" placeholder="your@email.com">
                                <div id="contact_email_exists" class="jy-checkout-emailexists" hidden>
                                    Welcome back! This email already has an account. <a href="#" data-co-action="login">Log in</a> to check out with it.
                                </div>
                            </div>

                            <!-- Name -->
                            <div class="jy-checkout-namegrid">
                                <div>
                                    <label for="billing_first_name" class="jy-checkout-label">First Name <span class="jy-checkout-req">*</span></label>
                                    <input type="text" id="billing_first_name" name="billing_first_name" maxlength="64"
                                           value="<?php echo htmlspecialchars($cart->billing_user['billing_first_name'] ?? $prefill_name['first'], ENT_QUOTES, 'UTF-8'); ?>"
                                           class="jy-checkout-input"
                                           required autocomplete="given-name">
                                </div>
                                <div>
                                    <label for="billing_last_name" class="jy-checkout-label">Last Name <span class="jy-checkout-req">*</span></label>
                                    <input type="text" id="billing_last_name" name="billing_last_name" maxlength="64"
                                           value="<?php echo htmlspecialchars($cart->billing_user['billing_last_name'] ?? $prefill_name['last'], ENT_QUOTES, 'UTF-8'); ?>"
                                           class="jy-checkout-input"
                                           required autocomplete="family-name">
                                </div>
                            </div>
                        <?php endif; ?>

                        <div id="billing_errors" class="jy-checkout-errors" hidden></div>

                        <div class="jy-checkout-actions">
                            <?php if ($cart->get_total() <= 0): ?>
                            <button type="button" class="btn btn-primary jy-w-full" data-co-action="complete">Complete Order</button>
                            <?php else: ?>
                            <button type="button" class="btn btn-primary jy-w-full" data-co-continue="billing">Continue</button>
                            <?php endif; ?>
                            <?php $consent_copy = LibraryFunctions::consent_copy('continuing'); if ($consent_copy): ?>
                            <p class="jy-checkout-consent">
                                <?php echo $consent_copy; ?>
                            </p>
                            <?php endif; ?>
                        </div>

                    <?php elseif ($section_key == 'payment'): ?>
                        <!-- PAYMENT SECTION -->
                        <?php if ($require_login): ?>
                        <div class="alert alert-warning">
                            <?php if ($session->is_logged_in()): ?>
                            The email <strong><?php echo htmlspecialchars($cart->billing_user['billing_email'], ENT_QUOTES, 'UTF-8'); ?></strong> belongs to another account.
                            <button type="submit" form="jy-cart-act" name="use_current_user" value="1" class="jy-link-button">Bill your own account</button>, or log in to that account to check out with it.
                            <?php else: ?>
                            The email <strong><?php echo htmlspecialchars($cart->billing_user['billing_email'], ENT_QUOTES, 'UTF-8'); ?></strong> already exists in our system.
                            <a href="/login">Log in</a> to continue checkout.
                            <?php endif; ?>
                        </div>
                        <?php elseif (!empty($page_vars['payment_refusal'])): ?>
                        <div class="alert alert-warning">
                            <?php echo htmlspecialchars($page_vars['payment_refusal'], ENT_QUOTES, 'UTF-8'); ?>
                            <a href="<?php echo htmlspecialchars(StoreAddress::get('cart', 'cart'), ENT_QUOTES, 'UTF-8'); ?>">Go to your cart</a>
                        </div>
                        <?php else: ?>

                            <?php if (($settings->get_setting('checkout_type') == 'stripe_checkout' || $settings->get_setting('checkout_type') == 'stripe_regular') && !empty($page_vars['stripe_helper'])): ?>
                            <div class="jy-checkout-pay-stripe">
                                <?php
                                $formwriter = $page->getFormWriter('form_stripe');
                                if ($settings->get_setting('checkout_type') == 'stripe_checkout') {
                                    echo '<h5 class="jy-checkout-payhead">Review & Pay</h5>';
                                    echo $page_vars['stripe_helper']->output_stripe_checkout_form($cart->get_hash(),
                                        'Pay ' . $currency_symbol . number_format($cart->get_total(), 2, '.', ','));
                                } else {
                                    echo $page_vars['stripe_helper']->output_stripe_regular_form($formwriter, '',
                                        'Pay ' . $currency_symbol . number_format($cart->get_total(), 2, '.', ','));
                                }
                                ?>
                            </div>
                            <?php endif; ?>

                            <?php if ($settings->get_setting('use_paypal_checkout') && !empty($page_vars['paypal_helper'])): ?>
                            <?php if ($cart->is_paypal_available()): ?>
                            <div class="jy-checkout-pay-paypal<?php if ($settings->get_setting('checkout_type')): ?> is-divided<?php endif; ?>">
                                <h5 class="jy-checkout-payhead">Pay with PayPal</h5>
                                <?php
                                if ($cart->get_num_recurring() == 1 && $cart->get_num_non_recurring() == 0) {
                                    echo $page_vars['paypal_helper']->output_paypal_subscription_checkout_code($cart->get_hash());
                                } else {
                                    echo $page_vars['paypal_helper']->output_paypal_checkout_code($page_vars['paypal_item_list'], $cart->get_hash());
                                }
                                ?>
                            </div>
                            <?php else: ?>
                            <div class="jy-checkout-paypal-unavail">
                                PayPal is not available for carts containing a mix of subscriptions and other items. You can pay with Stripe, or check out subscriptions separately.
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>

                            <?php
                            // What the buyer agrees to by paying, where they pay.
                            $co_terms = trim((string)$settings->get_setting('terms_url'));
                            $co_privacy = trim((string)$settings->get_setting('privacy_url'));
                            $co_links = array();
                            if ($co_terms !== '') { $co_links[] = '<a href="' . htmlspecialchars($co_terms, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Terms</a>'; }
                            if ($co_privacy !== '') { $co_links[] = '<a href="' . htmlspecialchars($co_privacy, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Privacy Policy</a>'; }
                            $co_recurring = $cart->get_num_recurring() > 0;
                            if ($co_links || $co_recurring): ?>
                            <p class="jy-muted jy-checkout-agree"><small>
                                <?php if ($co_links): ?>By paying you agree to our <?php echo implode(' and ', $co_links); ?>.<?php endif; ?>
                                <?php if ($co_recurring): ?>A subscription renews until you cancel it, which you can do at any time from your account.<?php endif; ?>
                            </small></p>
                            <?php endif; ?>

                            <div class="jy-checkout-secure">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="jy-checkout-secure-icon" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                Your order is protected by 256-bit SSL encryption
                            </div>
                        <?php endif; ?>

                    <?php endif; ?>

                    </div><!-- /section-body -->
                </fieldset><!-- /checkout-section -->
            <?php endforeach; ?>
            </div><!-- /accordion -->

            <!-- Order Summary (right) -->
            <div class="jy-checkout-summary-col" id="order-summary">
                <div class="jy-checkout-summary-card">
                    <div class="jy-checkout-summary-head">
                        <h3 class="jy-checkout-summary-title">Order Summary</h3>
                    </div>

                    <?php
                    $total_discount = 0;
                    foreach ($cart->items as $key => $cart_item):
                        list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
                        if ($discount) $total_discount += $discount;
                    ?>
                    <div class="jy-checkout-lineitem">
                        <div class="jy-checkout-lineitem-row">
                            <div class="jy-flex1min">
                                <h6 class="jy-checkout-lineitem-name">
                                    <?php echo htmlspecialchars($product->get('pro_name'), ENT_QUOTES, 'UTF-8'); ?>
                                    <small class="jy-muted"><?php echo htmlspecialchars($product_version->get('prv_version_name'), ENT_QUOTES, 'UTF-8'); ?></small>
                                </h6>
                                <?php if (!empty($data['full_name_first'])): ?>
                                <small class="jy-muted">
                                    <?php echo htmlspecialchars($data['full_name_first'] . ' ' . $data['full_name_last'], ENT_QUOTES, 'UTF-8'); ?>
                                </small>
                                <?php endif; ?>
                                <?php
                                // What a requirement recorded about this line (a domain, a
                                // configured site), as the cart shows it; 'internal' answers are the admin's.
                                foreach ($data as $co_val):
                                    if (!is_array($co_val) || !isset($co_val['question'], $co_val['answer'])
                                            || !empty($co_val['internal']) || (string)$co_val['answer'] === '') { continue; }
                                ?>
                                <small class="jy-muted" style="display:block;">
                                    <?php echo htmlspecialchars($co_val['question'] . ': ' . $co_val['answer'], ENT_QUOTES, 'UTF-8'); ?>
                                </small>
                                <?php endforeach; ?>
                            </div>
                            <div class="jy-checkout-lineitem-pricewrap">
                                <div class="jy-checkout-price">
                                    <?php echo $currency_symbol . number_format($price, 2, '.', ',') . htmlspecialchars($product_version->price_period_suffix(), ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if ($discount): ?>
                                    <div class="jy-checkout-discount">-<?php echo $currency_symbol . number_format($discount, 2, '.', ','); ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <!-- Per-item actions -->
                        <div class="jy-checkout-itemactions">
                            <a href="<?php echo $product->get_url(); ?>?edit_item=<?php echo $key; ?>" class="jy-checkout-link">Edit</a>
                            <button type="submit" form="jy-cart-act" name="r" value="<?php echo (int)$key; ?>" class="jy-checkout-link-danger" style="background:none;border:0;padding:0;font:inherit;cursor:pointer">Remove</button>
                        </div>
                    </div>
                    <?php endforeach; ?>

                    <?php if ($settings->get_setting('coupons_active')): ?>
                    <div class="jy-checkout-coupon">
                        <?php if (!empty($cart->coupon_codes)): ?>
                        <div class="jy-checkout-coupon-chips">
                            <?php foreach ($cart->coupon_codes as $coupon_code): ?>
                            <span class="jy-checkout-chip">
                                <?php echo htmlspecialchars($coupon_code, ENT_QUOTES, 'UTF-8'); ?>
                                <a href="#" data-co-remove-coupon="<?php echo htmlspecialchars($coupon_code, ENT_QUOTES, 'UTF-8'); ?>" class="jy-checkout-chip-x">&times;</a>
                            </span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <?php if (StripeHelper::isTestMode() && !empty($page_vars['all_coupons']) && count($page_vars['all_coupons'])): ?>
                        <div class="jy-checkout-coupon-test">
                            Test:
                            <?php foreach ($page_vars['all_coupons'] as $coupon): ?>
                            <a href="#" data-co-apply-coupon="<?php echo htmlspecialchars($coupon->get('ccd_code'), ENT_QUOTES, 'UTF-8'); ?>" class="jy-checkout-coupon-testlink">
                                <?php echo htmlspecialchars($coupon->get('ccd_code'), ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <div class="jy-checkout-coupon-row">
                            <input type="text" id="coupon_code_input" placeholder="Coupon code" class="jy-checkout-coupon-input">
                            <button type="button" class="btn btn-outline jy-checkout-coupon-apply" data-co-action="apply-coupon">Apply</button>
                        </div>
                        <div id="coupon_error" class="jy-checkout-coupon-error" hidden></div>
                        <?php if (!empty($page_vars['coupon_error'])): ?>
                        <div class="jy-checkout-coupon-error">
                            <?php echo htmlspecialchars($page_vars['coupon_error'], ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div class="jy-checkout-totals">
                        <dl class="jy-checkout-totals-dl">
                            <?php if ($total_discount > 0): ?>
                            <dt class="jy-checkout-subtotal-dt">Subtotal:</dt>
                            <dd><?php echo $currency_symbol . number_format($cart->get_total() + $total_discount, 2, '.', ','); ?></dd>
                            <dt class="jy-checkout-discount-dt">Discount:</dt>
                            <dd class="jy-checkout-discount-dd">-<?php echo $currency_symbol . number_format($total_discount, 2, '.', ','); ?></dd>
                            <?php endif; ?>
                            <dt class="jy-checkout-total-dt<?php if ($total_discount > 0): ?> is-bordered<?php endif; ?>">Total:</dt>
                            <dd class="jy-checkout-total-dd<?php if ($total_discount > 0): ?> is-bordered<?php endif; ?>">
                                <?php echo $currency_symbol . number_format($cart->get_total(), 2, '.', ','); ?>
                            </dd>
                        </dl>
                        <?php
                        // A subscription's first payment is in today's total;
                        // say what it renews at, so the total is not read as
                        // a one-time price.
                        $renewals = array();
                        foreach ($cart->items as $cart_item) {
                            list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
                            if ($product_version->is_subscription()) {
                                $renewals[] = $currency_symbol . number_format($quantity * $price - $discount, 2, '.', ',')
                                    . $product_version->price_period_suffix();
                            }
                        }
                        ?>
                        <?php if ($renewals): ?>
                        <p class="jy-muted"><small>Today's total includes the first payment of
                            <?php echo htmlspecialchars(implode(' and ', $renewals), ENT_QUOTES, 'UTF-8'); ?>,
                            which renews until you cancel.</small></p>
                        <?php endif; ?>
                    </div>

                    <div class="jy-checkout-addmore">
                        <?php if ($settings->get_setting('products_list_items_active')): ?>
                        <a href="<?php echo htmlspecialchars(StoreAddress::get('products', 'products'), ENT_QUOTES, 'UTF-8'); ?>" class="jy-checkout-link-muted">+ Add another item</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div><!-- /order summary -->

        </div>
    <?php endif; ?>

    </div>
</section>

<!-- Login Modal -->
<div id="login-modal" class="jy-checkout-modal" hidden>
    <div class="jy-checkout-modal-box">
        <button type="button" data-co-action="close-login" class="jy-checkout-modal-close">&times;</button>
        <h3 class="jy-checkout-modal-title">Log In</h3>
        <?php
        // The sign-in page's own handler takes it, and sends the buyer back
        // here: checkout_logic keeps this page as the session's return.
        $login_form = $page->getFormWriter('checkout_login', array('action' => '/login', 'method' => 'POST'));
        $login_form->begin_form();
        $login_form->textinput('email', 'Email or username', array(
            'id'           => 'login_modal_email',
            'required'     => true,
            'autocomplete' => 'username',
        ));
        $login_form->passwordinput('password', 'Password', array(
            'id'           => 'login_modal_password',
            'required'     => true,
            'autocomplete' => 'current-password',
        ));
        $login_form->submitbutton('login_modal_submit', 'Log In', array('class' => 'btn btn-primary jy-w-full'));
        $login_form->end_form();
        ?>
        <div class="jy-checkout-modal-foot">
            <a href="/password-reset-1" class="jy-checkout-modal-forgot">Forgot password?</a>
        </div>
    </div>
</div>

<?php echo PageScript::src('plugins/store/assets/js/checkout.js'); ?>

</div>
<?php
    $page->public_footer(['track' => true]);
?>
