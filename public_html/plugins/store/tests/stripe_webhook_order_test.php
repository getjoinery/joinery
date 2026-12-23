<?php
/** @joinery-test
 * name: stripe_webhook_order
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Stripe's events come in no fixed order, and one whose handling failed comes
 * again. Driven over real HTTP with events signed by the site's own secret.
 *
 *  - **A failed charge that is paid is announced once** (B291): whether
 *    customer.subscription.updated, invoice.paid or the daily check writes the
 *    line active first, subscription.payment_recovered goes out exactly once.
 *  - **A failed event is answered 500, is not counted as seen, and its second
 *    try acts** (B227). One a newer event has overtaken is left alone.
 *
 * What was announced is read from the delivery rows of a webhook receiver made
 * for this run. It has no signing secret, so the site can never send to it.
 *
 * Run: php plugins/store/tests/stripe_webhook_order_test.php [base_url] [origin_ip]
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_http_boot(isset($argv) ? $argv : array());
harness_boot();

$settings = Globalvars::get_instance();
$secret = '';
foreach (array('stripe_endpoint_secret', 'store_stripe_endpoint_secret_test') as $name) {
	$value = (string)$settings->get_setting($name);
	if ($secret === '' && strpos($value, 'whsec_') === 0) { $secret = $value; }
}
if ($secret === '') {
	harness_skip('Stripe\'s order of events', 'no Stripe webhook secret configured on this site');
	harness_finish();
	return;
}

$run = substr(md5(uniqid('swo', true)), 0, 8);

/** Post an event as Stripe does; returns the status answered. */
$post = function (string $id, string $type, array $object) use ($secret, $run): int {
	$payload = json_encode(array('id' => 'evt_swo_' . $run . '_' . $id, 'object' => 'event', 'api_version' => '2022-11-15',
		'created' => time(), 'type' => $type, 'data' => array('object' => $object)));
	$t = time();
	return (int)harness_request('POST', '/ajax/stripe_webhook', array('accept' => null,
		'headers' => array('Content-Type: application/json', 'Stripe-Signature: t=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret)),
		'body' => $payload, 'encode' => 'raw'))['status'];
};
harness_defer(function () use ($run) {
	$q = DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM wbh_webhook_logs WHERE wbh_event_id LIKE ?');
	$q->execute(array('evt_swo_' . $run . '%'));
});

$receiver = new SignalReceiver(NULL);
$receiver->set('sgr_name', harness_fixture_name('SWO'));
$receiver->set('sgr_url', 'https://swo.invalid/hook');
$receiver->set('sgr_signals', json_encode(array('subscription.payment_failed', 'subscription.payment_recovered', 'subscription.cancelled')));
$receiver->save();
$receiver->load();
harness_register_model('SignalReceiver', $receiver->key);
/** How often $signal went out for a line. */
$announced = function (string $signal, OrderItem $line) use ($receiver): int {
	$n = 0;
	foreach (new MultiSignalDelivery(array('receiver_id' => (int)$receiver->key)) as $row) {
		$payload = $row->get_json_decoded('sgd_payload');
		$n += (int)($row->get('sgd_signal') === $signal && (int)($payload['order_item_id'] ?? 0) === (int)$line->key);
	}
	return $n;
};

$product = new Product(NULL);
$product->set('pro_name', harness_fixture_name('SWO Plan'));
$product->set('pro_link', 'swo-plan-' . $run);
$product->set('pro_is_active', false);
$product->save();
$product->load();
harness_register_row('pro_products', 'pro_product_id', $product->key);

/** A subscription line with no user, so no email goes from here. */
$line_of = function (string $name, string $status) use ($run, $product): OrderItem {
	$order = new Order(NULL);
	$order->set('ord_total_cost', 9);
	$order->set('ord_status', Order::STATUS_PAID);
	$order->save();
	$order->load();
	$line = new OrderItem(NULL);
	$line->set('odi_ord_order_id', $order->key);
	$line->set('odi_pro_product_id', $product->key);
	$line->set('odi_price', 9);
	$line->set('odi_is_subscription', true);
	$line->set('odi_status', OrderItem::STATUS_PAID);
	$line->set('odi_stripe_subscription_id', 'sub_swo_' . $name . '_' . $run);
	$line->set('odi_subscription_status', $status);
	$line->save();
	$line->load();
	harness_register_row('ord_orders', 'ord_order_id', $order->key);
	harness_register_row('odi_order_items', 'odi_order_item_id', $line->key);
	return $line;
};
$state = function (OrderItem $line) { return (string)(new OrderItem((int)$line->key, TRUE))->get('odi_subscription_status'); };
$subscription = function (OrderItem $line, string $status) {
	return array('id' => $line->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => $status, 'cancel_at_period_end' => false,
		'canceled_at' => null, 'ended_at' => null, 'cancel_at' => null,
		'current_period_end' => time() + 30 * 86400, 'items' => array('object' => 'list', 'data' => array()));
};
$invoice = function (OrderItem $line, string $id) use ($run) {
	return array('id' => 'in_swo_' . $id . $run, 'object' => 'invoice', 'subscription' => $line->get('odi_stripe_subscription_id'),
		'lines' => array('object' => 'list', 'data' => array(array('object' => 'line_item', 'period' => array('start' => time(), 'end' => time() + 30 * 86400)))));
};

// ---------------------------------------------------------------------------
section('A paid retry is announced once, whichever event comes first');

foreach (array('past_due', 'unpaid', 'incomplete') as $from) {
	$line = $line_of('sub' . $from, $from);
	$post($from . '1', 'customer.subscription.updated', $subscription($line, 'active'));
	$first = $announced('subscription.payment_recovered', $line);
	$post($from . '2', 'invoice.paid', $invoice($line, $from));
	check($state($line) === 'active' && $first === 1 && $announced('subscription.payment_recovered', $line) === 1,
		"$from, the subscription event first: one recovery, from it", $first . ' then ' . $announced('subscription.payment_recovered', $line));
}
$line = $line_of('inv', 'past_due');
$post('inv1', 'invoice.paid', $invoice($line, 'inv'));
$first = $announced('subscription.payment_recovered', $line);
$post('inv2', 'customer.subscription.updated', $subscription($line, 'active'));
$post('inv3', 'invoice.payment_succeeded', $invoice($line, 'inv'));
check($state($line) === 'active' && $first === 1 && $announced('subscription.payment_recovered', $line) === 1,
	'the invoice first: one recovery, from it', $first . ' then ' . $announced('subscription.payment_recovered', $line));

$line = $line_of('day', 'past_due');
$daily = (new ReflectionClass('StripeHelper'))->newInstanceWithoutConstructor();
$daily->apply_subscription_to_order_item(new OrderItem((int)$line->key, TRUE), \Stripe\Subscription::constructFrom($subscription($line, 'active')));
$first = $announced('subscription.payment_recovered', $line);
$post('day1', 'customer.subscription.updated', $subscription($line, 'active'));
$post('day2', 'invoice.paid', $invoice($line, 'day'));
check($state($line) === 'active' && $first === 1 && $announced('subscription.payment_recovered', $line) === 1,
	'the daily check first: one recovery, from it', $first . ' then ' . $announced('subscription.payment_recovered', $line));

$line = $line_of('well', 'active');
$post('well', 'customer.subscription.updated', $subscription($line, 'active'));
$post('well2', 'invoice.paid', $invoice($line, 'well'));
check($announced('subscription.payment_recovered', $line) === 0, 'a line that was paid all along recovers from nothing');
$post('still', 'customer.subscription.updated', $subscription($line, 'past_due'));
check($state($line) === 'past_due' && $announced('subscription.payment_recovered', $line) === 0, 'nor does one that starts to fail');

// ---------------------------------------------------------------------------
section('An event whose handling failed is asked for again, and then acts');

$logged = function (string $id) use ($run) {
	$rows = array();
	foreach (new MultiWebhookLog(array('wbh_event_id' => 'evt_swo_' . $run . '_' . $id)) as $row) { $rows[] = (bool)$row->get('wbh_processed'); }
	return $rows;
};
$line = $line_of('again', 'past_due');
$too_long = str_repeat('x', 100); // longer than the column: the save fails
$status = $post('again', 'customer.subscription.updated', $subscription($line, $too_long));
check($status === 500 && $logged('again') === array(false), 'a save that fails is answered 500, so Stripe sends it again', $status . ' ' . json_encode($logged('again')));
check($state($line) === 'past_due', 'with nothing written');
$status = $post('again', 'customer.subscription.updated', $subscription($line, 'active'));
check($status === 200 && $state($line) === 'active' && $announced('subscription.payment_recovered', $line) === 1,
	'the second try is handled', $status . ' ' . $state($line));
check($logged('again') === array(true), 'on the row the first try left', json_encode($logged('again')));
$status = $post('again', 'customer.subscription.updated', $subscription($line, 'past_due'));
check($status === 200 && $state($line) === 'active', 'a third is a duplicate', $status . ' ' . $state($line));

$post('stale', 'customer.subscription.updated', $subscription($line, $too_long));
$post('gone', 'customer.subscription.deleted', $subscription($line, 'canceled'));
check($state($line) === 'canceled' && $announced('subscription.cancelled', $line) === 1, 'the subscription ends meanwhile');
$status = $post('stale', 'customer.subscription.updated', $subscription($line, 'active'));
check($status === 200 && $state($line) === 'canceled', 'and the failed event, sent again after that, does not bring it back', $status . ' ' . $state($line));
$post('gone', 'customer.subscription.deleted', $subscription($line, 'canceled'));
check($announced('subscription.cancelled', $line) === 1, 'the ending is announced once');

harness_finish();
