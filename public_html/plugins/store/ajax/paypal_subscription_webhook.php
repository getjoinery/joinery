<?php
/**
 * PayPal Subscription Webhook Handler
 *
 * Receives PayPal's events about subscriptions (BILLING.SUBSCRIPTION.*) and
 * about money gone back (PaypalWebhook::MONEY_BACK): checks the signature,
 * acts on the event (PaypalWebhook), and answers. Anything but a 200 makes
 * PayPal send the event again, so the answer comes after the handling: 500
 * when it failed or the signature could not be checked.
 *
 * @version 1.2 - says that it receives refunds and reversals too
 * @version 1.1 - the answer follows the handling: a failed event was lost, PayPal having been told it was done
 */
require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));

$body = file_get_contents('php://input');
$event = json_decode($body, true);

// Log for debugging
error_log("PayPal webhook received: " . (is_array($event) ? ($event['event_type'] ?? 'unknown') : 'unknown'));

if (!is_array($event) || !isset($event['event_type'])) {
    error_log("PayPal webhook: invalid payload");
    http_response_code(400);
    exit;
}

// Verify webhook signature
try {
    $paypal = new PaypalHelper();
    $headers = array(
        'PAYPAL-AUTH-ALGO' => $_SERVER['HTTP_PAYPAL_AUTH_ALGO'] ?? '',
        'PAYPAL-CERT-URL' => $_SERVER['HTTP_PAYPAL_CERT_URL'] ?? '',
        'PAYPAL-TRANSMISSION-ID' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'] ?? '',
        'PAYPAL-TRANSMISSION-SIG' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'] ?? '',
        'PAYPAL-TRANSMISSION-TIME' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'] ?? '',
    );

    $settings = Globalvars::get_instance();
    $webhook_id = StripeHelper::isTestMode()
        ? $settings->get_setting('store_paypal_webhook_id_test')
        : $settings->get_setting('store_paypal_webhook_id');

    // Reject if webhook ID is not configured — verification cannot be skipped
    if (!$webhook_id) {
        error_log("PayPal webhook: webhook ID not configured, rejecting request");
        http_response_code(400);
        exit;
    }
    if (!$paypal->verify_webhook_signature($headers, $body)) {
        error_log("PayPal webhook: signature verification failed");
        http_response_code(400);
        exit;
    }
} catch (Throwable $e) {
    error_log("PayPal webhook: verification error: " . $e->getMessage());
    http_response_code(500);
    exit;
}

// The event is PayPal's, verified above: no person is behind what it writes,
// so every write from here on is the server's own (spec declared_permissions 3.2).
SystemBase::$allow_get_mutation = true;

http_response_code(PaypalWebhook::handle($event));
