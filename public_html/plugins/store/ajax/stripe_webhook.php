<?php
require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/product_versions_class.php'));
require_once(PathHelper::getIncludePath('data/webhook_logs_class.php'));
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/TierBilling.php'));

try {
    // StripeHelper handles ALL Stripe setup internally
    $stripe_helper = new StripeHelper();
    $event = $stripe_helper->process_webhook();

} catch(StripeHelperException $e) {
    // Stripe configuration errors
    error_log("Stripe webhook configuration error: " . $e->getMessage());
    http_response_code(500);
    echo 'Stripe configuration error';
    exit();
} catch(\UnexpectedValueException $e) {
    // Invalid payload
    http_response_code(400);
    echo 'Invalid payload';
    exit();
} catch(\Stripe\Exception\SignatureVerificationException $e) {
    // Invalid signature
    http_response_code(400);
    echo 'Invalid signature';
    exit();
} catch(\Exception $e) {
    // Any other unexpected errors
    error_log("Stripe webhook unexpected error: " . $e->getMessage());
    http_response_code(500);
    echo 'Webhook processing error';
    exit();
}

// A test-mode event (livemode false) arriving at a live site is about
// something on Stripe's test side, a superadmin's test purchase: it is handled
// there, with the test keys, whatever this request's own side is.
if (empty($event->livemode) && !TestMode::active()) {
    TestMode::on_test_side(function () use ($event) {
        _stripe_webhook_handle($event, new StripeHelper());
    });
} else {
    _stripe_webhook_handle($event, $stripe_helper);
}

/**
 * Handle one verified event: record it once, act on it, log it, answer 200.
 * $stripe_helper is on the side the event came from.
 */
