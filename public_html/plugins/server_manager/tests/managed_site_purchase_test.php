<?php
/** @joinery-test
 * name: managed_site_purchase
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Managed hosting, phase 1: the buyer configures a site, pays once, and the
 * payment activates it (specs/managed_hosting_phase1_purchase.md).
 *
 * Everything between the configure page and the pipeline, without a payment
 * provider, a registrar or a cloud in the loop:
 *
 *  - **A draft holds nothing.** It is frozen for the cart with a quote and a
 *    sealed registrant, and it reserves no name, no slug, no instance.
 *  - **The cart carries one answer.** ManagedSiteRequirement refuses anything
 *    but the signed-in buyer's own frozen draft, stores its id, and adds the
 *    domain-year line from the frozen quote — deterministically.
 *  - **A stale draft is refused before the charge.** Edit after Continue
 *    returns the row to draft; checkAvailability() then answers with the
 *    sentence, while declining is free.
 *  - **Payment activates.** fulfill() turns pending_payment into ready with
 *    the paid order item, the hosting mode from the product, and the
 *    registration row from the sealed registrant and frozen quote. Twice is
 *    once. A refusal is alerted, never silent.
 *  - **The sweep** expires an old draft and thaws an old frozen one.
 *  - **The taken name** offers an alternate on the sites page, at the paid
 *    price or less, and returns the row to the queue.
 *
 *  - **One layer, never two.** A hosted activation is marked for an encrypted
 *    data root only where data_root_encryption_offered is on.
 *
 * Run: php plugins/server_manager/tests/managed_site_purchase_test.php
 *
 * @version 1.2 - the per-buyer limit: checkout refusal, hold at payment by account and card, Approve and Refuse
 * @version 1.1 - activation sets cvp_data_root_encrypted only where data root encryption is offered
 *                (specs/hosted_data_promise_disk_encryption.md D1a)
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
// The buyer's sign-in address must be at a domain that takes mail (the setup
// form asks DNS). This suite answers DNS itself, so no lookup leaves the box.
require_once(PathHelper::getIncludePath('tests/lib/dns_fixtures.php'));
$buyer_mail_dns = new FakeDnsBackend(array('buyer-mail.test|' . DNS_MX => array(array('target' => 'mx.buyer-mail.test', 'pri' => 10))));
DnsResolver::setBackend($buyer_mail_dns);
harness_defer(function () { DnsResolver::clearBackend(); });


// The plans and the bundle on offer are read from the products this box has
// live. A box with its own hosting or services products switched on (a
// person walking the pages) would change what this test sees, so they are
// set aside for the run and switched back on after it.
$set_aside = DbConnector::get_instance()->get_db_link()->query("SELECT pro_product_id FROM pro_products
	WHERE pro_is_active = true AND pro_delete_time IS NULL
	  AND pro_fulfillment_provider IN ('customer_cloud', 'joinery_services')")->fetchAll(PDO::FETCH_COLUMN);
if ($set_aside) {
	$ids = implode(',', array_map('intval', $set_aside));
	DbConnector::get_instance()->get_db_link()->exec("UPDATE pro_products SET pro_is_active = false WHERE pro_product_id IN ($ids)");
	harness_defer(function () use ($ids) {
		DbConnector::get_instance()->get_db_link()->exec("UPDATE pro_products SET pro_is_active = true WHERE pro_product_id IN ($ids)");
	});
}

require_once(PathHelper::getIncludePath('plugins/store/includes/requirements/AbstractProductRequirement.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/FulfillmentRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/fulfillment_providers/CustomerCloudFulfillment.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/requirements/ManagedSiteRequirement.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ManagedSiteDraft.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ManagedDomainIntake.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/SweepSiteDrafts.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/registered_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/profile_sites_logic.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/product_versions_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_item_requirements_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));

// ---------------------------------------------------------------------------
// Doubles: a scripted registrar, and a provider whose alert edge is captured.
// ---------------------------------------------------------------------------

class MspStubRegistrar implements DomainRegistrarProvider {
	public static $available = true;
	public static $price = '12.34';
	public static function getKey(): string { return 'mspstub'; }
	public static function getLabel(): string { return 'Stub Registrar'; }
	public static function isConfigured(): bool { return true; }
	public function checkAvailability(array $domains): array {
		$out = array();
		foreach ($domains as $d) {
			$out[strtolower($d)] = array('available' => self::$available,
				'price_year' => self::$available ? self::$price : null, 'premium' => false,
				'message' => self::$available ? '' : 'That name is already taken.');
		}
		return $out;
	}
	public function register(string $domain, array $registrant, int $years): array {
		return array('expiry' => gmdate('Y-m-d H:i:s', strtotime('+1 year')));
	}
	public function applyWhoisPrivacy(string $domain): void {}
	public function normalizeRegistrantPhone(string $phone): string {
		return preg_match('/^\+/', trim($phone)) ? trim($phone) : '';
	}
	public function dnsDriverKey(): string { return 'namecheap'; }
	public function dnsCredential(): array { return array(); }
	public function getExpiry(string $domain): ?string { return null; }
	public function inAccount(string $domain): bool { return true; }
	public function graduationMechanism(): string { return 'account_push'; }
}

class MspFulfillment extends CustomerCloudFulfillment {
	public static $alerts = array();
	protected function alert_activation_problem(User $user, OrderItem $order_item, string $reason): void {
		self::$alerts[] = array('order_item' => (int)$order_item->key, 'reason' => $reason);
	}
}

DomainRegistrarRegistry::reset();
ManagedDomainIntake::pinRegistrar(new MspStubRegistrar());
harness_defer(function () { DomainRegistrarRegistry::reset(); ManagedDomainIntake::pinRegistrar(null); });

// ---------------------------------------------------------------------------
// Fixtures: the Managed product, the domain-year product, a buyer, a stranger.
// ---------------------------------------------------------------------------

$run = substr(md5(uniqid('msp', true)), 0, 6);

function msp_product(string $name, string $link, array $fields = array()) {
	$product = new Product(NULL);
	$product->set('pro_name', $name);
	$product->set('pro_link', $link);
	$product->set('pro_is_active', true);
	foreach ($fields as $k => $v) { $product->set($k, $v); }
	$product->save();
	$product->load();
	harness_register_row('pro_products', 'pro_product_id', $product->key);
	return $product;
}
function msp_version($product, string $name, string $price, string $type) {
	$version = new ProductVersion(NULL);
	$version->set('prv_pro_product_id', $product->key);
	$version->set('prv_version_name', $name);
	$version->set('prv_version_price', $price);
	$version->set('prv_price_type', $type);
	$version->set('prv_status', 1);
	$version->save();
	$version->load();
	harness_register_row('prv_product_versions', 'prv_product_version_id', $version->key);
	return $version;
}

$managed = msp_product('Managed hosting [test]', 'msp-managed-' . $run, array(
	'pro_fulfillment_provider' => 'customer_cloud', 'pro_fulfillment_ref' => 1, 'pro_max_cart_count' => 1));
$managed_version = msp_version($managed, 'Hosting', '12.99', 'month');
$domain_product = msp_product('Domain registration (1 year) [test]', 'msp-domain-' . $run);
$domain_version = msp_version($domain_product, 'One year', '0.00', 'user');

harness_set_setting_mem('store_domain_registration_product_id', (string)$domain_product->key);
harness_set_setting_mem('server_manager_domain_tlds', 'com net org');
harness_set_setting_mem('server_manager_hosted_regions', '');
harness_set_setting_mem('server_manager_customer_cloud_region', 'us-southeast');
harness_set_setting_mem('server_manager_draft_days', '14');

$buyer = make_user('MspBuyer' . $run);
$stranger = make_user('MspStranger' . $run);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$buyer->key;
$_SESSION['permission'] = 0;

function msp_post(array $overrides = array()): array {
	return array_merge(array(
		// Named, as the form posts it: whether Starter is also on sale
		// depends on this box having a starter host with room.
		'plan'              => 'managed',
		'cvp_domain_source' => 'register',
		'cvp_domain'        => 'Msp-Register-Test.COM',
		'cvp_sitename'      => '',
		'cvp_buyer_email'   => 'admin@buyer-mail.test',
		'md_first_name'           => 'Jane',
		'md_last_name'            => 'Smith',
		'usa_cco_country_code_id' => (string)ManagedDomainIntake::countryIdFor('US'),
		'usa_address1'            => '14 Elm Street',
		'usa_address2'            => '',
		'usa_city'                => 'Springfield',
		'usa_state'               => 'IL',
		'usa_zip_code_id'         => '62704',
		'phn_cco_country_code_id' => (string)ManagedDomainIntake::countryIdFor('US'),
		'phn_phone_number'        => '555 123 4567',
		'md_email'                => 'jane@example.com',
		'licence_use'             => 'free',
	), $overrides);
}
function msp_register_provision($row) {
	harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $row->key);
	return $row;
}
/** A paid order with one Managed line carrying the draft id, the way cart_charge stores it. */
function msp_paid_line($buyer, $product, $version, array $form_data): array {
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $buyer->key);
	$order->set('ord_status', Order::STATUS_PAID);
	$order->save();
	$order->load();
	harness_register_row('ord_orders', 'ord_order_id', $order->key);
	$item = new OrderItem(NULL);
	$item->set('odi_ord_order_id', $order->key);
	$item->set('odi_pro_product_id', $product->key);
	$item->set('odi_prv_product_version_id', $version->key);
	$item->set('odi_usr_user_id', $buyer->key);
	$item->set('odi_product_info', base64_encode(serialize($form_data)));
	$item->set('odi_price', $version->get('prv_version_price'));
	$item->set('odi_status', OrderItem::STATUS_PAID);
	$item->save();
	$item->load();
	harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);
	return array($order, $item);
}

