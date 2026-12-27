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
 * Handle one verified event: act on it, log it, answer 200, or 500 when acting
 * on it failed, so Stripe sends it again. An event handled already is skipped.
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
    switch (_stripe_webhook_what($event)) {
        case 'overtaken':
            error_log("Stripe webhook: $event_type $event_id came after a newer event was handled; nothing to do");
            break;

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

                // A test-mode session this site never started (no order and
                // no checkout record of any age here) is another site's:
                // sites that share one Stripe account each have a test
                // endpoint, and each gets every test event. A live one still
                // goes on, so no real payment is ever dropped.
                if (!$order && empty($sessionobject->livemode) && !GatewayPaymentRecord::GetByRef((string)$sessionobject->id)) {
                    error_log("Stripe webhook: test-mode Checkout session {$sessionobject->id} was not started here; not this site's");
                    return;
                }

                // A paid session it could not complete (no open checkout
                // record, made for someone else, a line that no longer loads):
                // its payment is kept as an order with no lines, and the
                // operator told why. One refused after payment has its order.
                if (!$order) {
                    $order = new Order(NULL);
                    $order->set('ord_total_cost', $sessionobject->amount_total / 100);
                    $order->set('ord_test_mode', StripeHelper::isTestMode());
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
            // An event that says it runs, about lines that ended, is an old one.
            $current_lines = _stripe_webhook_running(StripeHelper::subscription_current_lines($subscription_id));

            if ($current_lines) {
                $status = $subscription->status; // active, past_due, unpaid, etc.
                foreach ($current_lines as $line) {
                    $line->set('odi_subscription_status', $status);
                    if ($subscription->current_period_end) {
                        $line->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', $subscription->current_period_end));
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

                        $user_id = $line->get('odi_usr_user_id');
                        if ($new_product->get('pro_sbt_subscription_tier_id') && $user_id) {
                            $new_tier = new SubscriptionTier($new_product->get('pro_sbt_subscription_tier_id'), TRUE);
                            TierBilling::settlePlanChange($user_id, $line, $new_tier, 'order_item', $line->key);
                        }
                        error_log("Stripe webhook: subscription $subscription_id price changed to $new_price_id, line #"
                            . $line->key . " moved to product " . $new_product->key);
                    }
                } elseif ($unmatched_items) {
                    error_log("Stripe webhook: subscription $subscription_id bills " . count($unmatched_items)
                        . " item(s) no line matches and " . count($unbilled) . " line(s) no item bills; no line was moved");
                }

                foreach ($current_lines as $line) {
                    $line->save_provider_state();
                }
                // Trigger tier validation
                $user_id = $current_lines[0]->get('odi_usr_user_id');
                if ($user_id) {
                    SubscriptionTier::GetUserTier($user_id);
                }

                error_log("Stripe webhook: subscription $subscription_id updated, status: $status");
            } else {
                error_log("Stripe webhook: no running order item found for subscription $subscription_id");
            }
            break;

        // Also an .updated that says the subscription is over: canceled, or
        // incomplete_expired (a first payment never made within Stripe's 23
        // hours). Whichever is handled first ends the lines and tells it.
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
                $never_paid = (string)($subscription->status ?? '') === 'incomplete_expired';
                $ended = _stripe_webhook_subscription_ended($order_items, $never_paid ? 'incomplete_expired' : 'canceled');
                // The buyer hears that it ended (a tier line from the tier,
                // above), unless it was recorded before this event: by a cancel
                // made here (at once, a refund, a site refused, discarded or
                // moved) or a check of Stripe, and whoever did that told them.
                $told = array();
                foreach ($order_items as $order_item) {
                    $told[] = '#' . $order_item->key . ' ' . (!in_array($order_item, $ended, true) ? 'told when it was recorded'
                        : ($never_paid ? 'the first payment was never made' : SubscriptionEmails::ended($order_item)));
                }
                error_log("Stripe webhook: subscription $subscription_id ended; ended notice: " . implode(', ', $told));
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
                    // A line that was in trouble hears that the charge went
                    // through (save_provider_state()), whichever of this and
                    // customer.subscription.updated arrives first. A payment
                    // does not bring back a subscription that is over (its last
                    // invoice, paid afterwards): the ended lines stay ended,
                    // and only the receipt goes. Nor does an invoice for an
                    // earlier period than the line is in settle the one after it.
                    $paid_to = _stripe_webhook_invoice_to($invoice);
                    $recovered = 0;
                    foreach (_stripe_webhook_decided_by($invoice, $order_items) as $order_item) {
                        $order_item->set('odi_subscription_status', 'active');
                        if ($paid_to) {
                            $order_item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', $paid_to));
                        }
                        $recovered += (int)$order_item->save_provider_state();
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
                // A line that ended has had its end told, and owes nothing. Nor
                // is a line unpaid because an earlier period's invoice failed
                // again: the newer one was paid, or its own failure says so.
                $order_items = _stripe_webhook_decided_by($invoice, StripeHelper::subscription_current_lines((string)$subscription_id));

                if ($order_items) {
                    // Every line is written before anything is announced: a
                    // write that fails is tried again with nothing said twice.
                    DbConnector::transaction(function () use ($order_items) {
                        foreach ($order_items as $order_item) {
                            $order_item->set('odi_subscription_status', 'past_due');
                            $order_item->save();
                        }
                    });
                    foreach ($order_items as $order_item) {
                        SignalBus::dispatch('subscription.payment_failed', array(
                            'order_item_id'            => $order_item->key,
                            'user_id'                  => $order_item->get('odi_usr_user_id'),
                            'provider'                 => 'stripe',
                            'provider_subscription_id' => $subscription_id,
                        ));
                    }

                    // One payment failure email for the subscription, whichever
                    // of this event, an earlier one and the daily check heard
                    // of the failure first.
                    $told = SubscriptionEmails::payment_failed($order_items, $invoice);

                    error_log("Stripe webhook: payment failed for subscription $subscription_id; email: $told");
                }
            }
            break;

        case 'charge.refunded':
            // A refund made anywhere (the admin refund page, Stripe's dashboard)
            // lands on the order at once, as all that went back on the charge so
            // far, a chargeback lost included, so a repeat changes nothing; one
            // that comes after a newer one never gets here (_stripe_webhook_what()).
            // The event's own copy of the charge is as old as the event, and a
            // chargeback may have come since: Stripe is asked for it as it is now.
            $charge = $event->data->object;
            $order = Order::GetByStripeCharge($charge->id);
            if (!$order && !empty($charge->payment_intent)) {
                $order = Order::GetByStripePaymentIntent($charge->payment_intent);
            }
            if ($order) {
                // What a line bought goes with its whole price, wherever the
                // refund was made. A line refunded here lost it then
                // (OrderItem::refund_payment()).
                $back = $stripe_helper->amount_gone_back($stripe_helper->get_charge($charge->id)) / 100;
                $order->money_went_back($back, 'Refunded at Stripe');
                error_log("Stripe webhook: charge {$charge->id} refunded, $back back in all on order {$order->key}");
            }
            break;

        case 'charge.dispute.created':
            // The buyer's bank opened a dispute (a chargeback). Nothing about
            // the order changes here; the fact goes out on order.disputed for
            // the operator's alert and for whatever the order paid for.
            _stripe_webhook_dispute($stripe_helper, $event->data->object, 'order.disputed', $event_id);
            break;

        case 'charge.dispute.closed':
            // Decided: won, lost, or warning_closed. order.dispute_closed carries
            // the status; a won dispute lets go of what the opening one held,
            // and a lost one is money gone back, as a refund is.
            _stripe_webhook_dispute($stripe_helper, $event->data->object, 'order.dispute_closed', $event_id);
            break;

        default:
            error_log("Stripe webhook: unhandled event type $event_type");
            break;
    }
} catch (Throwable $e) {
    $error_message = $e->getMessage();
    error_log("Stripe webhook processing error for $event_type: " . $error_message);
}