function _stripe_webhook_handle($event, $stripe_helper) {
// The event is Stripe's, verified above: no person is behind what it writes
// (orders, subscriptions, the log), so every write from here on is the
// server's own (spec declared_permissions 3.2).
SystemBase::$allow_get_mutation = true;

// Idempotency check
$event_id = $event->id ?? null;
if ($event_id && WebhookLog::isDuplicate($event_id)) {
    error_log("Stripe webhook: duplicate event $event_id, skipping");
    http_response_code(200);
    return;
}

$event_type = $event->type;
$error_message = null;

try {
    switch ($event_type) {
        case 'checkout.session.completed':
            $sessionobject = $event->data->object;

            // One order per session, under the lock the buyer's return
            // shares. When the return has completed it, this only records
            // what Stripe reports. Otherwise the order is completed here from
            // the checkout's record of what was paid for, so a buyer who
            // never comes back still gets their order, receipts and
            // fulfilment (cart_charge_complete_from_webhook()).
            require_once(PathHelper::getIncludePath('plugins/store/logic/cart_charge_logic.php'));
            Order::with_payment_lock((string)$sessionobject->id, function () use ($sessionobject) {
                $order = Order::GetByStripeSession($sessionobject->id);
                if ($order && $order->is_fulfilled()) {
                    if (!$order->get('ord_stripe_payment_intent_id') && $sessionobject->payment_intent) {
                        $order->set('ord_stripe_payment_intent_id', $sessionobject->payment_intent);
                    }
                    if (!$order->get('ord_raw_response')) {
                        $order->set('ord_raw_response', $sessionobject);
                    }
                    $order->save();
                    return;
                }
                $why = cart_charge_complete_from_webhook($sessionobject);
                if ($why === null) {
                    return;
                }

                // A paid session it could not complete (no open checkout
                // record, made for someone else, a line that no longer loads):
                // its payment is kept as an order with no lines, and the
                // operator told why. One refused after payment has its order.
                if (!$order) {
                    $order = new Order(NULL);
                    $order->set('ord_total_cost', $sessionobject->amount_total / 100);
                    if ($sessionobject->client_reference_id) {
                        $order->set('ord_usr_user_id', $sessionobject->client_reference_id);
                    }
                    $order->set('ord_stripe_session_id', $sessionobject->id);
                    $order->set('ord_raw_response', $sessionobject);
                    $order->set('ord_stripe_payment_intent_id', $sessionobject->payment_intent);
                    $order->set('ord_stripe_subscription_id_temp', $sessionobject->subscription);
                    $order->set('ord_status', Order::STATUS_PAID);
                    $order->set('ord_error', mb_substr('Paid at Stripe Checkout, not completed: ' . $why, 0, 250));
                    $order->prepare();
                    $order->save();
                    _cart_charge_alert_operator('Order #' . $order->key . ': a Stripe Checkout payment not completed',
                        'Stripe Checkout session ' . $sessionobject->id . ' was paid (' . ($sessionobject->amount_total / 100)
                        . ') but could not be made into its order: ' . $why . '. The order has no lines. Complete it by hand or refund it.');
                }
            });
            break;

        case 'customer.subscription.updated':
            $subscription = $event->data->object;
            $subscription_id = $subscription->id;

            // Every line the subscription currently pays for: one checkout
            // can put several on it, one item each; a tier line a tier
            // change replaced is not one (StripeHelper::subscription_current_lines).
            $current_lines = StripeHelper::subscription_current_lines($subscription_id);

            if ($current_lines) {
                $status = $subscription->status; // active, past_due, canceled, unpaid, etc.
                foreach ($current_lines as $line) {
                    $line->set('odi_subscription_status', $status);
                    if ($subscription->current_period_end) {
                        $line->set('odi_subscription_period_end', date('Y-m-d H:i:s', $subscription->current_period_end));
                    }
                    $line->set('odi_subscription_cancel_at_period_end', (bool)$subscription->cancel_at_period_end);
                }

                // Re-derive a line's product from whatever price Stripe is now
                // billing it. A scheduled downgrade lands here at period end,
                // when Stripe swaps the price on its own — nothing else would
                // move the subscriber onto the new tier; so does a price change
                // made in the Stripe dashboard. Each item is matched to the line
                // it bills; the one item that bills none of them is the changed
                // one, and it moves the one line no item bills. Anything else is
                // logged and left.
                $items = $subscription->items->data ?? array();
                $unbilled = $current_lines;
                $unmatched_items = array();
                foreach ($items as $item) {
                    $found = false;
                    foreach ($unbilled as $k => $line) {
                        if ($stripe_helper->item_bills_line($item, $line)) {
                            unset($unbilled[$k]);
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        $unmatched_items[] = $item;
                    }
                }
                if (count($unmatched_items) === 1 && count($unbilled) === 1) {
                    $line = reset($unbilled);
                    $new_price_id = (string)($unmatched_items[0]->price->id ?? '');
                    // $stripe_helper is the instance that already verified this event.
                    $price_column = $stripe_helper->test_mode ? 'prv_stripe_price_id_test' : 'prv_stripe_price_id';
                    $version = $new_price_id !== '' ? ProductVersion::GetByColumn($price_column, $new_price_id) : null;
                    if ($version && $version->get('prv_pro_product_id') != $line->get('odi_pro_product_id')) {
                        $new_product = new Product($version->get('prv_pro_product_id'), TRUE);
                        $line->set('odi_pro_product_id', $new_product->key);
                        $line->set('odi_prv_product_version_id', $version->key);
                        $line->set('odi_price', $version->get('prv_version_price'));

                        // 'subscription_change' is the reason that permits a move in
                        // either direction; 'purchase' would refuse the downgrade.
                        $user_id = $line->get('odi_usr_user_id');
                        if ($new_product->get('pro_sbt_subscription_tier_id') && $user_id) {
                            $new_tier = new SubscriptionTier($new_product->get('pro_sbt_subscription_tier_id'), TRUE);
                            $new_tier->addUser($user_id, 'subscription_change', 'order_item', $line->key, null);
                        }
                        error_log("Stripe webhook: subscription $subscription_id price changed to $new_price_id, line #"
                            . $line->key . " moved to product " . $new_product->key);
                    }
                } elseif ($unmatched_items) {
                    error_log("Stripe webhook: subscription $subscription_id bills " . count($unmatched_items)
                        . " item(s) no line matches and " . count($unbilled) . " line(s) no item bills; no line was moved");
                }

                $ended_tier_line = null;
                foreach ($current_lines as $line) {
                    $line->save();
                    // A first payment never made within Stripe's 23 hours ends the
                    // subscription as incomplete_expired. Whichever of this and
                    // .deleted arrives first sends the one cancellation; the other
                    // finds the line already ended (its cancelled time is set). A
                    // failed first invoice may have marked the line past_due in
                    // between, so the line's earlier status is not what decides.
                    if ($status === 'incomplete_expired' && !$line->get('odi_subscription_cancelled_time')) {
                        _stripe_webhook_subscription_ended($line, $subscription_id, false);
                        if ($ended_tier_line === null && TierBilling::lineGrantsTier($line)) {
                            $ended_tier_line = $line;
                        }
                    }
                }
                // The tier is revoked once, for the tier line among them.
                if ($ended_tier_line !== null && $ended_tier_line->get('odi_usr_user_id')) {
                    TierBilling::handleSubscriptionExpired($ended_tier_line->get('odi_usr_user_id'), $ended_tier_line);
                }

                // Trigger tier validation
                $user_id = $current_lines[0]->get('odi_usr_user_id');
                if ($user_id) {
                    SubscriptionTier::GetUserTier($user_id);
                }

                error_log("Stripe webhook: subscription $subscription_id updated, status: $status");
            } else {
                error_log("Stripe webhook: no order item found for subscription $subscription_id");
            }
            break;

        case 'customer.subscription.deleted':
            $subscription = $event->data->object;
            $subscription_id = $subscription->id;

            // Every line the subscription pays for ends: one checkout can put
            // several lines on one subscription (Stripe Checkout mode). A tier
            // line a tier change replaced ended with the change and is left
            // as it is; every other line on the id ends here
            // (StripeHelper::subscription_current_lines).
            $order_items = StripeHelper::subscription_current_lines($subscription_id);

            if ($order_items) {
                $ended_tier_line = null;
                $told = array();
                foreach ($order_items as $order_item) {
                    $ends = (string)$order_item->get('odi_subscription_cancelled_time');
                    if ((string)$order_item->get('odi_subscription_status') === 'incomplete_expired' && $ends !== '') {
                        // Ended already by its .updated (above).
                        error_log("Stripe webhook: subscription $subscription_id line #" . $order_item->key . " already ended as incomplete_expired");
                        continue;
                    }
                    // Read before it is overwritten: a line already cancelled was
                    // ended on this site (a cancel at once, a refund, a site
                    // refused, discarded or moved), and whoever did that told the
                    // buyer. A first payment never made is no ending to tell.
                    $ended_here = (string)$order_item->get('odi_subscription_status') === 'canceled';
                    $never_paid = in_array('incomplete_expired',
                        array((string)$order_item->get('odi_subscription_status'), (string)($subscription->status ?? '')), true);
                    _stripe_webhook_subscription_ended($order_item, $subscription_id, false);
                    if ($ended_tier_line === null && TierBilling::lineGrantsTier($order_item)) {
                        $ended_tier_line = $order_item;
                    }
                    // The buyer hears that it ended (a tier line from the tier, below).
                    $told[] = '#' . $order_item->key . ' ' . ($ended_here ? 'ended on this site'
                        : ($never_paid ? 'the first payment was never made' : SubscriptionEmails::ended($order_item)));
                }
                // The tier is revoked once, for the tier line among them.
                if ($ended_tier_line !== null && $ended_tier_line->get('odi_usr_user_id')) {
                    TierBilling::handleSubscriptionExpired($ended_tier_line->get('odi_usr_user_id'), $ended_tier_line);
                }
                error_log("Stripe webhook: subscription $subscription_id deleted; ended notice: " . implode(', ', $told));
            } else {
                error_log("Stripe webhook: no order item found for subscription $subscription_id");
            }
            break;

        // invoice.paid also arrives for an invoice marked paid by hand in
        // Stripe's dashboard, which sends no payment_succeeded. A charged
        // invoice sends both; the second finds the line already active and
        // changes nothing.
        case 'invoice.paid':
        case 'invoice.payment_succeeded':
            $invoice = $event->data->object;
            $subscription_id = $invoice->subscription;
            if ($subscription_id) {
                // Every line the subscription pays for: one checkout can put
                // several on it (a hosted site and its services).
                $order_items = StripeHelper::subscription_current_lines((string)$subscription_id);

                if ($order_items) {
                    $period_end = null;
                    if ($invoice->lines && $invoice->lines->data) {
                        foreach ($invoice->lines->data as $line) {
                            if ($line->period && $line->period->end) {
                                $period_end = date('Y-m-d H:i:s', $line->period->end);
                                break;
                            }
                        }
                    }

                    $recovered = 0;
                    foreach ($order_items as $order_item) {
                        // Was this line in trouble before this charge landed? Read
                        // BEFORE the status is overwritten: a recovery is only a
                        // recovery relative to the state it recovered from, and
                        // every ordinary renewal is already active.
                        $was_in_trouble = in_array((string)$order_item->get('odi_subscription_status'),
                            array('past_due', 'unpaid', 'incomplete'), true);
                        $order_item->set('odi_subscription_status', 'active');
                        if ($period_end !== null) {
                            $order_item->set('odi_subscription_period_end', $period_end);
                        }
                        $order_item->save();

                        // A failed charge broadcasts subscription.payment_failed, so
                        // whatever started a clock on that has to be able to hear the
                        // charge that fixed it. Without this, nothing on the platform
                        // can clear a grace period: subscription.expired carries only
                        // user and tier ids, and a successful invoice dispatched
                        // nothing at all.
                        if ($was_in_trouble) {
                            $recovered++;
                            require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
                            SignalBus::dispatch('subscription.payment_recovered', array(
                                'order_item_id'            => $order_item->key,
                                'user_id'                  => $order_item->get('odi_usr_user_id'),
                                'provider'                 => 'stripe',
                                'provider_subscription_id' => $subscription_id,
                            ));
                        }
                    }

                    // The buyer's receipt for a renewal, once for the invoice.
                    $receipt = SubscriptionEmails::renewal_paid($invoice, $order_items, $stripe_helper);

                    error_log("Stripe webhook: payment succeeded for subscription $subscription_id"
                        . ($recovered ? ' (recovered)' : '') . '; renewal receipt: ' . $receipt);
                }
                else {
                    // No line yet: a card checkout whose buyer confirmed with
                    // their bank and has not come back. Stripe has charged, so
                    // the order is completed here from the checkout's record.
                    require_once(PathHelper::getIncludePath('plugins/store/logic/cart_charge_logic.php'));
                    try {
                        $why = cart_charge_complete_card_from_webhook((string)$subscription_id);
                        error_log("Stripe webhook: subscription $subscription_id paid with no order line: "
                            . ($why === null ? 'completed from its card checkout record' : $why));
                    } catch (\Throwable $e) {
                        error_log("Stripe webhook: completing the card checkout for $subscription_id failed: " . $e->getMessage());
                        _cart_charge_alert_operator('A paid card checkout could not be completed',
                            "Stripe charged subscription $subscription_id after the buyer's bank confirmed it, the buyer's browser did not "
                            . "come back, and completing the order from the webhook failed:\n\n" . $e->getMessage()
                            . "\n\nFind the subscription in Stripe, then complete or refund it by hand.");
                    }
                }
            }
            break;

        case 'invoice.payment_failed':
            $invoice = $event->data->object;
            $subscription_id = $invoice->subscription;

            if ($subscription_id) {
                // Every line the subscription pays for is unpaid, and whatever
                // each pays for hears of it (a hosted site starts its grace).
                $order_items = StripeHelper::subscription_current_lines((string)$subscription_id);

                if ($order_items) {
                    require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
                    foreach ($order_items as $order_item) {
                        $order_item->set('odi_subscription_status', 'past_due');
                        $order_item->save();

                        SignalBus::dispatch('subscription.payment_failed', array(
                            'order_item_id'            => $order_item->key,
                            'user_id'                  => $order_item->get('odi_usr_user_id'),
                            'provider'                 => 'stripe',
                            'provider_subscription_id' => $subscription_id,
                        ));
                    }

                    // One payment failure email for the subscription (with
                    // dedup), for the lines whose product does not tell its
                    // buyer itself (a hosted site's grace notice does).
                    $told = SubscriptionEmails::told_by_store($order_items);
                    if ($told && $told[0]->get('odi_usr_user_id')) {
                        _stripe_webhook_send_payment_failure_email($told[0]->get('odi_usr_user_id'), $told[0], $told, $invoice);
                    }

                    error_log("Stripe webhook: payment failed for subscription $subscription_id");
                }
            }
            break;

        case 'charge.refunded':
            // A refund made anywhere (the admin refund page, Stripe's dashboard)
            // lands on the order at once; amount_refunded is the charge's total
            // refunded so far, so a repeat or out-of-order event changes nothing.
            $charge = $event->data->object;
            $order = Order::GetByStripeCharge($charge->id);
            if (!$order && !empty($charge->payment_intent)) {
                $order = Order::GetByStripePaymentIntent($charge->payment_intent);
            }
            if ($order) {
                $order->refresh_refund_amount($charge->amount_refunded / 100);
                if (!$order->get('ord_refund_time')) {
                    $order->set('ord_refund_time', 'now()');
                }
                $order->save();
                error_log("Stripe webhook: charge {$charge->id} refunded " . ($charge->amount_refunded / 100) . " on order {$order->key}");
            }
            break;

        case 'charge.dispute.created':
            // The buyer's bank opened a dispute (a chargeback). Nothing about
            // the order changes here; the fact goes out on order.disputed for
            // the operator's alert and for whatever the order paid for.
            _stripe_webhook_dispute($stripe_helper, $event->data->object, 'order.disputed');
            break;

        case 'charge.dispute.closed':
            // Decided: won, lost, or warning_closed. order.dispute_closed carries
            // the status; a won dispute lets go of what the opening one held.
            _stripe_webhook_dispute($stripe_helper, $event->data->object, 'order.dispute_closed');
            break;

        default:
            error_log("Stripe webhook: unhandled event type $event_type");
            break;
    }
} catch (Exception $e) {
    $error_message = $e->getMessage();
    error_log("Stripe webhook processing error for $event_type: " . $error_message);
}

// Log the event
WebhookLog::logEvent(
    'stripe',
    $event_type,
    $event_id,
    json_encode($event->data->object ?? null),
    ($error_message === null),
    $error_message
);

http_response_code(200);
}

/**
 * A Stripe subscription has ended: record it on its line, tell whatever
 * listens for a cancelled subscription (a hosted site's wind-down), and let
 * the buyer's tier lapse when the line is a tier's ($revoke_tier false: the
 * caller revokes it once for several lines).
 */
function _stripe_webhook_subscription_ended($order_item, $subscription_id, $revoke_tier = true) {
    if ((string)$order_item->get('odi_subscription_status') !== 'incomplete_expired') {
        $order_item->set('odi_subscription_status', 'canceled');
    }
    if (!$order_item->get('odi_subscription_cancelled_time')) {
        $order_item->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s'));
    }
    $order_item->save();

    require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
    SignalBus::dispatch('subscription.cancelled', array(
        'order_item_id'            => $order_item->key,
        'user_id'                  => $order_item->get('odi_usr_user_id'),
        'provider'                 => 'stripe',
        'provider_subscription_id' => $subscription_id,
    ));

    $user_id = $order_item->get('odi_usr_user_id');
    if ($revoke_tier && $user_id) {
        TierBilling::handleSubscriptionExpired($user_id, $order_item);
    }
}

/**
 * Send payment failure email to user with dedup check
 */
function _stripe_webhook_send_payment_failure_email($user_id, $order_item, array $order_items = array(), $invoice = null) {
    // Check for recent payment failure email
    if (WebhookLog::hasRecentPaymentFailure('stripe', 'invoice.payment_failed', (string)$order_item->get('odi_stripe_subscription_id'))) {
        error_log("Stripe webhook: skipping payment failure email, recent one exists");
        return;
    }

    try {
        require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
        require_once(PathHelper::getIncludePath('data/users_class.php'));

        $user = new User($user_id, TRUE);
        if (!$user->key) return;

        // Every line the unpaid invoice bills, by the names their buyer knows
        // them by, and the invoice's own amount.
        $vars = SubscriptionEmails::payment_failed_vars($order_items ?: array($order_item), $invoice);
        if ($order_item->buyer_label() === '' && count($order_items) < 2) {
            $tier = SubscriptionTier::GetUserTier($user_id);
            $vars['tier_name'] = $tier ? $tier->get('sbt_display_name') : 'your current plan';
        }

        EmailSender::sendTemplate('subscription_payment_failed', $user->get('usr_email'), [
            'recipient' => $user->export_as_array(),
            'tier_name' => $vars['tier_name'],
            'billing_amount' => $vars['billing_amount'],
        ]);
    } catch (Exception $e) {
        error_log("Stripe webhook: failed to send payment failure email: " . $e->getMessage());
    }
}

/**
 * A dispute opened or closed: find the order and lines its charge paid for
 * (an order's own charge, or a subscription's charge through its invoice) and
 * dispatch $signal (order.disputed or order.dispute_closed). An unmatched
 * live charge is still dispatched, so the operator hears of every real dispute;
 * an unmatched test-mode one is another site's on the same account and is only
 * logged. One whose lookup failed is recorded in the webhook log as not
 * processed.
 */
function _stripe_webhook_dispute($stripe_helper, $dispute, $signal) {
    $charge_id = (string)($dispute->charge ?? '');
    $order = $charge_id !== '' ? Order::GetByStripeCharge($charge_id) : null;
    if (!$order && !empty($dispute->payment_intent)) {
        $order = Order::GetByStripePaymentIntent((string)$dispute->payment_intent);
    }
    $item_ids = array();
    if ($order) {
        foreach (new MultiOrderItem(['odi_ord_order_id' => (int)$order->key]) as $item) {
            $item_ids[] = (int)$item->key;
        }
    } elseif ($charge_id !== '') {
        try {
            // charge->invoice and invoice->subscription are fields of the API
            // version StripeHelper pins (2022-11-15). Newer versions drop both
            // (the subscription moves under the invoice's parent); a bump of the
            // pin has to move this lookup with it, or renewals stop matching.
            $charge = $stripe_helper->get_charge($charge_id);
            $invoice_id = is_string($charge->invoice ?? null) ? $charge->invoice : ($charge->invoice->id ?? '');
            if ($invoice_id !== '') {
                $invoice = $stripe_helper->get_stripe_client()->invoices->retrieve($invoice_id);
                $subscription_id = is_string($invoice->subscription ?? null) ? $invoice->subscription : ($invoice->subscription->id ?? '');
                if ($subscription_id !== '') {
                    foreach (new MultiOrderItem(['odi_stripe_subscription_id' => $subscription_id]) as $item) {
                        $item_ids[] = (int)$item->key;
                        $order = $order ?: new Order((int)$item->get('odi_ord_order_id'), TRUE);
                    }
                }
            }
        } catch (Throwable $e) {
            $trace_failure = "dispute {$dispute->id}: could not trace charge $charge_id to a subscription: " . $e->getMessage();
            error_log("Stripe webhook: " . $trace_failure);
        }
    }

    // A test-mode dispute that matches nothing here is another site's: sites
    // that share one Stripe account each have a test endpoint, and each gets
    // every test event. Only a lookup that failed still goes on, to be logged.
    if (!$order && empty($dispute->livemode) && !isset($trace_failure)) {
        error_log("Stripe webhook: test-mode dispute " . ($dispute->id ?? '') . " on charge $charge_id matches no order here; not this site's");
        return;
    }

    require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
    SignalBus::dispatch($signal, array(
        'order_id'       => $order ? (int)$order->key : 0,
        'order_label'    => $order ? 'order #' . (int)$order->key : 'charge ' . $charge_id . ' (no order found)',
        'order_item_ids' => implode(',', $item_ids),
        'user_id'        => $order ? (int)$order->get('ord_usr_user_id') : 0,
        'amount'         => number_format(((int)($dispute->amount ?? 0)) / 100, 2) . ' ' . strtoupper((string)($dispute->currency ?? '')),
        'reason'         => (string)($dispute->reason ?? ''),
        'dispute_id'     => (string)($dispute->id ?? ''),
        'status'         => (string)($dispute->status ?? ''),
    ));
    error_log("Stripe webhook: dispute " . ($dispute->id ?? '') . " " . ($dispute->status ?? '') . " on charge $charge_id"
        . ($order ? " (order {$order->key})" : ' (no order found)'));
    // Dispatched all the same, so the operator hears of it; the event is
    // recorded as not processed, since what it paid for was never matched.
    if (isset($trace_failure)) {
        throw new Exception($trace_failure);
    }
}

