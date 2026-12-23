<?php
/** @joinery-test
 * name: provider_events
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/store/includes/PaypalWebhook.php, plugins/store/includes/PaypalHelper.php, plugins/store/includes/subscriptions/*.php, plugins/store/includes/TierBilling.php, data/webhook_logs_class.php]
 */
/**
 * What a payment provider says about a subscription, by webhook or by the
 * nightly check, in this process.
 *
 *  - **A plan that ends ends its tier**, whichever of them says so first, and
 *    the member is told once (B217).
 *  - **A failed charge that is paid is announced once** as
 *    subscription.payment_recovered, whoever writes it first (B291).
 *  - **PayPal keeps a subscription active while its payments fail**: here it is
 *    past_due until its count of failures is back to 0 (B305).
 *  - **A suspended subscription resumed at PayPal runs again here**, also when
 *    the event that says so is lost (B326).
 *  - **An event whose handling failed comes again** (B227): it is not counted
 *    as seen, its second try acts, and one a newer event has overtaken does not.
 *  - **A late event undoes nothing newer** (B442), by PayPal's own time for it,
 *    and nothing brings back a subscription that is over.
 *  - **PayPal that cannot be asked says nothing** (B427): no answer, a refusal or
 *    a body with no status stores nothing, and the next run asks again. A line
 *    left with an empty state is asked about until PayPal says what it is.
 *
 * PayPal and Stripe are fixed details; nothing is asked of either. Every row is
 * made inside one transaction and rolled back. The Stripe endpoint's own order
 * of events is stripe_webhook_order.
 *
 * Run: php plugins/store/tests/provider_events_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/store/includes/subscriptions/PaypalSubscriptionReconciler.php'));

/** Hears every signal, in place of the site's subscribers. */
class PeSignals {
	public static $heard = array();
	public static function handle($signal, $payload) { self::$heard[] = array($signal, (int)($payload['order_item_id'] ?? 0)); }
	public static function count(string $signal, OrderItem $line): int {
		return count(array_filter(self::$heard, function ($h) use ($signal, $line) { return $h === array($signal, (int)$line->key); }));
	}
}

/** PayPal, answering what the test says about each subscription; any other is not found. */
class PePaypal {
	public $details = array();
	public function subDetails($id) { return $this->details[$id] ?? array('name' => 'RESOURCE_NOT_FOUND'); }
}
/** The real client, with PayPal's HTTP answer given by the test. */
class PeHttpPaypal extends PaypalHelper {
	public $answer = array(0, '', '');
	public $asked = array();
	public function __construct() {}
	protected function get(string $path): array { $this->asked[] = $path; return $this->answer; }
}
class PeReconciler extends PaypalSubscriptionReconciler {
	public static $paypal;
	protected function paypal_helper() { return self::$paypal; }
}

$cache = new ReflectionProperty('SignalBus', 'subscribers_cache');
$cache->setValue(null, array('pe' => array('class' => 'PeSignals', 'method' => 'handle', 'signals' => array('*'))));
$sent = array();
EmailSender::$capture = function ($template, $to) use (&$sent) { $sent[] = $template; return true; };
harness_defer(function () use ($cache) { $cache->setValue(null, null); EmailSender::$capture = null; });
harness_set_setting_mem('subscription_notification_emails', '');
harness_set_setting_mem('store_subscription_ended_emails', '1');
SystemBase::$allow_get_mutation = true; // as the webhook endpoints and the nightly task run
PeReconciler::$paypal = new PePaypal();

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$run = substr(bin2hex(random_bytes(4)), 0, 8);

$make_tier = function (int $level, string $name) use ($run) {
	$tier = new SubscriptionTier(NULL);
	$tier->set('sbt_tier_level', $level);
	$tier->set('sbt_name', 'pe_' . $name . '_' . $run);
	$tier->set('sbt_display_name', 'PE ' . $name);
	$tier->set('sbt_is_active', true);
	$tier->save();
	$tier->load();
	return $tier;
};
$tier = $make_tier(9350, 'Plan');
$product = new Product(NULL);
$product->set('pro_name', 'PE plan ' . $run);
$product->set('pro_link', 'pe-plan-' . $run);
$product->set('pro_sbt_subscription_tier_id', (int)$tier->key);
$product->save();

