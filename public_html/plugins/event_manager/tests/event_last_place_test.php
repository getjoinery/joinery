<?php
/** @joinery-test
 * name: event_last_place
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * timeout: 300
 * covers: [public_html/plugins/store/includes/LimitedSupply.php, public_html/plugins/event_manager/tests/support/event_buyer.php]
 */
/**
 * The last place of an event is sold once.
 *
 * Whether an event has room is counted from its registrations, and those are
 * written after the payment. Here one buyer is stopped inside a call to Stripe
 * while another, a process with its own database connection, buys the same
 * thing:
 *  - the second is refused before their card is tried, at once, for a ticket, a
 *    bundle that holds the event, a free ticket and a product sold in a limited
 *    number;
 *  - with room for both, both buy, and neither waits;
 *  - a declined card or a checkout that breaks lets the place go;
 *  - a buyer sent to their bank is asked again when they come back;
 *  - nothing is held for a cart that takes nothing limited.
 *
 * Stripe is stood in for; nothing reaches it.
 *
 * Run: php plugins/event_manager/tests/event_last_place_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/support/event_buyer.php');
harness_boot();
harness_test_mode();
if (!PluginHelper::isPluginActive('event_manager') || !PluginHelper::isPluginActive('store')) {
	section('The last place');
	harness_skip('event_manager and store active', 'a plugin is inactive on this deployment');
	harness_finish();
	return;
}
eb_settings();
harness_defer(function () { EmailSender::$capture = null; });

$run = bin2hex(random_bytes(3));

function elp_event(string $name, int $max): Event {
	$event = new Event(NULL);
	foreach (array('evt_name' => harness_fixture_name($name), 'evt_start_time' => gmdate('Y-m-d H:i:s', time() + 86400),
		'evt_end_time' => gmdate('Y-m-d H:i:s', time() + 90000), 'evt_status' => Event::STATUS_ACTIVE,
		'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_max_signups' => $max, 'evt_is_accepting_signups' => true) as $field => $value) { $event->set($field, $value); }
	$event->save();
	$event->load();
	harness_register_row('evt_events', 'evt_event_id', $event->key);
	return $event;
}

/** A product at $price; with an event a ticket to it, with a group a bundle. */
function elp_product(?Event $event, string $price = '20.00', array $fields = array()): Product {
	$slug = bin2hex(random_bytes(4));
	$product = new Product(NULL);
	foreach ($fields + array('pro_name' => harness_fixture_name('Ticket ' . $slug), 'pro_link' => 'harnesstest-elp-' . $slug, 'pro_is_active' => true) as $field => $value) { $product->set($field, $value); }
	if ($event || isset($fields['pro_grp_group_id'])) {
		$product->set('pro_fulfillment_provider', 'event_registration');
		$product->set('pro_fulfillment_ref', $event ? $event->key : 0);
	}
	$product->save();
	$product->load();
	harness_register_row('pro_products', 'pro_product_id', $product->key);
	$version = new ProductVersion(NULL);
	foreach (array('prv_pro_product_id' => $product->key, 'prv_version_name' => 'One', 'prv_version_price' => $price, 'prv_status' => 1,
		'prv_price_type' => 'single') as $field => $value) { $version->set($field, $value); }
	$version->save();
	$version->load();
	harness_register_row('prv_product_versions', 'prv_product_version_id', $version->key);
	return $product;
}

function elp_taken(Event $event): int {
	return (int)(new MultiEventRegistrant(array('event_id' => $event->key, 'expired' => false)))->count_all();
}