// Log the event, with Stripe's time for it (WebhookLog::overtaken())
$object = $event->data->object ?? null;
WebhookLog::logEvent(
    'stripe',
    $event_type,
    $event_id,
    json_encode($object ? array('event_time' => _stripe_webhook_time($event)) + $object->toArray() : null),
    ($error_message === null),
    $error_message
);

// An event whose handling failed is not done: Stripe sends it again for three
// days, and its next try starts afresh (WebhookLog::isDuplicate()).
http_response_code($error_message === null ? 200 : 500);
}

/**
 * A Stripe subscription has ended: record it on its lines ($state: canceled, or
 * incomplete_expired when its first payment was never made) and settle the
 * member's tier for the tier line among them, as one write, then tell whatever
 * listens for a cancelled subscription (a hosted site's wind-down) and the
 * member whose tier ended. Nothing is announced unless all of it was written,
 * so a failed try can be made again. A line already recorded as ended keeps
 * its state and was announced then.
 *
 * @return OrderItem[] the lines this ended
 */
function _stripe_webhook_subscription_ended(array $order_items, string $state): array {
    $tier_line = null;
    foreach ($order_items as $order_item) {
        if (TierBilling::lineGrantsTier($order_item)) {
            $tier_line = $order_item;
            break;
        }
    }
    list($ended, $tier_change) = DbConnector::transaction(function () use ($order_items, $tier_line, $state) {
        $ended = array();
        foreach ($order_items as $order_item) {
            if (!$order_item->recorded_as_ended()) {
                $order_item->set('odi_subscription_status', $state);
            }
            $order_item->subscription_ends_by_now();
            if ($order_item->save_ended()) {
                $ended[] = $order_item;
            }
        }
        return array($ended, $tier_line ? TierBilling::settleTier($tier_line->get('odi_usr_user_id'), $tier_line, 'subscription_expired') : null);
    });

    foreach ($ended as $order_item) {
        $order_item->tell_ended();
    }
    if ($tier_line) {
        TierBilling::tellTierEnded($tier_line->get('odi_usr_user_id'), $tier_change);
    }
    return $ended;
}