/** A member on the plan, their line billed at PayPal unless $fields say otherwise. */
$member = function (string $name, array $fields = array()) use ($run, $tier, $product) {
	$user = make_user_row('pe-' . $name . '-' . $run);
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $user->key);
	$order->set('ord_status', Order::STATUS_PAID);
	$order->set('ord_total_cost', 9);
	$order->save();
	$line = new OrderItem(NULL);
	foreach ($fields + array('odi_ord_order_id' => $order->key, 'odi_usr_user_id' => $user->key, 'odi_pro_product_id' => $product->key,
		'odi_price' => 9, 'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => true, 'odi_subscription_status' => 'active',
		'odi_payment_source' => 'paypal', 'odi_paypal_subscription_id' => 'I-PE' . strtoupper($name . $run),
		'odi_subscription_period_end' => gmdate('Y-m-d H:i:s', time() + 20 * 86400)) as $k => $v) {
		$line->set($k, $v);
	}
	$line->save();
	$tier->addUser((int)$user->key, 'purchase', 'order', (int)$order->key);
	return array($user, $line, (string)$line->get('odi_paypal_subscription_id'));
};
$has_tier = function ($user) use ($tier) {
	$t = SubscriptionTier::GetUserTier((int)$user->key);
	return $t !== null && (int)$t->key === (int)$tier->key;
};
$state = function (OrderItem $line) { return (string)(new OrderItem((int)$line->key, TRUE))->get('odi_subscription_status'); };
/** PayPal's event, handled now; made $ago seconds before when that is given. */
$event = function (string $type, string $sub, string $id, array $resource = array(), ?int $ago = null) use ($run) {
	return PaypalWebhook::handle(array('id' => 'WH-PE-' . $run . '-' . $id, 'event_type' => 'BILLING.SUBSCRIPTION.' . $type,
		'resource' => $resource + array('id' => $sub)) + ($ago === null ? array() : array('create_time' => gmdate('Y-m-d\TH:i:s.000\Z', time() - $ago))));
};
$says = function (string $status, int $failed, int $next = 0) {
	return array('status' => $status, 'billing_info' => array('failed_payments_count' => $failed,
		'next_billing_time' => gmdate('Y-m-d\TH:i:s\Z', $next ?: time() + 20 * 86400)));
};
$nightly = function () { return (new PeReconciler())->run(array()); };

// ---------------------------------------------------------------------------
section('A cancel or an end at PayPal ends the tier, and is told once');

list($user, $line, $sub) = $member('CAN');
check($event('CANCELLED', $sub, 'can') === 200 && !$has_tier($user) && $line->load() !== false && $line->subscription_has_ended(),
	'a cancel at PayPal ends the line and its tier');
check($sent === array('subscription_expired'), 'the member is told once that their plan ended', json_encode($sent));
check(PeSignals::count('subscription.cancelled', $line) === 1, 'and the cancel is announced once');
$event('EXPIRED', $sub, 'can-exp');
check(count($sent) === 1, 'an expiry after it says nothing more', json_encode($sent));

list($user, $line, $sub) = $member('HERE');
$sent = array();
$line->set('odi_subscription_status', 'canceled');
$line->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s'));
$line->save();
TierBilling::settleTier((int)$user->key, $line, 'subscription_cancelled', (int)$user->key);
check(!$has_tier($user) && !$sent, 'a cancel made on this site settles the tier; its page writes the email');
check($event('CANCELLED', $sub, 'here') === 200 && !$sent, 'and PayPal\'s word of it sends no second one', json_encode($sent));

// ---------------------------------------------------------------------------
section('The nightly check finds a plan over that no webhook reported');

list($user, $line, $sub) = $member('LOST');
$sent = array();
PeReconciler::$paypal->details[$sub] = $says('CANCELLED', 0);
$nightly();
check($state($line) === 'canceled' && !$has_tier($user), 'a subscription PayPal says is cancelled ends its tier');
check($sent === array('subscription_expired'), 'and the member is told', json_encode($sent));
$nightly();
check(count($sent) === 1, 'the next night says nothing more');

$stripe = (new ReflectionClass('StripeHelper'))->newInstanceWithoutConstructor();
$as_stripe = array('odi_payment_source' => 'stripe', 'odi_paypal_subscription_id' => null);
$subscription = function (string $status, ?int $ended = null) {
	return \Stripe\Subscription::constructFrom(array('id' => 'sub_pe', 'object' => 'subscription', 'status' => $status,
		'current_period_end' => time() + 20 * 86400, 'cancel_at_period_end' => false,
		'canceled_at' => $ended, 'ended_at' => $ended, 'cancel_at' => null));
};
list($user, $line) = $member('SLOST', $as_stripe + array('odi_stripe_subscription_id' => 'sub_pe_lost_' . $run));
$sent = array();
$stripe->apply_subscription_to_order_item($line, $subscription('canceled', time() - 60));
check($state($line) === 'canceled' && !$has_tier($user) && $sent === array('subscription_expired'), 'a check of Stripe does the same',
	json_encode(array($state($line), $has_tier($user), $sent)));