// ---------------------------------------------------------------------------
section('Configure: a draft is validated in full and frozen, holding nothing');

$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain_source' => 'maybe')), $buyer);
check(count($r['errors']) === 1 && $r['row'] === null, 'a submission has to say whether we register the name');

MspStubRegistrar::$available = false;
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(), $buyer);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'taken') !== false,
	'a taken name is refused at configure time, before anything is written', implode(' | ', $r['errors']));
MspStubRegistrar::$available = true;

$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_sitename' => '9bad name')), $buyer);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'site name') !== false,
	'a site name that cannot be a folder and database name is refused');
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_sitename' => 'x')), $buyer);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'site name') !== false,
	'a one-letter site name is refused (Docker takes no such container name)');
check(ManagedSiteDraft::default_sitename('x.com') === 'site_x', 'a one-letter domain label defaults to site_<label>');
foreach (array('my-shop.example.com', '1shop.com', 'x.com', str_repeat('a', 60) . '.com', '-.com', '') as $domain) {
	check(preg_match(ManagedSiteDraft::SITENAME_REGEX, ManagedSiteDraft::default_sitename($domain)) === 1,
		"the default name for '" . substr($domain, 0, 20) . "' is one a site can be installed under", ManagedSiteDraft::default_sitename($domain));
}
check(strpos((string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/PollHostingOrders.php')),
	"\$provision->set('cvp_sitename',    ManagedSiteDraft::default_sitename(\$domain))") !== false,
	'an order that names only its domain gets that name too, not the node slug, which holds hyphens');
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => str_repeat('a', 47) . '.com')), $buyer);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'too long') !== false,
	'a domain whose slug would not fit the slug column is refused with a sentence, not a crash',
	implode(' | ', $r['errors']));
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_buyer_email' => 'nope')), $buyer);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'email') !== false, 'a bad admin email is refused');
// An address at a domain that takes no mail: the new site's account would
// refuse it and be left as the username admin, with the buyer told otherwise.
DnsResolver::setBackend(new class { public function getRecords($name, $type) { return array(); } });
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_buyer_email' => 'owner@no-mail-here.example')), $buyer);
DnsResolver::setBackend($buyer_mail_dns);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'does not receive email today') !== false,
	'a sign-in email at a domain that takes no mail is refused on the setup form', implode(' | ', $r['errors']));
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('phn_cco_country_code_id' => '')), $buyer);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'country code') !== false,
	'the registrant block is gated the same way the checkout field was');

$r = ManagedSiteDraft::save_and_freeze(null, msp_post(), $buyer);
check($r['errors'] === array() && $r['row'] !== null, 'a good submission is saved', implode(' | ', $r['errors']));
$draft = msp_register_provision($r['row']);
check($draft->get('cvp_status') === 'pending_payment', 'and frozen for the cart in the same step');
check($draft->get('cvp_origin') === 'buyer', 'it is buyer-origin');
check($draft->get('cvp_domain') === 'msp-register-test.com', 'the domain is normalized');
check($draft->get('cvp_slug') === 'msp-register-test-com', 'the slug follows the pipeline\'s rule');
check($draft->get('cvp_sitename') === 'msp_register_test', 'a blank site name defaults to the domain\'s first label, made safe');
check($draft->get('cvp_region') === 'us-southeast', 'one region in the list means the default, unasked');
check($draft->get('cvp_domain_source') === 'register' && (string)$draft->get('cvp_domain_quote') === '12.34',
	'the registrar\'s quote is frozen on the row', 'quote: ' . var_export($draft->get('cvp_domain_quote'), true));
check(trim((string)$draft->get('cvp_domain_quote_time')) !== '', 'with the time it was frozen');
$opened = $draft->open_registrant();
check(is_array($opened) && ($opened['first_name'] ?? '') === 'Jane' && ($opened['country'] ?? '') === 'US',
	'the registrant block is sealed on the row and reads back');
check($draft->get('cvp_external_order_item_id') === null, 'no order item: nothing has been paid for');
check($draft->get('cvp_hosting_mode') === 'customer', 'the hosting mode is not decided until activation');
check(new MultiRegisteredDomain(array('domain' => 'msp-register-test.com')) !== null
	&& count(new MultiRegisteredDomain(array('domain' => 'msp-register-test.com'))) === 0,
	'no registration row exists — a draft reserves no name');
