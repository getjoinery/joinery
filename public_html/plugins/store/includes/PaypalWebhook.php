<?php
/**
 * PaypalWebhook — acts on a PayPal event the endpoint
 * (ajax/paypal_subscription_webhook) has verified, and logs it: the
 * BILLING.SUBSCRIPTION.* ones and those of money gone back (MONEY_BACK).
 *
 * An event whose handling failed is answered 500, so PayPal sends it again,
 * and is not counted as seen (WebhookLog::isDuplicate()). Every case can
 * therefore run twice: what it writes is written whole before anything is
 * announced, and an event a newer one has overtaken is left alone.
 *
 * @version 1.5 - a subscription PayPal suspends after failed payments ends as a cancelled one does, and its plan comes back
 *                when PayPal says it runs again
 * @version 1.4 - an amount added to what is recorded is one write with what follows from it, as on a subscription (B600)
 * @version 1.3 - a payment refunded or reversed at PayPal is recorded, and one that went back whole takes back what it bought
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
     * The events that say money went back on a payment: refunded by the seller
     * at PayPal, or reversed (a dispute or a chargeback the buyer won). An
     * order's payment is a capture, a subscription's is a sale.
     */
    const MONEY_BACK = array('PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED', 'PAYMENT.SALE.REFUNDED', 'PAYMENT.SALE.REVERSED');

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
        if (in_array($event_type, self::MONEY_BACK, true)) {
            return self::logged($event, function () use ($event_type, $event) {
                self::money_back($event_type, $event);
            });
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

        return self::logged($event, function (?int $when) use ($event_type, $event, $event_id, $order_item, $subscription_id) {
            if (WebhookLog::overtaken($event_id, $subscription_id, self::OVERTAKEN_BY[$event_type] ?? array(), $when)) {
                error_log("PayPal webhook: $event_type $event_id came after a newer event was handled; nothing to do");
            } elseif ($order_item->is_suspended() && $event_type === 'BILLING.SUBSCRIPTION.PAYMENT.FAILED') {
                // The failed payment it was suspended for, heard of after it.
                error_log("PayPal webhook: $event_type $event_id is about subscription $subscription_id, which is suspended; nothing to do");
            } elseif ($order_item->recorded_as_ended() && !$order_item->is_suspended() && !in_array($event_type, self::ENDINGS, true)) {
                // Final at PayPal: only an event made before the end says otherwise.
                error_log("PayPal webhook: $event_type $event_id is about subscription $subscription_id, which is over; nothing to do");
            } else {
                self::act($event_type, $event, $order_item, $subscription_id);
            }
        });
    }

    /**
     * Run $handle, given PayPal's time for the event, and log how it went.
     * @return int the HTTP status to answer
     */
    private static function logged(array $event, callable $handle): int {
        $event_type = (string)($event['event_type'] ?? '');
        $error_message = null;
        $when = strtotime((string)($event['create_time'] ?? '')) ?: null;
        try {
            $handle($when);
        } catch (Throwable $e) {
            $error_message = $e->getMessage();
            error_log("PayPal webhook processing error for $event_type: " . $error_message);
        }

        WebhookLog::logEvent('paypal', $event_type, $event['id'] ?? null, array('event_time' => $when) + $event, ($error_message === null), $error_message);
        return $error_message === null ? 200 : 500;
    }

    /** PayPal's API. A seam, so a test can answer for PayPal. */
    protected static function paypal_helper() {
        return new PaypalHelper();
    }

    /**
     * Money went back on a payment (MONEY_BACK): record it, and take back what
     * it bought once all of it has gone back, as a refund made here does. The
     * event names the payment, or, for a subscription's payment reversed, only
     * the refund; PayPal is asked which order or subscription that paid for. A
     * payment of neither here is somebody else's on the account.
     *
     * An order's event says how much has gone back in all, or, as a
     * subscription's does, only its own amount. That is added to what is
     * recorded as one write with what follows from it, so a try that failed
     * counts for nothing.
     */
    private static function money_back(string $event_type, array $event): void {
        $refund = (array)($event['resource'] ?? array());
        if (in_array(strtoupper((string)($refund['status'] ?? $refund['state'] ?? '')), array('FAILED', 'CANCELLED'), true)) {
            error_log("PayPal webhook: $event_type did not go through; nothing to do");
            return;
        }
        $note = substr($event_type, -9) === '.REVERSED' ? 'Reversed at PayPal' : 'Refunded at PayPal';

        if (strpos($event_type, 'PAYMENT.CAPTURE.') === 0) {
            $capture_id = self::linked_id($refund, 'captures');
            if ($capture_id === '') {
                throw new PaypalHelperException("$event_type names no payment");
            }
            $paypal_order_id = static::paypal_helper()->order_of_capture($capture_id);
            $order = $paypal_order_id !== '' ? Order::GetByColumn('ord_paypal_order_id', $paypal_order_id) : null;
            if (!$order) {
                error_log("PayPal webhook: $event_type of payment $capture_id matches no order here");
                return;
            }
            $before = (float)$order->get('ord_refund_amount');
            $total = $refund['seller_payable_breakdown']['total_refunded_amount']['value'] ?? null;
            $total = $total !== null ? (float)$total : $before + (float)($refund['amount']['value'] ?? 0);
            if ($total <= 0) {
                throw new PaypalHelperException("$event_type of payment $capture_id names no amount");
            }
            // One that comes late says less than is known.
            $order->money_went_back(max($before, $total), $note);
            error_log("PayPal webhook: $event_type of payment $capture_id on order {$order->key}: $total back in all");
            return;
        }

        $subscription_id = (string)($refund['billing_agreement_id'] ?? '');
        if ($subscription_id === '') {
            $sale_id = (string)($refund['sale_id'] ?? '') ?: self::linked_id($refund, 'sale');
            if ($sale_id === '') {
                $refund_id = self::linked_id($refund, 'refund');
                if ($refund_id === '') {
                    throw new PaypalHelperException("$event_type names no payment");
                }
                $sale_id = static::paypal_helper()->sale_of_refund($refund_id);
            }
            $subscription_id = $sale_id === '' ? '' : static::paypal_helper()->subscription_of_sale($sale_id);
        }
        $order_item = $subscription_id === '' ? null : (new MultiOrderItem(
            array('odi_paypal_subscription_id' => $subscription_id),
            array('order_item_id' => 'DESC')
        ))->first();
        if (!$order_item) {
            error_log("PayPal webhook: $event_type matches no subscription here" . ($subscription_id !== '' ? " ($subscription_id)" : ''));
            return;
        }
        $amount = round(abs((float)($refund['amount']['total'] ?? 0)), 2);
        if ($amount <= 0) {
            throw new PaypalHelperException("$event_type on subscription $subscription_id names no amount");
        }
        $order_item->record_refund($amount, $note);
        error_log("PayPal webhook: $event_type of $amount on subscription $subscription_id");
    }

    /** The id of the payment ('captures', 'sale') or the refund ('refund') a refund's own links lead to, or ''. */
    private static function linked_id(array $refund, string $kind): string {
        foreach ((array)($refund['links'] ?? array()) as $link) {
            if (preg_match('~/payments/' . $kind . '/([A-Za-z0-9-]+)$~', (string)($link['href'] ?? ''), $m)) {
                return $m[1];
            }
        }
        return '';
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
                // PayPal charges nothing while it lasts. When it takes the
                // subscription up again, the save that records it gives the
                // tier back (OrderItem::is_suspended()).
                self::end($order_item, 'suspended', $subscription_id);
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
