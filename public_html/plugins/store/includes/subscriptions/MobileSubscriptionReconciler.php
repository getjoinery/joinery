<?php
/**
 * MobileSubscriptionReconciler
 *
 * Nightly backstop for the subscriptions bought in the mobile apps. Apple and
 * Google tell the store's webhooks of a renewal and of an ending; when the last
 * notice is lost, nothing says the plan is over. So the store is asked about
 * each line still recorded as running past the day it was paid to, and only
 * those: one paid to a later day needs no asking.
 *
 * The answer is stored, and an ending settled and told, by the store's helper
 * (update_subscription_in_order_item()). A store that gives no answer leaves the
 * line as it is, and the next night asks again.
 *
 * @version 1.0
 */

class MobileSubscriptionReconciler {

    /** Store name => [payment source, helper class]. */
    const STORES = array(
        'App Store'   => array('app_store', 'AppStoreHelper'),
        'Google Play' => array('play_store', 'GooglePlayHelper'),
    );

    public function run(array $config) {
        $said = array();
        $failed = false;
        foreach (self::STORES as $store => list($source, $helper)) {
            $lines = new MultiOrderItem(
                array('odi_payment_source' => $source, 'is_past_paid_date' => true),
                array('order_item_id' => 'ASC')
            );
            $due = count($lines);
            if ($due === 0) {
                continue;
            }
            if (!$helper::isConfiguredForApi()) {
                $said[] = "$store: $due past the day paid to, not asked about: its API is not set up";
                continue;
            }

            $changed = 0;
            $errors = 0;
            foreach ($lines as $line) {
                $before = array($line->get('odi_subscription_status'), $line->get('odi_subscription_period_end'));
                try {
                    $helper::update_subscription_in_order_item($line);
                    $changed += $before === array($line->get('odi_subscription_status'), $line->get('odi_subscription_period_end')) ? 0 : 1;
                } catch (Throwable $e) {
                    // No answer, or none that says how the subscription stands: nothing was stored.
                    error_log("MobileSubscriptionReconciler: $store, order item {$line->key}: " . $e->getMessage());
                    $errors++;
                }
            }
            $failed = $failed || $errors > 0;
            $said[] = "$store: asked about $due past the day paid to, $changed changed, $errors error(s)";
        }

        if (!$said) {
            return array('status' => 'skipped', 'message' => 'No app store subscription is past the day it was paid to');
        }
        return array('status' => $failed ? 'error' : 'success', 'message' => implode('; ', $said));
    }
}
