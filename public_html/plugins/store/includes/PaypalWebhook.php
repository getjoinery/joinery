<?php
/**
 * PaypalWebhook — acts on a PayPal BILLING.SUBSCRIPTION.* event the endpoint
 * (ajax/paypal_subscription_webhook) has verified, and logs it.
 *
 * An event whose handling failed is answered 500, so PayPal sends it again,
 * and is not counted as seen (WebhookLog::isDuplicate()). Every case can
 * therefore run twice: what it writes is written whole before anything is
 * announced, and an event a newer one has overtaken is left alone.
 *
 * @version 1.2 - an ending is announced once, by whatever records it first (this event, a cancel made here, the nightly
 *                check), an expiry too; an event is out of date by PayPal's own times, also the first time it comes; a
 *                subscription that is over takes nothing more from an event
 * @version 1.1 - an ending this site has already recorded (a cancel made here, a check of PayPal) sends no second
 *                email; the failed-payment email is SubscriptionEmails::payment_failed()
 * @version 1.0 - moved out of the endpoint, which had answered PayPal before it began: a failed event was lost; a
 *                cancel ends the member's tier; a recovered payment sends subscription.payment_recovered; a
 *                subscription whose payments fail is past_due whatever event names it
 */
class PaypalWebhook {

    /**
     * The events that overtake one PayPal made before them: what they say is
     * newer, and stands. A cancel or an expiry is final, so nothing does.
     */
    const OVERTAKEN_BY = array(
        'BILLING.SUBSCRIPTION.ACTIVATED'      => self::BAD_NEWS,
        'BILLING.SUBSCRIPTION.RE-ACTIVATED'   => self::BAD_NEWS,
        'BILLING.SUBSCRIPTION.RENEWED'        => self::BAD_NEWS,
        'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => self::GOOD_NEWS_OR_OVER,
        'BILLING.SUBSCRIPTION.SUSPENDED'      => self::GOOD_NEWS_OR_OVER,
    );
    const BAD_NEWS = array('BILLING.SUBSCRIPTION.PAYMENT.FAILED', 'BILLING.SUBSCRIPTION.SUSPENDED',
        'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.EXPIRED');
    const GOOD_NEWS_OR_OVER = array('BILLING.SUBSCRIPTION.ACTIVATED', 'BILLING.SUBSCRIPTION.RE-ACTIVATED',
        'BILLING.SUBSCRIPTION.RENEWED', 'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.EXPIRED');
    /** The events that say the subscription is over, for good. */
    const ENDINGS = array('BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.EXPIRED');

    /**
     * Handle one verified event.
     *
     * @return int the HTTP status to answer: 200 done or nothing to do, 500 send it again
     */
    public static function handle(array $event): int {
        $event_type = (string)($event['event_type'] ?? '');
        $event_id = $event['id'] ?? null;
        if ($event_id && WebhookLog::isDuplicate($event_id)) {
            error_log("PayPal webhook: duplicate event $event_id, skipping");
            return 200;
        }

        $subscription_id = (string)($event['resource']['id'] ?? '');
        if ($subscription_id === '') {
            error_log("PayPal webhook: no resource.id in event");
            return 200;
        }
        $order_item = (new MultiOrderItem(
            array('odi_paypal_subscription_id' => $subscription_id),
            array('order_item_id' => 'DESC')
        ))->first();
        if (!$order_item) {
            error_log("PayPal webhook: no order item found for subscription $subscription_id");
            return 200;
        }

        $error_message = null;
        $when = strtotime((string)($event['create_time'] ?? '')) ?: null;
        try {
            if (WebhookLog::overtaken($event_id, $subscription_id, self::OVERTAKEN_BY[$event_type] ?? array(), $when)) {
                error_log("PayPal webhook: $event_type $event_id came after a newer event was handled; nothing to do");
            } elseif ($order_item->recorded_as_ended() && !in_array($event_type, self::ENDINGS, true)) {
                // Final at PayPal: only an event made before the end says otherwise.
                error_log("PayPal webhook: $event_type $event_id is about subscription $subscription_id, which is over; nothing to do");
            } else {
                self::act($event_type, $event, $order_item, $subscription_id);
            }
        } catch (Throwable $e) {
            $error_message = $e->getMessage();
            error_log("PayPal webhook processing error for $event_type: " . $error_message);
        }

        WebhookLog::logEvent('paypal', $event_type, $event_id, array('event_time' => $when) + $event, ($error_message === null), $error_message);
        return $error_message === null ? 200 : 500;
    }

