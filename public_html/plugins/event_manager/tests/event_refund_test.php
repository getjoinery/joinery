<?php
/** @joinery-test
 * name: event_refund
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/event_manager/includes/fulfillment_providers/EventRegistrationFulfillment.php, public_html/plugins/store/admin/admin_order_refund.php, public_html/plugins/store/includes/FulfillmentRegistry.php, public_html/plugins/store/includes/RefundEmail.php]
 */
/**
 * The refund of a ticket's whole price ends the registrations the ticket made
 * and frees their places: from the refund page, whose box turns that off, and
 * at the payment provider. One given by hand, or paid for again since, stays.
 * The buyer gets one email for a refund made here, naming what ended.
 *
 * The page is the real one; Stripe's answers are made here, behind its
 * library's network layer, so nothing reaches it. The signal is seen as a
 * receiver sees it (event_purchase_test.php).
 *
 * Run: php plugins/event_manager/tests/event_refund_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
harness_boot();
harness_test_mode();
if (!PluginHelper::isPluginActive('event_manager') || !PluginHelper::isPluginActive('store')) {
	section('A refunded ticket');
	harness_skip('event_manager and store active', 'a plugin is inactive on this deployment');
	harness_finish();
	return;
}
$run = bin2hex(random_bytes(3));

/** Stripe's charges and the refunds made of them, in cents. */
class ErfStripe implements \Stripe\HttpClient\ClientInterface {
	public static $charges = array();   // id => [amount, amount_refunded]
	public static $refunds = array();   // [charge, amount]
	public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1') {
		$path = (string)parse_url($absUrl, PHP_URL_PATH);
		if ($method === 'post' && $path === '/v1/refunds') {
			self::$refunds[] = array($params['charge'], (int)$params['amount']);
			self::$charges[$params['charge']][1] += (int)$params['amount'];
			return array(json_encode(array('id' => 're_erf' . count(self::$refunds), 'object' => 'refund')), 200, array());
		}
		$id = basename($path);
		if ($method === 'get' && isset(self::$charges[$id])) {
			return array(json_encode(array('id' => $id, 'object' => 'charge', 'amount' => self::$charges[$id][0], 'amount_refunded' => self::$charges[$id][1], 'disputed' => false)), 200, array());
		}
		return array(json_encode(array('error' => array('type' => 'invalid_request_error', 'message' => 'not answered here: ' . $method . ' ' . $path))), 404, array());
	}
}
foreach (array('stripe_api_key', 'stripe_api_pkey', 'stripe_api_key_test', 'stripe_api_pkey_test') as $name) { harness_set_setting_mem($name, 'sk_test_erf'); }
harness_set_setting_mem('email_validation_mx_check', '0');
\Stripe\ApiRequestor::setHttpClient(new ErfStripe());
harness_defer(function () { \Stripe\ApiRequestor::setHttpClient(null); EmailSender::$capture = null; });

require_once(__DIR__ . '/../../store/tests/support/refund_template.php');
rt_refund_template();
$mailed = array();
EmailSender::$capture = function ($template, $to, $vars, $message = null) use (&$mailed) {
	$mailed[] = array($template, $to, $vars, $message ? $message->getHtmlBody() : '');
	return true;
};

$admin = make_user('ErfAdmin' . $run, 10);
$_SESSION = array('loggedin' => 1, 'usr_user_id' => (int)$admin->key, 'permission' => 10);

$receiver = new SignalReceiver(NULL);
foreach (array('sgr_kind' => SignalReceiver::KIND_SANDBOX, 'sgr_plugin' => 'hts_' . $run, 'sgr_name' => harness_fixture_name('withdrawn signals'),
	'sgr_signals' => array('event.withdrawn'), 'sgr_is_active' => true) as $field => $value) { $receiver->set($field, $value); }
$receiver->save();
$receiver->load();
harness_register_row('sgr_signal_receivers', 'sgr_signal_receiver_id', (int)$receiver->key);
SignalDeliveryQueue::reset_cache();
$withdrawn = function () use ($receiver): array {
	$out = array();
	foreach (new MultiSignalDelivery(array('sgd_sgr_signal_receiver_id' => (int)$receiver->key), array('sgd_signal_delivery_id' => 'ASC')) as $delivery) {
		$payload = $delivery->get('sgd_payload');
		$payload = is_array($payload) ? $payload : (array)json_decode((string)$payload, true);
		$payload = $payload['data'] ?? $payload;
		$out[] = array((int)$payload['event_id'], (int)$payload['user_id']);
	}
	return $out;
};