check($draft->is_pre_payment(), 'the row knows it is before payment');

$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain_source' => 'own', 'cvp_domain' => 'Msp-Own-Test.rocks',
	'phn_phone_number' => '')), $buyer);
check($r['errors'] === array() && $r['row'] !== null, 'an owned domain needs no registrant block and no offered ending',
	implode(' | ', $r['errors']));
$own = msp_register_provision($r['row']);
check($own->get('cvp_domain_quote') === null && trim((string)$own->get('cvp_registrant_sealed')) === '',
	'and carries no quote and no registrant');

$values = ManagedSiteDraft::form_values($draft, $buyer);
check($values['cvp_domain'] === 'msp-register-test.com' && $values['usa_city'] === 'Springfield',
	'the form prefills from the row, registrant included');

// ---------------------------------------------------------------------------
section('Two buyers may draft the same name; a name a LIVE provision holds is refused');

$_SESSION['usr_user_id'] = (int)$stranger->key;
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(), $stranger);
check($r['errors'] === array() && $r['row'] !== null, 'a second buyer may draft the same name — a draft holds nothing');
$rival = msp_register_provision($r['row']);
$_SESSION['usr_user_id'] = (int)$buyer->key;

$live = new CustomerCloudProvision(NULL);
$live->set('cvp_origin', 'admin');
$live->set('cvp_usr_user_id', 990000 + random_int(0, 9999));
$live->set('cvp_domain', 'msp-held-test.com');
$live->set('cvp_slug', 'msp-held-test-com');
$live->set('cvp_status', 'installing');
$live->save();
$live->load();
msp_register_provision($live);
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => 'msp-held-test.com')), $buyer);
check($r['row'] === null && stripos(implode(' ', $r['errors']), 'already has a site') !== false,
	'a name a live provision holds is refused at Continue', implode(' | ', $r['errors']));
check(CustomerCloudProvision::held_by_live('msp-register-test.com', 'msp-register-test-com') === null,
	'and a name held only by drafts is not held');
$own_host = strtolower(trim((string)Globalvars::get_instance()->get_setting('webDir')));
if ($own_host !== '') {
	check(ManagedSiteDraft::serves_already($own_host), 'the selling site\'s own address already serves a site');
	$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => $own_host, 'cvp_domain_source' => 'own')), $buyer);
	check($r['row'] === null && stripos(implode(' ', $r['errors']), 'already has a site') !== false,
		'and is refused as a buyer\'s own domain', implode(' | ', $r['errors']));
}
check(!ManagedSiteDraft::serves_already('msp-nobody-serves-this.com'), 'a name nothing here answers at is free');

// ---------------------------------------------------------------------------
section('The origin rule: a buyer row leaves the pre-payment states only with an order item');

$refused = null;
try {
	$bad = new CustomerCloudProvision(NULL);
	$bad->set('cvp_origin', 'buyer');
	$bad->set('cvp_usr_user_id', $buyer->key);
	$bad->set('cvp_domain', 'msp-bad.com');
	$bad->set('cvp_slug', 'msp-bad-com');
	$bad->set('cvp_status', 'ready');
	$bad->save();
	msp_register_provision($bad);
} catch (CustomerCloudProvisionException $e) { $refused = $e->getMessage(); }
check($refused !== null, 'a buyer row at ready with no order item is refused', (string)$refused);
$refused = null;
try {
	$bad = new CustomerCloudProvision(NULL);
	$bad->set('cvp_origin', 'admin');
	$bad->set('cvp_usr_user_id', $buyer->key);
	$bad->set('cvp_domain', 'msp-bad2.com');
	$bad->set('cvp_slug', 'msp-bad2-com');
	$bad->set('cvp_status', 'draft');
	$bad->save();
	msp_register_provision($bad);
} catch (CustomerCloudProvisionException $e) { $refused = $e->getMessage(); }
check($refused !== null, 'and only a buyer row may be a draft', (string)$refused);

// ---------------------------------------------------------------------------
section('The cart carries one answer: the buyer\'s own frozen draft');

$provider = new MspFulfillment();
$reqs = $provider->extraRequirements($managed, 1);
check(count($reqs) === 1 && $reqs[0] instanceof ManagedSiteRequirement,
	'the fulfilment provider contributes ManagedSiteRequirement and nothing else');
check(!AbstractProductRequirement::has('ManagedSiteRequirement'),
	'it is not in the registry, so it never appears in the product-edit picker');

$req = new ManagedSiteRequirement();
check(count($req->validate(array(), $managed)) === 1, 'no draft id: refused');
check(count($req->validate(array('managed_site' => (int)$rival->key), $managed)) === 1,
	'another buyer\'s draft: refused');
check(count($req->validate(array('managed_site' => (int)$live->key), $managed)) === 1,
	'a row that is not a frozen draft: refused');
$_SESSION['loggedin'] = 0;
check(count($req->validate(array('managed_site' => (int)$draft->key), $managed)) === 1, 'a guest: refused');
$_SESSION['loggedin'] = 1;
check($req->validate(array('managed_site' => (int)$draft->key), $managed) === array(),
	'the buyer\'s own frozen draft: accepted');

list($data, $display) = $req->process(array('managed_site' => (int)$draft->key), $managed, null, null);
check(($data['managed_site']['answer'] ?? '') === (string)$draft->key, 'the draft id is stored in question/answer shape');
check(($data['managed_site_summary']['question'] ?? '') === 'Site'
	&& strpos((string)($data['managed_site_summary']['answer'] ?? ''), 'msp-register-test.com') === 0,
	'the site itself travels as a labelled answer, so the cart and the order show the domain');
check(is_array($data['managed_site_frozen'] ?? null) && ($data['managed_site_frozen']['question'] ?? '') !== ''
	&& ManagedSiteRequirement::frozen_from($data) === (string)$draft->get('cvp_freeze_token') && (string)$draft->get('cvp_freeze_token') !== '',
	'the freeze is labelled too, and read back through frozen_from()');
foreach ($data as $k => $v) {
	check(is_array($v) && isset($v['question'], $v['answer']) || $k === 'managed_domain_price_line',
		'every stored key is question/answer-shaped (' . $k . ')');
}
check(($data['managed_domain_price_line'] ?? '') === '12.34', 'the frozen quote travels under the key the registration guard reads');
check(($data['managed_domain']['answer'] ?? '') === 'msp-register-test.com', 'and so does the domain');
check(isset($display['Site']) && strpos($display['Site'], 'msp-register-test.com') !== false,
	'the buyer sees the domain, not the draft id', var_export($display, true));

$lines = $req->extra_cart_lines($data, $managed);
check(count($lines) === 1 && (int)$lines[0]['product_id'] === (int)$domain_product->key,
	'exactly one companion line, the domain-year product');
