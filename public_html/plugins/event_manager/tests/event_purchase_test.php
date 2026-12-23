<?php
/** @joinery-test
 * name: event_purchase
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/event_manager/includes/fulfillment_providers/EventRegistrationFulfillment.php, public_html/plugins/store/includes/FulfillmentRegistry.php]
 */
/**
 * A cart of event tickets and bundles, before the charge and after it.
 *
 * Before: an event that is cancelled or deleted, or whose registration is
 * closed, is refused, a finished one is not; so is a second place for one
 * person; the places of one event are counted over every line of the cart, a
 * single ticket and a bundle alike. After: a bundle keeps its product's expiry
 * and tells of each registration as a single ticket does, more timed access is
 * added to what still runs, and the confirmation page's survey is asked only of
 * a buyer who holds the ticket.
 *
 * The signal is seen as a receiver sees it: a delivery row queued for one that
 * wants it. The receiver is a sandboxed plugin's that does not exist, so
 * nothing is sent anywhere.
 *
 * Run: php plugins/event_manager/tests/event_purchase_test.php
 *
 * @version 1.1 - registration closed, one place a person, more time bought while access runs
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$run = bin2hex(random_bytes(3));
$owner = make_user('EpOwner' . $run);

function ep_event(string $name, int $max = 0, array $more = array()): Event {
	$event = new Event(NULL);
	$event->set('evt_name', harness_fixture_name($name));
	$event->set('evt_start_time', gmdate('Y-m-d H:i:s', time() + 86400));
	$event->set('evt_end_time', gmdate('Y-m-d H:i:s', time() + 90000));
	$event->set('evt_status', Event::STATUS_ACTIVE);
	$event->set('evt_visibility', Event::VISIBILITY_PUBLIC);
	$event->set('evt_max_signups', $max);
	$event->set('evt_is_accepting_signups', true);
	foreach ($more as $field => $value) { $event->set($field, $value); }
	$event->save();
	$event->load();
	harness_register_row('evt_events', 'evt_event_id', $event->key);
	return $event;
}

/** A ticket to $event_id, or with $group a bundle. */
function ep_product(int $event_id, ?Group $group = null, int $expires = 0): Product {
	$product = new Product(NULL);
	$product->set('pro_name', harness_fixture_name('Ticket ' . bin2hex(random_bytes(3))));
	$product->set('pro_link', 'harnesstest-ep-' . bin2hex(random_bytes(4)));
	$product->set('pro_is_active', true);
	$product->set('pro_fulfillment_provider', 'event_registration');
	$product->set('pro_fulfillment_ref', $event_id);
	$product->set('pro_expires', $expires);
	if ($group) { $product->set('pro_grp_group_id', $group->key); }
	$product->save();
	$product->load();
	harness_register_row('pro_products', 'pro_product_id', $product->key);
	return $product;
}

function ep_bundle(User $owner, array $events): Group {
	$group = Group::add_group(harness_fixture_name('Bundle ' . bin2hex(random_bytes(3))), $owner->key, 'event');
	harness_register_row('grp_groups', 'grp_group_id', $group->key);
	foreach ($events as $event) {
		$member = $group->add_member($event->key);
		harness_register_row('grm_group_members', 'grm_group_member_id', $member->key);
	}
	return $group;
}

/** What the checkout is told about a cart of [product, the person's email, quantity] lines. */
$asked_for = function (array ...$lines): ?string {
	return FulfillmentRegistry::cartRefusal((object)array('items' => array_map(function ($line) {
		return array($line[2] ?? 1, $line[0], array('email' => $line[1]), 0, 0, null);
	}, $lines)));
};
/** The same for a cart holding one line of each product, each for a person of its own. */
$asked = function (Product ...$products) use ($asked_for, $run): ?string {
	return $asked_for(...array_map(function ($p, $i) use ($run) { return array($p, "ep$i-$run@example.com"); }, $products, array_keys($products)));
};

