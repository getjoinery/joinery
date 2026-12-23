<?php
/** @joinery-test
 * name: subscription_checked_state
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/store/data/order_items_class.php, data/webhook_logs_class.php, plugins/store/includes/SubscriptionEmails.php, plugins/store/includes/PaypalWebhook.php, plugins/store/includes/StripeHelper.php, plugins/store/ajax/stripe_webhook.php]
 */
/**
 * A payment provider's news reaches this site twice: as its event, and by the
 * daily check that asks. Either can be first, and the event can be lost.
 *
 *  - **A failed charge the check finds first** sends
 *    subscription.payment_failed and the buyer's email (B325). The event that
 *    comes after it signals again, as each retry's does, and emails nobody.
 *  - **An ending the check finds first** sends subscription.cancelled (B332) and
 *    the ended email of a line that grants no tier (B327), and the buyer never
 *    gets two.
 *  - **An ending is announced once**, by the first of the event, the check and
 *    the cancel made here to record it, and each of them can be the only one
 *    (B425): a hosted site's wind-down starts on that signal alone.
 *  - **An event that comes late undoes nothing newer** (B442): Stripe's own time
 *    for it decides, not when it arrived, and nothing brings back a
 *    subscription that is over.
 *  - **An older invoice paid late settles nothing after it** (B516): the line
 *    stays unpaid until the invoice it is behind on is paid. One that fails
 *    again undoes nothing either (B522): the line stays paid, no signal goes
 *    and no buyer is told.
 *  - **A tier bought once goes when its price is refunded in Stripe's
 *    dashboard** (B515), and stays while part of the price is kept. So do the
 *    ownerships the line granted (B523); one a person restored after a refund,
 *    made here or in the dashboard (B554), is not taken again by an event about it.
 *  - **A chargeback lost on an order's own charge is money gone back** (B555),
 *    on top of what Stripe counts as refunded there, whichever comes first and
 *    whoever looks next (B598); one won takes nothing.
 *  - **A day Stripe names is stored in UTC** whatever PHP's zone is (B558).
 *
 * Nothing is asked of Stripe or PayPal. The Stripe endpoint's handler is loaded
 * from its file without the lines that read a request, and the send-once emails
 * need rows that are really written: they are registered and removed.
 *
 * Run: php plugins/store/tests/subscription_checked_state_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/** Hears every signal, in place of the site's subscribers. */
class CsSignals {
	public static $heard = array();
	public static function handle($signal, $payload) { self::$heard[] = array($signal, (int)($payload['order_item_id'] ?? 0)); }
	public static function count(string $signal, OrderItem $line): int {
		return count(array_filter(self::$heard, function ($h) use ($signal, $line) { return $h === array($signal, (int)$line->key); }));
	}
}

/** Stripe, once a cancel has been asked of it: the subscription is over. */
class CsStripe extends StripeHelper {
	public $test_mode = false;
	public $says;
	public $charges = array();   // id => [amount, amount_refunded] in cents; none: Stripe is out of reach
	public $disputes = array();  // charge id => [dispute id => [amount, status]]; null: Stripe is out of reach
	public function __construct() {}
	public function get_charge($id) {
		if (!isset($this->charges[$id])) { throw new Exception('Stripe is out of reach'); }
		return (object)array('id' => $id, 'amount' => $this->charges[$id][0], 'amount_refunded' => $this->charges[$id][1], 'invoice' => null,
			'disputed' => $this->disputes === null || !empty($this->disputes[$id]));
	}
	protected function get_disputes(string $charge_id): iterable {
		if ($this->disputes === null) { throw \Stripe\Exception\ApiConnectionException::factory('no answer'); }
		foreach ($this->disputes[$charge_id] ?? array() as $id => $d) { yield (object)array('id' => $id, 'amount' => $d[0], 'status' => $d[1]); }
	}
	public function cancel_subscription($id, $type = 'period_end') { return (object)array('id' => $id); }
	public function get_subscription($id) { return $this->says; }
}
class CsOrderItem extends OrderItem {
	public static $stripe;
	protected function stripe_helper() { return self::$stripe; }
}

/** A provider that tells its buyer itself, as a hosted site's does. */
class CsTellingProvider implements FulfillmentProvider, FulfillmentTellsBuyer {
	public function key(): string { return 'cs_telling'; }
	public function label(): string { return 'Tells its buyer'; }
	public function options(): array { return array(); }
	public function extraRequirements(Product $product, int $ref): array { return array(); }
	public function checkAvailability(Product $product, int $ref, int $quantity, array $data = []): ?string { return null; }
	public function fulfill(User $user, Product $product, OrderItem $order_item, Order $order, int $ref): array { return array(); }
	public function displayReference(int $ref): string { return ''; }
	public function tellsBuyerOfEnding(OrderItem $order_item): bool { return true; }
}
FulfillmentRegistry::register(new CsTellingProvider());

$source = file_get_contents(PathHelper::getIncludePath('plugins/store/ajax/stripe_webhook.php'));
$functions = strpos($source, "/**\n * Handle one verified event");
check($functions !== false, 'the Stripe endpoint\'s handler is where this suite reads it');
eval(substr($source, (int)$functions));