check(($lines[0]['form_data']['user_price_override'] ?? '') === '12.34', 'priced at the frozen quote');
MspStubRegistrar::$price = '99.00';
check($req->extra_cart_lines($data, $managed) === $lines, 'and never re-quoted: identical data, identical line');
MspStubRegistrar::$price = '12.34';
$repriced = $domain_product->get_price($domain_version, $lines[0]['form_data']);
check((string)$repriced === '12.34', 'a prv_price_type=user version prices the line from its stored form data');

$req_own = new ManagedSiteRequirement();
$req_own->validate(array('managed_site' => (int)$own->key), $managed);
list($data_own) = $req_own->process(array('managed_site' => (int)$own->key), $managed, null, null);
check(!isset($data_own['managed_domain_price_line']) && $req_own->extra_cart_lines($data_own, $managed) === array(),
	'an owned domain contributes no domain line');

// ---------------------------------------------------------------------------
section('The stale draft is refused before the charge');

check($provider->checkAvailability($managed, 1, 1, $data) === null, 'a frozen draft passes the pre-charge check');
ManagedSiteDraft::unfreeze($draft);
$draft->load();
check($draft->get('cvp_status') === 'draft', 'Edit returns the row to draft');
check($provider->checkAvailability($managed, 1, 1, $data) === CustomerCloudFulfillment::STALE_DRAFT_SENTENCE,
	'and the charge is refused with the sentence');
check($provider->checkAvailability($managed, 1, 1, array()) !== null, 'a line with no draft at all is refused too');
sleep(1);   // the freeze time is whole seconds; a re-freeze in the same second would look like the first
$r = ManagedSiteDraft::save_and_freeze($draft, msp_post(), $buyer);
check($r['errors'] === array(), 're-freezing after Edit works', implode(' | ', $r['errors']));
$draft->load();
check($provider->checkAvailability($managed, 1, 1, $data) === CustomerCloudFulfillment::STALE_DRAFT_SENTENCE,
	'a line built from the EARLIER freeze is still stale — same id, different freeze');
$req2 = new ManagedSiteRequirement();
$req2->validate(array('managed_site' => (int)$draft->key), $managed);
list($data) = $req2->process(array('managed_site' => (int)$draft->key), $managed, null, null);
$_SESSION['usr_user_id'] = (int)$stranger->key;
check($provider->checkAvailability($managed, 1, 1, $data) !== null, 'a frozen draft that is not the session user\'s is refused');
$_SESSION['usr_user_id'] = (int)$buyer->key;
check($provider->checkAvailability($managed, 1, 1, $data) === null, 'a line built from the current freeze passes');

// The store asks through one helper, with a real cart line, wherever a
// payment step is about to start.
FulfillmentRegistry::register($provider);
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => 'msp-cart-test.com')), $buyer);
$carted = msp_register_provision($r['row']);
$req_c = new ManagedSiteRequirement();
$req_c->validate(array('managed_site' => (int)$carted->key), $managed);
list($data_c) = $req_c->process(array('managed_site' => (int)$carted->key), $managed, null, null);
// Lines are hand-built the way the store's own suites do it: add_item() wants
// a Stripe price behind every subscription version, and no gateway is here.
$cart = ShoppingCart::current();
$cart->items[] = array(1, $managed, $data_c + array('product_version' => (int)$managed_version->key), 12.99, 0, $managed_version);
$cart->persist();
check(FulfillmentRegistry::cartRefusal($cart) === null, 'the cart helper passes a cart whose line is current');
$headings = $cart->purchase_path_headings();
check(count($headings) === 1 && strpos($headings[0], 'aria-current="step"><span class="sms-step-n">3</span>') !== false,
	'the cart and checkout carry the buyer\'s step strip once, at Payment', var_export($headings, true));
$cart->items[] = $cart->items[0];
check(count($cart->purchase_path_headings()) === 1, 'two Managed lines still show one strip');
array_pop($cart->items);
check(JobResultProcessor::dns_record_type('173.255.229.58') === 'A'
	&& JobResultProcessor::dns_record_type('2600:3c00::f03c:91ff:fe00:1') === 'AAAA'
	&& JobResultProcessor::dns_record_type('dev.getjoinery.com') === '',
	'the record named for a target follows its kind: A, AAAA, none for a hostname');
ManagedSiteDraft::unfreeze($carted);
$cart = ShoppingCart::current();
check(count($cart->items) === 0, 'Edit drops the line from the session cart');
$cart->items[] = array(1, $managed, $data_c + array('product_version' => (int)$managed_version->key), 12.99, 0, $managed_version);
check(FulfillmentRegistry::cartRefusal($cart) === CustomerCloudFulfillment::STALE_DRAFT_SENTENCE,
	'and a stale line put back is refused by the cart helper with the sentence');
$cart->items = array();
$cart->persist();

// ---------------------------------------------------------------------------
section('Payment activates: pending_payment -> ready, the domain row filed');

list($order, $item) = msp_paid_line($buyer, $managed, $managed_version, $data);
$item->save_cart_data($data);
$oir = new MultiOrderItemRequirement(array('order_item_id' => $item->key));
foreach ($oir as $row) { harness_register_row('oir_order_item_requirements', 'oir_order_item_requirement_id', $row->key); }

MspFulfillment::$alerts = array();
// While this management node does not offer an encrypted data root, a hosted
// birth is exactly as before (specs/hosted_data_promise_disk_encryption.md).
harness_set_setting_mem('data_root_encryption_offered', '0');
$f1 = $provider->fulfill($buyer, $managed, $item, $order, 1);
check((int)($f1['ref_id'] ?? 0) === (int)$draft->key, 'fulfill activates the draft the line names', var_export($f1, true));
$draft->load();
check(!$draft->get('cvp_data_root_encrypted'),
	'with data root encryption not offered, the hosted site is not marked for an encrypted data root');
check(($f1['label'] ?? '') === 'Server for msp-register-test.com', 'the order line says which server');
check(($f1['outcome'] ?? '') === 'subscription', 'the receipt reads the line as a subscription, not an event registration');
$draft->load();
check($draft->get('cvp_status') === 'ready', 'the row is ready for the pipeline');
check((int)$draft->get('cvp_external_order_item_id') === (int)$item->key, 'with the paid order item stamped');
check($draft->get('cvp_hosting_mode') === 'operator', 'the hosting mode comes from the product\'s reference');
check($draft->get('cvp_mail_state') === 'pending', 'the hosted mail leg is owed from birth');
check(trim((string)$draft->get('cvp_buyer_name')) !== '', 'the buyer\'s name rides the row');
check(MspFulfillment::$alerts === array(), 'no alert on a clean activation');