$wanted = function () use ($run) {
	$load = new ReflectionMethod('StripeSubscriptionReconciler', 'load_wanted_items');
	$mine = array();
	foreach ($load->invoke(new StripeSubscriptionReconciler()) as $id => $lines) {
		if (strpos((string)$id, 'sub_pe_set_') === 0 && strpos((string)$id, $run) !== false) {
			$mine[substr((string)$id, 11, -strlen($run) - 1)] = array_map(function ($l) { return (int)$l->key; }, is_array($lines) ? $lines : array($lines));
		}
	}
	ksort($mine);
	return $mine;
};
$ago = gmdate('Y-m-d H:i:s', time() - 3 * 86400);
$on = function (string $id, array $fields = array()) use ($as_stripe, $run) {
	return $as_stripe + $fields + array('odi_stripe_subscription_id' => 'sub_pe_set_' . $id . '_' . $run);
};
list(, $one) = $member('TWO1', $on('two'));
list(, $other) = $member('TWO2', $on('two'));
list(, $lapsed) = $member('LAPSED', $on('lapsed', array('odi_subscription_cancelled_time' => $ago)));
$member('OVER', $on('over', array('odi_subscription_cancelled_time' => $ago, 'odi_subscription_status' => 'canceled')));
$member('OLD', $on('old', array('odi_subscription_cancelled_time' => gmdate('Y-m-d H:i:s', time() - 60 * 86400))));
$set = $wanted() + array('two' => array());
sort($set['two']);
check($set['two'] === array((int)$one->key, (int)$other->key), 'the check of Stripe looks at every line a subscription pays for', json_encode($set));
check(($set['lapsed'] ?? null) === array((int)$lapsed->key), 'and at one whose cancel date passed with nothing recording the end', json_encode($set));
check(!isset($set['over']) && !isset($set['old']), 'and not at one already recorded as ended, or long over', json_encode($set));

// ---------------------------------------------------------------------------
section('A failed charge that is paid is announced once, by whoever writes it first');

list($user, $line) = $member('PAID', $as_stripe + array('odi_stripe_subscription_id' => 'sub_pe_paid_' . $run, 'odi_subscription_status' => 'past_due'));
$stripe->apply_subscription_to_order_item($line, $subscription('past_due'));
check($state($line) === 'past_due' && PeSignals::count('subscription.payment_recovered', $line) === 0, 'a check that finds it still failing announces nothing');
$stripe->apply_subscription_to_order_item($line, $subscription('active'));
check($state($line) === 'active' && PeSignals::count('subscription.payment_recovered', $line) === 1, 'the check that first finds it paid announces it',
	json_encode(PeSignals::$heard));
$stripe->apply_subscription_to_order_item($line, $subscription('active'));
check(PeSignals::count('subscription.payment_recovered', $line) === 1, 'and the next one does not');
check($has_tier($user), 'the tier was never touched');

// ---------------------------------------------------------------------------
section('PayPal says active while its payments fail');

list($user, $line, $sub) = $member('FAIL');
check($event('PAYMENT.FAILED', $sub, 'fail') === 200 && $state($line) === 'past_due', 'a failed payment marks the line past_due');
PeReconciler::$paypal->details[$sub] = $says('ACTIVE', 1);
$nightly();
check($state($line) === 'past_due', 'the nightly check leaves it past_due while PayPal counts a failure', $state($line));
check(PeSignals::count('subscription.payment_recovered', $line) === 0, 'and announces no recovery');
$next = time() + 5 * 86400;
PeReconciler::$paypal->details[$sub] = $says('ACTIVE', 2, $next);
$nightly();
check($state($line) === 'past_due' && strtotime((new OrderItem((int)$line->key, TRUE))->get('odi_subscription_period_end') . ' UTC') === $next,
	'it still keeps the next payment date as PayPal has it');
