<?php
/**
 * The billing page: the card on file, each active subscription with its own
 * billing cycle, and the history.
 *
 * A buyer may hold more than one subscription at once (a tier and a hosted
 * site, say), so every subscription gets its own section, and a cycle change
 * names the subscription it changes (odi_order_item_id) and is checked to be
 * one of the buyer's own active ones. The card is one per Stripe customer,
 * shown once.
 *
 * @version 1.9 - an invoice lost to a chargeback reads as refunded (B598)
 * @version 1.8 - PayPal is asked for the year up to now whatever the site's time zone
 * @version 1.7 - only a button on the page (a POST) acts; a link shows the page and changes nothing
 * @version 1.6 - each payment in the history carries its amount as a number, and its currency
 * @version 1.5 - a payment given back says 'refunded', or 'partly refunded', wherever its row comes from
 * @version 1.4 - the page answers while the store is on, whether or not it sells tiers; it says whether the buyer
 *                has a subscription to manage
 * @version 1.3 - store page addresses come from the store's area words (StoreAddress), never written here
 * @version 1.2 - each subscription carries what its line was bought for (a site's name); the history
 *                lists one-time purchases beside the subscription invoices
 * @version 1.1 - one section per active subscription; change_billing_cycle names its subscription
 *                (hosting_paid_launch B12)
 */

/**
 * What a requirement recorded about a bought line (a domain, a configured
 * site), as the cart and checkout showed it: 'Site: example.com'. It tells two
 * subscriptions to the same product apart.
 *
 * @return string[]
 */
function billing_line_details(OrderItem $item): array {
    $lines = array();
    foreach ($item->get_data() as $value) {
        if (is_array($value) && isset($value['question'], $value['answer'])
                && empty($value['internal']) && (string)$value['answer'] !== '') {
            $lines[] = $value['question'] . ': ' . $value['answer'];
        }
    }
    return $lines;
}

/**
 * The word the history shows for a payment: what its record says, unless it
 * was paid and money went back since.
 */
function billing_payment_status(string $status, float $paid, float $refunded): string {
    if ($status !== 'paid' || round($refunded, 2) <= 0) {
        return $status;
    }
    return round($refunded, 2) >= round($paid, 2) ? 'refunded' : 'partly refunded';
}

/** PayPal's word for a payment in the history's own words. */
function billing_paypal_status(string $status): string {
    $status = strtolower($status);
    return array('completed' => 'paid', 'partially_refunded' => 'partly refunded')[$status] ?? $status;
}

/**
 * One active subscription as the page shows it: the line, how it is paid, its
 * product and price, and the other billing cycles it could switch to.
 */
function billing_subscription_section(OrderItem $item): array {
    $section = array(
        'item'            => $item,
        'payment_system'  => $item->get('odi_stripe_subscription_id') ? 'stripe'
            : ($item->get('odi_paypal_subscription_id') ? 'paypal' : null),
        'product'         => null,
        'version'         => null,
        'alternatives'    => array(),
        'show_switcher'   => false,
        'details'         => billing_line_details($item),
    );
    $product = new Product($item->get('odi_pro_product_id'), TRUE);
    $section['product'] = $product->key ? $product : null;
    $version = new ProductVersion($item->get('odi_prv_product_version_id'), TRUE);
    $section['version'] = $version->key ? $version : null;
    if ($section['payment_system'] !== 'stripe' || !$section['product'] || !$section['version']) {
        return $section;
    }
    $type = $version->get('prv_price_type');
    if ($type && $type !== 'single') {
        foreach (($product->get_product_versions(true) ?: array()) as $alt) {
            $alt_type = $alt->get('prv_price_type');
            if ($alt_type && $alt_type !== 'single' && $alt_type !== $type) {
                $section['alternatives'][] = $alt;
            }
        }
        $section['show_switcher'] = !empty($section['alternatives']) && !$item->get('odi_subscription_cancelled_time');
    }
    return $section;
}