$filed = new MultiRegisteredDomain(array('external_order_item_id' => (int)$item->key, 'deleted' => false));
$rdm = null;
foreach ($filed as $row) { $rdm = $row; }
check($rdm !== null, 'a registration row is filed for the paid line');
if ($rdm) {
	harness_register_row('rdm_registered_domains', 'rdm_registered_domain_id', $rdm->key);
	check($rdm->get('rdm_domain') === 'msp-register-test.com', 'it carries the domain');
	check((int)$rdm->get('rdm_usr_user_id') === (int)$buyer->key, 'and the buyer');
	check($rdm->get('rdm_status') === RegisteredDomain::STATUS_PENDING, 'it starts pending — nothing is bought until the pipeline runs');
	check((string)$rdm->get('rdm_price_paid') === '12.34', 'the frozen quote is the recorded price');
	$stored = $rdm->open_registrant();
	check(is_array($stored) && ($stored['first_name'] ?? '') === 'Jane' && ($stored['email'] ?? '') === 'jane@example.com',
		'the sealed registrant moved from the draft to the registration row');
	$draft->load();
	check(trim((string)$draft->get('cvp_registrant_sealed')) === '', 'and the draft no longer holds a copy');
	check(JobResultProcessor::plane_registered_domain($draft), 'the welcome email knows this plane registered the name');
}

// A live purchase names what it creates plainly; a test-mode purchase puts
// test_ in front of every external name, so a rehearsal's leftovers are
// told from a customer's in every provider's console.
check(!$draft->is_test_purchase() && $draft->external_name_prefix() === '',
	'a site bought with a live payment names its instance, node and mail account plainly');
$order->set('ord_test_mode', true);
$order->save();
$draft_again = new CustomerCloudProvision($draft->key, TRUE);
check($draft_again->is_test_purchase() && $draft_again->external_name_prefix() === 'test_',
	'a site bought with a test-mode payment names them with test_ in front');
check(strpos(Smtp2GoClient::mintUsername('msp-register-test-com', $draft_again->external_name_prefix()), 'test_mspregistertestcom-') === 0,
	'the SMTP username carries the prefix as given');
$order->set('ord_test_mode', false);
$order->save();

$f2 = $provider->fulfill($buyer, $managed, $item, $order, 1);
check((int)($f2['ref_id'] ?? 0) === (int)$draft->key, 'a second fulfil for the same line returns the same row');
$dupes = new MultiCustomerCloudProvision(array('external_order_item_id' => (int)$item->key, 'deleted' => false));
check((int)$dupes->count_all() === 1, 'and creates nothing');
$filed2 = new MultiRegisteredDomain(array('external_order_item_id' => (int)$item->key, 'deleted' => false));
check(count($filed2) === 1, 'nor a second registration row');

// An owned domain: activated, no registration row, the welcome email will
// carry the A record.
list($order_own, $item_own) = msp_paid_line($buyer, $managed, $managed_version, $data_own);
// Where it is offered, a hosted birth is marked for an encrypted data root at
// activation, the moment the product says the server is ours (D1a).
harness_set_setting_mem('data_root_encryption_offered', '1');
$f3 = $provider->fulfill($buyer, $managed, $item_own, $order_own, 1);
harness_set_setting_mem('data_root_encryption_offered', '0');
$own->load();
check((int)($f3['ref_id'] ?? 0) === (int)$own->key && $own->get('cvp_status') === 'ready', 'an owned-domain draft activates too');
check((bool)$own->get('cvp_data_root_encrypted'),
	'with data root encryption offered, the hosted site is marked for an encrypted data root at activation');
$none = new MultiRegisteredDomain(array('external_order_item_id' => (int)$item_own->key, 'deleted' => false));
check(count($none) === 0, 'with no registration row');
check(!JobResultProcessor::plane_registered_domain($own), 'so the welcome email carries the A-record instruction');

// ---------------------------------------------------------------------------
section('A refusal at fulfil is alerted with the order item, never silent');

$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => 'msp-refused-test.com')), $buyer);
$edited = msp_register_provision($r['row']);
$req3 = new ManagedSiteRequirement();
$req3->validate(array('managed_site' => (int)$edited->key), $managed);
list($data3) = $req3->process(array('managed_site' => (int)$edited->key), $managed, null, null);
list($order3, $item3) = msp_paid_line($buyer, $managed, $managed_version, $data3);
ManagedSiteDraft::unfreeze($edited);   // the buyer edited after the line was made
MspFulfillment::$alerts = array();
$f4 = $provider->fulfill($buyer, $managed, $item3, $order3, 1);
check(($f4['ref_id'] ?? null) === null && stripos((string)$f4['label'], 'attention') !== false,
	'a draft that moved is not activated', var_export($f4, true));
check(count(MspFulfillment::$alerts) === 1 && MspFulfillment::$alerts[0]['order_item'] === (int)$item3->key
	&& stripos(MspFulfillment::$alerts[0]['reason'], 'reopened or changed') !== false,
	'and the operator is told which order item, and why', var_export(MspFulfillment::$alerts, true));
$edited->load();
check($edited->get('cvp_status') === 'failed' && (int)$edited->get('cvp_external_order_item_id') === (int)$item3->key,
	'the row fails closed holding the paid order item: on the board and the buyer\'s page, and never swept away',
	$edited->get('cvp_status') . ' / ' . var_export($edited->get('cvp_external_order_item_id'), true));
// A person confirms the setup with the buyer and presses Retry setup: the
// activation runs again against the paid line, all of it (hosting_after_purchase B18).
MspFulfillment::$alerts = array();
$edited->retry_setup();
$edited = new CustomerCloudProvision($edited->key, TRUE);
check($edited->get('cvp_status') === 'ready' && (int)$edited->get('cvp_external_order_item_id') === (int)$item3->key
	&& (string)$edited->get('cvp_hosting_mode') === 'operator' && trim((string)$edited->get('cvp_buyer_email')) !== ''
	&& (string)$edited->get('cvp_mail_state') === 'pending',
	'Retry setup activates it in full: built on our account, with its buyer, its line and its mail leg owed',
	$edited->get('cvp_status') . ' / ' . $edited->get('cvp_hosting_mode') . ' / ' . $edited->get('cvp_mail_state'));
foreach (new MultiRegisteredDomain(array('external_order_item_id' => (int)$item3->key)) as $retry_rdm) {
	harness_register_row('rdm_registered_domains', 'rdm_registered_domain_id', $retry_rdm->key);
}

// The slug rule at activation: a live provision took the name meanwhile.
$_SESSION['usr_user_id'] = (int)$stranger->key;
$req4 = new ManagedSiteRequirement();
$req4->validate(array('managed_site' => (int)$rival->key), $managed);
list($data4) = $req4->process(array('managed_site' => (int)$rival->key), $managed, null, null);
list($order4, $item4) = msp_paid_line($stranger, $managed, $managed_version, $data4);
MspFulfillment::$alerts = array();
$f5 = $provider->fulfill($stranger, $managed, $item4, $order4, 1);
$rival->load();
check(($f5['ref_id'] ?? null) === null, 'the second buyer to pay for the same name is not activated');
check($rival->get('cvp_status') === 'failed' && (int)$rival->get('cvp_external_order_item_id') === (int)$item4->key,
	'the row fails closed with the paid order item on it, so it is on the operator\'s board',
	$rival->get('cvp_status') . ' / ' . var_export($rival->get('cvp_external_order_item_id'), true));
check(count(MspFulfillment::$alerts) === 1 && stripos(MspFulfillment::$alerts[0]['reason'], 'already held') !== false,
	'and the alert names the clash', var_export(MspFulfillment::$alerts, true));