$new_event = function (string $name, int $max = 0): Event {
	$event = new Event(NULL);
	foreach (array('evt_name' => harness_fixture_name($name), 'evt_start_time' => gmdate('Y-m-d H:i:s', time() + 86400), 'evt_end_time' => gmdate('Y-m-d H:i:s', time() + 90000),
		'evt_status' => Event::STATUS_ACTIVE, 'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_max_signups' => $max, 'evt_is_accepting_signups' => true) as $field => $value) { $event->set($field, $value); }
	$event->save();
	$event->load();
	harness_register_row('evt_events', 'evt_event_id', $event->key);
	return $event;
};
$new_ticket = function (int $event_id, array $fields = array()): Product {
	$product = new Product(NULL);
	foreach ($fields + array('pro_name' => harness_fixture_name('Ticket ' . bin2hex(random_bytes(3))), 'pro_link' => 'harnesstest-erf-' . bin2hex(random_bytes(4)),
		'pro_is_active' => true, 'pro_fulfillment_provider' => 'event_registration', 'pro_fulfillment_ref' => $event_id) as $field => $value) { $product->set($field, $value); }
	$product->save();
	$product->load();
	harness_register_row('pro_products', 'pro_product_id', $product->key);
	return $product;
};
/** $buyer pays 20.00 for $product, for $holder: the paid line, on a charge of its own. */
$buy = function (User $buyer, User $holder, Product $product): OrderItem {
	static $n = 0;
	$charge = 'ch_erf' . (++$n);
	ErfStripe::$charges[$charge] = array(2000, 0);
	$order = new Order(NULL);
	foreach (array('ord_usr_user_id' => $buyer->key, 'ord_test_mode' => StripeHelper::isTestMode(), 'ord_total_cost' => '20.00', 'ord_status' => Order::STATUS_PAID,
		'ord_stripe_charge_id' => $charge) as $field => $value) { $order->set($field, $value); }
	$order->save();
	$order->load();
	harness_register_row('ord_orders', 'ord_order_id', $order->key);
	$line = new OrderItem(NULL);
	foreach (array('odi_ord_order_id' => $order->key, 'odi_pro_product_id' => $product->key, 'odi_usr_user_id' => $holder->key, 'odi_price' => '20.00',
		'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => false) as $field => $value) { $line->set($field, $value); }
	$line->save();
	$line->load();
	(new EventRegistrationFulfillment())->fulfill($holder, $product, $line, $order, (int)$product->get('pro_fulfillment_ref'));
	foreach (new MultiEventRegistrant(array('evr_odi_order_item_id' => $line->key)) as $made) { harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $made->key); }
	harness_register_row('odi_order_items', 'odi_order_item_id', $line->key);
	return new OrderItem((int)$line->key, TRUE);
};
$place = function (User $user, Event $event): ?EventRegistrant { return EventRegistrant::check_if_registrant_exists($user->key, $event->key) ?: null; };
/** The refund page: drawn for a line, or with $post as its form sends it. */
$page = function (OrderItem $line, ?array $post = null): string {
	$_REQUEST = $post === null ? array('oi' => (int)$line->key) : array('order_item_id' => (int)$line->key, 'confirm' => '1') + $post;
	$_POST = $post === null ? array() : $_REQUEST;
	$_SERVER['REQUEST_URI'] = '/plugins/store/admin/admin_order_refund';
	ob_start();
	try {
		include PathHelper::getIncludePath('plugins/store/admin/admin_order_refund.php');
	} catch (Throwable $e) {
		echo 'PAGE FAILED: ' . get_class($e) . ' ' . $e->getMessage();
	}
	$_REQUEST = $_POST = array();
	unset($_SERVER['REQUEST_URI']);
	return html_entity_decode(strip_tags((string)ob_get_clean(), '<input>'), ENT_QUOTES);
};
$box = function (string $html): string { return preg_match('/<input[^>]*name="end_delivered"[^>]*type="checkbox"[^>]*>|<input[^>]*type="checkbox"[^>]*name="end_delivered"[^>]*>/', $html, $m) ? $m[0] : ''; };
$charged = function (OrderItem $line): string { return (string)$line->get_order()->get('ord_stripe_charge_id'); };
$ticket_says = function (string $html, string $needle): string { return strpos($html, $needle) !== false ? '' : substr(preg_replace('/\s+/', ' ', $html), -400); };

section('From the refund page');
$buyer = make_user('ErfBuyer' . $run);
$yoga = $new_event('Yoga', 1);
$ticket = $new_ticket($yoga->key);
$line = $buy($buyer, $buyer, $ticket);
check($place($buyer, $yoga) !== null, 'the ticket registers its buyer');
$drawn = $page($line);
$label = 'When the whole price goes back, also end: registration for ' . $yoga->get('evt_name');
check(strpos($drawn, $label) !== false && strpos($box($drawn), 'checked') !== false, 'the page offers to end the registration, ticked, naming it', $box($drawn) . $ticket_says($drawn, $label));
$said = $page($line, array('refund_amount' => '5.00', 'end_delivered' => '1'));
check($place($buyer, $yoga) !== null && $withdrawn() === array(), 'a part of the price back leaves it', substr($said, -300));
check(count($mailed) === 1 && $mailed[0][0] === 'order_refunded' && $mailed[0][1] === $buyer->get('usr_email') && $mailed[0][2]['amount'] === CurrencyHelper::money(5, (string)Globalvars::get_instance()->get_setting('site_currency'))
	&& $mailed[0][2]['what_ends'] === '' && strpos($mailed[0][3], 'Ends with this refund') === false, 'the buyer is told the amount, and of nothing ending', json_encode($mailed));
$mailed = array();
$line = new OrderItem((int)$line->key, TRUE);
$said = $page($line, array('refund_amount' => '15.00', 'end_delivered' => '1'));
$ended = 'registration for ' . $yoga->get('evt_name');
check($place($buyer, $yoga) === null && strpos($said, 'Ended with it: ' . $ended . '.') !== false, 'the rest back ends it, and the page says so', substr($said, -300));
check($withdrawn() === array(array((int)$yoga->key, (int)$buyer->key)), 'the operator\'s alert hears of it once, as of a withdrawal', json_encode($withdrawn()));
check(count($mailed) === 1 && $mailed[0][0] === 'order_refunded' && $mailed[0][2]['what_ends'] === ucfirst($ended) && strpos($mailed[0][3], ucfirst($ended)) !== false,
	'one email, naming what ends', json_encode($mailed));
check((new EventRegistrationFulfillment())->checkAvailability($ticket, (int)$yoga->key, 1, array('email' => 'next@example.com')) === null, 'and the place is free for somebody else');
$line->get_order()->money_went_back(20.0, 'Refunded in Stripe');
check(count($mailed) === 1 && count($withdrawn()) === 1, 'Stripe\'s own event about it sends nothing and ends nothing more', json_encode(array($mailed, $withdrawn())));

section('The box unticked');
$mailed = array();
$kept = $buy($buyer, $buyer, $ticket);
$page($kept, array('refund_amount' => '20.00'));
check(count($mailed) === 1 && $mailed[0][2]['what_ends'] === '' && $place($buyer, $yoga) !== null, 'the money is back and the registration stays', json_encode($mailed));
$kept->get_order()->money_went_back(20.0, 'Refunded in Stripe');
check($place($buyer, $yoga) !== null && count($mailed) === 1, 'after Stripe\'s own event about it too');

section('A refund made at the payment provider');
$run_event = $new_event('Run');
$friend = make_user('ErfFriend' . $run);
$line = $buy($buyer, $friend, $new_ticket($run_event->key));
$drawn = $page($line);
check(strpos($drawn, 'registration for ' . $run_event->get('evt_name') . ' (' . $friend->display_name() . ')') !== false, 'a ticket bought for somebody else says whose it is',
	$ticket_says($drawn, $friend->display_name()));
$mailed = array();
$before = count($withdrawn());
$line->get_order()->money_went_back(12.0, 'Refunded in Stripe');
check($place($friend, $run_event) !== null, 'a part leaves the registration');
$line->get_order()->money_went_back(20.0, 'Refunded in Stripe');
check($place($friend, $run_event) === null && count($withdrawn()) === $before + 1 && !$mailed, 'the whole ends it: the provider tells its own refund', json_encode(array($withdrawn(), $mailed)));

section('Only what the line made');
$given = $new_event('Given');
$guest = make_user('ErfGuest' . $run);
harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $given->add_registrant($guest->key)->key);
$line = $buy($guest, $guest, $new_ticket($given->key));
$drawn = $page($line);
check($box($drawn) === '' && strpos($drawn, 'Stays after this refund: registration for ' . $given->get('evt_name') . ', with no end date.') !== false,
	'a registration that was there before is not offered: the page says it stays', $ticket_says($drawn, 'Stays after'));