$cache = new ReflectionProperty('SignalBus', 'subscribers_cache');
$cache->setValue(null, array('cs' => array('class' => 'CsSignals', 'method' => 'handle', 'signals' => array('*'))));
$sent = array();
$buyer = make_user('CheckedState');
// The buyer's mail only: an operator's address on this site's notify list hears of a failed PayPal charge too.
EmailSender::$capture = function ($template, $to, $vars) use (&$sent, $buyer) {
	if ($to === $buyer->get('usr_email')) { $sent[] = array($template, $to, $vars); }
	return true;
};
harness_defer(function () use ($cache) {
	$cache->setValue(null, null);
	EmailSender::$capture = null;
	SubscriptionEmails::$now = null;
	SystemBase::$allow_get_mutation = false;
	FulfillmentRegistry::resetCache();
});
harness_set_setting_mem('store_subscription_ended_emails', '1');
SystemBase::$allow_get_mutation = true; // as the webhook endpoints and the nightly task run

$run = substr(bin2hex(random_bytes(4)), 0, 8);
$n = 0;
harness_defer(function () use ($run, &$n) {
	for ($i = 1; $i <= $n; $i++) {
		foreach (new MultiWebhookLog(array('wbh_event_id' => 'cs-' . $run . '-' . $i)) as $row) { $row->permanent_delete(); }
	}
});

$product = function (string $name, string $provider = '') use ($run): Product {
	$p = new Product(NULL);
	$p->set('pro_name', harness_fixture_name($name));
	$p->set('pro_link', 'cs-' . strtolower($name) . '-' . $run);
	$p->set('pro_is_active', false);
	if ($provider !== '') { $p->set('pro_fulfillment_provider', $provider); }
	$p->save();
	$p->load();
	harness_register_row('pro_products', 'pro_product_id', $p->key);
	return $p;
};
$services = $product('Services');
$support = $product('Support');
$site = $product('Site', 'cs_telling');

$order = new Order(NULL);
$order->set('ord_usr_user_id', $buyer->key);
$order->set('ord_status', Order::STATUS_PAID);
$order->set('ord_total_cost', 10);
$order->save();
$order->load();
harness_register_row('ord_orders', 'ord_order_id', $order->key);

/** A paid-up line of the buyer's, billed at Stripe unless $fields say otherwise. */
$line_of = function (string $name, Product $p, array $fields = array()) use ($order, $buyer, $run): OrderItem {
	$line = new OrderItem(NULL);
	foreach ($fields + array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $buyer->key, 'odi_pro_product_id' => $p->key,
		'odi_price' => 10, 'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => true, 'odi_subscription_status' => 'active',
		'odi_payment_source' => 'stripe', 'odi_stripe_subscription_id' => 'sub_cs_' . $name . '_' . $run,
		'odi_subscription_period_end' => gmdate('Y-m-d H:i:s', time() + 20 * 86400)) as $k => $v) {
		$line->set($k, $v);
	}
	$line->save();
	$line->load();
	harness_register_row('odi_order_items', 'odi_order_item_id', $line->key);
	return $line;
};
$at_paypal = function (string $name) use ($run) {
	return array('odi_payment_source' => 'paypal', 'odi_stripe_subscription_id' => null, 'odi_paypal_subscription_id' => 'I-CS' . $name . $run);
};
$fresh = function (OrderItem $line) { return new OrderItem((int)$line->key, TRUE); };
$subscription = function (OrderItem $line, string $status) {
	$ended = $status === 'canceled' ? time() - 60 : null;
	return \Stripe\Subscription::constructFrom(array('id' => $line->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => $status,
		'current_period_end' => time() + 20 * 86400, 'cancel_at_period_end' => false, 'canceled_at' => $ended, 'ended_at' => $ended, 'cancel_at' => null));
};
$stripe = new CsStripe();
/** The daily check, or a page that looks: the line read now, given what Stripe says. */
$check_finds = function (OrderItem $line, string $status) use ($stripe, $fresh, $subscription) {
	$stripe->apply_subscription_to_order_item($fresh($line), $subscription($line, $status));
};
/** Stripe's event, made $ago seconds before now and handled now. */
$stripe_says = function (string $type, $object, int $ago = 0) use ($stripe, $run, &$n) {
	@_stripe_webhook_handle(\Stripe\Event::constructFrom(array('id' => 'cs-' . $run . '-' . ++$n, 'object' => 'event', 'type' => $type,
		'created' => time() - $ago, 'livemode' => true, 'data' => array('object' => $object))), $stripe);
};
$unpaid_invoice = function (OrderItem $line) use ($run) {
	return array('id' => 'in_cs_' . $line->key, 'object' => 'invoice', 'subscription' => $line->get('odi_stripe_subscription_id'),
		'amount_due' => 1250, 'currency' => 'usd');
};
$paypal_says = function (string $type, OrderItem $line) use ($run, &$n): int {
	return PaypalWebhook::handle(array('id' => 'cs-' . $run . '-' . ++$n, 'event_type' => 'BILLING.SUBSCRIPTION.' . $type,
		'resource' => array('id' => $line->get('odi_paypal_subscription_id'))));
};
$templates = function () use (&$sent) { return array_column($sent, 0); };

// ---------------------------------------------------------------------------
section('A failed charge the daily check finds first');

$line = $line_of('first', $services);
$check_finds($line, 'past_due');
check($fresh($line)->get('odi_subscription_status') === 'past_due' && CsSignals::count('subscription.payment_failed', $line) === 1,
	'the check announces it, so what winds down on it starts', json_encode(CsSignals::$heard));
check($templates() === array('subscription_payment_failed') && $sent[0][1] === $buyer->get('usr_email')
	&& strpos($sent[0][2]['tier_name'], 'Services') !== false && $sent[0][2]['billing_amount'] === '10.00',
	'and the buyer is told which plan and how much', json_encode($sent));