$_SESSION['usr_user_id'] = (int)$buyer->key;

// ---------------------------------------------------------------------------
section('The sweep: an old draft goes, an old frozen draft thaws, fresh ones stay');

$db = DbConnector::get_instance()->get_db_link();
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => 'msp-old-draft.com')), $buyer);
$old_draft = msp_register_provision($r['row']);
ManagedSiteDraft::unfreeze($old_draft);
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => 'msp-old-frozen.com')), $buyer);
$old_frozen = msp_register_provision($r['row']);
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => 'msp-fresh-frozen.com')), $buyer);
$fresh = msp_register_provision($r['row']);
$backdate = gmdate('Y-m-d H:i:s', time() - 15 * 86400);
$q = $db->prepare('UPDATE cvp_customer_cloud_provisions SET cvp_update_time = ? WHERE cvp_customer_cloud_provision_id IN (?, ?)');
$q->execute(array($backdate, (int)$old_draft->key, (int)$old_frozen->key));

$sweep = (new SweepSiteDrafts())->run(array());
check(($sweep['status'] ?? '') === 'success', 'the sweep ran', var_export($sweep, true));
$old_draft->load();
$old_frozen->load();
$fresh->load();
check(trim((string)$old_draft->get('cvp_delete_time')) !== '', 'a draft older than the setting is deleted');
check($old_frozen->get('cvp_status') === 'draft' && trim((string)$old_frozen->get('cvp_delete_time')) === '',
	'a frozen draft older than the setting returns to draft — its quote is stale');
check($fresh->get('cvp_status') === 'pending_payment', 'a fresh frozen draft is untouched');
$draft->load();
check($draft->get('cvp_status') === 'ready', 'and an activated row is never seen by the sweep');
$sweep2 = (new SweepSiteDrafts())->run(array());
check(($sweep2['status'] ?? '') === 'skipped', 'a second pass finds nothing to do');

// ---------------------------------------------------------------------------
section('The taken name: an alternate at the paid price, back into the queue');

if ($rdm) {
	$rdm->set('rdm_taken_time', gmdate('Y-m-d H:i:s'));
	$rdm->fail('The registrar reports msp-register-test.com is no longer available.');
	$rdm->load();
	check($rdm->offers_alternate(), 'a row the registrar found taken offers an alternate');

	$fresh_fail = new RegisteredDomain(NULL);
	$fresh_fail->set('rdm_domain', 'msp-other-failure.com');
	$fresh_fail->set('rdm_usr_user_id', $buyer->key);
	$fresh_fail->set('rdm_price_paid', '12.34');
	$fresh_fail->set('rdm_status', RegisteredDomain::STATUS_FAILED);
	$fresh_fail->set('rdm_error', 'The order contains no paid domain-registration line.');
	$fresh_fail->save();
	$fresh_fail->load();
	harness_register_row('rdm_registered_domains', 'rdm_registered_domain_id', $fresh_fail->key);
	check(!$fresh_fail->offers_alternate(), 'a row that failed for any other reason does not');

	$m = profile_sites_take_alternate(array('rdm_registered_domain_id' => $rdm->key, 'alternate_domain' => 'bad name'), (int)$buyer->key);
	check(!$m['ok'], 'a malformed alternate is refused');
	$m = profile_sites_take_alternate(array('rdm_registered_domain_id' => $rdm->key, 'alternate_domain' => 'msp-alt.com'), (int)$stranger->key);
	check(!$m['ok'], 'somebody else\'s row is not theirs to rename');
	$m = profile_sites_take_alternate(array('rdm_registered_domain_id' => $fresh_fail->key, 'alternate_domain' => 'msp-alt.com'), (int)$buyer->key);
	check(!$m['ok'], 'a row not waiting for a name is refused');

	MspStubRegistrar::$price = '20.00';
	$m = profile_sites_take_alternate(array('rdm_registered_domain_id' => $rdm->key, 'alternate_domain' => 'msp-dearer.com'), (int)$buyer->key);
	check(!$m['ok'] && stripos($m['text'], 'more than') !== false, 'a name dearer than the paid amount is refused, and says so', $m['text']);
	MspStubRegistrar::$price = '12.34';

	MspStubRegistrar::$available = false;
	$m = profile_sites_take_alternate(array('rdm_registered_domain_id' => $rdm->key, 'alternate_domain' => 'msp-alt.com'), (int)$buyer->key);
	check(!$m['ok'], 'a taken alternate is refused');
	MspStubRegistrar::$available = true;

	// The provision is at ready with no box yet: its own name follows.
	$m = profile_sites_take_alternate(array('rdm_registered_domain_id' => $rdm->key, 'alternate_domain' => 'Msp-Alt.COM'), (int)$buyer->key);
	check($m['ok'], 'an available alternate at the paid price is accepted', $m['text']);
	$rdm->load();
	check($rdm->get('rdm_domain') === 'msp-alt.com' && $rdm->get('rdm_status') === RegisteredDomain::STATUS_PENDING,
		'the row carries the new name and is back in the queue');
	check(trim((string)$rdm->get('rdm_taken_time')) === '' && trim((string)$rdm->get('rdm_error')) === '',
		'the taken stamp and the error are cleared');
	check((string)$rdm->get('rdm_price_paid') === '12.34', 'the paid amount is unchanged — the registration guard compares against it');
	$draft->load();
	check($draft->get('cvp_domain') === 'msp-alt.com' && $draft->get('cvp_slug') === 'msp-alt-com',
		'the provision\'s own domain and slug follow while no box exists');
}


// ---------------------------------------------------------------------------
section('The per-buyer limit: checkout refuses past it; a paid order past it is held (hosted_abuse_response)');

harness_set_setting_mem('server_manager_hosted_sites_per_buyer', '2');
harness_set_setting_mem('server_manager_hosted_sites_limit_exempt', '');
$lim_buyer = make_user('MspLimit' . $run);
$lim_other = make_user('MspLimitOther' . $run);
$_SESSION['usr_user_id'] = (int)$lim_buyer->key;
$lim_card = 'fp_test_' . $run;
CustomerCloudFulfillment::$fingerprint_stand_in = function ($order, $item) use (&$lim_card) { return $lim_card; };
harness_defer(function () { CustomerCloudFulfillment::$fingerprint_stand_in = null; });

/** One frozen draft for $who, its cart line, and the paid order for it. */
$lim_buy = function ($who, string $domain) use ($managed, $managed_version, $provider) {
	$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain_source' => 'own', 'cvp_domain' => $domain)), $who);
	$row = msp_register_provision($r['row']);
	$req = new ManagedSiteRequirement();
	$req->validate(array('managed_site' => (int)$row->key), $managed);
	list($data) = $req->process(array('managed_site' => (int)$row->key), $managed, null, null);
	return array($row, $data);
};