section('An event that is not on any more');
$cancelled = ep_event('Cancelled', 0, array('evt_status' => Event::STATUS_CANCELED));
$answer = $asked(ep_product($cancelled->key));
check($answer === $cancelled->get('evt_name') . ' has been cancelled.', 'a cancelled event is refused, by name', var_export($answer, true));
$deleted = ep_event('Deleted', 0, array('evt_delete_time' => gmdate('Y-m-d H:i:s')));
$answer = $asked(ep_product($deleted->key));
check($answer === $deleted->get('evt_name') . ' is no longer available.', 'a deleted event is refused, by name', var_export($answer, true));
$done = ep_event('Finished', 0, array('evt_status' => Event::STATUS_COMPLETED));
check($asked(ep_product($done->key)) === null, 'a finished event is still sold');
$open = ep_event('Open');
$answer = $asked(ep_product(0, ep_bundle($owner, array($open, $cancelled))));
check($answer === $cancelled->get('evt_name') . ' has been cancelled.', 'a bundle holding a cancelled event is refused, naming it', var_export($answer, true));

section('Registration is closed');
$shut = ep_event('Shut', 0, array('evt_is_accepting_signups' => false));
$answer = $asked(ep_product($shut->key));
check($answer === 'Registration for ' . $shut->get('evt_name') . ' is closed.', 'a ticket reached by its own link is refused, saying so', var_export($answer, true));
$answer = $asked(ep_product(0, ep_bundle($owner, array($open, $shut))));
check($answer === 'Registration for ' . $shut->get('evt_name') . ' is closed.', 'so is a bundle that holds the event, naming it', var_export($answer, true));

section('One place left, two in the cart');
$last = ep_event('Last', 1);
$single = ep_product($last->key);
$second = ep_product($last->key);
$bundle = ep_product(0, ep_bundle($owner, array($open, $last)));
$left = $last->get('evt_name') . ' has only 1 place left.';
check($asked($single) === null, 'one ticket takes the last place');
$answer = $asked($single, $single);
check($answer === $left, 'two tickets do not', var_export($answer, true));
$answer = $asked($single, $second);
check($answer === $left, 'nor do two products of the same event', var_export($answer, true));
$answer = $asked($bundle, $single);
check($answer === $left, 'nor a bundle and a ticket', var_export($answer, true));
check($asked($bundle, ep_product($open->key)) === null, 'an event with no limit takes both');
check($asked($bundle, ep_product(ep_event('Other', 1)->key)) === null, 'the last places of two events are two places');

class EpPlainProvider implements FulfillmentProvider {
	public function key(): string { return 'ep_plain'; }
	public function label(): string { return 'Plain'; }
	public function options(): array { return array(); }
	public function extraRequirements(Product $product, int $ref): array { return array(); }
	public function checkAvailability(Product $product, int $ref, int $quantity, array $data = []): ?string { return null; }
	public function fulfill(User $user, Product $product, OrderItem $order_item, Order $order, int $ref): array { return array(); }
	public function displayReference(int $ref): string { return ''; }
}
FulfillmentRegistry::register(new EpPlainProvider());
$plain = ep_product(0);
$plain->set('pro_fulfillment_provider', 'ep_plain');
check($asked($plain, $plain) === null, 'a provider that shares no supply is asked line by line, as before');
FulfillmentRegistry::resetCache();

section('After the purchase');
$receiver = new SignalReceiver(NULL);
$receiver->set('sgr_kind', SignalReceiver::KIND_SANDBOX);
$receiver->set('sgr_plugin', 'hts_' . $run);
$receiver->set('sgr_name', harness_fixture_name('event signals'));
$receiver->set('sgr_signals', array('event.registered'));
$receiver->set('sgr_is_active', true);
$receiver->save();
$receiver->load();
harness_register_row('sgr_signal_receivers', 'sgr_signal_receiver_id', (int)$receiver->key);
SignalDeliveryQueue::reset_cache();