$check_finds($line, 'past_due');
$check_finds($line, 'unpaid');
check(CsSignals::count('subscription.payment_failed', $line) === 1 && count($sent) === 1, 'the next check says nothing more');
$stripe_says('invoice.payment_failed', $unpaid_invoice($line));
check(CsSignals::count('subscription.payment_failed', $line) === 2, 'Stripe\'s event after it signals again, as each retry\'s does');
check(count($sent) === 1, 'and the buyer is not told twice', json_encode($templates()));
$check_finds($line, 'active');
check(CsSignals::count('subscription.payment_recovered', $line) === 1 && count($sent) === 1, 'the charge going through later is announced once');

$sent = array();
$line = $line_of('event', $services);
$stripe_says('invoice.payment_failed', $unpaid_invoice($line));
check($templates() === array('subscription_payment_failed') && $sent[0][2]['billing_amount'] === '12.50',
	'the event first: the buyer is told the invoice\'s amount', json_encode($sent));
$check_finds($line, 'past_due');
check(CsSignals::count('subscription.payment_failed', $line) === 1 && count($sent) === 1, 'and the check after it says nothing');
SubscriptionEmails::$now = gmdate('Y-m-d H:i:s', time() + 23 * 3600);
$early = SubscriptionEmails::payment_failed(array($fresh($line)));
SubscriptionEmails::$now = gmdate('Y-m-d H:i:s', time() + 25 * 3600);
$later = SubscriptionEmails::payment_failed(array($fresh($line)));
SubscriptionEmails::$now = null;
check($early === 'already told' && $later === 'sent' && count($sent) === 2, 'a retry that fails is told again after a day, not before', $early . ' / ' . $later);

$sent = array();
$line = $line_of('retried', $services);
$stripe_says('invoice.payment_failed', $unpaid_invoice($line));
SubscriptionEmails::$now = gmdate('Y-m-d H:i:s', time() + 20 * 3600);
$stripe_says('invoice.payment_failed', $unpaid_invoice($line));
$within = count($sent);
SubscriptionEmails::$now = gmdate('Y-m-d H:i:s', time() + 25 * 3600);
$stripe_says('invoice.payment_failed', $unpaid_invoice($line));
SubscriptionEmails::$now = null;
check($within === 1 && count($sent) === 2, 'a retry that emailed nobody does not put off the next day\'s email', $within . ' then ' . count($sent));

$sent = array();
$both = array('odi_stripe_subscription_id' => 'sub_cs_both_' . $run);
$one = $line_of('both', $services, $both);
$two = $line_of('both', $support, $both);
$check_finds($one, 'past_due');
$check_finds($two, 'past_due');
check(CsSignals::count('subscription.payment_failed', $one) === 1 && CsSignals::count('subscription.payment_failed', $two) === 1,
	'two lines on one subscription: each is announced');
check(count($sent) === 1 && strpos($sent[0][2]['tier_name'], 'Services') !== false && strpos($sent[0][2]['tier_name'], 'Support') !== false
	&& $sent[0][2]['billing_amount'] === '20.00', 'and one email names both', json_encode($sent));

$sent = array();
$hosted = $line_of('hosted', $site);
$check_finds($hosted, 'past_due');
check(CsSignals::count('subscription.payment_failed', $hosted) === 1 && !$sent, 'a hosted site\'s line is announced, and its product writes the email',
	json_encode($templates()));
$apple = $line_of('apple', $services, array('odi_payment_source' => 'app_store', 'odi_stripe_subscription_id' => null,
	'odi_app_store_original_transaction_id' => 'cs' . $run));
$apple->set('odi_subscription_status', 'grace_period');
$apple->save_checked_state();
check(CsSignals::count('subscription.payment_failed', $apple) === 1 && !$sent, 'an App Store line is announced, and Apple writes to its own buyers',
	json_encode($templates()));

$line = $line_of('paypal', $services, $at_paypal('FAIL'));
$checked = $fresh($line);
$checked->set('odi_subscription_status', 'past_due');
$checked->save_checked_state();
check(CsSignals::count('subscription.payment_failed', $line) === 1 && $templates() === array('subscription_payment_failed'),
	'a check of PayPal does the same', json_encode($templates()));
check($paypal_says('PAYMENT.FAILED', $line) === 200 && count($sent) === 1, 'and PayPal\'s event after it sends no second email', json_encode($templates()));

// ---------------------------------------------------------------------------
section('An ending the daily check finds first, on a line that grants no tier');

$sent = array();
$line = $line_of('over', $services);
$stale = $fresh($line);
$check_finds($line, 'canceled');
check($templates() === array('subscription_expired') && strpos($sent[0][2]['tier_name'], 'Services') !== false, 'the buyer is told it ended', json_encode($sent));
check(CsSignals::count('subscription.cancelled', $line) === 1, 'and the end is announced, so what winds down on it starts');
$check_finds($line, 'canceled');
$stripe_says('customer.subscription.deleted', array('id' => $line->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => 'canceled'));
// Once: a second one would be a second webhook to the operator's receivers and a second notice for one ending.
check(CsSignals::count('subscription.cancelled', $line) === 1 && count($sent) === 1, 'the next check says nothing more, nor does Stripe\'s event after it',
	CsSignals::count('subscription.cancelled', $line) . ' ' . json_encode($templates()));
$said = SubscriptionEmails::ended($stale);
check($said === 'already told' && count($sent) === 1, 'nor does one that read the line before the check wrote it', $said);