list($l1, $l1_data) = $lim_buy($lim_buyer, 'msp-limit-one-' . $run . '.com');
check($provider->checkAvailability($managed, 1, 1, $l1_data) === null, 'a buyer with no hosted site passes checkout');
list($o1, $i1) = msp_paid_line($lim_buyer, $managed, $managed_version, $l1_data);
$provider->fulfill($lim_buyer, $managed, $i1, $o1, 1);
$l1->load();
check($l1->get('cvp_status') === 'ready' && $l1->get('cvp_card_fingerprint') === $lim_card,
	'under the limit it activates, with the paying card\'s fingerprint recorded');

list($l2, $l2_data) = $lim_buy($lim_buyer, 'msp-limit-two-' . $run . '.com');
list($o2, $i2) = msp_paid_line($lim_buyer, $managed, $managed_version, $l2_data);
$provider->fulfill($lim_buyer, $managed, $i2, $o2, 1);
$l2->load();
check($l2->get('cvp_status') === 'ready', 'the second site, at the limit of 2, activates too');

list($l3, $l3_data) = $lim_buy($lim_buyer, 'msp-limit-three-' . $run . '.com');
check($provider->checkAvailability($managed, 1, 1, $l3_data) === CustomerCloudFulfillment::limit_sentence(2),
	'a third is refused at checkout, while declining is free, with the limit named');
// The hosted limit counts our servers only; a site on the buyer's own Linode
// has its own limit (own_linode_purchase). A Managed draft is never paid as one.
check($provider->checkAvailability($managed, 0, 1, $l3_data) === CustomerCloudFulfillment::WRONG_PLAN_SENTENCE,
	'a Managed draft cannot be paid with the own-Linode product to get around the limit');
harness_set_setting_mem('server_manager_hosted_sites_limit_exempt', '1, ' . (int)$lim_buyer->key);
check($provider->checkAvailability($managed, 1, 1, $l3_data) === null, 'an account on the exempt list passes');
harness_set_setting_mem('server_manager_hosted_sites_limit_exempt', '');

// Two lines in one cart each passed checkout alone: activation counts again.
MspFulfillment::$alerts = array();
list($o3, $i3) = msp_paid_line($lim_buyer, $managed, $managed_version, $l3_data);
$f = $provider->fulfill($lim_buyer, $managed, $i3, $o3, 1);
$l3->load();
check($l3->get('cvp_status') === 'held' && (int)($f['ref_id'] ?? 0) === (int)$l3->key,
	'a paid order past the account limit is held, not built', $l3->get('cvp_status') . ' ' . $l3->get('cvp_error'));
check(strpos((string)$l3->get('cvp_error'), 'account already has 2') !== false, 'the board says why');
check(count(MspFulfillment::$alerts) === 1 && strpos(MspFulfillment::$alerts[0]['reason'], 'held') !== false,
	'and a person is alerted with the order item');

// The same card on another account.
$_SESSION['usr_user_id'] = (int)$lim_other->key;
list($c1, $c1_data) = $lim_buy($lim_other, 'msp-limit-card-' . $run . '.com');
check($provider->checkAvailability($managed, 1, 1, $c1_data) === null, 'another account passes checkout: its card is not known yet');
list($oc, $ic) = msp_paid_line($lim_other, $managed, $managed_version, $c1_data);
$provider->fulfill($lim_other, $managed, $ic, $oc, 1);
$c1->load();
check($c1->get('cvp_status') === 'held' && strpos((string)$c1->get('cvp_error'), 'paying card already paid for') !== false,
	'but a card that already paid for the limit on any account is held at payment', $c1->get('cvp_error'));
$lim_card = '';
list($c2, $c2_data) = $lim_buy($lim_other, 'msp-limit-paypal-' . $run . '.com');
list($op, $ip) = msp_paid_line($lim_other, $managed, $managed_version, $c2_data);
$provider->fulfill($lim_other, $managed, $ip, $op, 1);
$c2->load();
check($c2->get('cvp_status') === 'ready' && trim((string)$c2->get('cvp_card_fingerprint')) === '',
	'a payment with no card (PayPal) is judged by the account alone: one held site is under the limit of 2', $c2->get('cvp_status'));

$open = new MultiCustomerCloudProvision(array('open' => true, 'deleted' => false));
$open_ids = array();
foreach ($open as $o) { $open_ids[] = (int)$o->key; }
check(in_array((int)$l3->key, $open_ids, true), 'a held order is on the board');
$ready = new MultiCustomerCloudProvision(array('status' => 'ready', 'deleted' => false));
$ready_ids = array();
foreach ($ready as $o) { $ready_ids[] = (int)$o->key; }
check(!in_array((int)$l3->key, $ready_ids, true), 'and not where the pipeline looks');

$_SESSION['permission'] = 10;   // the board's admin
CustomerCloudFulfillment::approve_held($l3, 1);
$l3->load();
check($l3->get('cvp_status') === 'ready' && $l3->get('cvp_mail_state') === 'pending' && trim((string)$l3->get('cvp_error')) === '',
	'Approve releases it exactly as an activation under the limit');
// Refuse gives the money back, tells the buyer, and only then takes it off the board.
$refund_calls = array();
$refused_mail = array();
EmailSender::$capture = function ($template, $to, $vars) use (&$refused_mail) { $refused_mail[] = array($template, $to, $vars); return true; };
CustomerCloudFulfillment::$refund_stand_in = function ($line, $note) { throw new RuntimeException('card network down'); };
$threw_refund = '';
try { CustomerCloudFulfillment::refuse_held($c1, 1); } catch (RuntimeException $e) { $threw_refund = $e->getMessage(); }
$c1->load();
check(strpos($threw_refund, 'still on the board') !== false && empty($c1->get('cvp_delete_time')) && (string)$c1->get('cvp_status') === 'held'
	&& $refused_mail === array(), 'a refund that cannot be made stops Refuse: the order stays, nobody is told', $threw_refund);
CustomerCloudFulfillment::$refund_stand_in = function ($line, $note) use (&$refund_calls) { $refund_calls[] = (int)$line->key; return 9.99; };
$c1_lines = CustomerCloudFulfillment::site_lines($c1);
$refusal = CustomerCloudFulfillment::refuse_held($c1, 1);
CustomerCloudFulfillment::$refund_stand_in = null;
EmailSender::$capture = null;
$c1->load();
check(!empty($c1->get('cvp_delete_time')), 'Refuse takes it off the board');
check(count($c1_lines) >= 1 && count($refund_calls) === count($c1_lines) && abs($refusal['refunded'] - 9.99 * count($c1_lines)) < 0.001,
	'every line bought for the site is refunded', json_encode(array($refund_calls, $refusal)));
check($refusal['emailed'] && count($refused_mail) === 1 && $refused_mail[0][0] === 'hosting_order_refused'
	&& strpos((string)$refused_mail[0][2]['refund_amount'], '9.99') !== false,
	'and the buyer is emailed what was refunded', json_encode($refused_mail));
$threw = false;
try { CustomerCloudFulfillment::approve_held($l1, 1); } catch (RuntimeException $e) { $threw = true; }
check($threw, 'only a held order can be approved');
check(SmActionLevels::level('index', 'approve_held_provision') === 10 && SmActionLevels::level('index', 'refuse_held_provision') === 10,
	'approving and refusing a held order is a superadmin decision');
