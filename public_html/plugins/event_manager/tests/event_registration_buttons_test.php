<?php
/** @joinery-test
 * name: event_registration_buttons
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The registration buttons on an event's page.
 *
 *  - one product that sells the event: one Register Now button to it;
 *  - several (a member and a guest price): one button per product, named after
 *    it, each to its own page, for a visitor and for a registrant who pays more;
 *  - a product that costs nothing gets no Make a payment button for a registrant;
 *  - a sold-out, inactive or deleted product gets no button, and with none left
 *    the page says there is no registration;
 *  - the page prints each link and name escaped.
 *
 * Run: php tests/run.php db --only=plugins/event_manager/tests/event_registration_buttons_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();

if (!PluginHelper::isPluginActive('event_manager') || !PluginHelper::isPluginActive('store')) {
	harness_skip('event_manager and store active', 'a plugin is inactive on this deployment');
	harness_finish();
}

$run = bin2hex(random_bytes(3));

$event = new Event(NULL);
$event->set('evt_name', harness_fixture_name('buttons event'));
$event->set('evt_link', 'harnesstest-buttons-' . strtolower($run));
$event->set('evt_start_time', gmdate('Y-m-d H:i:s', time() + 86400));
$event->set('evt_end_time', gmdate('Y-m-d H:i:s', time() + 90000));
$event->set('evt_status', Event::STATUS_ACTIVE);
$event->set('evt_visibility', Event::VISIBILITY_PUBLIC);
$event->set('evt_is_accepting_signups', true);
$event->save();
$event->load();
harness_register_row('evt_events', 'evt_event_id', $event->key);

$sell = function (string $name) use ($event, $run): Product {
	$product = new Product(NULL);
	$product->set('pro_name', harness_fixture_name($name));
	$product->set('pro_link', 'harnesstest-' . strtolower(preg_replace('/[^A-Za-z]+/', '-', $name)) . '-' . strtolower($run));
	$product->set('pro_is_active', true);
	$product->set('pro_fulfillment_provider', 'event_registration');
	$product->set('pro_fulfillment_ref', (int)$event->key);
	$product->save();
	$product->load();
	harness_register_row('pro_products', 'pro_product_id', $product->key);
	return $product;
};
$page = function () use ($event): array {
	$r = harness_call_logic('plugins/event_manager/logic/event_logic.php', 'event_logic', array('evt_event_id' => $event->key), 'GET');
	return (array)$r->data;
};
$sign_in = function ($user) {
	$_SESSION = array();
	if ($user) { SessionControl::get_instance()->store_session_variables($user); }
};

section('No product');
$sign_in(null);
$data = $page();
check($data['register_urls'] === array(), 'no button', json_encode($data['register_urls']));
check($data['registration_message'] === 'There is no registration for this event at this time.', 'and the page says so', $data['registration_message']);

section('One product');
$member_price = $sell('Member & "friend" price');
$data = $page();
check($data['register_urls'] === array(array('label' => 'Register Now', 'link' => $member_price->get_url())),
	'one Register Now button to it', json_encode($data['register_urls']));

section('Several products');
$guest_price = $sell('Guest price');
$both = array(
	array('label' => $guest_price->get('pro_name'), 'link' => $guest_price->get_url()),
	array('label' => $member_price->get('pro_name'), 'link' => $member_price->get_url()),
);
$data = $page();
check($data['register_urls'] === $both, 'one button per product, named after it', json_encode($data['register_urls']));

$html = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' '
	. escapeshellarg(__DIR__ . '/support/event_page_runner.php') . ' event ' . escapeshellarg($event->get('evt_link')) . ' 2>&1');
foreach ($both as $button) {
	check(strpos($html, '<a href="' . htmlspecialchars($button['link'], ENT_QUOTES, 'UTF-8') . '" class="btn btn-primary">'
		. htmlspecialchars($button['label'], ENT_QUOTES, 'UTF-8') . '</a>') !== false,
		'the page prints the button for ' . $button['label'], substr(strip_tags($html), 0, 300));
}
check(strpos($html, 'Array') === false, 'and no link reads "Array"');

$member = make_user('EvButtons');
$registration = new EventRegistrant(NULL);
$registration->set('evr_evt_event_id', $event->key);
$registration->set('evr_usr_user_id', $member->key);
$registration->save();
$registration->load();
harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $registration->key);
$sign_in($member);
$data = $page();
check(array_slice($data['register_urls'], 0, 2) === $both && ($data['register_urls'][2]['label'] ?? '') === 'View Course' && count($data['register_urls']) === 3,
	'a registrant gets the same buttons, then View Course', json_encode($data['register_urls']));
foreach (array($member_price, $guest_price) as $i => $product) {
	$version = new ProductVersion(NULL);
	foreach (array('prv_pro_product_id' => $product->key, 'prv_version_name' => 'Only', 'prv_version_price' => $i * 10, 'prv_price_type' => 'single', 'prv_status' => 1) as $k => $v) { $version->set($k, $v); }
	$version->save();
	$version->load();
	harness_register_row('prv_product_versions', 'prv_product_version_id', $version->key);
}
$data = $page();
check(array_column($data['register_urls'], 'label') === array($guest_price->get('pro_name'), 'View Course'),
	'a registrant is not sent to pay for the free one', json_encode($data['register_urls']));
$sign_in(null);
$data = $page();
check($data['register_urls'] === $both, 'a visitor still gets both', json_encode($data['register_urls']));
$sign_in($member);
$event->set('evt_is_accepting_signups', false);
$event->save();
$data = $page();
check(array_column($data['register_urls'], 'label') === array('View Course'), 'with registration closed, which the store refuses, only View Course', json_encode($data['register_urls']));
$event->set('evt_is_accepting_signups', true);
$event->save();

section('A product that cannot be bought gets no button');
$sign_in(null);
$guest_price->set('pro_max_purchase_count', 1);
$guest_price->save();
$buyer = make_user('EvBuyer');
$order = new Order(NULL);
$order->set('ord_usr_user_id', $buyer->key);
$order->set('ord_total_cost', '10.00');
$order->save();
$order->load();
harness_register_row('ord_orders', 'ord_order_id', $order->key);
$item = new OrderItem(NULL);
$item->set('odi_ord_order_id', $order->key);
$item->set('odi_pro_product_id', $guest_price->key);
$item->set('odi_usr_user_id', $buyer->key);
$item->set('odi_status', OrderItem::STATUS_PAID);
$item->save();
$item->load();
harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);
check((new Product($guest_price->key, TRUE))->is_sold_out(), 'the guest price is sold out');
$data = $page();
check($data['register_urls'] === array($both[1]), 'the other product keeps its named button, alone', json_encode($data['register_urls']));

$member_price->soft_delete();
$data = $page();
check($data['register_urls'] === array() && $data['registration_message'] === 'There is no registration for this event at this time.',
	'with one sold out and one deleted there is no registration', json_encode($data['register_urls']) . ' ' . $data['registration_message']);

harness_finish();
