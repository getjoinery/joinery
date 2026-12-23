<?php
/**
 * PaypalSubscriptionReconciler
 *
 * Safety net: checks PayPal subscription status for every PayPal subscription not recorded as over.
 * Catches cancellations or status changes that webhooks may have missed.
 *
 * @version 1.6 - a subscription it finds suspended ends the member's tier, and one it finds running again gives it back
 * @version 1.5 - a subscription PayPal could not be asked about keeps its state and is asked about again the next time; a
 *               line whose stored state is empty is looked at
 * @version 1.4 - looks at a suspended subscription too: one resumed at PayPal whose event was lost stayed suspended here
 * @version 1.3 - PayPal's 'active' with payments failing stays past_due (PaypalHelper::line_state()); it was written active
 * @version 1.2 - a plan it finds over ends the member's tier, and a charge it finds paid after failing says so
 *               (OrderItem::save_checked_state())
 * @version 1.1 - keeps each line's next payment date as PayPal has it, status changed or not
 * @version 1.0
 */

class PaypalSubscriptionReconciler {

    /** The PayPal client. A test hands a stand-in back from here. */
    protected function paypal_helper() {
        return new PaypalHelper();
    }

    public function run(array $config) {
        require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));
        require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));

        $synced = 0;
        $changed = 0;
        $errors = 0;

        // Every line with a PayPal subscription that runs, or can run again: a suspended one is resumed at PayPal.
        // One with no state on record is asked about too: only PayPal can say what it is.
        $dbconnector = DbConnector::get_instance();
        $dblink = $dbconnector->get_db_link();

        $sql = "SELECT odi_order_item_id, odi_paypal_subscription_id, odi_subscription_status, odi_subscription_period_end, odi_subscription_cancelled_time
                FROM odi_order_items
                WHERE odi_paypal_subscription_id IS NOT NULL
                AND odi_paypal_subscription_id != ''
                AND odi_is_subscription = true
                AND (odi_subscription_status IS NULL OR odi_subscription_status IN ('', 'active', 'past_due', 'suspended'))";

        $q = $dblink->prepare($sql);
        $q->execute();
        $items = $q->fetchAll(PDO::FETCH_ASSOC);

        if (empty($items)) {
            return array('status' => 'skipped', 'message' => 'No active PayPal subscriptions to sync');
        }

        try {
            $paypal = $this->paypal_helper();
        } catch (Exception $e) {
            return array('status' => 'error', 'message' => 'PayPal not configured: ' . $e->getMessage());
        }

        foreach ($items as $item) {
            $synced++;

            try {
                // Throws when PayPal could not be asked: nothing is stored, and the next run asks again.
                $details = $paypal->subDetails($item['odi_paypal_subscription_id']);

                if (isset($details['name']) && $details['name'] === 'RESOURCE_NOT_FOUND') {
                    error_log("SyncPaypalSubscriptions: subscription {$item['odi_paypal_subscription_id']} not found at PayPal");
                    $errors++;
                    continue;
                }

                $current_status = $item['odi_subscription_status'];
                $new_status = PaypalHelper::line_state($details);

                // One stored as suspended with no end time has not ended its plan yet.
                if ($new_status !== $current_status || ($new_status === 'suspended' && $item['odi_subscription_cancelled_time'] === null)) {
                    $order_item = new OrderItem($item['odi_order_item_id'], TRUE);
                    $order_item->set('odi_subscription_status', $new_status);

                    if ($order_item->recorded_as_ended()) {
                        $order_item->subscription_ends_by_now();
                    }

                    // Update period end if available
                    if (isset($details['billing_info']['next_billing_time'])) {
                        $order_item->set('odi_subscription_period_end',
                            gmdate('Y-m-d H:i:s', strtotime($details['billing_info']['next_billing_time'])));
                    }

                    $order_item->save_checked_state();
                    $changed++;

                    error_log("SyncPaypalSubscriptions: subscription {$item['odi_paypal_subscription_id']} status changed from $current_status to $new_status");
                }
                elseif (isset($details['billing_info']['next_billing_time'])) {
                    // The next payment date, kept current: a new line has none
                    // until its first renewal, and the renewal reminder reads it.
                    $next = gmdate('Y-m-d H:i:s', strtotime($details['billing_info']['next_billing_time']));
                    $have = trim((string)$item['odi_subscription_period_end']);
                    if ($have === '' || strtotime($have . ' UTC') !== strtotime($next . ' UTC')) {
                        $order_item = new OrderItem($item['odi_order_item_id'], TRUE);
                        $order_item->set('odi_subscription_period_end', $next);
                        $order_item->save();
                        $changed++;
                    }
                }
            } catch (Throwable $e) {
                error_log("SyncPaypalSubscriptions: error syncing {$item['odi_paypal_subscription_id']}: " . $e->getMessage());
                $errors++;
            }
        }

        return array(
            'status' => ($errors > 0) ? 'error' : 'success',
            'message' => "Synced $synced subscription(s), $changed changed, $errors error(s)"
        );
    }
}