$sent = array();
$line = $line_of('gone', $services);
$stripe_says('customer.subscription.deleted', array('id' => $line->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => 'canceled'));
$check_finds($line, 'canceled');
check($templates() === array('subscription_expired') && CsSignals::count('subscription.cancelled', $line) === 1,
	'the event first: one email, one announcement, and the check after it says nothing', json_encode($templates()));

$sent = array();
$line = $line_of('saidtwice', $services);
$is_over = array('id' => $line->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => 'canceled');
$stripe_says('customer.subscription.updated', $is_over);
$first = CsSignals::count('subscription.cancelled', $line);
$stripe_says('customer.subscription.deleted', $is_over);
check($first === 1 && CsSignals::count('subscription.cancelled', $line) === 1 && $templates() === array('subscription_expired'),
	'an .updated that says it is over ends it; the .deleted after it says nothing more', $first . ' ' . json_encode($templates()));

$sent = array();
$line = $line_of('unpaid', $services, array('odi_subscription_status' => 'past_due'));
$never_paid = array('status' => 'incomplete_expired') + $is_over;
$never_paid['id'] = $line->get('odi_stripe_subscription_id');
$stripe_says('customer.subscription.updated', $never_paid);
$stripe_says('customer.subscription.deleted', $never_paid);
check($fresh($line)->get('odi_subscription_status') === 'incomplete_expired' && $fresh($line)->get('odi_subscription_cancelled_time')
	&& CsSignals::count('subscription.cancelled', $line) === 1 && !$sent, 'a first payment never made: ended as such, announced once, no email',
	$fresh($line)->get('odi_subscription_status') . ' ' . CsSignals::count('subscription.cancelled', $line) . ' ' . json_encode($templates()));

$sent = array();
$hosted = $line_of('hostedover', $site);
$check_finds($hosted, 'canceled');
check(!$sent && CsSignals::count('subscription.cancelled', $hosted) === 1, 'a hosted site\'s ending is announced, and told by its product', json_encode($templates()));
$never = $line_of('never', $services, array('odi_subscription_status' => 'incomplete'));
$check_finds($never, 'incomplete_expired');
check(!$sent && CsSignals::count('subscription.cancelled', $never) === 0, 'a first payment that was never made is no ending to tell', json_encode($templates()));

foreach (array('EXPIRED' => 'expired', 'CANCELLED' => 'canceled') as $type => $state) {
	$sent = array();
	$line = $line_of('pp' . $type, $services, $at_paypal($type));
	$checked = $fresh($line);
	$checked->set('odi_subscription_status', $state);
	$checked->save_checked_state();
	$first = count($sent);
	check($paypal_says($type, $line) === 200 && $first === 1 && $templates() === array('subscription_expired'),
		"PayPal's $type after a check that found it: one email, from the check", $first . ' then ' . count($sent));
	check(CsSignals::count('subscription.cancelled', $line) === 1, 'and one announcement', (string)CsSignals::count('subscription.cancelled', $line));

	$line = $line_of('ppfirst' . $type, $services, $at_paypal('F' . $type));
	$paypal_says($type, $line);
	check(CsSignals::count('subscription.cancelled', $line) === 1, "PayPal's $type first: it announces the end", (string)CsSignals::count('subscription.cancelled', $line));
}
$sent = array();
$line = $line_of('ppevents', $services, $at_paypal('EV'));
$paypal_says('CANCELLED', $line);
$paypal_says('EXPIRED', $line);
check($templates() === array('subscription_expired') && CsSignals::count('subscription.cancelled', $line) === 1,
	'PayPal\'s own two events: one email, one announcement', json_encode($templates()));

// ---------------------------------------------------------------------------
section('A cancel made here is announced by its own save, and its buyer told by whoever made it');

$sent = array();
$both = array('odi_stripe_subscription_id' => 'sub_cs_here_' . $run);
$one = $line_of('here', $services, $both);
$two = $line_of('here', $support, $both);
CsOrderItem::$stripe = $stripe;
$stripe->says = $subscription($one, 'canceled');
(new CsOrderItem((int)$one->key, TRUE))->cancel_subscription_by_system('immediate');
check($fresh($one)->recorded_as_ended() && $fresh($two)->recorded_as_ended(), 'the cancel ends every line of the subscription');
// Announced here, not left to Stripe's event: when that is lost nobody else
// ever would, since every later check finds the line already ended.
$announced = function (OrderItem ...$lines): array {
	return array_map(function ($line) { return CsSignals::count('subscription.cancelled', $line); }, $lines);
};
check(!$sent && $announced($one, $two) === array(1, 1), 'and announces each, with no email from here', json_encode(array($announced($one, $two), $templates())));
$stripe_says('customer.subscription.deleted', array('id' => $one->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => 'canceled'));
$check_finds($one, 'canceled');
check(!$sent && $announced($one, $two) === array(1, 1), 'Stripe\'s event about it, and the check, add nothing', json_encode(array($announced($one, $two), $templates())));

$line = $line_of('raced', $services);
$cancelling = new CsOrderItem((int)$line->key, TRUE);
$stripe->says = $subscription($line, 'canceled');
$stripe_says('customer.subscription.deleted', array('id' => $line->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => 'canceled'));
$cancelling->cancel_subscription_by_system('immediate');
check($announced($line) === array(1), 'Stripe\'s event handled before the cancel is written: still one announcement', json_encode($announced($line)));

