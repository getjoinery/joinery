<?php
/**
 * TierBilling — the billing-facing half of subscription tiers.
 *
 * SubscriptionTier (core) owns tier gating: who is in which tier, feature
 * resolution, and the group membership that enforces access. TierBilling owns
 * the money side: granting a tier when its product is purchased, revoking it
 * when a subscription lapses, and the tier offers core's plans page shows. It reaches into the
 * core tier primitives (GetUserTier, addUser, removeUserFromAllTiers) only
 * through those public methods — the only place grant/revoke crosses the
 * gating/billing boundary.
 *
 * Store-owned. Callers (cart_charge_logic, change_tier_logic, the
 * Stripe/PayPal/App Store/Play webhooks, and the mobile claim actions) are all
 * store-side.
 *
 * @version 1.4.0 - sellsTiers() and tierNotice(), named with tierOffers() in plugin.json (contract tier_offers)
 * @version 1.3.0 - tierOffers(): the offers core's plans page lists (TierOfferRegistry); getUpgradeOptions() is gone; a subscriber is one change-tier acts on (cancelled at period end included)
 * @version 1.2.0 - every reading of 'the user's subscription' here is a tier subscription (grants_tier);
 *                a hosting or service subscription ending never revokes the tier (hosting_paid_launch B10)
 * @version 1.1.0
 */
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));

class TierBilling {

    /**
     * Grant the product's subscription tier to the buyer on purchase.
     * Returns true if a tier was granted, false otherwise.
     */
    public static function handleProductPurchase($user, $product, $order_item, $order) {
        // Check if product has a subscription tier
        if (!$product->get('pro_sbt_subscription_tier_id')) {
            return false;
        }

        try {
            $tier = new SubscriptionTier($product->get('pro_sbt_subscription_tier_id'), TRUE);

            // Add user to tier with purchase context
            $result = $tier->addUser(
                $user->key,
                'purchase',
                'order',
                $order->key,
                null  // No admin user for purchases
            );

            return true;

        } catch (Exception $e) {
            // Log error but don't break checkout
            return false;
        }
    }