$line->refund_payment(20);
check($place($guest, $given) !== null, 'nor ended');

list($one, $two) = array($new_event('One'), $new_event('Two'));
$group = Group::add_group(harness_fixture_name('Bundle ' . $run), $admin->key, 'event');
harness_register_row('grp_groups', 'grp_group_id', $group->key);
foreach (array($one, $two) as $of_bundle) { harness_register_row('grm_group_members', 'grm_group_member_id', $group->add_member($of_bundle->key)->key); }
$line = $buy($guest, $guest, $new_ticket(0, array('pro_grp_group_id' => $group->key)));
check($place($guest, $one) !== null && $place($guest, $two) !== null, 'a bundle registers its buyer for both events');
$result = $line->refund_payment(20);
check($place($guest, $one) === null && $place($guest, $two) === null && count($result['ended']) === 2, 'and its refund ends both', json_encode($result));

$library = $new_event('Library');
$month = $new_ticket($library->key, array('pro_expires' => 30));
$first = $buy($guest, $guest, $month);
$second = $buy($guest, $guest, $month);
check((int)$place($guest, $library)->get('evr_odi_order_item_id') === (int)$first->key, 'two months bought one after the other are one registration');
$drawn = $page($first);
check($box($drawn) === '' && strpos($drawn, 'Stays after this refund: registration for ' . $library->get('evt_name') . ', until '
	. $place($guest, $library)->get_local('evr_expires_time', 'M j, Y') . '.') !== false, 'paid for again since, it is not offered, and the page says until when it stays', $ticket_says($drawn, 'Stays after'));