$sent = array();
$line = $line_of('pphere', $services, $at_paypal('HERE'));
$fresh($line)->end_here_now();
check($announced($line) === array(1), 'a PayPal cancel made here is announced by its own save', json_encode($announced($line)));
$paypal_says('CANCELLED', $line);
$paypal_says('EXPIRED', $line);
check(!$sent && $announced($line) === array(1), 'and what PayPal sends after it adds nothing', json_encode(array($announced($line), $templates())));
$line = $line_of('ppraced', $services, $at_paypal('RACED'));
$cancelling = $fresh($line);
$paypal_says('CANCELLED', $line);
$cancelling->end_here_now();
check($announced($line) === array(1), 'PayPal\'s event handled before the cancel is written: still one announcement', json_encode($announced($line)));
$free = $line_of('free', $services, array('odi_price' => 0, 'odi_payment_source' => null, 'odi_stripe_subscription_id' => null));
$fresh($free)->end_here_now();
$fresh($free)->end_here_now();
check($announced($free) === array(1), 'one bought for nothing is announced once too', json_encode($announced($free)));

// ---------------------------------------------------------------------------
section('An event that comes late undoes nothing newer');

$invoice = function (OrderItem $line, string $id) use ($run) {
	return array('id' => 'in_cs_' . $id . $run, 'object' => 'invoice', 'subscription' => $line->get('odi_stripe_subscription_id'),
		'amount_due' => 1000, 'currency' => 'usd', 'billing_reason' => 'manual',
		'lines' => array('object' => 'list', 'data' => array(array('object' => 'line_item', 'period' => array('start' => time(), 'end' => time() + 30 * 86400)))));
};
$state = function (OrderItem $line) use ($fresh) { return (string)$fresh($line)->get('odi_subscription_status'); };

$sent = array();
$line = $line_of('late', $services);
$stripe_says('invoice.paid', $invoice($line, 'late'));
$stripe_says('invoice.payment_failed', $invoice($line, 'late'), 3600);
check($state($line) === 'active' && CsSignals::count('subscription.payment_failed', $line) === 0 && !$sent,
	'a failed charge heard of after its invoice was paid: the line stays paid, no site winds down, no buyer is told',
	$state($line) . ' ' . CsSignals::count('subscription.payment_failed', $line) . ' ' . json_encode($templates()));
$stripe_says('invoice.payment_failed', $invoice($line, 'next'));
check($state($line) === 'past_due' && CsSignals::count('subscription.payment_failed', $line) === 1, 'the next invoice failing is news', $state($line));

// Two periods open at once: the one before was never paid, the line is in the next.
$sent = array();
$this_ends = time() + 20 * 86400;
$pays_to = function (int ...$ends): array {
	return array('lines' => array('object' => 'list', 'data' => array_map(function ($end) {
		return array('object' => 'line_item', 'period' => array('start' => $end - 30 * 86400, 'end' => $end));
	}, $ends)));
};
$line = $line_of('older', $services, array('odi_subscription_period_end' => gmdate('Y-m-d H:i:s', $this_ends)));
$stripe_says('invoice.payment_failed', $pays_to($this_ends) + $invoice($line, 'newer'));
$stripe_says('invoice.paid', $pays_to($this_ends - 30 * 86400) + $invoice($line, 'older'));
check($state($line) === 'past_due' && CsSignals::count('subscription.payment_recovered', $line) === 0
	&& strtotime($fresh($line)->get('odi_subscription_period_end') . ' UTC') === $this_ends,
	'an earlier period\'s invoice paid after the newer one failed: the line stays unpaid, to the same day',
	$state($line) . ' ' . CsSignals::count('subscription.payment_recovered', $line) . ' ' . $fresh($line)->get('odi_subscription_period_end'));
$stripe_says('invoice.paid', $pays_to($this_ends) + $invoice($line, 'newer'));
check($state($line) === 'active' && CsSignals::count('subscription.payment_recovered', $line) === 1, 'the newer one paid settles it', $state($line));
$sent = array();
$line = $line_of('settled', $services, array('odi_subscription_period_end' => gmdate('Y-m-d H:i:s', $this_ends)));
$stripe_says('invoice.payment_failed', $pays_to($this_ends - 30 * 86400) + $invoice($line, 'retried'));
check($state($line) === 'active' && CsSignals::count('subscription.payment_failed', $line) === 0 && !$sent,
	'an earlier period\'s invoice failing again after the newer one was paid: the line stays paid, no signal, no email',
	$state($line) . ' ' . CsSignals::count('subscription.payment_failed', $line) . ' ' . json_encode($templates()));
$next_ends = $this_ends + 30 * 86400;
$stripe_says('invoice.payment_failed', $pays_to($next_ends) + $invoice($line, 'following'));
check($state($line) === 'past_due' && CsSignals::count('subscription.payment_failed', $line) === 1 && $templates() === array('subscription_payment_failed'),
	'the next period\'s failing is news', $state($line) . ' ' . json_encode($templates()));
$line = $line_of('renewed', $services, array('odi_subscription_status' => 'past_due', 'odi_subscription_period_end' => gmdate('Y-m-d H:i:s', $next_ends)));
$stripe_says('invoice.paid', $pays_to($this_ends, $next_ends) + $invoice($line, 'renewed'));
check($state($line) === 'active' && strtotime($fresh($line)->get('odi_subscription_period_end') . ' UTC') === $next_ends,
	'a renewal that also bills a change in the period before it is the newer one', $state($line) . ' ' . $fresh($line)->get('odi_subscription_period_end'));