foreach (array('ACTIVATED' => array(), 'RENEWED' => $says('ACTIVE', 2)) as $type => $resource) {
	$event($type, $sub, 'late-' . $type, $resource);
	check($state($line) === 'past_due' && PeSignals::count('subscription.payment_recovered', $line) === 0,
		"$type that is no payment leaves it unpaid", $state($line));
}
PeReconciler::$paypal->details[$sub] = $says('ACTIVE', 0);
$nightly();
$nightly();
check($state($line) === 'active', 'once PayPal counts none, it is active', $state($line));
check(PeSignals::count('subscription.payment_recovered', $line) === 1, 'with exactly one recovery', json_encode(PeSignals::$heard));

list($user, $line, $sub) = $member('QUIET');
PeReconciler::$paypal->details[$sub] = $says('ACTIVE', 1);
$nightly();
check($state($line) === 'past_due', 'a failure no webhook reported is found by the nightly check');

list($user, $line, $sub) = $member('PAUSED');
$event('SUSPENDED', $sub, 'paused');
PeReconciler::$paypal->details[$sub] = $says('SUSPENDED', 3);
$nightly();
check($state($line) === 'suspended' && PeSignals::count('subscription.payment_recovered', $line) === 0, 'a suspended subscription stays so while PayPal says it is', $state($line));
PeReconciler::$paypal->details[$sub] = $says('ACTIVE', 0);
$nightly();
$nightly();
check($state($line) === 'active' && PeSignals::count('subscription.payment_recovered', $line) === 1,
	'one resumed at PayPal with no event received is active after the nightly check, announced once', $state($line));

foreach (array(
	array(array('status' => 'ACTIVE'), 'active'), array($says('ACTIVE', 0), 'active'), array($says('ACTIVE', 1), 'past_due'),
	array($says('APPROVED', 0), 'active'), array($says('SUSPENDED', 3), 'suspended'), array($says('CANCELLED', 1), 'canceled'), array($says('EXPIRED', 0), 'expired'),
) as list($details, $want)) {
	check(PaypalHelper::line_state($details) === $want, "PayPal's {$details['status']} with " . ($details['billing_info']['failed_payments_count'] ?? 'no count') . " failed is $want");
}

// ---------------------------------------------------------------------------
section('PayPal could not be asked');

$http = new PeHttpPaypal();
$asked_of = function () use ($http) {
	try { return $http->subDetails('I-PEASK'); } catch (PaypalHelperException $e) { return $e->getMessage(); }
};
foreach (array(
	'no answer' => array(0, '', 'Operation timed out'), 'refused credentials' => array(401, '{"error":"invalid_token"}', ''),
	'a rate limit' => array(429, '{"name":"RATE_LIMIT_REACHED","message":"Too many requests"}', ''), 'an error of PayPal\'s' => array(500, '{"name":"INTERNAL_SERVICE_ERROR"}', ''),
	'a page in place of an answer' => array(200, '<html></html>', ''), 'a body with no status' => array(200, '{"id":"I-PEASK"}', ''),
	'a 404 that is not about the subscription' => array(404, '<html></html>', ''),
) as $what => $answer) {
	$http->answer = $answer;
	$said = $asked_of();
	check(is_string($said) && strpos($said, 'I-PEASK') !== false, "$what is a failure, not an answer", json_encode($said));
}
$http->answer = array(404, '{"name":"RESOURCE_NOT_FOUND","message":"The specified resource does not exist."}', '');
check(($asked_of()['name'] ?? null) === 'RESOURCE_NOT_FOUND', 'a subscription PayPal does not know is said to be that', json_encode($asked_of()));
$http->answer = array(200, json_encode($says('ACTIVE', 0)), '');
check(($asked_of()['status'] ?? null) === 'ACTIVE' && end($http->asked) === '/v1/billing/subscriptions/I-PEASK', 'and one it knows is answered with its details');
$why = null;
try { PaypalHelper::line_state(array('name' => 'INTERNAL_SERVICE_ERROR')); } catch (PaypalHelperException $e) { $why = $e->getMessage(); }
check($why !== null, 'a body without a status is never a state', (string)$why);

list($user, $line, $sub) = $member('DOWN');
PeReconciler::$paypal->details[$sub] = array('name' => 'INTERNAL_SERVICE_ERROR', 'message' => 'An internal server error has occurred.');
$night = $nightly();
check($state($line) === 'active' && $has_tier($user) && $night['status'] === 'error', 'a bad night at PayPal stores nothing and is reported', $state($line) . ' ' . json_encode($night));
$answers = PeReconciler::$paypal;
$http->answer = array(503, '', '');
PeReconciler::$paypal = $http;
$night = $nightly();
check($state($line) === 'active' && $night['status'] === 'error', 'so does one with nothing but errors', $state($line) . ' ' . json_encode($night));
PeReconciler::$paypal = $answers;
PeReconciler::$paypal->details[$sub] = $says('CANCELLED', 0);
$nightly();
check($state($line) === 'canceled' && !$has_tier($user), 'and the next night that PayPal answers is heard', $state($line));