    /**
     * Whether the user has at least one active tier subscription.
     */
    public static function userHasActiveSubscription($user_id) {
        require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
        $subscriptions = new MultiOrderItem(
            array('user_id' => $user_id, 'is_active_subscription' => true, 'grants_tier' => true)
        );
        $subscriptions->load();

        if ($subscriptions->count() > 0) {
            foreach ($subscriptions as $subscription) {
                if ($subscription->check_subscription_status()) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The billing system the user's active tier subscription runs through:
     * 'stripe', 'paypal', 'app_store', or 'play_store' — null when the user
     * has none. A hosting or service subscription is not a tier, so it never
     * stands in the way of buying one in an app. Reads stored state only (no
     * provider API calls), so it is safe on request paths.
     */
    public static function getActiveSubscriptionSource($user_id) {
        require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
        $subscriptions = new MultiOrderItem(
            array('user_id' => $user_id, 'is_active_subscription' => true, 'grants_tier' => true),
            array('order_item_id' => 'DESC')
        );
        $subscriptions->load();

        foreach ($subscriptions as $subscription) {
            $source = $subscription->get_payment_source();
            if ($source !== 'none') {
                return $source;
            }
        }
        return null;
    }

    /**
     * Exclusivity gate: a user with an active subscription from one source
     * cannot start one from another. Returns the conflicting source name when
     * the user's active subscription is billed somewhere other than
     * $new_source, or null when the purchase may proceed.
     */
    public static function sourceConflict($user_id, $new_source) {
        $active_source = self::getActiveSubscriptionSource($user_id);
        if ($active_source !== null && $active_source !== $new_source) {
            return $active_source;
        }
        return null;
    }

    /** Whether an order line's product grants a subscription tier. */
    public static function lineGrantsTier($order_item): bool {
        if (!$order_item || !$order_item->get('odi_pro_product_id')) {
            return false;
        }
        // Asked in SQL: a product removed for good leaves its lines, and
        // loading the model for a missing row throws.
        $q = DbConnector::get_instance()->get_db_link()->prepare(
            'SELECT pro_sbt_subscription_tier_id FROM pro_products WHERE pro_product_id = ?');
        $q->execute(array((int)$order_item->get('odi_pro_product_id')));
        return (bool)$q->fetchColumn();
    }

    /**
     * Human-readable name for a payment source value.
     */
    public static function sourceLabel($source) {
        $labels = array(
            'stripe'     => 'this website',
            'paypal'     => 'PayPal',
            'app_store'  => 'the App Store',
            'play_store' => 'Google Play',
        );
        return isset($labels[$source]) ? $labels[$source] : $source;
    }

    /**
     * Revoke a user's tier when their tier subscription expires or cancels,
     * and notify. Called from the Stripe, PayPal and app store paths with the
     * line that ended: a line whose product grants no tier (hosting, our
     * services) leaves the user's tier alone.
     */
    public static function handleSubscriptionExpired($user_id, $order_item) {
        if (!self::lineGrantsTier($order_item)) {
            return;
        }
        $current_tier = SubscriptionTier::GetUserTier($user_id);
        if ($current_tier) {
            $old_tier_level = $current_tier->get('sbt_tier_level');
            SubscriptionTier::removeUserFromAllTiers($user_id);

            ChangeTracking::logChange(
                'subscription_tier',
                null,
                $user_id,
                'tier_removed',
                $old_tier_level,
                null,
                'subscription_expired'
            );

            // Send expiration email
            try {
                require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
                require_once(PathHelper::getIncludePath('data/users_class.php'));
                $user = new User($user_id, TRUE);
                if ($user->key) {
                    EmailSender::sendTemplate('subscription_expired', $user->get('usr_email'), [
                        'recipient' => $user->export_as_array(),
                        'tier_name' => $current_tier->get('sbt_display_name'),
                    ]);
                }
            } catch (Exception $e) {
                error_log('Subscription expiration email failed: ' . $e->getMessage());
            }

            // In-app notification: subscription expired
            try {
                require_once(PathHelper::getIncludePath('data/notifications_class.php'));
                Notification::create_notification(
                    $user_id,
                    'subscription',
                    'Your ' . $current_tier->get('sbt_name') . ' subscription has expired',
                    'Your subscription tier access has been removed.',
                    '/pricing',
                    null
                );
            } catch (Exception $e) { /* notification system not available */ }

            // Admin alert: a subscription lapsed.
            require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
            SignalBus::dispatch('subscription.expired', array(
                'user_id'   => $user_id,
                'tier_id'   => $current_tier->key,
                'tier_name' => $current_tier->get('sbt_name'),
            ));

            SubscriptionTier::clearUserCache($user_id);
        }
    }

    /**
     * Whether the store sells tiers right now: products and subscriptions are
     * both on. Core's plans page is a page only while it does.
     */
    public static function sellsTiers(): bool {
        $settings = Globalvars::get_instance();
        return (bool)$settings->get_setting('products_active') && (bool)$settings->get_setting('subscriptions_active');
    }

    /** The notice above the plans (HTML): a coupon waiting to be used, or null. */
    public static function tierNotice() {
        return ShoppingCart::pending_coupon_flash();
    }

    /**
     * The offers for one tier on core's plans page (TierOfferRegistry): each
     * active product granting the tier, at its highest-priority public
     * version for the period. A visitor, or a member with no tier
     * subscription, buys; a subscriber (one cancelled at period end
     * included, still entitled) sees their tier as current and switches to
     * any other on the change-tier page.
     *
     * @param string   $period  'month' or 'year'
     * @param int|null $user_id the viewer, or null for a visitor
     */
    public static function tierOffers(SubscriptionTier $tier, string $period, ?int $user_id): array {
        static $subscribed = array();
        $current_tier_id = null;
        if ($user_id) {
            if (!array_key_exists($user_id, $subscribed)) {
                $subscribed[$user_id] = self::holdsCurrentTierSubscription($user_id);
            }
            if ($subscribed[$user_id]) {
                $current = SubscriptionTier::GetUserTier($user_id);
                $current_tier_id = $current ? (int)$current->key : 0;
            }
        }

        $offers = array();
        $products = new MultiProduct(array(
            'pro_sbt_subscription_tier_id' => $tier->key,
            'is_active' => true,
            'deleted' => false,
        ));
        foreach ($products as $product) {
            $versions = new MultiProductVersion(array(
                'product_id' => $product->key,
                'prv_display_priority' => '> 0',
                'is_active' => true,
            ), array('prv_display_priority' => 'DESC'));
            $version = null;
            foreach ($versions as $candidate) {
                if ($candidate->get('prv_price_type') == $period) {
                    $version = $candidate;
                    break;
                }
            }
            if (!$version) {
                continue;
            }
            if ($current_tier_id === null) {
                $action = 'buy';
                $url = $product->get_url() . '?product_version_id=' . $version->key;
            } else {
                $action = ((int)$tier->key === $current_tier_id) ? 'current' : 'switch';
                $url = StoreAddress::get('account', 'change_tier', array('period' => $period));
            }
            $offers[] = array(
                'name'          => (string)$product->get('pro_name'),
                'summary'       => (string)$product->get('pro_short_description'),
                'description'   => (string)$product->get('pro_description'),
                'price'         => (string)$product->get_readable_price($version->key),
                'period_suffix' => (string)$version->price_period_suffix(),
                'url'           => $url,
                'action'        => $action,
            );
        }
        return $offers;
    }

    /**
     * Whether the member holds a tier subscription the change-tier page acts
     * on: the lines it reads (paid, a cancel at period end still counting,
     * its product granting a tier). Read only: no billing provider is asked
     * here, so a line past its period end still counts, and change-tier
     * settles it when the member gets there.
     */
    private static function holdsCurrentTierSubscription(int $user_id): bool {
        $lines = new MultiOrderItem(
            array('user_id' => $user_id, 'is_current_subscription' => true, 'grants_tier' => true)
        );
        return $lines->count() > 0;
    }
}