$updated = function (OrderItem $line, string $status) use ($subscription) { return $subscription($line, $status)->toArray(); };
$line = $line_of('order', $services);
$stripe_says('customer.subscription.updated', $updated($line, 'past_due'), 60);
$stripe_says('customer.subscription.updated', $updated($line, 'active'), 600);
check($state($line) === 'past_due', 'the older of two changes, heard of last, is left', $state($line));
$stripe_says('customer.subscription.updated', $updated($line, 'active'));
check($state($line) === 'active', 'a newer one is not', $state($line));

$zone = date_default_timezone_get();
date_default_timezone_set('America/New_York');
$change = $updated($line, 'active');
$stripe_says('customer.subscription.updated', $change);
date_default_timezone_set($zone);
$stored = substr((string)$fresh($line)->get('odi_subscription_period_end'), 0, 19);
check($stored === gmdate('Y-m-d H:i:s', $change['current_period_end']), 'the day it is paid to is stored in UTC on a server in another zone', $stored);

$sent = array();
$line = $line_of('stays', $services);
$stripe_says('customer.subscription.deleted', array('id' => $line->get('odi_stripe_subscription_id'), 'object' => 'subscription', 'status' => 'canceled'), 60);
foreach (array(
	array('customer.subscription.updated', $updated($line, 'active'), 60, 'a change made in the same second'),
	array('customer.subscription.updated', $updated($line, 'past_due'), 600, 'an older change'),
	array('invoice.payment_failed', $invoice($line, 'laststays'), 0, 'its last invoice failing'),
	array('invoice.paid', $invoice($line, 'laststays'), 0, 'its last invoice paid by hand'),
) as list($type, $object, $ago, $what)) {
	$stripe_says($type, $object, $ago);
	check($state($line) === 'canceled', "$what does not bring back a subscription that is over", $state($line));
}
$check_finds($line, 'canceled');
check($announced($line) === array(1) && CsSignals::count('subscription.payment_failed', $line) === 0 && $templates() === array('subscription_expired'),
	'so its end is told once, and no failed charge after it', json_encode(array($announced($line), $templates())));

// ---------------------------------------------------------------------------
section('A tier bought once, refunded in Stripe\'s dashboard');

$tier = new SubscriptionTier(NULL);
foreach (array('sbt_name' => 'cs_once_' . $run, 'sbt_display_name' => 'CS Once', 'sbt_tier_level' => 9200, 'sbt_is_active' => true) as $k => $v) { $tier->set($k, $v); }
$tier->save();
$tier->load();
harness_register_row('grp_groups', 'grp_group_id', $tier->get('sbt_grp_group_id'));
harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', $tier->key);
harness_defer(function () use ($buyer) { SubscriptionTier::removeUserFromAllTiers($buyer->key); });
$lifetime = $product('Lifetime');
$lifetime->set('pro_sbt_subscription_tier_id', $tier->key);
$lifetime->save();
$once_order = new Order(NULL);
foreach (array('ord_usr_user_id' => $buyer->key, 'ord_status' => Order::STATUS_PAID, 'ord_total_cost' => 90, 'ord_stripe_charge_id' => 'ch_cs_once_' . $run) as $k => $v) { $once_order->set($k, $v); }
$once_order->save();
$once_order->load();
harness_register_row('ord_orders', 'ord_order_id', $once_order->key);
$once = $line_of('once', $lifetime, array('odi_ord_order_id' => $once_order->key, 'odi_price' => 90, 'odi_is_subscription' => false,
	'odi_subscription_status' => null, 'odi_stripe_subscription_id' => null, 'odi_subscription_period_end' => null));
// A free line beside it: nothing was paid for it, so no refund covers it.
$gift = $line_of('gift', $services, array('odi_ord_order_id' => $once_order->key, 'odi_price' => 0, 'odi_is_subscription' => false,
	'odi_subscription_status' => null, 'odi_stripe_subscription_id' => null, 'odi_subscription_period_end' => null));
$owned = array();
foreach (array('once' => $once, 'gift' => $gift) as $name => $granted_by) {
	$own = new Ownership(NULL);
	foreach (array('own_usr_user_id' => $buyer->key, 'own_tag' => 'cs-' . $name . '-' . $run, 'own_odi_order_item_id' => $granted_by->key,
		'own_ord_order_id' => $once_order->key) as $k => $v) { $own->set($k, $v); }
	$own->save();
	$own->load();
	harness_register_row('own_ownerships', 'own_ownership_id', $own->key);
	$owned[$name] = (int)$own->key;
}
$held = function () use ($owned): array {
	return array_keys(array_filter($owned, function ($id) { return !(new Ownership($id, TRUE))->get('own_revoked_time'); }));
};
$tier->addUser($buyer->key, 'purchase', 'order', $once_order->key);
$has_tier = function () use ($buyer): bool { return SubscriptionTier::GetUserTier($buyer->key) !== null; };
$refunded = function (int $cents) use ($run, $stripe) {
	$stripe->charges['ch_cs_once_' . $run] = array(9000, $cents);
	return array('id' => 'ch_cs_once_' . $run, 'object' => 'charge', 'amount' => 9000, 'amount_refunded' => $cents, 'payment_intent' => null);
};
$sent = array();
$stripe_says('charge.refunded', $refunded(4000));
check($has_tier() && !$sent, 'a part refunded leaves the tier', json_encode($templates()));
check($held() === array('once', 'gift'), 'and what the lines granted', json_encode($held()));
$stripe_says('charge.refunded', $refunded(9000));
check(!$has_tier() && $templates() === array('subscription_expired') && $sent[0][2]['tier_name'] === 'CS Once',
	'the whole price refunded takes the tier back, and the member is told', json_encode(array($has_tier(), $templates())));