$first->refund_payment(20);
check($place($guest, $library) !== null && (int)$place($guest, $library)->get('evr_odi_order_item_id') === (int)$second->key, 'the first refunded, it stays, on the second');
(new OrderItem((int)$second->key, TRUE))->refund_payment(20);
check($place($guest, $library) === null, 'both refunded, it ends');

section('Taking back fails after the money went back');
$late = new class((int)$buy($guest, $guest, $new_ticket($library->key))->key, TRUE) extends OrderItem {
	public $fails = 1;
	public function take_back(?int $by = null, string $note = '', bool $end_delivered = true): ?array {
		if ($this->fails-- > 0) { throw new RuntimeException('no answer from the database'); }
		return parent::take_back($by, $note, $end_delivered);
	}
};
$mailed = array();
$result = $late->refund_payment(20);
$stored = new OrderItem((int)$late->key, TRUE);
check($result['end_error'] === 'no answer from the database' && $result['ended'] === array() && $place($guest, $library) !== null, 'the refund stands and says what it could not end', json_encode($result));
check((float)$stored->get('odi_refund_amount') === 0.0 && (float)$stored->get_order()->get('ord_refund_amount') === 20.0 && $stored->refund_unsettled(),
	'the money is on the order, and the line is still to be settled', json_encode(array($stored->get('odi_refund_amount'), $stored->get_order()->get('ord_refund_amount'))));