/** Buy $product as $buyer for $holder: fulfill()'s answer. */
$registered = array();
$buy = function (User $buyer, User $holder, Product $product) use (&$registered): array {
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $buyer->key);
	$order->save();
	$order->load();
	harness_register_row('ord_orders', 'ord_order_id', $order->key);
	$item = new OrderItem(NULL);
	$item->set('odi_ord_order_id', $order->key);
	$item->set('odi_pro_product_id', $product->key);
	$item->set('odi_usr_user_id', $holder->key);
	$item->set('odi_price', '10.00');
	$item->save();
	$item->load();
	$answer = (new EventRegistrationFulfillment())->fulfill($holder, $product, $item, $order, (int)$product->get('pro_fulfillment_ref'));
	foreach (new MultiEventRegistrant(array('user_id' => $holder->key)) as $registrant) {
		if (!isset($registered[$registrant->key])) { harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $registrant->key); }
		$registered[$registrant->key] = true;
	}
	// Last in, first out: the line that names a registration goes before it.
	harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);
	return $answer;
};
/** The events $holder was told of, and those the receiver was. */
$told = function (User $holder) use ($receiver): array {
	$titles = array();
	foreach (new MultiNotification(array('ntf_usr_user_id' => $holder->key)) as $notice) { $titles[] = $notice->get('ntf_title'); }
	$signalled = array();
	foreach (new MultiSignalDelivery(array('sgd_sgr_signal_receiver_id' => (int)$receiver->key)) as $delivery) {
		$payload = $delivery->get('sgd_payload');
		$payload = is_array($payload) ? $payload : (array)json_decode((string)$payload, true);
		$payload = $payload['data'] ?? $payload;
		if ((int)($payload['user_id'] ?? 0) === (int)$holder->key) { $signalled[] = (int)$payload['event_id']; }
	}
	sort($titles);
	sort($signalled);
	return array($titles, $signalled);
};

section('One place for one person');
$holder = make_user('EpHolder' . $run);
$his = (string)$holder->get('usr_email');
$course = ep_event('Course', 3);
$ticket = ep_product($course->key);
$name = $course->get('evt_name');
$twice = 'Your cart has more than one place at ' . $name . ' for ' . strtolower($his) . '.';
$answer = (string)$asked_for(array($ticket, $his), array($ticket, strtoupper($his)));
check(strpos($answer, $twice) === 0 && strpos($answer, 'enter the other person\'s name and email') !== false, 'two lines for one person are refused, asking for the other\'s details', $answer);
$answer = (string)$asked_for(array($ticket, $his, 2));
check(strpos($answer, $twice) === 0, 'so is one line of two', $answer);
check($asked_for(array($ticket, $his), array($ticket, 'friend-' . $his)) === null, 'a line for each of two people is not');
$pair = ep_product(0, ep_bundle($owner, array($open, $course)));
$answer = (string)$asked_for(array($pair, $his), array($ticket, $his));
check(strpos($answer, $twice) === 0, 'a ticket beside a bundle that holds the event is refused', $answer);

$mine = function (User $user, Event $event): EventRegistrant { return EventRegistrant::check_if_registrant_exists($user->key, $event->key); };
$buy($holder, $holder, $ticket);
$answer = (string)$asked_for(array($ticket, $his));
check($answer === strtolower($his) . ' is already registered for ' . $name . '. To bring someone else, edit it in your cart and enter that person\'s name and email.',
	'someone registered with no end date is refused another place', $answer);
check($asked_for(array($pair, $his)) === null, 'and may buy a bundle that adds an event');
$answer = $buy($holder, $holder, $ticket);
check(strpos((string)$answer['problem'], 'already had a place at ' . $name) !== false, 'one paid for all the same, on a payment page, is reported to the operator', json_encode($answer));

