<?php
/** @joinery-test
 * name: provider_events
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/store/ajax/paypal_subscription_webhook.php, plugins/store/includes/PaypalWebhook.php, plugins/store/includes/PaypalHelper.php, plugins/store/includes/subscriptions/*.php, plugins/store/includes/TierBilling.php, data/webhook_logs_class.php]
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
 *  - **A subscription PayPal suspends ends as a cancelled one does**, told of or
 *    found by the nightly check, and gets its plan back when PayPal says it runs
 *    again, also when the event that says so is lost (B326).
 *  - **An app store plan whose last notice was lost ends** when Apple or Google,
 *    asked at night about those past the day they were paid to, says so; no
 *    answer ends nothing.
 *  - **An event whose handling failed comes again** (B227): it is not counted
 *    as seen, its second try acts, and one a newer event has overtaken does not.
 *  - **A late event undoes nothing newer** (B442), by PayPal's own time for it,
 *    and nothing brings back a subscription that is over.
 *  - **PayPal that cannot be asked says nothing** (B427): no answer, a refusal or
 *    a body with no status stores nothing, and the next run asks again. A line
 *    left with an empty state is asked about until PayPal says what it is.
 *  - **Money that goes back at PayPal takes back what it bought** (B524), once
 *    all of it has: a refund or a reversal of an order's payment, by the total
 *    PayPal gives, and one of a subscription's, by its own amount. The events
 *    have the shape of PayPal's own samples (its sandbox's simulate-event), where
 *    a subscription's payment reversed names only the refund. What a person
 *    gave back since stays, and a payment of nothing here is left alone.
 *  - **A request PayPal did not sign says nothing in the error log**, and a
 *    body over 1 MB is refused unread.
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
require_once(PathHelper::getIncludePath('plugins/store/tasks/ReconcileSubscriptions.php'));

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
/** The real client, asked about payments: path => what PayPal says of it. Any other it does not know; null is no answer. */
class PePayments extends PaypalHelper {
	public $says = array();
	public $asked = array();
	public function __construct() {}
	protected function get(string $path): array {
		$this->asked[] = $path;
		if (!array_key_exists($path, $this->says)) { return array(404, '{"name":"RESOURCE_NOT_FOUND"}', ''); }
		return $this->says[$path] === null ? array(0, '', 'Operation timed out') : array(200, json_encode($this->says[$path]), '');
	}
}
class PeWebhook extends PaypalWebhook {
	public static $paypal;
	protected static function paypal_helper() { return self::$paypal; }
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
check($has_tier($user), 'and its member has the plan back');

// ---------------------------------------------------------------------------
section('PayPal suspends a subscription after failed payments, and takes it up again');

/** The line as stored: [state, whether it is over, whether an end is on record]. */
$stands = function (OrderItem $line): array {
	$l = new OrderItem((int)$line->key, TRUE);
	return array((string)$l->get('odi_subscription_status'), $l->subscription_has_ended(), $l->get('odi_subscription_cancelled_time') !== null);
};
$over = array('suspended', true, true);
$runs = array('active', false, false);
foreach (array('by its event' => 'event', 'found by the nightly check' => 'check') as $how => $by) {
	list($user, $line, $sub) = $member('SUS' . $by);
	$event('PAYMENT.FAILED', $sub, 'sus-fail-' . $by, array(), 60);
	check($has_tier($user), "$how: a failed payment alone leaves the plan");
	$sent = array();
	PeReconciler::$paypal->details[$sub] = $says('SUSPENDED', 3);
	$by === 'event' ? $event('SUSPENDED', $sub, 'sus-' . $by, array(), 50) : $nightly();
	check($stands($line) === $over && !$has_tier($user), "$how: a suspension ends the line and its plan", json_encode($stands($line)));
	check($sent === array('subscription_expired') && PeSignals::count('subscription.cancelled', $line) === 1, "$how: the member is told, and it is announced, once",
		json_encode($sent));
	$event('PAYMENT.FAILED', $sub, 'sus-late-' . $by, array(), 0);
	$event('SUSPENDED', $sub, 'sus-again-' . $by, array(), 0);
	$nightly();
	check($stands($line) === $over && !$has_tier($user) && count($sent) === 1 && PeSignals::count('subscription.cancelled', $line) === 1
		&& PeSignals::count('subscription.payment_failed', $line) === 1, "$how: the failed payment heard of after it, and hearing it again, change and say nothing",
		json_encode(array($stands($line), $sent)));
	PeReconciler::$paypal->details[$sub] = $says('ACTIVE', 0);
	$by === 'event' ? $event('ACTIVATED', $sub, 'sus-back-' . $by, $says('ACTIVE', 0), 0) : $nightly();
	check($stands($line) === $runs && $has_tier($user) && PeSignals::count('subscription.payment_recovered', $line) === 1,
		"$how: once PayPal says it is active the line runs and the member has the plan again", json_encode(array($stands($line), $has_tier($user))));
}
$event('CANCELLED', $sub, 'sus-over');
check($stands($line)[0] === 'cancelled' && !$has_tier($user) && PeSignals::count('subscription.cancelled', $line) === 2, 'one that ran again and is cancelled is announced again');

list($user, $line, $sub) = $member('SUSGONE');
$event('SUSPENDED', $sub, 'susgone', array(), 60);
$event('CANCELLED', $sub, 'susgone-can', array(), 30);
check($stands($line) === array('cancelled', true, true) && PeSignals::count('subscription.cancelled', $line) === 1, 'one cancelled while suspended is recorded so, and not announced twice',
	json_encode($stands($line)));
$event('ACTIVATED', $sub, 'susgone-act', $says('ACTIVE', 0), 0);
check($stands($line)[0] === 'cancelled' && !$has_tier($user), 'and nothing brings it back');

list($user, $line, $sub) = $member('SUSOWES');
$event('SUSPENDED', $sub, 'susowes');
$event('RE-ACTIVATED', $sub, 'susowes-back', $says('ACTIVE', 2));
check($stands($line) === array('past_due', false, false) && $has_tier($user) && PeSignals::count('subscription.payment_recovered', $line) === 0,
	'one PayPal runs again while a payment is still owed has its plan, as any with a failed payment', json_encode($stands($line)));

// Recorded by an earlier release: suspended, with no end and the plan still held.
list($user, $line, $sub) = $member('SUSOLD', array('odi_subscription_status' => 'suspended'));
$sent = array();
PeReconciler::$paypal->details[$sub] = $says('SUSPENDED', 3);
$nightly();
$nightly();
check($stands($line) === $over && !$has_tier($user) && $sent === array('subscription_expired'), 'a suspension stored with no end is ended by the nightly check, once',
	json_encode(array($stands($line), $sent)));

list($user, $line, $sub) = $member('SUSHIGH');
$event('SUSPENDED', $sub, 'sushigh');
$higher = $make_tier(9370, 'Higher');
$higher->addUser((int)$user->key, 'manual', 'admin');
$event('ACTIVATED', $sub, 'sushigh-back', $says('ACTIVE', 0));
$now = SubscriptionTier::GetUserTier((int)$user->key);
check($stands($line) === $runs && $now && (int)$now->key === (int)$higher->key, 'a member who holds a higher plan by then keeps it');

$paypal_line = new class((int)$line->key, TRUE) extends OrderItem {
	protected function paypal_helper() {
		return new class { public function cancel_subscription($id) { $GLOBALS['pe_cancelled'][] = $id; return true; } };
	}
};
$event('SUSPENDED', $sub, 'sushigh-2');
$paypal_line->load();
$paypal_line->cancel_subscription_by_system('immediate');
check(($GLOBALS['pe_cancelled'] ?? array()) === array($sub) && $stands($line) === array('canceled', true, true), 'a suspended one can still be cancelled at PayPal, for good',
	json_encode(array($GLOBALS['pe_cancelled'] ?? null, $stands($line))));

// ---------------------------------------------------------------------------
section('An app store plan whose last notice was lost');

foreach (array('store_app_store_issuer_id', 'store_app_store_key_id', 'store_app_store_private_key', 'store_play_service_account_json') as $name) {
	harness_set_setting_mem($name, 'stand-in');   // what the stores answer is given below; no key is used
}
harness_set_setting_mem('store_play_package_names', 'com.test.pe');
foreach (array('cached_access_token' => 'pe', 'cached_access_token_expires' => time() + 3600) as $name => $value) {
	(new ReflectionProperty('GooglePlayHelper', $name))->setValue(null, $value);
}
harness_defer(function () {
	AppStoreHelper::$api_response_override = null;
	GooglePlayHelper::$http_override = null;
	(new ReflectionProperty('GooglePlayHelper', 'cached_access_token'))->setValue(null, null);
});
$apple_says = array();    // transaction => Apple's status number; another has no answer
$google_says = array();   // purchase token => [HTTP status, body]; another has no answer
$google_asked = array();
$apple = function () use (&$apple_says) {
	$rows = array();
	foreach ($apple_says as $id => $status) { $rows[] = array('originalTransactionId' => (string)$id, 'status' => $status); }
	AppStoreHelper::$api_response_override = array('data' => array(array('lastTransactions' => $rows)));
};
GooglePlayHelper::$http_override = function ($method, $url) use (&$google_says, &$google_asked) {
	$token = rawurldecode(basename($url));
	$google_asked[] = $token;
	return $google_says[$token] ?? array(503, '');
};
$bought_in = function (string $name, string $source, ?int $paid_to, array $fields = array()) use ($member, $run) {
	return $member($name, $fields + array('odi_payment_source' => $source, 'odi_paypal_subscription_id' => null,
		$source === 'app_store' ? 'odi_app_store_original_transaction_id' : 'odi_play_purchase_token' => 'pe-' . $name . '-' . $run,
		'odi_subscription_period_end' => $paid_to === null ? null : gmdate('Y-m-d H:i:s', $paid_to)));
};
$app_stores = (new ReflectionMethod('ReconcileSubscriptions', 'providers'))->invoke(new ReconcileSubscriptions())['App stores'] ?? null;
check($app_stores !== null, 'the nightly task has the app stores among its providers');
$night = function () use ($app_stores): array {
	if ($app_stores === null) { return array('status' => 'no such check'); }
	require_once(PathHelper::getIncludePath($app_stores[0]));
	return (new $app_stores[1]())->run(array());
};
$past = time() - 3600;
list($a_user, $a_line) = $bought_in('AOVER', 'app_store', $past);
list($g_user, $g_line) = $bought_in('GOVER', 'play_store', $past);
list($r_user, $r_line) = $bought_in('GRENEW', 'play_store', $past);
list($m_user, $m_line) = $bought_in('AMUTE', 'app_store', $past);
list($d_user, $d_line) = $bought_in('GDOWN', 'play_store', $past);
list($l_user, $l_line) = $bought_in('GLATER', 'play_store', time() + 86400);
$later = time() + 20 * 86400;
$google_says['pe-GRENEW-' . $run] = array(200, json_encode(array('subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
	'lineItems' => array(array('expiryTime' => gmdate('Y-m-d\TH:i:s\Z', $later))))));
$google_says['pe-GLATER-' . $run] = array(200, '{"subscriptionState":"SUBSCRIPTION_STATE_EXPIRED"}');
$apple();
$sent = array();
$result = $night();
check($state($a_line) === 'active' && $has_tier($a_user) && $state($g_line) === 'active' && $has_tier($g_user) && !$sent,
	'a night Apple and Google give no answer ends nothing', json_encode(array($state($a_line), $state($g_line), $sent)));
check($result['status'] === 'error', 'and the task says it could not ask', json_encode($result));

$apple_says['pe-AOVER-' . $run] = 2;
$apple_says['pe-AMUTE-' . $run] = 99;
$google_says['pe-GOVER-' . $run] = array(200, '{"subscriptionState":"SUBSCRIPTION_STATE_EXPIRED"}');
$apple();
$google_asked = array();
$result = $night();
check($state($a_line) === 'expired' && !$has_tier($a_user), 'a plan Apple says is over ends, and its tier with it', $state($a_line) . ' ' . json_encode($result));
check($state($g_line) === 'expired' && !$has_tier($g_user), 'so does one of Google\'s', $state($g_line));
check(PeSignals::count('subscription.cancelled', $a_line) === 1 && PeSignals::count('subscription.cancelled', $g_line) === 1 && $sent === array('subscription_expired', 'subscription_expired'),
	'each announced once, and told to its member', json_encode($sent));
$renewed = new OrderItem((int)$r_line->key, TRUE);
check($renewed->get('odi_subscription_status') === 'active' && $has_tier($r_user) && strtotime($renewed->get('odi_subscription_period_end') . ' UTC') === $later,
	'one that was renewed runs on, to the day Google gives', (string)$renewed->get('odi_subscription_period_end'));
check($state($m_line) === 'active' && $has_tier($m_user) && $state($d_line) === 'active' && $has_tier($d_user), 'an answer that names no state, or none at all, leaves the plan');
check($state($l_line) === 'active' && $has_tier($l_user) && !in_array('pe-GLATER-' . $run, $google_asked, true) && in_array('pe-GOVER-' . $run, $google_asked, true),
	'one paid to a later day is not asked about', json_encode($google_asked));
$google_asked = array();
$night();
check(!in_array('pe-GOVER-' . $run, $google_asked, true) && !in_array('pe-GRENEW-' . $run, $google_asked, true) && in_array('pe-GDOWN-' . $run, $google_asked, true),
	'the next night asks again only about the one left without an answer', json_encode($google_asked));
harness_set_setting_mem('store_play_service_account_json', '');
$google_asked = array();
$night();
check(!$google_asked && $state($d_line) === 'active' && $has_tier($d_user), 'a store with no API key here is not asked, and its plans run on');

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

// ---------------------------------------------------------------------------
section('Money gone back on an order paid at PayPal');

$pay = new PePayments();
PeWebhook::$paypal = $pay;
$once_tier = $make_tier(9360, 'Once');
$once_product = new Product(NULL);
foreach (array('pro_name' => 'PE once ' . $run, 'pro_link' => 'pe-once-' . $run, 'pro_sbt_subscription_tier_id' => (int)$once_tier->key) as $k => $v) { $once_product->set($k, $v); }
$once_product->save();
$owns = function (OrderItem $line): bool {
	foreach (new MultiOwnership(array('order_item_id' => (int)$line->key)) as $own) { if (!$own->get('own_revoked_time')) { return true; } }
	return false;
};
$grant = function (OrderItem $line) {
	$own = new Ownership(NULL);
	foreach (array('own_usr_user_id' => $line->get('odi_usr_user_id'), 'own_tag' => 'pe-own', 'own_odi_order_item_id' => $line->key,
		'own_ord_order_id' => $line->get('odi_ord_order_id')) as $k => $v) { $own->set($k, $v); }
	$own->save();
};
/** A plan bought once for 30.00, with a licence, on a PayPal order of its own: [user, order, line, its payment's id]. */
$bought = function (string $name) use ($run, $member, $once_tier, $once_product, $grant, $pay): array {
	list($user, $line) = $member($name, array('odi_pro_product_id' => $once_product->key, 'odi_price' => 30, 'odi_is_subscription' => false,
		'odi_subscription_status' => null, 'odi_paypal_subscription_id' => null, 'odi_subscription_period_end' => null));
	$once_tier->addUser((int)$user->key, 'purchase', 'order', (int)$line->get('odi_ord_order_id'));
	$grant($line);
	$order = new Order((int)$line->get('odi_ord_order_id'), TRUE);
	$order->set('ord_total_cost', 30);
	$order->set('ord_paypal_order_id', 'PEORDER' . $name . $run);
	$order->save();
	$capture = 'PECAP' . $name . $run;
	$pay->says['/v2/payments/captures/' . $capture] = array('id' => $capture, 'status' => 'REFUNDED',
		'supplementary_data' => array('related_ids' => array('order_id' => 'PEORDER' . $name . $run)));
	return array($user, $order, $line, $capture);
};
$holds = function ($user): string { $t = SubscriptionTier::GetUserTier((int)$user->key); return $t ? (string)$t->get('sbt_display_name') : 'none'; };
/** PayPal's event about $amount gone back on payment $capture, $total in all. */
$back = function (string $type, string $capture, string $id, string $amount, string $total, string $status = 'COMPLETED') use ($run): int {
	return PeWebhook::handle(array('id' => 'WH-PE-' . $run . '-' . $id, 'event_type' => 'PAYMENT.CAPTURE.' . $type, 'resource_type' => 'refund',
		'resource' => array('id' => 'PEREF' . $id, 'status' => $status, 'amount' => array('value' => $amount, 'currency_code' => 'USD'),
			'seller_payable_breakdown' => array('total_refunded_amount' => array('value' => $total, 'currency_code' => 'USD')),
			'links' => array(array('rel' => 'self', 'href' => 'https://api.paypal.com/v2/payments/refunds/PEREF' . $id),
				array('rel' => 'up', 'href' => 'https://api.paypal.com/v2/payments/captures/' . $capture)))));
};
$total_back = function (Order $order): float { return (float)(new Order((int)$order->key, TRUE))->get('ord_refund_amount'); };

list($user, $order, $line, $capture) = $bought('ONCE');
$sent = array();
check($back('REFUNDED', $capture, 'part', '10.00', '10.00') === 200 && $total_back($order) === 10.0 && $holds($user) === 'PE Once' && $owns($line),
	'a part is recorded on the order, and leaves what was bought', $total_back($order) . ' ' . $holds($user));
check($back('REFUNDED', $capture, 'rest', '20.00', '30.00') === 200 && $total_back($order) === 30.0 && $holds($user) === 'none' && !$owns($line)
	&& $sent === array('subscription_expired'), 'the rest takes the tier and the licence, and the member is told', json_encode(array($total_back($order), $holds($user), $owns($line), $sent)));
$line->load();
check((float)$line->get('odi_refund_amount') === 30.0 && $line->get('odi_refund_note') === 'Refunded at PayPal', 'and the line says so',
	$line->get('odi_refund_amount') . ' ' . $line->get('odi_refund_note'));
$grant($line);
check($back('REFUNDED', $capture, 'late', '10.00', '10.00') === 200 && $total_back($order) === 30.0 && $owns($line) && count($sent) === 1,
	'an event that comes late lowers nothing, and what a person gave back stays', json_encode(array($total_back($order), $owns($line))));

list($user, $order, $line, $capture) = $bought('REV');
$asked = count($pay->asked);
check($back('REFUNDED', $capture, 'failed', '30.00', '30.00', 'FAILED') === 200 && count($pay->asked) === $asked && $owns($line) && $total_back($order) === 0.0,
	'a refund that did not go through is none');
$pay->says['/v2/payments/captures/' . $capture] = null;
check($back('REVERSED', $capture, 'rev', '30.00', '30.00') === 500 && $owns($line) && $total_back($order) === 0.0, 'PayPal cannot be asked whose payment it was: nothing is done, and it comes again');
$pay->says['/v2/payments/captures/' . $capture] = array('id' => $capture, 'supplementary_data' => array('related_ids' => array('order_id' => 'PEORDERREV' . $run)));
check($back('REVERSED', $capture, 'rev', '30.00', '30.00') === 200 && !$owns($line) && $holds($user) === 'none' && (new OrderItem((int)$line->key, TRUE))->get('odi_refund_note') === 'Reversed at PayPal',
	'a payment PayPal reversed takes back what it bought', json_encode(array($owns($line), $holds($user))));

list($user, $order, $line) = $bought('OTHERS');
// PayPal's event that names no total: its own amount is added, once, however often it is sent.
list($sum_user, $sum_order, $sum_line, $sum_capture) = $bought('SUM');
$own_amount = function (string $id, string $amount) use ($run, $sum_capture): int {
	return PeWebhook::handle(array('id' => 'WH-PE-' . $run . '-' . $id, 'event_type' => 'PAYMENT.CAPTURE.REVERSED', 'resource' => array('id' => 'R' . $id,
		'amount' => array('value' => $amount, 'currency_code' => 'USD'), 'links' => array(array('rel' => 'up', 'href' => 'https://api.paypal.com/v2/payments/captures/' . $sum_capture)))));
};
check($own_amount('sum-part', '10.00') === 200 && $total_back($sum_order) === 10.0 && $owns($sum_line), 'an amount and no total is added to what is recorded', (string)$total_back($sum_order));
check($back('REFUNDED', $sum_capture, 'sum-late', '5.00', '5.00') === 200 && $total_back($sum_order) === 10.0, 'an event that comes late, naming less in all, lowers nothing', (string)$total_back($sum_order));
check($own_amount('sum-rest', '20.00') === 200 && $total_back($sum_order) === 30.0 && !$owns($sum_line), 'and one that makes it the whole price takes back what was bought', (string)$total_back($sum_order));

$pay->says['/v2/payments/captures/PENOTOURS'] = array('id' => 'PENOTOURS', 'supplementary_data' => array('related_ids' => array('order_id' => 'NOTOURS' . $run)));
check($back('REFUNDED', 'PENOTOURS', 'notours', '30.00', '30.00') === 200 && $back('REFUNDED', 'PEUNKNOWN', 'unknown', '30.00', '30.00') === 200 && $owns($line),
	'a payment of no order here, or that PayPal does not know, is left alone');
check(PeWebhook::handle(array('id' => 'WH-PE-' . $run . '-mute', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => array('id' => 'X', 'amount' => array('value' => '30.00')))) === 500,
	'an event that names no payment is logged as failed, not passed over');

// ---------------------------------------------------------------------------
section('Money gone back on a subscription\'s payment at PayPal');

/** PayPal's event about $amount gone back on a payment of a subscription; $fields name the payment. */
$sale_back = function (string $id, string $amount, array $fields, string $type = 'REFUNDED') use ($run): int {
	return PeWebhook::handle(array('id' => 'WH-PE-' . $run . '-' . $id, 'event_type' => 'PAYMENT.SALE.' . $type, 'resource_type' => $type === 'REFUNDED' ? 'refund' : 'sale',
		'resource' => $fields + array('id' => 'PESREF' . $id, 'state' => 'completed', 'amount' => array('total' => $amount, 'currency' => 'USD'))));
};
list($user, $line, $sub) = $member('SALE');
$grant($line);
$pay->says['/v1/payments/sale/PESALE' . $run] = array('id' => 'PESALE' . $run, 'state' => 'refunded', 'billing_agreement_id' => $sub);
$order = new Order((int)$line->get('odi_ord_order_id'), TRUE);
$got = $sale_back('sale1', '-4.00', array('sale_id' => 'PESALE' . $run));
check($got === 200 && $owns($line) && $total_back($order) === 4.0, 'a part is recorded, and leaves what was bought', $got . ' ' . $total_back($order));
$got = $sale_back('sale2', '-5.00', array('sale_id' => 'PESALE' . $run));
$line->load();
check($got === 200 && !$owns($line) && (float)$line->get('odi_refund_amount') === 9.0 && $total_back($order) === 9.0, 'the rest takes the licence',
	json_encode(array($got, $owns($line), $line->get('odi_refund_amount'), $total_back($order))));
check($state($line) === 'active' && $has_tier($user), 'and the tier stays while the subscription runs', $state($line));
check($sale_back('sale2', '-5.00', array('sale_id' => 'PESALE' . $run)) === 200 && $total_back($order) === 9.0, 'the same event again adds nothing', (string)$total_back($order));

list($user, $line, $sub) = $member('SALESUS');
$event('SUSPENDED', $sub, 'salesus');
$sent = array();
$got = $sale_back('salesusback', '-9.00', array('billing_agreement_id' => $sub));
$line->load();
check($got === 200 && (float)$line->get('odi_refund_amount') === 9.0 && $stands($line) === $over && $sent === array()
	&& PeSignals::count('subscription.cancelled', $line) === 1, 'one refunded at PayPal while it is suspended: the refund is recorded, it stays suspended, and nothing is said twice',
	json_encode(array($got, $line->get('odi_refund_amount'), $stands($line), $sent)));

list($user, $line, $sub) = $member('AGREED');
$grant($line);
$asked = count($pay->asked);
check($sale_back('agreed', '-9.00', array('billing_agreement_id' => $sub), 'REVERSED') === 200 && !$owns($line) && count($pay->asked) === $asked,
	'a reversal that names its subscription needs no asking', json_encode($owns($line)));
// PayPal's own sample of a reversed subscription payment names nothing but the refund.
list($user, $line, $sub) = $member('REFONLY');
$grant($line);
$only_refund = array('id' => 'PEREV' . $run, 'links' => array(array('rel' => 'self', 'href' => 'https://api.sandbox.paypal.com/v1/payments/refund/PEREV' . $run)));
$pay->says['/v1/payments/refund/PEREV' . $run] = null;
$pay->says['/v1/payments/sale/PESREV' . $run] = array('id' => 'PESREV' . $run, 'billing_agreement_id' => $sub);
check($sale_back('refonly', '-9.00', $only_refund, 'REVERSED') === 500 && $owns($line), 'a reversal that names only its refund, while PayPal does not answer, comes again');
$pay->says['/v1/payments/refund/PEREV' . $run] = array('id' => 'PEREV' . $run, 'sale_id' => 'PESREV' . $run);
$got = $sale_back('refonly', '-9.00', $only_refund, 'REVERSED');
$line->load();
check($got === 200 && !$owns($line) && (float)$line->get('odi_refund_amount') === 9.0, 'and then takes back what that payment bought',
	json_encode(array($got, $owns($line), $line->get('odi_refund_amount'))));
$strange = array('id' => 'PESTRANGE', 'links' => array(array('rel' => 'self', 'href' => 'https://api.sandbox.paypal.com/v1/payments/refund/PESTRANGE')));
check($sale_back('strange', '-9.00', $strange, 'REVERSED') === 200, 'a reversal of a refund PayPal does not know is left alone');
check($sale_back('nobody', '-9.00', array('billing_agreement_id' => 'I-NOBODY')) === 200, 'one of a subscription that is not here is left alone');

$_SESSION = array();
$db->rollBack();

section('A request to the PayPal address that PayPal did not sign');
// The address itself, in a PHP server of this suite's own with a log of its own.
$dir = harness_scratch_dir('paypal_hook');
$log = $dir . '/error.log';
file_put_contents($log, '');
file_put_contents($dir . '/router.php', '<?php
if ($_SERVER["REQUEST_URI"] === "/up") { echo "up"; return; }
$root = getenv("PE_ROOT");
chdir($root);
require_once($root . "/includes/PathHelper.php");
$gv = Globalvars::get_instance();
$held = new ReflectionProperty("Globalvars", "settings");
// No web hook id: PayPal is asked nothing, and every event is refused.
$held->setValue($gv, array("store_paypal_webhook_id" => "", "store_paypal_webhook_id_test" => "",
	"paypal_api_key" => "x", "paypal_api_secret" => "x", "paypal_api_key_test" => "x", "paypal_api_secret_test" => "x") + (array)$held->getValue($gv));
ini_set("error_log", __DIR__ . "/error.log");
ini_set("log_errors", "1");
require($root . "/plugins/store/ajax/paypal_subscription_webhook.php");
');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$null = array('file', '/dev/null', 'w');
$server = proc_open(array(PHP_BINARY, '-S', $address, $dir . '/router.php'), array(array('pipe', 'r'), $null, $null), $pipes, null,
	array('PE_ROOT' => rtrim(PathHelper::getIncludePath(''), '/')) + getenv());
harness_defer(function () use (&$server) { if (is_resource($server)) { proc_terminate($server); proc_close($server); } });
for ($i = 0, $up = false; $i < 100 && !$up; $i++) {
	$up = @file_get_contents('http://' . $address . '/up') === 'up';
	if (!$up) { usleep(50000); }
}
check($up, 'the server is up');
/** Send $body there; the status it answers. */
$send = function (string $body) use ($address): int {
	$ch = curl_init('http://' . $address . '/ajax/paypal_subscription_webhook');
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => $body,
		CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'Expect:')));
	curl_exec($ch);
	return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
};
$name = 'PE.UNSIGNED.' . $run;
$status = $send(json_encode(array('id' => 'WH-PE-unsigned', 'event_type' => $name)));
$logged = (string)file_get_contents($log);
check($status === 400 && strpos($logged, 'webhook ID not configured') !== false, 'is refused', $status . ' ' . substr($logged, 0, 300));
check(strpos($logged, $name) === false, 'and nothing it says is in the error log', substr($logged, 0, 300));
$long = json_encode(array('id' => 'WH-PE-long', 'event_type' => $name, 'summary' => str_repeat('a', 1048576)));
$before = filesize($log);
$status = $send($long);
clearstatcache();
check($status === 413 && filesize($log) === $before, 'one over 1 MB is refused unread', $status . ' ' . substr((string)file_get_contents($log), $before, 200));

harness_finish();