$stored->get_order()->money_went_back(20.0, 'Refunded at Stripe');
$stored->load();
check($place($guest, $library) === null && !$stored->refund_unsettled() && (float)$stored->get_order()->get('ord_refund_amount') === 20.0, 'Stripe\'s own event about it takes it back');
$beside = $buy($guest, $guest, $new_ticket($library->key));
$order = $beside->get_order();
ErfStripe::$charges[(string)$order->get('ord_stripe_charge_id')] = array(4000, 0);
$order->set('ord_total_cost', '40.00');
$order->save();
$also = new OrderItem(NULL);
foreach (array('odi_ord_order_id' => $order->key, 'odi_pro_product_id' => $beside->get('odi_pro_product_id'), 'odi_usr_user_id' => $guest->key, 'odi_price' => '20.00',
	'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => false) as $field => $value) { $also->set($field, $value); }
$also->save();
harness_register_row('odi_order_items', 'odi_order_item_id', $also->key);
$one_of_two = new class((int)$beside->key, TRUE) extends OrderItem {
	public function take_back(?int $by = null, string $note = '', bool $end_delivered = true): ?array { throw new RuntimeException('no answer from the database'); }
};
$one_of_two->refund_payment(20);
$stored = new OrderItem((int)$beside->key, TRUE);
$refused = '';
try { $stored->refund_payment(20); } catch (SystemDisplayableError $e) { $refused = $e->getMessage(); }
check((float)$stored->get('odi_refund_amount') === 20.0 && (float)$stored->get_order()->get('ord_refund_amount') === 20.0 && $refused !== ''
	&& (float)(new OrderItem((int)$also->key, TRUE))->get('odi_refund_amount') === 0.0,
	'beside another line, whose order cannot say which was refunded, the line itself holds the money, so it is not refunded twice', json_encode(array($stored->get('odi_refund_amount'), $refused)));
$twice = $buy($guest, $guest, $new_ticket($library->key));
$other = new OrderItem((int)$twice->key, TRUE);
$twice->refund_payment(12);
$refused = '';
try { $other->refund_payment(12); } catch (SystemDisplayableError $e) { $refused = $e->getMessage(); }
$other->load();
check(strpos($refused, 'at most 8.00') !== false && (float)$other->get('odi_refund_amount') === 12.0, 'a second refund, read before the first was recorded, is judged by what is left', $refused);

section('A line an admin adds, and an event sold only in a bundle');
$talk = $new_event('Talk');
$talk_ticket = $new_ticket($talk->key);
$order = $buy($buyer, $buyer, $new_ticket($new_event('Beside')->key))->get_order();
harness_page_in_child('plugins/store/admin/admin_order_item_edit.php', array('user' => (int)$admin->key, 'level' => 10, 'post' => array('ord_order_id' => (int)$order->key,
	'odi_price' => '20.00', 'odi_usr_user_id' => (int)$guest->key, 'odi_pro_product_id' => (int)$talk_ticket->key, 'odi_comment' => '')));
$added = (new MultiOrderItem(array('order_id' => (int)$order->key, 'odi_pro_product_id' => (int)$talk_ticket->key)))->first();
$made = $place($guest, $talk);
if ($made) { harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $made->key); }
if ($added) { harness_register_row('odi_order_items', 'odi_order_item_id', $added->key); }
check($added && $made && (int)$made->get('evr_odi_order_item_id') === (int)$added->key, 'the registration it makes is that line\'s, so its refund would end it',
	json_encode(array($added ? $added->key : null, $made ? $made->get('evr_odi_order_item_id') : null)));

require_once(PathHelper::getIncludePath('plugins/event_manager/admin/logic/admin_event_edit_logic.php'));
$open_registration = function (Event $event): bool {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array('edit_primary_key_value' => $event->key, 'evt_name' => $event->get('evt_name'), 'evt_short_description' => '', 'evt_description' => '', 'evt_fil_file_id' => '',
		'evt_usr_user_id_leader' => '', 'evt_max_signups' => '', 'evt_is_accepting_signups' => '1', 'evt_external_register_link' => '', 'evt_loc_location_id' => '',
		'evt_status' => '1', 'evt_visibility' => '1', 'evt_timezone' => 'America/New_York', 'evt_recurrence_type' => '');
	admin_event_edit_logic($_POST);
	$_POST = array();
	unset($_SERVER['REQUEST_METHOD']);
	return (bool)(new Event($event->key, TRUE))->get('evt_is_accepting_signups');
};
check($open_registration($one), 'registration can be opened for an event sold only in a bundle');
check(!$open_registration($new_event('Unsold')), 'and is left closed for one nothing sells');

check(count(array_filter(ErfStripe::$refunds, function ($r) { return $r[1] > 2000; })) === 0 && count(ErfStripe::$refunds) === 10, 'Stripe was asked for each refund once', json_encode(ErfStripe::$refunds));

harness_finish();