$_SESSION['permission'] = 0;
$_SESSION['usr_user_id'] = (int)$buyer->key;

section('A site with a server to itself is bare metal, with its own mail server');
$r = ManagedSiteDraft::save_and_freeze(null, msp_post(array('cvp_domain' => 'msp-bare-' . bin2hex(random_bytes(3)) . '.com')), $buyer);
if ($r['row']) {
	harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $r['row']->key);
}
check($r['row'] && (string)$r['row']->get('cvp_docker_mode') === 'bare-metal' && !(bool)$r['row']->get('cvp_no_mail_server'),
	'a Managed setup is bare metal with its own mail server: it receives at its own domain', implode(' | ', $r['errors']));

section('The Dashboard shows a buyer their sites (walkthrough Q8)');
require_once(PathHelper::getIncludePath('includes/ProfileDashboardRegistry.php'));
harness_set_setting_mem('server_manager_offer_hosting', '1');
$panel = SmHosting::dashboard_section($buyer);
check($panel !== null && $panel->title === 'Your sites' && $panel->view_all_url === ManagedSiteDraft::SITES_URL
	&& count($panel->items) >= 1 && $panel->stat && $panel->stat->count >= 1,
	'a buyer with a site setup gets a Your sites panel that leads to Your Sites');
$states = array();
foreach ($panel ? $panel->items : array() as $it) { $states[] = (string)$it->subtitle; }
check($states && !array_diff($states, array_values(SmHosting::DASHBOARD_STATES)), 'each site says where it stands, in words',
	implode(' | ', $states));
$nobody = new User(NULL);
$nobody->key = 999999998;
check(SmHosting::dashboard_section($nobody) === null, 'an account with no site gets no panel');

section('A buyer who has not confirmed their email is told before they are locked out (walkthrough Q6)');
$fresh = new User(NULL);
$fresh->set('usr_email', 'msp-unconfirmed@example.com');
$fresh->key = 999999999;
$fresh->set('usr_is_activated', false);
harness_set_setting_mem('activation_required_login', '1');
check(SmHosting::email_unconfirmed($fresh), 'where sign-in needs a confirmed address, an unconfirmed buyer is told');
check(strpos(SmHosting::email_unconfirmed_line($fresh), 'msp-unconfirmed@example.com') !== false, 'with the address the link went to');
$fresh->set('usr_is_activated', true);
check(!SmHosting::email_unconfirmed($fresh), 'a confirmed buyer is told nothing');
$fresh->set('usr_is_activated', false);
harness_set_setting_mem('activation_required_login', '0');
check(!SmHosting::email_unconfirmed($fresh), 'nor anyone where sign-in does not need it');
$pending_row = new CustomerCloudProvision(NULL);
$pending_row->set('cvp_status', 'ready');
harness_set_setting_mem('activation_required_login', '1');
check(strpos(CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null), 'Confirm your email address') !== false,
	'the confirmation page says it under the line');
$fresh->set('usr_is_activated', true);
$pending_row->set('cvp_domain_source', 'register');
$reg_said = CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null);
check(stripos($reg_said, 'registrar') !== false && strpos($reg_said, 'within 15 days') !== false,
	'a buyer whose domain we register is told to expect the registrar\'s email', $reg_said);
check(stripos($reg_said, 'no DNS records for you to add') !== false && stripos($reg_said, 'lists the DNS records') === false,
	'and that there is no DNS to add, with nothing about the other case', $reg_said);
$pending_row->set('cvp_domain_source', 'own');
$pending_row->set('cvp_domain', 'msp-own.example');
$own_said = CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null);
check(stripos($own_said, 'registrar') === false && strpos($own_said, 'DNS records to add where msp-own.example is registered') !== false
	&& strpos($own_said, 'msp-own.example is being built now') !== false,
	'a buyer who brought their own domain is told their one step, and nothing about a registrar', $own_said);
check(stripos($own_said, 'licence') === false, 'no licence is mentioned where none was bought');
$pending_row->set('cvp_license_choice', array_key_first(BusinessLicense::KINDS));
$lic_said = CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null);
check(strpos($lic_said, 'Your licence:') !== false, 'a licence bought with the site is named on the confirmation', $lic_said);
$pending_row->set('cvp_license_choice', 'free');
check(stripos(CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null), 'Your licence:') === false,
	'a free licence is not');
$pending_row->set('cvp_license_choice', BusinessLicense::HELD_PREFIX . '7');
check(strpos(CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null), 'licence you already own covers this site') !== false,
	'a licence already owned is named as the one covering the site');
$pending_row->set('cvp_license_choice', 'free');
$pending_row->set('cvp_status', 'held');
$held_said = CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null);
check(strpos($held_said, 'a person here needs to look at this order') !== false && stripos($held_said, 'being built now') === false
	&& stripos($held_said, 'admin password') === false,
	'an order held for a person says so, and nothing about a build that has not started', $held_said);
$fresh->set('usr_is_activated', false);
check(strpos(CustomerCloudFulfillment::after_purchase_message($pending_row, $fresh, null), 'Confirm your email address') !== false,
	'a held order still tells an unconfirmed buyer to confirm their email');
$pending_row->set('cvp_status', 'ready');

section('The hosting emails end with this site\'s name and support address');
$gv = Globalvars::get_instance();
$closing = SmHosting::buyer_mail_closing();
$support = SmHosting::support_email();
check($support === '' ? strpos($closing, 'Questions?') === false : strpos($closing, 'write to ' . htmlspecialchars($support) . '.') !== false,
	'the address is the one the buyer\'s own sites page gives, left out where none is set', $closing);
check(strpos(html_entity_decode($closing, ENT_QUOTES), trim((string)$gv->get_setting('site_name'))) !== false
	&& strpos(SmHosting::buyer_mail_closing(false), '<') === false, 'and it is from this site, by name', $closing);
foreach (array('includes/JobResultProcessor.php', 'includes/provisioning/PollHostingOrders.php', 'includes/provisioning/ProvisionCustomerCloud.php') as $file) {
	check(!preg_match('/support@getjoinery|Get Joinery Team/', (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/' . $file))),
		'no email written in ' . basename($file) . ' sends its reader to another company');
}

section('The hosting emails are sent from an address this site can send from');
list($sender_email, $sender_name) = SmHosting::buyer_mail_sender();
$welcome_set = trim((string)$gv->get_setting('server_manager_provisioning_welcome_from_email'));
$site_default = trim((string)$gv->get_setting('defaultemail'));
if ($welcome_set !== '') {
	check($sender_email === $welcome_set, 'the welcome address, when one is set');
} elseif ($site_default !== '') {
	check($sender_email === $site_default, 'with no welcome address set, the site\'s own default sender, never a fixed address of ours',
		$sender_email);
} else {
	check($sender_email !== '', 'a sender is always named');
}
check($sender_name !== '', 'and a sender name');

harness_finish();