/** The advisory locks this connection has now, two-key ones: what is held of a supply. */
function elp_held(): int {
	return (int)DbConnector::get_instance()->get_db_link()->query("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND objsubid = 2
		AND mode = 'ShareLock' AND pid = pg_backend_pid() AND classid::bigint <> (hashtext('harness_run')::bigint & 4294967295)
		AND classid::bigint <> (hashtext('scheduled_tasks')::bigint & 4294967295)")->fetchColumn();
}

/** A new buyer pays for $products while $during runs inside Stripe's $call: [the buyer, their answer, what $during answered]. */
$pay_while = function (array $products, string $call, callable $during, string $authorized_as = 'requires_capture') use ($run): array {
	static $n = 0;
	$user = make_user('Elp' . (++$n) . $run);
	$other = null;
	eb_cart($user, array_map(function ($p) { return $p->key; }, $products));
	$stripe = eb_stripe(array($call => function () use (&$other, $during) { $other = $during(); }), $authorized_as);
	$said = eb_pay($user, $stripe);
	return array($user, $said, $other);
};
$text = function ($answer): string { return (string)json_encode($answer); };

section('Two buyers, one place');
$event = elp_event('Yoga', 1);
$ticket = elp_product($event);
list(, $first, $second) = $pay_while(array($ticket), 'capture', function () use ($ticket) { return eb_other_buyer((int)$ticket->key); });
check($first['paid'] && $first['places'] === 1, 'the first buyer has the place', $text($first));
check($second['paid'] === false && $second['places'] === 0, 'the second does not', $text($second));
check($second['calls'] === '', 'and Stripe was asked nothing about their card', $text($second));
check($second['back'] === true && strpos($second['told'], 'Someone else is paying for the last of ' . $event->get('evt_name') . ' right now.') !== false,
	'they are told at the checkout, by the event\'s name', $text($second));
check($second['took'] < 5, 'at once: they do not wait for the first', $text($second));
check(elp_taken($event) === 1, 'one place, one registration', (string)elp_taken($event));
$third = eb_other_buyer((int)$ticket->key);
check($third['paid'] === false && strpos($third['told'], $event->get('evt_name') . ' is full.') !== false, 'a buyer after them is told it is full', $text($third));

section('Room for both');
$event = elp_event('Wide', 2);
$ticket = elp_product($event);
list(, $first, $second) = $pay_while(array($ticket), 'capture', function () use ($ticket) { return eb_other_buyer((int)$ticket->key); });
check($first['paid'] && $first['places'] === 1 && $second['paid'] === true && $second['places'] === 1, 'both buy, the second while the first is still paying', $text(array($first, $second)));

section('A bundle that holds the event');
$event = elp_event('Shared', 1);
$ticket = elp_product($event);
$owner = make_user('ElpOwner' . $run);
$group = Group::add_group(harness_fixture_name('Bundle ' . $run), $owner->key, 'event');
harness_register_row('grp_groups', 'grp_group_id', $group->key);
foreach (array(elp_event('Beside', 1), $event) as $of_bundle) {
	harness_register_row('grm_group_members', 'grm_group_member_id', $group->add_member($of_bundle->key)->key);
}
$bundle = elp_product(null, '50.00', array('pro_grp_group_id' => $group->key));
list(, $first, $second) = $pay_while(array($bundle), 'capture', function () use ($ticket) { return eb_other_buyer((int)$ticket->key); });
check($first['paid'] && $first['places'] === 2, 'the bundle\'s buyer is in both events', $text($first));
check($second['paid'] === false && $second['calls'] === '' && elp_taken($event) === 1, 'a ticket to one of them is refused meanwhile', $text($second));

section('A free ticket, and a product sold in a limited number');
$event = elp_event('Free', 1);
$paid_ticket = elp_product($event);
$free_ticket = elp_product($event, '0.00');
list(, $first, $second) = $pay_while(array($paid_ticket), 'capture', function () use ($free_ticket) { return eb_other_buyer((int)$free_ticket->key); });
check($first['paid'] && $second['paid'] === false && elp_taken($event) === 1, 'a free registration does not take the place either', $text($second));
$event = elp_event('Free again', 1);
$again = eb_other_buyer((int)elp_product($event, '0.00')->key);
check($again['paid'] === true && $again['places'] === 1 && $again['calls'] === '', 'with room it registers, and no card is asked for', $text($again));
$print = elp_product(null, '20.00', array('pro_max_purchase_count' => 1));
list(, $first, $second) = $pay_while(array($print), 'capture', function () use ($print) { return eb_other_buyer((int)$print->key); });
check($first['paid'] && $second['paid'] === false && $second['calls'] === ''
	&& strpos($second['told'], 'Someone else is paying for the last of ' . $print->get('pro_name')) !== false, 'the last one of a product is sold once', $text($second));

section('What is held is let go');
$event = elp_event('Declined', 1);
$ticket = elp_product($event);
$held = null;
list(, $first) = $pay_while(array($ticket), 'capture', function () use (&$held) { $held = elp_held(); throw new SystemDisplayablePermanentError('Your card was declined.'); });
check($held === 1 && $first['paid'] === false && strpos($first['told'], 'declined') !== false, 'a card is declined while the place is held', $held . ' ' . $text($first));
$second = eb_other_buyer((int)$ticket->key);
check(elp_held() === 0 && $second['paid'] === true && $second['places'] === 1, 'the next buyer gets it', $text($second));

foreach (array('an exception' => 'RuntimeException', 'a fault in the code' => 'TypeError') as $what => $class) {
	$event = elp_event('Broken', 1);
	$ticket = elp_product($event);
	list(, $first) = $pay_while(array($ticket), 'authorize', function () use ($class) { throw new $class('broke here'); });
	$second = eb_other_buyer((int)$ticket->key);
	check($first['paid'] === false && elp_held() === 0 && $second['paid'] === true, 'so does the one after ' . $what, $text(array($first, $second)));
}

section('Back from the bank');
harness_defer(function () {   // what the stop for the bank recorded
	$record = GatewayPaymentRecord::GetByRef('pi_eb');
	if ($record) { $record->permanent_delete(); }
});
$event = elp_event('Bank', 1);
$ticket = elp_product($event);
list($user, $first) = $pay_while(array($ticket), 'attach', function () {}, 'requires_action');
check($first['back'] && $first['told'] === '' && $first['paid'] === false && elp_held() === 0, 'nothing is held while the buyer confirms with their bank', $text($first));
$browser = $_SESSION;
list(, $second) = $pay_while(array($ticket), 'attach', function () {});
check($second['paid'] === true && elp_taken($event) === 1, 'another buyer takes the place meanwhile', $text($second));
$_SESSION = $browser;
(new ReflectionProperty('ShoppingCart', 'active'))->setValue(null, null);
$first = eb_pay($user, eb_stripe(), array('card_payment_confirm' => '1'));
check($first['calls'] === 'read,undo' && $first['places'] === 0 && elp_taken($event) === 1, 'the first is not charged: the authorization is let go', $text($first));
check(strpos($first['told'], $event->get('evt_name') . ' is full. Nothing was charged.') !== false, 'and told so', $text($first));
$event = elp_event('Bank room', 1);
list($user, $first) = $pay_while(array(elp_product($event)), 'attach', function () {}, 'requires_action');
$first = eb_pay($user, eb_stripe(), array('card_payment_confirm' => '1'));
check($first['paid'] && $first['calls'] === 'read,capture' && elp_taken($event) === 1 && elp_held() === 0, 'with the place still free they get it', $text($first));

section('Nothing limited, nothing held');
$held = null;
list(, $first) = $pay_while(array(elp_product(elp_event('Open', 0)), elp_product(null)), 'capture', function () use (&$held) { $held = elp_held(); });
check($first['paid'] && $held === 0, 'an event with no limit and a product with none hold nothing', $held . ' ' . $text($first));

harness_finish();