section('More time, bought while access still runs');
$timed_event = ep_event('Timed', 1);
$month = ep_product($timed_event->key, null, 30);
$reader = make_user('EpReader' . $run);
$buy($reader, $reader, $month);
$first = $mine($reader, $timed_event);
$first_end = (string)$first->get('evr_expires_time');
check($asked_for(array($month, (string)$reader->get('usr_email'))) === null, 'they may buy more, though the event is full: they take no second place');
$answer = (string)$asked_for(array($month, 'new-' . $his));
check($answer === $timed_event->get('evt_name') . ' is full.', 'which nobody new can have', $answer);
$answer = $buy($reader, $reader, $month);
$now_end = (string)$mine($reader, $timed_event)->get('evr_expires_time');
check(empty($answer['problem']) && abs(strtotime($now_end) - strtotime($first_end) - 30 * 86400) <= 3600, 'the 30 days are added to the end of the first 30', $first_end . ' ' . $now_end . ' ' . json_encode($answer));
$over = $mine($reader, $timed_event);
$over->set('evr_expires_time', gmdate('Y-m-d H:i:s', time() - 5 * 86400));
$over->save();
$buy($reader, $reader, $month);
$now_end = (string)$mine($reader, $timed_event)->get('evr_expires_time');
check(abs(strtotime($now_end . ' UTC') - time() - 30 * 86400) <= 3600, 'bought after it ran out, they start now', $now_end);
$buy($holder, $holder, ep_product($course->key, null, 30));
check(!$mine($holder, $course)->get('evr_expires_time'), 'access with no end is not given one');

section('What a purchase tells');
$one = ep_event('Alpha');
$two = ep_event('Beta');
$member = make_user('EpMember' . $run);
$answer = $buy($member, $member, ep_product(0, ep_bundle($owner, array($one, $two)), 30));
check($answer['labels'] === array($one->get('evt_name'), $two->get('evt_name')), 'a bundle registers its buyer for each event', json_encode($answer));
$until = array();
foreach (new MultiEventRegistrant(array('user_id' => $member->key)) as $registrant) { $until[] = (string)$registrant->get('evr_expires_time'); }
$day = gmdate('Y-m-d', time() + 30 * 86400);
check(count($until) === 2 && count(array_filter($until, function ($t) use ($day) { return strpos($t, $day) === 0; })) === 2,
	'each registration ends when the product says', json_encode($until));
list($titles, $signalled) = $told($member);
check($titles === array("You're registered for " . $one->get('evt_name'), "You're registered for " . $two->get('evt_name')),
	'the member is told of each event', json_encode($titles));
check($signalled === array((int)$one->key, (int)$two->key), 'and so is the operator\'s alert or webhook, once an event', json_encode($signalled));

$solo = make_user('EpSolo' . $run);
$buy($solo, $solo, ep_product($one->key));
list($titles, $signalled) = $told($solo);
check(count($titles) === 1 && $signalled === array((int)$one->key), 'a single ticket tells once, the same two ways', json_encode(array($titles, $signalled)));

section('The survey on the confirmation page');
$survey = new Survey(NULL);
$survey->set('svy_name', harness_fixture_name('Ep survey'));
$survey->save();
$survey->load();
harness_register_row('svy_surveys', 'svy_survey_id', $survey->key);
$asking = ep_event('Asking', 0, array('evt_svy_survey_id' => $survey->key, 'evt_survey_display' => 'optional_at_confirmation'));
$ticket = ep_product($asking->key);
$answer = $buy($solo, $solo, $ticket);
check((int)($answer['confirmation_survey']['event_id'] ?? 0) === (int)$asking->key, 'a buyer who holds the ticket is asked');
$answer = $buy($solo, $member, $ticket);
check(!empty($answer['ref_id']) && empty($answer['confirmation_survey']), 'a buyer whose friend holds it is not: only the friend may answer', json_encode($answer));

harness_finish();