function billing_logic(array $input): LogicResult {
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
    require_once(PathHelper::getIncludePath('data/users_class.php'));
    require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
    require_once(PathHelper::getIncludePath('plugins/store/data/product_versions_class.php'));
    require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
    require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));

    $page_vars = array();
    $settings = Globalvars::get_instance();
    $session = SessionControl::get_instance();

    if (!$session->is_logged_in()) {
        $session->set_return(StoreAddress::get('account', 'billing'));
        return LogicResult::redirect('/login');
    }

    if (!$settings->get_setting('products_active')) {
        return LogicResult::redirect('/profile');
    }

    $user_id = $session->get_user_id();
    $user = new User($user_id, TRUE);
    $page_vars['user'] = $user;
    $page_vars['settings'] = $settings;

    // Every active subscription, newest first, each with its own section.
    $page_vars['subscriptions'] = array();
    foreach (new MultiOrderItem(
        array('user_id' => $user_id, 'is_active_subscription' => true),
        array('order_item_id' => 'DESC')
    ) as $item) {
        $page_vars['subscriptions'][] = billing_subscription_section($item);
    }
    $systems = array_column($page_vars['subscriptions'], 'payment_system');
    $page_vars['has_stripe'] = in_array('stripe', $systems, true);
    $page_vars['has_paypal'] = in_array('paypal', $systems, true);
    // One cancelled to end later counts: its cancel can be taken back.
    $page_vars['has_current_subscription'] = count(new MultiOrderItem(
        array('user_id' => $user_id, 'is_current_subscription' => true))) > 0;
    // Change tier manages a tier subscription; hosting is managed elsewhere.
    $page_vars['has_tier_subscription'] = TierBilling::sellsTiers() && count(new MultiOrderItem(
        array('user_id' => $user_id, 'is_active_subscription' => true, 'grants_tier' => true))) > 0;

    // Get Stripe customer ID (identity lives in the store's stc_stripe_customers table)
    require_once(PathHelper::getIncludePath('plugins/store/data/stripe_customers_class.php'));
    $stripe_cust = StripeCustomer::GetForUser($user->key);
    $stripe_customer_id = null;
    $stripe_helper = null;
    if ($page_vars['has_stripe'] || $stripe_cust->get('stc_customer_id') || $stripe_cust->get('stc_customer_id_test')) {
        try {
            $stripe_helper = new StripeHelper();
            $stripe_customer_id = $stripe_helper->get_stripe_customer_id($user);
        } catch (Exception $e) {
            // Stripe not configured or customer doesn't exist
        }
    }
    $page_vars['stripe_customer_id'] = $stripe_customer_id;

    // The card on file: one per Stripe customer, whatever it pays for.
    $page_vars['payment_method'] = null;
    if ($stripe_customer_id && $page_vars['has_stripe']) {
        try {
            $methods = $stripe_helper->get_payment_methods($stripe_customer_id);
            if ($methods && count($methods->data) > 0) {
                $pm = $methods->data[0];
                $page_vars['payment_method'] = array(
                    'brand' => ucfirst($pm->card->brand),
                    'last4' => $pm->card->last4,
                    'exp_month' => $pm->card->exp_month,
                    'exp_year' => $pm->card->exp_year,
                );
            }
        } catch (Exception $e) {
            // Payment method lookup failed
        }
    }

    // Load invoices: each payment's amount, with the currency it was made in
    $page_vars['invoices'] = array();
    $site_currency = (string)$settings->get_setting('site_currency');
    if ($stripe_customer_id) {
        try {
            $stripe_invoices = $stripe_helper->get_customer_invoices($stripe_customer_id, 10);
            $listed = array();
            foreach ($stripe_invoices as $inv) {
                // Stripe's own currency for the invoice, whatever the site charges in.
                $currency = (string)($inv->currency ?? $site_currency);
                $paid = CurrencyHelper::from_minor($inv->amount_paid, $currency);
                $listed[] = array(
                    'time' => (int)$inv->created,
                    'date' => date('M j, Y', $inv->created),
                    'description' => $inv->lines->data[0]->description ?? 'Subscription payment',
                    'amount' => $paid,
                    'currency' => $currency,
                    'status' => billing_payment_status((string)$inv->status, $paid,
                        is_object($inv->charge ?? null) ? CurrencyHelper::from_minor($stripe_helper->amount_gone_back($inv->charge), $currency) : 0),
                    'pdf_url' => $inv->invoice_pdf,
                );
            }
            $page_vars['invoices'] = $listed;
        } catch (Exception $e) {
            // Invoice lookup failed — fall back to local orders
        }
    }

    // A one-time purchase (a licence, a domain's first year) is charged on its
    // own and has no invoice, so the history takes it from the order.
    if (!empty($page_vars['invoices'])) {
        foreach (new MultiOrderItem(
            array('user_id' => $user_id, 'status' => OrderItem::STATUS_PAID),
            array('order_item_id' => 'DESC'),
            20
        ) as $bought) {
            if ($bought->get('odi_is_subscription') || (float)$bought->get('odi_price') <= 0) {
                continue;
            }
            $bought_product = new Product($bought->get('odi_pro_product_id'), TRUE);
            $bought_time = strtotime((string)$bought->get('odi_status_change_time') . ' UTC');
            $page_vars['invoices'][] = array(
                'time' => (int)$bought_time,
                'date' => $bought->get_local('odi_status_change_time', 'M j, Y'),
                'description' => trim((string)$bought_product->get('pro_name') . ' '
                    . implode(', ', billing_line_details($bought))),
                'amount' => (float)$bought->get('odi_price'),
                'currency' => $site_currency,
                'status' => billing_payment_status('paid', (float)$bought->get('odi_price'), $bought->amount_given_back()),
                'pdf_url' => null,
            );
        }
        usort($page_vars['invoices'], function ($a, $b) { return ($b['time'] ?? 0) <=> ($a['time'] ?? 0); });
    }

    // Try PayPal transaction history if no Stripe invoices
    // PayPal history, only when Stripe has none: the first PayPal
    // subscription's (PayPal checkout is off at launch, B8).
    $paypal_item = null;
    foreach ($page_vars['subscriptions'] as $section) {
        if ($section['payment_system'] === 'paypal') { $paypal_item = $section['item']; break; }
    }
    if (empty($page_vars['invoices']) && $paypal_item) {
        try {
            require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));
            $paypal = new PaypalHelper();
            $transactions = $paypal->get_subscription_transactions(
                $paypal_item->get('odi_paypal_subscription_id'),
                gmdate('Y-m-d\TH:i:s\Z', strtotime('-1 year')),
                gmdate('Y-m-d\TH:i:s\Z')
            );
            if (!empty($transactions['transactions'])) {
                foreach ($transactions['transactions'] as $txn) {
                    $page_vars['invoices'][] = array(
                        'date' => date('M j, Y', strtotime($txn['time'] ?? $txn['create_time'] ?? 'now')),
                        'description' => $txn['payer_name']['given_name'] ?? 'Subscription payment',
                        'amount' => floatval($txn['amount_with_breakdown']['gross_amount']['value'] ?? 0),
                        'currency' => (string)($txn['amount_with_breakdown']['gross_amount']['currency_code'] ?? $site_currency),
                        'status' => billing_paypal_status((string)($txn['status'] ?? 'COMPLETED')),
                        'pdf_url' => null,
                    );
                }
            }
        } catch (Exception $e) {
            // PayPal transaction lookup failed
        }
    }

    // Fall back to local order history if no Stripe or PayPal invoices
    if (empty($page_vars['invoices'])) {
        $orders = new MultiOrder(
            array('user_id' => $user_id),
            array('ord_order_id' => 'DESC'),
            10
        );
        $orders->load();
        foreach ($orders as $order) {
            if ($order->get('ord_status') == Order::STATUS_PAID) {
                $page_vars['invoices'][] = array(
                    'date' => $order->get_local('ord_timestamp', 'M j, Y'),
                    'description' => 'Order #' . $order->key,
                    'amount' => (float)$order->get('ord_total_cost'),
                    'currency' => $site_currency,
                    'status' => billing_payment_status('paid', (float)$order->get('ord_total_cost'), (float)$order->get('ord_refund_amount')),
                    'pdf_url' => null,
                );
            }
        }
    }

    // Handle POST actions: a link is a GET any other site can make the browser follow.
    if (LibraryFunctions::isFormSubmission() && isset($input['action'])) {
        try {
            switch ($input['action']) {
                case 'update_payment_method':
                    if (!$stripe_customer_id) {
                        throw new Exception('No Stripe account found.');
                    }
                    $return_url = StoreAddress::get('account', 'billing', array('payment_updated' => 1), true);
                    $portal_session = $stripe_helper->create_billing_portal_session($stripe_customer_id, $return_url);
                    return LogicResult::redirect($portal_session->url);

                case 'change_billing_cycle':
                    // The subscription this changes, named by the form and
                    // found among the buyer's own active ones.
                    $current_subscription = null;
                    $named = null;
                    $wanted = intval($input['odi_order_item_id'] ?? 0);
                    foreach ($page_vars['subscriptions'] as $section) {
                        if ((int)$section['item']->key === $wanted && $section['payment_system'] === 'stripe') {
                            $named = $section;
                            $current_subscription = $section['item'];
                        }
                    }
                    if (!$current_subscription || !$stripe_helper) {
                        throw new Exception('Billing cycle changes are only available for your own Stripe subscriptions.');
                    }
                    // Only a cycle the page offers this subscription: another
                    // active recurring version of its product, while it runs.
                    $new_version = null;
                    foreach ($named['show_switcher'] ? $named['alternatives'] : array() as $alt) {
                        if ((int)$alt->key === intval($input['new_version_id'] ?? 0)) {
                            $new_version = $alt;
                        }
                    }
                    if ($new_version === null) {
                        throw new Exception('Invalid billing option selected.');
                    }

                    // The version's own price, looked up rather than read from the
                    // stored id: an id stored before 10-26 may be a coupon's
                    // discounted price, and the lookup replaces it.
                    $new_price_id = $stripe_helper->get_or_create_price($new_version)->id;

                    // The item that bills this line: one subscription may pay
                    // for several lines, one item each.
                    $stripe_sub = $stripe_helper->get_subscription($current_subscription->get('odi_stripe_subscription_id'));
                    $item_id = $stripe_helper->subscription_item_for_line($stripe_sub, $current_subscription)->id;

                    $stripe_helper->change_subscription(
                        $current_subscription->get('odi_stripe_subscription_id'),
                        $item_id,
                        $new_price_id
                    );

                    // Update local record
                    $current_subscription->set('odi_prv_product_version_id', $new_version->key);
                    $current_subscription->set('odi_price', $new_version->get('prv_version_price'));
                    $current_subscription->save();

                    $session->save_message(new DisplayMessage(
                        'Your billing cycle has been updated to ' . $new_version->get('prv_version_name') . '.',
                        'Billing Updated',
                        null,
                        DisplayMessage::MESSAGE_ANNOUNCEMENT
                    ));
                    return LogicResult::redirect(StoreAddress::get('account', 'billing'));
            }
        } catch (Exception $e) {
            error_log("Billing page error: " . $e->getMessage());
            $page_vars['error_message'] = $e->getMessage();
        }
    }

    // Success messages from redirects
    if (isset($input['payment_updated'])) {
        $page_vars['success_message'] = 'Your payment method has been updated.';
    }


    return LogicResult::render($page_vars);
}
?>