list($user, $line, $sub) = $member('EMPTY', array('odi_subscription_status' => ''));
$db->prepare("UPDATE odi_order_items SET odi_subscription_status = '' WHERE odi_order_item_id = ?")->execute(array((int)$line->key));
PeReconciler::$paypal->details[$sub] = $says('ACTIVE', 0);
$nightly();
check($state($line) === 'active', 'a line whose stored state was emptied is asked about again, and has its state back', $state($line));

$source = file_get_contents(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));
$unbounded = array();
foreach (array_slice(explode('curl_init(', $source), 1) as $i => $call) {
	if (!preg_match('/CURLOPT_TIMEOUT(?: =>|,) (self::TIMEOUT_SECONDS|[1-9][0-9]*)/', substr($call, 0, (int)strpos($call, 'curl_exec(')))) { $unbounded[] = $i + 1; }
}
check(!$unbounded && PaypalHelper::TIMEOUT_SECONDS === 15, 'no call to PayPal waits without end', json_encode($unbounded));

// ---------------------------------------------------------------------------
section('An event that comes late undoes nothing newer');

list($user, $line, $sub) = $member('LATE');
$event('RENEWED', $sub, 'late-new', $says('ACTIVE', 0), 60);
$event('PAYMENT.FAILED', $sub, 'late-old', array(), 3600);
check($state($line) === 'active' && PeSignals::count('subscription.payment_failed', $line) === 0, 'a failed payment heard of after the renewal that followed it is old news', $state($line));
$event('PAYMENT.FAILED', $sub, 'late-next', array(), 0);
check($state($line) === 'past_due' && PeSignals::count('subscription.payment_failed', $line) === 1, 'one made after it is not', $state($line));

list($user, $line, $sub) = $member('OVER');
$event('CANCELLED', $sub, 'over', array(), 60);
foreach (array('ACTIVATED' => 3600, 'RENEWED' => 60, 'RE-ACTIVATED' => 0, 'SUSPENDED' => 0, 'PAYMENT.FAILED' => null) as $type => $ago) {
	$event($type, $sub, 'over-' . $type, $says('ACTIVE', 0), $ago);
	check($state($line) === 'cancelled' && !$has_tier($user), "$type does not bring back a subscription that is over", $state($line));
}
check(PeSignals::count('subscription.payment_failed', $line) === 0 && PeSignals::count('subscription.cancelled', $line) === 1, 'nor announce anything about it');

// ---------------------------------------------------------------------------
section('An event whose handling failed comes again');

list($user, $line, $sub) = $member('AGAIN', array('odi_subscription_status' => 'past_due'));
$bad = array('billing_info' => array('next_billing_time' => array('not a time')));
$logged = function (string $id) use ($run) {
	$rows = array();
	foreach (new MultiWebhookLog(array('wbh_event_id' => 'WH-PE-' . $run . '-' . $id)) as $row) { $rows[] = (bool)$row->get('wbh_processed'); }
	return $rows;
};
check($event('RENEWED', $sub, 'again', $bad) === 500 && $logged('again') === array(false), 'a failed event is answered 500 and logged as not handled', json_encode($logged('again')));
check($state($line) === 'past_due' && PeSignals::count('subscription.payment_recovered', $line) === 0, 'with nothing written or announced');
check($event('RENEWED', $sub, 'again', $says('ACTIVE', 0)) === 200 && $state($line) === 'active', 'its second try is handled', $state($line));
check($logged('again') === array(true), 'on the row the first try left', json_encode($logged('again')));
$line->load();
$line->set('odi_subscription_status', 'past_due');
$line->save();
check($event('RENEWED', $sub, 'again', $says('ACTIVE', 0)) === 200 && $state($line) === 'past_due', 'a third is a duplicate, and does nothing', $state($line));

$event('RENEWED', $sub, 'stale', $bad);
$event('CANCELLED', $sub, 'newer');
check($event('RENEWED', $sub, 'stale', $says('ACTIVE', 0)) === 200 && $state($line) === 'cancelled' && !$has_tier($user),
	'one sent again after a cancel was handled does not bring the subscription back', $state($line));

$_SESSION = array();
$db->rollBack();
harness_finish();
