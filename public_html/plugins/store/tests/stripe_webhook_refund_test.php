<?php
/** @joinery-test
 * name: stripe_webhook_refund
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * charge.refunded: a refund made anywhere, Stripe's dashboard included, lands
 * on its order at once instead of waiting for an admin to open the order page.
 *
 * The endpoint's handler runs here, with a stand-in for Stripe, which it asks
 * for the charge as it is now. How a signed event reaches the handler is
 * stripe_webhook_test's.
 *
 *   - found by the charge id, else by the payment intent;
 *   - ord_refund_amount is the charge's total refunded so far, so a second,
 *     larger refund raises it and a repeat changes nothing;
 *   - ord_refund_time is set once and kept;
 *   - the whole price back revokes what the order's line granted; a part does not.
 *
 * Run: php plugins/store/tests/stripe_webhook_refund_test.php
 *
 * @version 1.2 - the handler itself, since it asks Stripe for the charge; one Stripe cannot be asked about (B598)
 * @version 1.1 - the ownership the line granted (B523)
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$run_id = substr(md5(uniqid('swr', true)), 0, 8);

$source = file_get_contents(PathHelper::getIncludePath('plugins/store/ajax/stripe_webhook.php'));
$functions = strpos($source, "/**\n * Handle one verified event");
check($functions !== false, 'the Stripe endpoint\'s handler is where this suite reads it');
eval(substr($source, (int)$functions));

/** Stripe, answering for the charges it is given. */
class SwrStripe extends StripeHelper {
	public $test_mode = false;
	public $charges = array();   // id => [amount, amount_refunded] in cents; none: Stripe is out of reach
	public function __construct() {}
	public function get_charge($id) {
		if (!isset($this->charges[$id])) { throw new Exception('Stripe is out of reach'); }
		return (object)array('id' => $id, 'amount' => $this->charges[$id][0], 'amount_refunded' => $this->charges[$id][1], 'disputed' => false);
	}
}
$stripe = new SwrStripe();

/** Stripe's event about a charge refunded to $refunded of $amount cents by then; whether it was handled. */
function swr_event(string $id, string $charge, int $amount, int $refunded, ?string $intent = null, int $ago = 0): bool {
	global $stripe;
	@_stripe_webhook_handle(\Stripe\Event::constructFrom(array('id' => $id, 'object' => 'event', 'type' => 'charge.refunded', 'created' => time() - $ago, 'livemode' => true,
		'data' => array('object' => array('id' => $charge, 'object' => 'charge', 'amount' => $amount, 'amount_refunded' => $refunded, 'payment_intent' => $intent)))), $stripe);
	$logged = (new MultiWebhookLog(array('wbh_event_id' => $id), array('webhook_log_id' => 'DESC')))->first();
	return $logged && (bool)$logged->get('wbh_processed');
}

harness_defer(function () use ($run_id) {
	$q = DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM wbh_webhook_logs WHERE wbh_event_id LIKE ?');
	$q->execute(array('evt_swr_' . $run_id . '%'));
});

$by_charge = new Order(NULL);
$by_charge->set('ord_total_cost', 30.00);
$by_charge->set('ord_status', Order::STATUS_PAID);
$by_charge->set('ord_stripe_charge_id', 'ch_swr_' . $run_id);
$by_charge->save();
harness_register_row('ord_orders', 'ord_order_id', $by_charge->key);

$buyer = make_user('RefundWebhook');
$line = new OrderItem(NULL);
foreach (array('odi_ord_order_id' => $by_charge->key, 'odi_usr_user_id' => $buyer->key, 'odi_pro_product_id' => 999999003,
	'odi_price' => 30, 'odi_status' => OrderItem::STATUS_PAID,
	'odi_is_subscription' => false) as $k => $v) { $line->set($k, $v); }
$line->save();
harness_register_row('odi_order_items', 'odi_order_item_id', $line->key);
$own = new Ownership(NULL);
foreach (array('own_usr_user_id' => $buyer->key, 'own_tag' => 'swr-' . $run_id, 'own_odi_order_item_id' => $line->key,
	'own_ord_order_id' => $by_charge->key) as $k => $v) { $own->set($k, $v); }
$own->save();
harness_register_row('own_ownerships', 'own_ownership_id', $own->key);
$revoked = function () use ($own): bool { return (bool)(new Ownership((int)$own->key, TRUE))->get('own_revoked_time'); };

$by_intent = new Order(NULL);
$by_intent->set('ord_total_cost', 12.00);
$by_intent->set('ord_status', Order::STATUS_PAID);
$by_intent->set('ord_stripe_payment_intent_id', 'pi_swr_' . $run_id);
$by_intent->save();
harness_register_row('ord_orders', 'ord_order_id', $by_intent->key);

section('a refund lands on the order found by its charge');
check(!swr_event('evt_swr_' . $run_id . '_0', 'ch_swr_' . $run_id, 3000, 1000) && (float)(new Order($by_charge->key, TRUE))->get('ord_refund_amount') === 0.0,
	'while Stripe cannot be asked nothing is recorded, and the event is to come again');
$stripe->charges['ch_swr_' . $run_id] = array(3000, 1000);
check(swr_event('evt_swr_' . $run_id . '_1', 'ch_swr_' . $run_id, 3000, 1000), 'handled');
$o = new Order($by_charge->key, TRUE);
check(abs((float)$o->get('ord_refund_amount') - 10.00) < 0.001, 'the order records 10.00 refunded', (string)$o->get('ord_refund_amount'));
$first_time = (string)$o->get('ord_refund_time');
check($first_time !== '', 'and the refund time');
check(!$revoked(), 'a part refund leaves what the line granted');

section('a second refund raises the total; the time is kept');
$stripe->charges['ch_swr_' . $run_id] = array(3000, 3000);
swr_event('evt_swr_' . $run_id . '_2', 'ch_swr_' . $run_id, 3000, 3000);
$o = new Order($by_charge->key, TRUE);
check(abs((float)$o->get('ord_refund_amount') - 30.00) < 0.001, 'the order records 30.00, the charge\'s total refunded', (string)$o->get('ord_refund_amount'));
check((string)$o->get('ord_refund_time') === $first_time, 'the first refund time is kept');
check($revoked(), 'the whole price back revokes it');

section('the first refund\'s event comes again, late');
$handled = swr_event('evt_swr_' . $run_id . '_4', 'ch_swr_' . $run_id, 3000, 1000, null, 3600);
$o = new Order($by_charge->key, TRUE);
check($handled && abs((float)$o->get('ord_refund_amount') - 30.00) < 0.001, 'the newer figure stands', (string)$o->get('ord_refund_amount'));

section('an order known only by its payment intent');
$stripe->charges['ch_other_' . $run_id] = array(1200, 1200);
swr_event('evt_swr_' . $run_id . '_3', 'ch_other_' . $run_id, 1200, 1200, 'pi_swr_' . $run_id);
$o = new Order($by_intent->key, TRUE);
check(abs((float)$o->get('ord_refund_amount') - 12.00) < 0.001, 'is found through the intent and records 12.00', (string)$o->get('ord_refund_amount'));

harness_finish();