$stripe_says('charge.refunded', $refunded(9000));
check(count($sent) === 1, 'once', json_encode($templates()));
check($held() === array('gift'), 'the ownership the line granted is revoked with it; the free line\'s stays', json_encode($held()));
$marked = $fresh($once);
check((float)$marked->get('odi_refund_amount') === 90.0 && $marked->get('odi_refund_time') && $marked->get('odi_refund_note') === 'Refunded at Stripe'
	&& !$marked->refund_unsettled(), 'the line says its price went back, and where', $marked->get('odi_refund_amount') . ' ' . $marked->get('odi_refund_note'));
// Given back by hand, and Stripe tells of a refund on that charge once more.
$own = new Ownership($owned['once'], TRUE);
$own->set('own_revoked_time', NULL);
$own->save();
$tier->addUser($buyer->key, 'manual');
$stripe_says('charge.refunded', $refunded(9000));
check($held() === array('once', 'gift') && $has_tier() && count($sent) === 1, 'what a person gives back after a refund made in the dashboard stays, whatever refund event comes next',
	json_encode(array($held(), $has_tier(), $templates())));
SubscriptionTier::removeUserFromAllTiers($buyer->key);
// Refunded on the order page, and the ownership given back by hand before Stripe's event for that refund came.
$once = $fresh($once);
$once->set('odi_refund_amount', 90);
$once->save();
$own = new Ownership($owned['once'], TRUE);
$own->set('own_revoked_time', NULL);
$own->save();
$stripe_says('charge.refunded', $refunded(9000));
check($held() === array('once', 'gift'), 'one restored after a refund made here stays, whenever that refund\'s event comes', json_encode($held()));

// ---------------------------------------------------------------------------
section('A chargeback on an order\'s own charge');

/** A purchase of $of_product for 90.00 on a charge of its own, with an ownership: [order, line, ownership id, charge id]. */
$bought = function (string $name, Product $of_product) use ($buyer, $line_of, $run): array {
	$charge = 'ch_cs_' . $name . '_' . $run;
	$bought_order = new Order(NULL);
	foreach (array('ord_usr_user_id' => $buyer->key, 'ord_status' => Order::STATUS_PAID, 'ord_total_cost' => 90, 'ord_stripe_charge_id' => $charge) as $k => $v) { $bought_order->set($k, $v); }
	$bought_order->save();
	$bought_order->load();
	harness_register_row('ord_orders', 'ord_order_id', $bought_order->key);
	$bought_line = $line_of($name, $of_product, array('odi_ord_order_id' => $bought_order->key, 'odi_price' => 90, 'odi_is_subscription' => false,
		'odi_subscription_status' => null, 'odi_stripe_subscription_id' => null, 'odi_subscription_period_end' => null));
	$own = new Ownership(NULL);
	foreach (array('own_usr_user_id' => $buyer->key, 'own_tag' => 'cs-' . $name . '-' . $run, 'own_odi_order_item_id' => $bought_line->key,
		'own_ord_order_id' => $bought_order->key) as $k => $v) { $own->set($k, $v); }
	$own->save();
	$own->load();
	harness_register_row('own_ownerships', 'own_ownership_id', $own->key);
	return array($bought_order, $bought_line, (int)$own->key, $charge);
};
$owns = function (int $id): bool { return !(new Ownership($id, TRUE))->get('own_revoked_time'); };
$closed = function (string $charge, string $status, int $cents, string $which = '') use ($stripe_says, $stripe, $run) {
	$stripe->disputes[$charge]['dp_' . $charge . $which] = array($cents, $status);
	$stripe_says('charge.dispute.closed', array('id' => 'dp_' . $charge . $which, 'object' => 'dispute', 'charge' => $charge, 'amount' => $cents, 'currency' => 'usd',
		'reason' => 'general', 'livemode' => true, 'status' => $status));
};
$told_closed = function (): int { return count(array_keys(array_column(CsSignals::$heard, 0), 'order.dispute_closed', true)); };

list($d_order, $d_line, $d_own, $d_charge) = $bought('disputed', $lifetime);
$tier->addUser($buyer->key, 'purchase', 'order', $d_order->key);
$sent = array();
$stripe->charges[$d_charge] = array(9000, 0);
$closed($d_charge, 'won', 9000);
check($owns($d_own) && $has_tier() && !$sent, 'won: nothing went back, and the buyer keeps what was bought');
unset($stripe->charges[$d_charge]);
$before = $told_closed();
$closed($d_charge, 'lost', 9000);
$logged = (new MultiWebhookLog(array('wbh_event_id' => 'cs-' . $run . '-' . $n)))->first();
check($owns($d_own) && $told_closed() === $before && $logged && !$logged->get('wbh_processed'), 'lost, with Stripe out of reach: nothing is done or announced, and the event counts as failed, so it comes again',
	json_encode(array($owns($d_own), $told_closed() - $before, $logged ? (bool)$logged->get('wbh_processed') : null)));
$stripe->charges[$d_charge] = array(9000, 0);
$closed($d_charge, 'lost', 9000);
$d_order->load();
check(!$owns($d_own) && !$has_tier() && $templates() === array('subscription_expired'), 'lost: the licence and the tier go, and the member is told',
	json_encode(array($owns($d_own), $has_tier(), $templates())));