    private static function act(string $event_type, array $event, OrderItem $order_item, string $subscription_id): void {
        switch ($event_type) {
            case 'BILLING.SUBSCRIPTION.ACTIVATED':
                // Activation is no payment: one that arrives after a failed
                // charge leaves the line unpaid, and the nightly check of
                // PayPal's own count says when it is paid.
                if (!$order_item->subscription_payment_failed()) {
                    $order_item->set('odi_subscription_status', self::active_state($event));
                    $order_item->save_provider_state();
                }
                error_log("PayPal webhook: subscription $subscription_id activated, status: " . $order_item->get('odi_subscription_status'));
                break;

            case 'BILLING.SUBSCRIPTION.CANCELLED':
                // PayPal bills nothing more after a cancel and sends no
                // EXPIRED for one, so the tier ends with it.
                $order_item->set('odi_subscription_cancel_at_period_end', true);
                self::end($order_item, 'cancelled', $subscription_id);
                break;

            case 'BILLING.SUBSCRIPTION.SUSPENDED':
                $order_item->set('odi_subscription_status', 'suspended');
                $order_item->save();
                error_log("PayPal webhook: subscription $subscription_id suspended");
                break;

            case 'BILLING.SUBSCRIPTION.EXPIRED':
                self::end($order_item, 'expired', $subscription_id);
                break;

            case 'BILLING.SUBSCRIPTION.RE-ACTIVATED':
                $order_item->set('odi_subscription_status', self::active_state($event));
                $order_item->set('odi_subscription_cancelled_time', null);
                $order_item->set('odi_subscription_cancel_at_period_end', false);
                $order_item->save_provider_state();
                error_log("PayPal webhook: subscription $subscription_id reactivated");
                break;

            case 'BILLING.SUBSCRIPTION.RENEWED':
                $order_item->set('odi_subscription_status', self::active_state($event));
                // Update period end if available in the resource
                if (isset($event['resource']['billing_info']['next_billing_time'])) {
                    $next_billing = $event['resource']['billing_info']['next_billing_time'];
                    $order_item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', strtotime($next_billing)));
                }
                $order_item->save_provider_state();
                error_log("PayPal webhook: subscription $subscription_id renewed");
                break;

            case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
                $order_item->set('odi_subscription_status', 'past_due');
                $order_item->save();
                error_log("PayPal webhook: subscription $subscription_id payment failed");

                self::signal('subscription.payment_failed', $order_item, $subscription_id);

                error_log('PayPal webhook: payment failure email: ' . SubscriptionEmails::payment_failed(array($order_item)));
                self::tell_admins_of_failure($order_item, $subscription_id);
                break;

            default:
                error_log("PayPal webhook: unhandled event type $event_type for subscription $subscription_id");
                break;
        }
    }

    /** The line's state for an event that says the subscription runs: past_due while its payments fail. */
    private static function active_state(array $event): string {
        return PaypalHelper::line_state(array('status' => 'ACTIVE') + (array)$event['resource']);
    }

    /**
     * Record that the subscription is over and settle the member's tier, as
     * one write, then tell it. A line already recorded as ended was announced,
     * and its buyer told, by the cancel made on this site or the check of
     * PayPal that recorded it.
     */
    private static function end(OrderItem $order_item, string $status, string $subscription_id): void {
        $order_item->set('odi_subscription_status', $status);
        $order_item->subscription_ends_by_now();
        list($ended_it, $tier_change) = DbConnector::transaction(function () use ($order_item) {
            return array($order_item->save_ended(),
                TierBilling::settleTier($order_item->get('odi_usr_user_id'), $order_item, 'subscription_expired'));
        });
        if ($ended_it) {
            $order_item->tell_ended();
        }
        TierBilling::tellTierEnded($order_item->get('odi_usr_user_id'), $tier_change);
        error_log("PayPal webhook: subscription $subscription_id $status; ended notice: "
            . ($ended_it ? SubscriptionEmails::ended($order_item) : 'told when it was recorded'));
    }

    private static function signal(string $signal, OrderItem $order_item, string $subscription_id): void {
        SignalBus::dispatch($signal, array(
            'order_item_id'            => $order_item->key,
            'user_id'                  => $order_item->get('odi_usr_user_id'),
            'provider'                 => 'paypal',
            'provider_subscription_id' => $subscription_id,
        ));
    }

    /** Each address on subscription_notification_emails hears of it. Never throws. */
    private static function tell_admins_of_failure(OrderItem $order_item, string $subscription_id): void {
        $emails = (string)Globalvars::get_instance()->get_setting('subscription_notification_emails');
        foreach (array_filter(array_map('trim', explode(',', $emails))) as $email) {
            try {
                EmailSender::quickSend(
                    $email,
                    'PayPal Subscription Payment Failed',
                    "PayPal subscription $subscription_id has a failed payment. Order Item ID: {$order_item->key}"
                );
            } catch (Throwable $e) {
                error_log("PayPal webhook: failed to tell $email of a failed payment: " . $e->getMessage());
            }
        }
    }
}