/**
 * The lines among $order_items not recorded as ended. A subscription that is
 * over at Stripe is over for good, so no event about its payments or its state
 * is acted on for a line that ended.
 */
function _stripe_webhook_running(array $order_items): array {
    return array_values(array_filter($order_items, function ($order_item) { return !$order_item->recorded_as_ended(); }));
}

/**
 * The day $invoice pays to (Unix seconds): its latest line's, since a renewal
 * can also bill for a change in the period before it. 0 when it does not say.
 */
function _stripe_webhook_invoice_to($invoice): int {
    $to = 0;
    foreach ($invoice->lines->data ?? array() as $line) {
        $to = max($to, (int)($line->period->end ?? 0));
    }
    return $to;
}

/**
 * The running lines among $order_items whose state $invoice decides, paid or
 * failed: not a line that is in a later period than the invoice pays to.
 * Stripe goes by a subscription's newest invoice, and says so itself
 * (customer.subscription.updated) when that settles.
 */
function _stripe_webhook_decided_by($invoice, array $order_items): array {
    $to = _stripe_webhook_invoice_to($invoice);
    return array_values(array_filter(_stripe_webhook_running($order_items), function ($order_item) use ($to) {
        $line_to = trim((string)$order_item->get('odi_subscription_period_end'));
        return !$to || $line_to === '' || $to >= strtotime($line_to . ' UTC');
    }));
}

/** When Stripe made this event (Unix seconds), or null when it does not say. */
function _stripe_webhook_time($event): ?int {
    return isset($event->created) ? (int)$event->created : null;
}

/**
 * What to do with $event: its type; 'customer.subscription.deleted' for an
 * .updated that says the subscription is over; or 'overtaken' when a newer
 * event that says otherwise was handled (WebhookLog::overtaken()): a
 * subscription changed again or ended, an unpaid invoice paid, a dispute
 * closed, a charge refunded further. invoice.paid is never overtaken: its receipt is still owed.
 */
function _stripe_webhook_what($event): string {
    $object = $event->data->object;
    $id = (string)($object->id ?? '');
    $when = _stripe_webhook_time($event);
    $overtaken = false;
    switch ($event->type) {
        case 'customer.subscription.updated':
            if (in_array((string)($object->status ?? ''), OrderItem::ENDED_STATES, true)) {
                return 'customer.subscription.deleted';
            }
            $overtaken = WebhookLog::overtaken($event->id, $id, array('customer.subscription.updated', 'customer.subscription.deleted'), $when);
            break;
        case 'invoice.payment_failed':
            $overtaken = WebhookLog::overtaken($event->id, $id, array('invoice.paid', 'invoice.payment_succeeded'), $when);
            break;
        case 'charge.dispute.created':
            $overtaken = WebhookLog::overtaken($event->id, $id, array('charge.dispute.closed'), $when);
            break;
        case 'charge.refunded':
            $overtaken = WebhookLog::overtaken($event->id, $id, array('charge.refunded'), $when);
            break;
    }
    return $overtaken ? 'overtaken' : $event->type;
}

/**
 * A dispute opened or closed: find the order and lines its charge paid for
 * (an order's own charge, or a subscription's charge through its invoice) and
 * dispatch $signal (order.disputed or order.dispute_closed). An unmatched
 * live charge is still dispatched, so the operator hears of every real dispute;
 * an unmatched test-mode one is another site's on the same account and is only
 * logged. One whose lookup failed is dispatched once and recorded as not
 * processed, so Stripe sends it again; a later try that finds the order
 * dispatches it with its order. A dispute lost on an order's own charge is
 * recorded there first, with what was refunded (StripeHelper::amount_gone_back()).
 */
function _stripe_webhook_dispute($stripe_helper, $dispute, $signal, $event_id = null) {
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
        if ($signal === 'order.dispute_closed' && (string)($dispute->status ?? '') === 'lost' && $charge_id !== '') {
            $order->money_went_back($stripe_helper->amount_gone_back($stripe_helper->get_charge($charge_id)) / 100, 'Lost to a chargeback');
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

    if (isset($trace_failure)) {
        $earlier = WebhookLog::failedTry($event_id);
        if ($earlier && strpos((string)$earlier->get('wbh_error_message'), "dispute {$dispute->id}: could not trace") === 0) {
            // An earlier try told the operator and could not match it either.
            throw new Exception($trace_failure);
        }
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
    // recorded as not processed, since what it paid for was never matched, and
    // comes again.
    if (isset($trace_failure)) {
        throw new Exception($trace_failure);
    }
}