check((float)$d_order->get('ord_refund_amount') === 90.0 && $d_order->get('ord_refund_time') && $fresh($d_line)->get('odi_refund_note') === 'Lost to a chargeback',
	'and the order says how much went back, and why', $d_order->get('ord_refund_amount') . ' ' . $fresh($d_line)->get('odi_refund_note'));
check($told_closed() === $before + 1, 'and its close is announced once');
$closed($d_charge, 'lost', 9000);
$d_order->load();
check((float)$d_order->get('ord_refund_amount') === 90.0 && count($sent) === 1, 'the same news again changes nothing', (string)$d_order->get('ord_refund_amount'));

list($p_order, $p_line, $p_own, $p_charge) = $bought('part', $services);
$stripe->charges[$p_charge] = array(9000, 0);
$closed($p_charge, 'lost', 3000);
$p_order->load();
check($owns($p_own) && (float)$p_order->get('ord_refund_amount') === 30.0, 'a part lost is recorded, and leaves what was bought', (string)$p_order->get('ord_refund_amount'));
list($r_order, $r_line, $r_own, $r_charge) = $bought('rest', $services);
$stripe->charges[$r_charge] = array(9000, 6000);
$closed($r_charge, 'lost', 3000);
$r_order->load();
check(!$owns($r_own) && (float)$r_order->get('ord_refund_amount') === 90.0, 'the rest lost after a part was refunded is the whole price', (string)$r_order->get('ord_refund_amount'));

/** Stripe says $cents of $charge were refunded there in all; it says nothing of a dispute but that there was one. */
$refunded_there = function (string $charge, int $cents) use (&$stripe_says, $stripe) {
	$stripe->charges[$charge][1] = $cents;
	$stripe_says('charge.refunded', array('id' => $charge, 'object' => 'charge', 'amount' => 9000, 'amount_refunded' => $cents, 'payment_intent' => null,
		'disputed' => !empty($stripe->disputes[$charge])));
};
$back = function (Order $of): float { return (float)(new Order($of->key, TRUE))->get('ord_refund_amount'); };
$refunded_there($p_charge, 6000);
check(!$owns($p_own) && $back($p_order) === 90.0, 'a part lost, then the rest refunded at Stripe: the whole price is back (B598)', (string)$back($p_order));
list($v_order, $v_line, $v_own, $v_charge) = $bought('viewed', $services);
$stripe->charges[$v_charge] = array(9000, 0);
$refunded_there($v_charge, 2000);
$closed($v_charge, 'lost', 3000);
$closed($v_charge, 'lost', 3000);
check($back($v_order) === 50.0 && $owns($v_own), 'a part refunded, then a part lost, heard of twice: each counts once', (string)$back($v_order));
$stripe->update_order_refund_amount_from_stripe(new Order($v_order->key, TRUE));
check($back($v_order) === 50.0, 'and a view of the order page leaves it so', (string)$back($v_order));
$closed($v_charge, 'won', 1000, '-b');
check($back($v_order) === 50.0, 'a second dispute won takes nothing', (string)$back($v_order));
$closed($v_charge, 'lost', 1000, '-c');
check($back($v_order) === 60.0 && $owns($v_own), 'and one lost adds to the first', (string)$back($v_order));
$closed($v_charge, 'lost', 9000, '-d');
check($back($v_order) === 90.0 && !$owns($v_own), 'never more than was paid', (string)$back($v_order));
list($d_order, $d_line, $d_own, $d_charge) = $bought('delayed', $services);
$stripe->charges[$d_charge] = array(9000, 2000);
$closed($d_charge, 'lost', 3000);
$stripe_says('charge.refunded', array('id' => $d_charge, 'object' => 'charge', 'amount' => 9000, 'amount_refunded' => 2000, 'payment_intent' => null, 'disputed' => false), 3600);
check($back($d_order) === 50.0, 'a refund\'s event that comes late, made before the chargeback, leaves both counted', (string)$back($d_order));
$all_disputes = $stripe->disputes;
$stripe->disputes = null;
$refunded_there($d_charge, 9000);
$logged = (new MultiWebhookLog(array('wbh_event_id' => 'cs-' . $run . '-' . $n)))->first();
check($back($d_order) === 50.0 && $owns($d_own) && $logged && !$logged->get('wbh_processed'), 'an event during which Stripe cannot say what was disputed counts for nothing, and comes again');
check($stripe->update_order_refund_amount_from_stripe(new Order($d_order->key, TRUE)) === false && $back($d_order) === 50.0, 'and the order page keeps the total it has', (string)$back($d_order));
$stripe->disputes = $all_disputes;

$dispute = array('id' => 'dp_cs_' . $run, 'object' => 'dispute', 'charge' => 'ch_cs_none_' . $run, 'amount' => 500, 'currency' => 'usd', 'reason' => 'general', 'livemode' => true);
$order->set('ord_stripe_charge_id', 'ch_cs_none_' . $run);
$order->save();
$heard = count(array_filter(CsSignals::$heard, function ($h) { return $h[0] === 'order.disputed'; }));
$stripe_says('charge.dispute.closed', $dispute + array('status' => 'won'));
$stripe_says('charge.dispute.created', $dispute + array('status' => 'needs_response'), 3600);
$names = array_column(CsSignals::$heard, 0);
check(in_array('order.dispute_closed', $names, true) && count(array_keys($names, 'order.disputed')) === $heard,
	'a dispute\'s opening heard of after its close holds nothing again', json_encode(array_slice($names, -3)));

harness_finish();
