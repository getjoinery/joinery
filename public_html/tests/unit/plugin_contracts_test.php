<?php
/** @joinery-test
 * name: plugin_contracts
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: includes/PluginContracts.php, contracts.json, data/seo_page_metadata_class.php, includes/EntityPhotoRegistry.php, includes/TierGatedContentRegistry.php, includes/ProfileDashboardRegistry.php, includes/AccessGateRegistry.php, includes/AdminEntityPanelRegistry.php, includes/AdminUserPanelRegistry.php, includes/RecipientGroupProviderRegistry.php, includes/MessageContextRegistry.php, includes/ContactPreferencesRegistry.php, includes/SignupFieldRegistry.php, includes/PublicPageBase.php, includes/SiteLinkRegistry.php, includes/RequestWords.php, public_html/plugins/**plugin.json, public_html/plugins/server_manager/includes/**.php
 */
/**
 * What a plugin implements, declared under "contracts" in plugin.json.
 *
 * Core declares its contracts in contracts.json; PluginContracts reads each
 * plugin's block without running the plugin. Proven against the real tree
 * (every declaration is well formed, every plugin's block passes, the search
 * metadata registry lists exactly what the manifests declare, and no plugin
 * registers a type by running code) and against a stand-in plugins directory
 * of hand-made manifests, one refusal at a time.
 *
 * Run: php tests/run.php --filter=plugin_contracts
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// ---------------------------------------------------------------------------
section('contracts.json: every declaration is well formed');

PluginContracts::resetForTests();
$raw = json_decode((string)file_get_contents(PathHelper::getIncludePath('contracts.json')), true);
check(is_array($raw), 'contracts.json parses');
$declared = PluginContracts::declared();
foreach ((array)$raw as $name => $declaration) {
	if ($name[0] === '_') continue;
	$problems = PluginContracts::declarationErrors($name, $declaration);
	check($problems === array(), "contract '{$name}' is well formed", json_encode($problems));
	check(isset($declared[$name]), "contract '{$name}' is declared to the reader");
}
check(($declared['entity_photo']['status'] ?? '') === 'internal' && ($declared['tier_gated_content']['status'] ?? '') === 'internal',
	'photo types and tier-gated content are contracts for our own plugins');
check(isset($declared['seo_entity']) && $declared['seo_entity']['status'] === 'alpha'
	&& $declared['seo_entity']['unique'] === 'type', 'search metadata is a contract, alpha, one plugin per type');

// ---------------------------------------------------------------------------
section('the real tree: every plugin block passes, and search metadata reads it');

$plugin_dir = PathHelper::getIncludePath('plugins');
$declared_types = array();
foreach (array_keys(harness_plugin_manifests($plugin_dir)) as $path) {
	$plugin = basename(dirname($path));
	$data = json_decode((string)file_get_contents($path), true);
	if (!is_array($data) || !isset($data['contracts'])) continue;
	$errors = PluginContracts::errorsFor($plugin);
	check($errors === array(), "{$plugin}'s contracts block passes the check", json_encode($errors));
	foreach ((array)($data['contracts']['seo_entity'] ?? array()) as $entry) {
		$declared_types[$entry['type']] = $plugin;
	}
}
check(count($declared_types) === 8, 'the tree declares eight search metadata types in six plugins', json_encode($declared_types));
check(array_keys($declared_types) == array_unique(array_keys($declared_types))
	&& count(array_unique(array_values($declared_types))) === 6, 'in six plugins', json_encode($declared_types));

$types = SeoPageMetadata::entity_classes();
check(isset($types['video']) && $types['video']['class'] === 'Video', "core's own type is registered in code");
foreach ($declared_types as $type => $plugin) {
	if (PluginHelper::isPluginActive($plugin)) {
		check(isset($types[$type]) && class_exists($types[$type]['class']) && class_exists($types[$type]['multi']),
			"{$type} is known from {$plugin}'s manifest on the command line, and its classes resolve", json_encode($types[$type] ?? null));
		check(isset($types[$type]) && array_keys($types[$type]) === array('class', 'multi', 'namespace', 'admin_edit_url', 'og_type'),
			"{$type} carries the registry's five facts", json_encode($types[$type] ?? null));
	} else {
		check(!isset($types[$type]), "{$type} is not known while {$plugin} is off");
	}
}
$from_plugins = array_diff(array_keys($types), array('video'));
foreach ($from_plugins as $type) {
	check(isset($declared_types[$type]), "{$type} comes from a manifest, not from running code");
}

// That no plugin registers one by running code is tests/unit/plugin_registers_by_declaring_test.php.

// ---------------------------------------------------------------------------
section('the real tree: photo types and tier-gated content read the manifests');

$photo_types = array('mailing_list' => array('email_lists', 'MailingList'), 'post' => array('joinery_blog', 'Post'),
	'product' => array('store', 'Product'), 'event' => array('event_manager', 'Event'),
	'location' => array('event_manager', 'Location'), 'page' => array('joinery_pages', 'Page'));
check(EntityPhotoRegistry::get('user') === array('class' => 'User'), "core's own photo type is registered in code");
foreach ($photo_types as $type => list($plugin, $class)) {
	if (PluginHelper::isPluginActive($plugin)) {
		check(EntityPhotoRegistry::get($type) === array('class' => $class) && class_exists($class),
			"photo type {$type} is known from {$plugin}'s manifest on the command line", json_encode(EntityPhotoRegistry::get($type)));
	} else {
		check(!EntityPhotoRegistry::has($type), "photo type {$type} is not known while {$plugin} is off");
	}
}
check(!EntityPhotoRegistry::has('no_such_type'), 'a type nobody registered is not known');

// What each plugin handed the registry as strings before; the model now names the same.
$gated = array('Forum categories' => array('forum', 'fcg_forum_categories', 'fcg_tier_min_level', 'fcg_delete_time'),
	'Posts' => array('joinery_blog', 'pst_posts', 'pst_tier_min_level', 'pst_delete_time'),
	'Products' => array('store', 'pro_products', 'pro_tier_min_level', 'pro_delete_time'),
	'Events' => array('event_manager', 'evt_events', 'evt_tier_min_level', 'evt_delete_time'),
	'Pages' => array('joinery_pages', 'pag_pages', 'pag_tier_min_level', 'pag_delete_time'));
$by_label = array();
foreach (TierGatedContentRegistry::all() as $info) $by_label[$info['label']] = $info;
check(($by_label['Files']['table'] ?? '') === 'fil_files' && ($by_label['Files']['level_column'] ?? '') === 'fil_tier_min_level'
	&& ($by_label['Videos']['table'] ?? '') === 'vid_videos' && ($by_label['Videos']['delete_column'] ?? '') === 'vid_delete_time',
	"core's files and videos are gated content, their table and columns read from the model", json_encode(array_keys($by_label)));
foreach ($gated as $label => list($plugin, $table, $level_column, $delete_column)) {
	if (PluginHelper::isPluginActive($plugin)) {
		$info = $by_label[$label] ?? array();
		check(($info['table'] ?? '') === $table && ($info['level_column'] ?? '') === $level_column && ($info['delete_column'] ?? '') === $delete_column,
			"{$label}: the model names the table and columns {$plugin} used to hand over", json_encode($info));
	} else {
		check(!isset($by_label[$label]), "{$label} is not gated content while {$plugin} is off");
	}
}
$counts = TierGatedContentRegistry::countAt(2147483000);
check($counts === array(), 'the count runs against every type and finds nothing at a level no tier has', json_encode($counts));

TierGatedContentRegistry::register('Not a model', 'PathHelper');
TierGatedContentRegistry::register('No such class', 'NoSuchClass' . getmypid());
TierGatedContentRegistry::register('No tier column', 'User');
$labels = array_column(TierGatedContentRegistry::all(), 'label');
check(!in_array('Not a model', $labels, true) && !in_array('No such class', $labels, true) && !in_array('No tier column', $labels, true)
	&& in_array('Files', $labels, true),
	'a class that is not a model, does not exist or has no tier column is left out; the rest stay', json_encode($labels));
TierGatedContentRegistry::resetCache();
TierGatedContentRegistry::registerCoreDefaults();

$threw = 0;
try { TierGatedContentRegistry::register('Old form', 'usr_users', 'usr_permission', 'usr_delete_time'); } catch (LogicException $ex) { $threw++; }
try { EntityPhotoRegistry::register('old_form', 'Old', 'plugins/old/data/olds_class.php'); } catch (LogicException $ex) { $threw++; }
check($threw === 2 && !EntityPhotoRegistry::has('old_form') && !in_array('Old form', array_column(TierGatedContentRegistry::all(), 'label'), true),
	'the call an older plugin makes, with table and column names or a file path, is refused');

// ---------------------------------------------------------------------------
section('the real tree: member dashboard sections read the manifests');

$sections = array('boards_cards_due' => 'boards', 'mailing_lists' => 'email_lists', 'upcoming_events' => 'event_manager',
	'pending_surveys' => 'event_manager', 'your_sites' => 'server_manager', 'recent_orders' => 'store', 'subscriptions' => 'store');
$providers = ProfileDashboardRegistry::providers();
$expected_order = array();
foreach ($sections as $id => $plugin) {
	if (PluginHelper::isPluginActive($plugin)) {
		$expected_order[] = $id;
		check(isset($providers[$id]) && is_callable($providers[$id]), "section {$id} is known from {$plugin}'s manifest on the command line, and can be called",
			json_encode($providers[$id] ?? null));
	} else {
		check(!isset($providers[$id]), "section {$id} is not known while {$plugin} is off");
	}
}
check(array_keys($providers) === $expected_order, 'sections come in the order the route files used to register them: by plugin, then as listed',
	json_encode(array_keys($providers)));
ProfileDashboardRegistry::register('test_double', function ($user) { return null; });
check(array_keys(ProfileDashboardRegistry::providers())[0] === 'test_double', 'a test can still stand a section in by code');
ProfileDashboardRegistry::resetCache();

// ---------------------------------------------------------------------------
section('the real tree: access gates and admin panels read the manifests');

$gates = array('forum_post' => array('forum', 'ForumAttachmentGate'), 'boards_board' => array('boards', 'BoardsAttachmentGate'),
	'messenger_conversation' => array('messenger', 'MessengerAttachmentGate'), 'event_registration' => array('event_manager', 'EventRegistrationGate'));
foreach ($gates as $key => list($plugin, $class)) {
	$gate = AccessGateRegistry::get($key);
	if (PluginHelper::isPluginActive($plugin)) {
		check($gate instanceof $class && $gate->key() === $key, "gate {$key} is known from {$plugin}'s manifest on the command line", $gate ? get_class($gate) : 'null');
		check(AccessGateRegistry::userMayAccess($key, 2147483000, null) === false, "gate {$key} is asked, and refuses a signed-out visitor a record that does not exist");
	} else {
		check($gate === null && AccessGateRegistry::userMayAccess($key, 1, 1) === false, "gate {$key} is unknown while {$plugin} is off, so it denies");
	}
}
check(AccessGateRegistry::userMayAccess('no_such_gate', 1, 1) === false, 'a record gated on a provider nobody declares is denied');
check(AccessGateRegistry::userMayAccess('', 1, null) === true && AccessGateRegistry::userMayAccess(null, 1, null) === true, 'an ungated record is open');

$panel_ids = function (string $type) { return array_map(function ($p) { return get_class($p); }, AdminEntityPanelRegistry::panels($type)); };
$expect_user = array();
foreach (array('email_lists' => array('MailingListsUserPanel'), 'event_manager' => array('EventsPanel'), 'store' => array('OrdersPanel', 'SubscriptionsPanel')) as $plugin => $classes) {
	if (PluginHelper::isPluginActive($plugin)) $expect_user = array_merge($expect_user, $classes);
}
check($panel_ids('user') === $expect_user && $panel_ids('user') === array_map('get_class', AdminUserPanelRegistry::panels()),
	'the user page gets its panels from the manifests, in the order the route files used to register them', json_encode($panel_ids('user')));
if (PluginHelper::isPluginActive('email_lists')) {
	check($panel_ids('group') === array('CampaignsToGroupPanel'), 'the group page gets the campaigns panel', json_encode($panel_ids('group')));
	check($panel_ids('event') === array('CampaignsToRegistrantsPanel', 'CampaignsToWaitingListPanel'), 'the event page gets its two, in listed order', json_encode($panel_ids('event')));
	$ids = array_map(function ($p) { return $p->id(); }, array_merge(AdminEntityPanelRegistry::panels('group'), AdminEntityPanelRegistry::panels('event')));
	check($ids === array('campaigns_to_group', 'campaigns_to_event', 'campaigns_to_event_waiting_list'), 'each under the id it had before', json_encode($ids));
}
check($panel_ids('no_such_entity') === array(), 'a page nobody declared a panel for gets none');

// ---------------------------------------------------------------------------
section('the real tree: audiences, the message label, the two forms and the header read the manifests');

foreach (array('mailing_list' => array('email_lists', 'MailingListRecipientProvider'), 'event' => array('event_manager', 'EventRecipientProvider'),
	'event_waiting_list' => array('event_manager', 'EventWaitingListRecipientProvider')) as $key => list($plugin, $class)) {
	$provider = RecipientGroupProviderRegistry::get($key);
	check(PluginHelper::isPluginActive($plugin) ? ($provider instanceof $class) : ($provider === null),
		"audience {$key} is known exactly while {$plugin} is on", $provider ? get_class($provider) : 'null');
}
check(RecipientGroupProviderRegistry::get('group') instanceof GroupRecipientProvider && RecipientGroupProviderRegistry::get('user') instanceof UserRecipientProvider,
	"core's two audiences are still core's");
$keys = array_map(function ($p) { return $p->key(); }, RecipientGroupProviderRegistry::all());
check(array_slice($keys, 0, 2) === array('group', 'user') && count($keys) === count(array_unique($keys)), "core's come first and no key is listed twice", json_encode($keys));
check(PluginContracts::declared()['email_audience']['reserved'] === array('group', 'user'), "core's two audience keys are reserved: a plugin may not declare them");

if (PluginHelper::isPluginActive('event_manager')) {
	check(MessageContextRegistry::resolve('event', 2147483000) === null, 'a message about an event that is gone gets no label, and nothing throws');
}
check(MessageContextRegistry::resolve('no_such_type', 1) === null, 'a context type nobody declares gets no label');
check(PluginContracts::callableOf(array('_plugin' => 'x', 'class' => 'PluginContracts', 'method' => 'no_such_method')) === null
	&& PluginContracts::callableOf(array('_plugin' => 'x', 'class' => 'NoSuchClassAtAll', 'method' => 'm')) === null,
	'an entry whose method cannot be called gives no callable');
check(PluginContracts::callableOf(array('class' => 'PluginContracts', 'method' => 'declared')) === array('PluginContracts', 'declared'), 'and one that can gives the pair');

if (PluginHelper::isPluginActive('email_lists')) {
	check(ContactPreferencesRegistry::hasSections(), 'the contact preferences page has its mailing-list section with nothing registered in code');
	foreach (array('contact_preferences_section' => array('render', 'save'), 'signup_field' => array('render', 'handle')) as $contract => $fields) {
		foreach (PluginContracts::entries($contract) as $entry) {
			foreach ($fields as $field) {
				check(PluginContracts::callableOf($entry, $field) !== null, "{$contract} {$entry['id']}: {$entry['class']}::{$entry[$field]} can be called");
			}
		}
	}
}
if (PluginHelper::isPluginActive('store')) {
	$cart = PluginContracts::entries('header_menu_item');
	check(count($cart) === 1 && $cart[0]['key'] === 'cart' && PluginContracts::callableOf($cart[0]) === array('StoreHeaderMenu', 'cart'), 'the store declares the header cart');
	$got = StoreHeaderMenu::cart(null);
	check(is_array($got) && isset($got['count'], $got['link'], $got['has_items']), 'and it answers with what themes read', json_encode($got));
}

// ---------------------------------------------------------------------------
section('the real tree: fulfilment, reports, menu counts, tracking and checkout requirements read the manifests');

$active = function (array $by_plugin): array {
	$out = array();
	foreach ($by_plugin as $plugin => $values) {
		if (PluginHelper::isPluginActive($plugin)) $out = array_merge($out, $values);
	}
	sort($out);
	return $out;
};
$sorted = function (array $values): array { sort($values); return $values; };

if (PluginHelper::isPluginActive('store')) {
	check(isset(PluginContracts::ownedBy('store')['store.fulfillment']) && PluginContracts::declarationOf('store.checkout_requirement') !== null,
		'the store declares the contracts it owns in its own plugin.json');
	$keys = array();
	foreach (FulfillmentRegistry::all() as $provider) $keys[] = $provider->key();
	check($sorted($keys) === $active(array('event_manager' => array('event_registration'),
		'server_manager' => array('customer_cloud', 'joinery_services', 'hosted_ai_credit'))),
		'every declared fulfilment provider is read, under the key it answers', json_encode($keys));
	check(AbstractProductRequirement::has('NewsletterSignupRequirement') === PluginHelper::isPluginActive('email_lists')
		&& AbstractProductRequirement::has('FullNameRequirement') && !AbstractProductRequirement::has('PathHelper'),
		'a checkout requirement another plugin declares is known beside the store\'s own');
	if (PluginHelper::isPluginActive('email_lists')) {
		check(AbstractProductRequirement::createInstance('NewsletterSignupRequirement', array()) instanceof NewsletterSignupRequirement,
			'and is made by name, with no file path given');
		// The product edit page draws its checkboxes from this list, and a save
		// removes every requirement that was not offered.
		$offered = AbstractProductRequirement::getGrouped()['system'];
		check(isset($offered['NewsletterSignupRequirement']) && isset($offered['FullNameRequirement']) && !isset($offered['QuestionRequirement']),
			'and is offered on the product edit page beside the store\'s own', json_encode(array_keys($offered)));
	}
} else {
	check(PluginContracts::entries('store.fulfillment') === array(), 'with the store off, nothing implements its contracts');
}

check(array_keys(ContentReportRegistry::all()) === $active(array('forum' => array('forum_post'))),
	'every declared report handler is read, under the type it answers', json_encode(array_keys(ContentReportRegistry::all())));

$slugs = array();
foreach (PluginContracts::entries('admin_menu_count') as $entry) {
	$slugs[] = $entry['slug'];
	$counter = PluginContracts::callableOf($entry);
	check($counter !== null && is_int($counter()), "menu count {$entry['slug']}: {$entry['class']}::{$entry['method']} answers a number");
}
check($sorted($slugs) === $active(array('forum' => array('forum-admin-held'), 'server_manager' => array('server-manager-incidents'),
	'support_desk' => array('support-desk'))), 'every declared menu count is read', json_encode($slugs));
AdminMenuCounts::register('harness-declared-test', function () { return 4; });
check((AdminMenuCounts::all()['harness-declared-test'] ?? null) === 4, 'a counter registered in code is still counted');
AdminMenuCounts::resetForTests();

Tracking::resetForTests(true);
check($sorted(array_keys(array_diff_key(Tracking::sources(), Tracking::CORE_SOURCES))) === $active(array('bug_reports' => array('bug_reports.fault', 'bug_reports.report'),
	'server_manager' => array('server_manager.incident'))), 'every declared tracking source is read', json_encode(Tracking::sources()));
check(array_slice(array_keys(Tracking::sources()), 0, count(Tracking::CORE_SOURCES)) === array_keys(Tracking::CORE_SOURCES),
	'core\'s own tracking sources are read before them', json_encode(array_keys(Tracking::sources())));
check($sorted(PluginContracts::declarationOf('tracking_source')['reserved']) === $sorted(array_keys(Tracking::CORE_SOURCES)),
	'contracts.json reserves exactly the keys core\'s sources hold', json_encode(PluginContracts::declarationOf('tracking_source')['reserved']));
check(array_keys(Tracking::trackers()) === $active(array('boards' => array('boards.card'))), 'every declared tracker is read', json_encode(Tracking::trackers()));
Tracking::resetForTests();
check(Tracking::sources() === array() && Tracking::trackers() === array(), 'a test that resets Tracking sees only what it stands up');
Tracking::resetForTests(true);
$before = Tracking::sources();
Tracking::source('harness.pc_made_up', array('label' => 'Made up'));
PluginHelper::forgetActiveSet();
$now = Tracking::sources();
$want = $before + array('harness.pc_made_up' => 'Made up');
ksort($now); ksort($want);
check($now === $want,
	'when the active plugins change, the declared ones are read again and what code registered stays', json_encode(Tracking::sources()));
Tracking::resetForTests(true);

// ---------------------------------------------------------------------------
section('the real tree: the registries of WP4 read the manifests');

if (PluginHelper::isPluginActive('forum')) {
	check((SpaceAccess::types()['forum_category'] ?? null) === 'ForumCategory' && SpaceAccess::resolve('forum_category:999999999') === null,
		'the forum\'s space type is read from its manifest');
}
check(SetupSteps::interruptExempt('/support_desk/ask') === PluginHelper::isPluginActive('support_desk')
	&& SetupSteps::interruptExempt('/profile/server_manager') === PluginHelper::isPluginActive('server_manager')
	&& SetupSteps::interruptExempt('/profile/server_manager/any/page') === PluginHelper::isPluginActive('server_manager')
	&& SetupSteps::interruptExempt('/services/authorize') === PluginHelper::isPluginActive('server_manager'),
	'a quiet page given as a path, and one given with /*, are left alone while their plugin is active');
if (PluginHelper::isPluginActive('store')) {
	$store_quiet = true;
	foreach (array(array('cart', 'cart'), array('cart', 'checkout'), array('cart', 'charge'), array('cart', 'confirm'),
		array('account', 'subscriptions'), array('account', 'billing')) as $pair) {
		$store_quiet = $store_quiet && SetupSteps::interruptExempt(PluginAreas::pagePath('store', $pair[0], $pair[1]));
	}
	check($store_quiet && !SetupSteps::interruptExempt(PluginAreas::pagePath('store', 'cart', 'clear'))
		&& !SetupSteps::interruptExempt(PluginAreas::pagePath('store', 'account', 'orders')),
		'a quiet page given as an area and a page is left alone at the word the site gave the area, and its neighbours are not');
	$sells = TierBilling::sellsTiers();
	TierOfferRegistry::forget();
	check(TierOfferRegistry::hasProvider() === $sells, 'the store is the offers provider exactly while it sells tiers', json_encode($sells));
	$vars = EmailTemplateVars::merge('subscription_cancelled', array());
	check(isset($vars['subscriptions_url'], $vars['billing_url']) && EmailTemplateVars::merge('no_such_template_wp4', array()) === array()
		&& EmailTemplateVars::merge('subscription_cancelled', array('billing_url' => 'mine'))['billing_url'] === 'mine',
		'the subscription templates get their links from the manifest, another template gets none, and the sender\'s value wins');
}
check(in_array('mailbox_attention', AdminNotices::names(), true) === PluginHelper::isPluginActive('mailbox')
	&& array_slice(AdminNotices::names(), 0, count(AdminNotices::coreNames())) === AdminNotices::coreNames(),
	'the mailbox notice is read from its manifest, after core\'s');
$reserved_notices = PluginContracts::declarationOf('admin_notice')['reserved'];
check($sorted($reserved_notices) === $sorted(AdminNotices::coreNames()), 'contracts.json reserves exactly the names core\'s notices hold',
	json_encode(array_merge(array_diff($reserved_notices, AdminNotices::coreNames()), array_diff(AdminNotices::coreNames(), $reserved_notices))));
if (PluginHelper::isPluginActive('office_editor')) {
	$block = json_decode(file_get_contents(PathHelper::getIncludePath('plugins/office_editor/plugin.json')), true)['contracts'];
	check($block['drive_opener'][0]['extensions'] === OfficeEditor::EXTENSIONS, 'the opener lists exactly the extensions the editor opens',
		json_encode(array_merge(array_diff($block['drive_opener'][0]['extensions'], OfficeEditor::EXTENSIONS), array_diff(OfficeEditor::EXTENSIONS, $block['drive_opener'][0]['extensions']))));
	$creator_keys = array();
	foreach (PluginContracts::entries('drive_creator') as $entry) $creator_keys[] = $entry['key'] . ':' . json_encode($entry['params'] ?? null);
	check($creator_keys === array('office_document:{"kind":"document"}', 'office_spreadsheet:{"kind":"spreadsheet"}', 'office_presentation:{"kind":"presentation"}')
		&& PluginContracts::callableOf(PluginContracts::entries('drive_opener')[0], 'url') === array('OfficeEditor', 'openerUrl'),
		'Drive reads the editor\'s opener and its three creators', json_encode($creator_keys));
}
if (PluginHelper::isPluginActive('server_manager')) {
	$sources = IncidentSources::all();
	$in_folder = glob(PathHelper::getIncludePath('plugins/server_manager/includes/incident_sources') . '/*.php');
	check(count($sources) === count($in_folder) && count($sources) >= 42 && isset($sources['plane:site_down'])
		&& glob(PathHelper::getIncludePath('plugins/server_manager/includes') . '/IncidentSource[A-Z]*.php') !== array(),
		'every class file in the incident sources folder is a source, and the interfaces stay outside it',
		count($sources) . ' sources, ' . count($in_folder) . ' files');
	$counters = array();
	foreach (PluginContracts::entries('joinery_ai.usage_counter') as $entry) $counters[] = $entry['name'];
	check($counters === (PluginHelper::isPluginActive('joinery_ai') ? array('incident_analysis') : array()),
		'incident analysis counts its tokens toward the AI ceiling while Joinery AI is active', json_encode($counters));
	$facts = array();
	foreach (PluginContracts::entries('user_facts') as $entry) {
		if ($entry['_plugin'] === 'server_manager') $facts[] = $entry['class'] . '::' . $entry['method'] . ' for ' . implode(',', $entry['audiences']);
	}
	check($facts === array('SmHosting::user_facts for self'),
		'a buyer\'s sites are listed as user facts, for the self audience only', json_encode($facts));
}
foreach (array('forum', 'store', 'support_desk', 'office_editor') as $no_bootstrap) {
	check(!is_file(PathHelper::getIncludePath("plugins/{$no_bootstrap}/includes/bootstrap.php"))
		&& !isset(json_decode(file_get_contents(PathHelper::getIncludePath("plugins/{$no_bootstrap}/plugin.json")), true)['bootstrap']),
		"{$no_bootstrap} has no bootstrap file and names none");
}

section('the real tree: site links and the coupon word read the manifests');

$offered = array();
foreach (PluginContracts::entries('site_link') as $entry) {
	$offered[] = $entry['role'] . '/' . $entry['key'];
	check(PluginContracts::callableOf($entry) !== null, "site link {$entry['role']}/{$entry['key']}: {$entry['class']}::{$entry['method']} can be called");
}
$want = array();
foreach (array('email_lists' => array('newsletter_signup/email_lists'), 'joinery_blog' => array('homepage/joinery_blog', 'suggested_page/blog'),
	'joinery_calls' => array('call/joinery_calls'), 'joinery_sso' => array('sign_in_option/joinery_sso'), 'joinery_pages' => array('homepage/joinery_pages', 'menu_link/joinery_pages'),
	'store' => array('suggested_page/store_products')) as $plugin => $links) {
	if (PluginHelper::isPluginActive($plugin)) $want = array_merge($want, $links);
}
sort($offered); sort($want);
check($offered === $want, 'every link a route file used to offer is declared, under the same role and key', json_encode($offered));
SiteLinkRegistry::forget();
foreach (array('homepage', 'suggested_page', 'menu_link', 'newsletter_signup', 'call', 'sign_in_option', 'no_such_role') as $role) {
	$links = SiteLinkRegistry::links($role);
	$sound = true;
	foreach ($links as $link) { $sound = $sound && isset($link['label'], $link['url']) && $link['url'] !== ''; }
	check($sound, "role {$role} answers on the command line with sound links (" . count($links) . ')');
}
check(SiteLinkRegistry::links('no_such_role') === array() && SiteLinkRegistry::link('no_such_role') === null, 'a role nobody offers has no link');
SiteLinkRegistry::offer('suggested_page', 'blog', function () { return array('label' => 'Stand-in', 'url' => '/stand-in'); });
$labels = array_column(SiteLinkRegistry::links('suggested_page'), 'label');
check(in_array('Stand-in', $labels, true) && !in_array('Blog', $labels, true), 'an offer made in code holds its key over a declared one');
SiteLinkRegistry::forget();

// The word: called only when the address carries it, with its value, and never fatal.
if (PluginHelper::isPluginActive('store')) {
	$words = PluginContracts::entries('request_word');
	check(count($words) === 1 && $words[0]['word'] === 'coupon' && PluginContracts::callableOf($words[0]) === array('ShoppingCart', 'capture_coupon_word'),
		'the store declares the coupon word, and nothing else declares any');
}
check(PluginContracts::declared()['request_word']['unique'] === 'word', 'a word belongs to one plugin');
$words_dir = harness_scratch_dir('words');
mkdir("$words_dir/www_word/includes", 0770, true);
file_put_contents("$words_dir/www_word/includes/PcWordProbe.php", "<?php\nclass PcWordProbe {\n\tpublic static \$got = array();\n"
	. "\tpublic static function take(string \$value): void { self::\$got[] = \$value; echo 'printed'; }\n"
	. "\tpublic static function fail(string \$value): void { throw new RuntimeException('boom'); }\n}\n");
require_once("$words_dir/www_word/includes/PcWordProbe.php");
file_put_contents("$words_dir/www_word/plugin.json", json_encode(array('name' => 'www_word', 'contracts' => array('request_word' => array(
	array('word' => 'pcw_fail', 'class' => 'PcWordProbe', 'method' => 'fail'), array('word' => 'pcw', 'class' => 'PcWordProbe', 'method' => 'take'))))));
PluginContracts::useForTest($words_dir, array('www_word'));
check(PluginContracts::errorsFor('www_word', array()) === array() && count(PluginContracts::entries('request_word')) === 2, 'a stand-in plugin declares two words',
	implode('|', PluginContracts::errorsFor('www_word', array())));
$saved_get = $_GET;
$run = function (array $get) { $_GET = $get; ob_start(); RequestWords::run(); return ob_get_clean(); };
check($run(array()) === '' && $run(array('other' => '1')) === '' && PcWordProbe::$got === array(), 'a request that does not carry the word calls nothing');
check($run(array('pcw' => array('x'))) === '' && PcWordProbe::$got === array(), 'a word sent as a list is not handed over');
check($run(array('pcw_fail' => '1', 'pcw' => 'SPRING')) === '' && PcWordProbe::$got === array('SPRING'),
	'a request that carries it gets the method called once with the value; what it prints is dropped, and another word that throws does not stop it', json_encode(PcWordProbe::$got));
$_GET = $saved_get;
PluginContracts::useForTest(null);

// ---------------------------------------------------------------------------
section('a stand-in plugins directory: the refusals, one by one');

$dir = harness_scratch_dir('plugin_contracts') . '/' . bin2hex(random_bytes(4));
mkdir($dir, 0770, true);
$good = array('type' => 'thing', 'class' => 'AaaThing', 'multi' => 'MultiAaaThing', 'namespace' => 'things',
	'admin_edit_url' => '/plugins/aaa_good/admin/admin_thing?id=', 'og_type' => 'article');
$manifests = array(
	'aaa_good'      => array('contracts' => array('seo_entity' => array($good, array('type' => 'other', 'class' => 'AaaThing',
		'multi' => 'MultiAaaThing', 'namespace' => '{area:aaa_good.things}', 'admin_edit_url' => '/x?id=')))),
	'bbb_unknown'   => array('contracts' => array('no_such_contract' => array(array('a' => 'b')))),
	'ccc_missing'   => array('contracts' => array('seo_entity' => array(array('type' => 'ccc', 'class' => 'CccThing')))),
	'ddd_mistyped'  => array('contracts' => array('seo_entity' => array(
		array('type' => 7, 'class' => 'Not A Class', 'multi' => 'MultiDddThing', 'namespace' => '', 'admin_edit_url' => 'https://elsewhere.example/x'),
		array('type' => 'ddd', 'class' => 'DddThing', 'multi' => 'MultiDddThing', 'namespace' => 'ddd', 'admin_edit_url' => '//elsewhere.example/x'),
	))),
	'eee_noclass'   => array('contracts' => array('seo_entity' => array(array('type' => 'eee', 'class' => 'EeeMissing',
		'multi' => 'AaaThing', 'namespace' => 'eee', 'admin_edit_url' => '/x?id=')))),
	'fff_coreclass' => array('contracts' => array('seo_entity' => array(array('type' => 'fff', 'class' => 'PathHelper',
		'multi' => 'MultiFffThing', 'namespace' => 'fff', 'admin_edit_url' => '/x?id=')))),
	'ggg_clash'     => array('contracts' => array('seo_entity' => array(array('type' => 'thing', 'class' => 'GggThing',
		'multi' => 'MultiGggThing', 'namespace' => 'elsewhere', 'admin_edit_url' => '/g?id=')))),
	'hhh_reserved'  => array('contracts' => array('seo_entity' => array(array('type' => 'video', 'class' => 'HhhThing',
		'multi' => 'MultiHhhThing', 'namespace' => 'video', 'admin_edit_url' => '/h?id=')))),
	'iii_twice'     => array('contracts' => array('seo_entity' => array(
		array('type' => 'iii', 'class' => 'IiiThing', 'multi' => 'MultiIiiThing', 'namespace' => 'iii', 'admin_edit_url' => '/i?id='),
		array('type' => 'iii', 'class' => 'IiiThing', 'multi' => 'MultiIiiThing', 'namespace' => 'iii2', 'admin_edit_url' => '/i?id='),
	))),
	'jjj_extra'     => array('contracts' => array('seo_entity' => array(array('type' => 'jjj', 'class' => 'JjjThing',
		'multi' => 'MultiJjjThing', 'namespace' => 'jjj', 'admin_edit_url' => '/j?id=', 'file' => 'plugins/jjj/x.php')))),
	'kkk_list'      => array('contracts' => array(array('type' => 'kkk'))),
	'lll_notlist'   => array('contracts' => array('seo_entity' => array('type' => 'lll'))),
	'mmm_none'      => array(),
);
foreach ($manifests as $plugin => $manifest) {
	mkdir("$dir/$plugin/data", 0770, true);
	file_put_contents("$dir/$plugin/plugin.json", json_encode(array('name' => $plugin) + $manifest));
	$stem = ucfirst(substr($plugin, 0, 3));
	file_put_contents("$dir/$plugin/data/things_class.php",
		"<?php\nclass {$stem}Thing {}\nclass Multi{$stem}Thing {}\n" . ($plugin === 'fff_coreclass' ? "class PathHelper {}\n" : ''));
}
PluginContracts::useForTest($dir, array_keys($manifests));

check(PluginContracts::errorsFor('aaa_good', array()) === array(), 'a well-formed block passes', json_encode(PluginContracts::errorsFor('aaa_good', array())));
check(PluginContracts::errorsFor('mmm_none') === array(), 'a plugin with no block passes');
check(PluginContracts::errorsFor('no_such_plugin') === array(), 'a plugin that is not on disk has nothing to report');

$e = PluginContracts::errorsFor('bbb_unknown');
check(count($e) === 1 && strpos($e[0], "'no_such_contract': no such contract") !== false, 'a contract nobody declared is refused', json_encode($e));

$e = PluginContracts::errorsFor('ccc_missing');
check(count($e) === 3 && strpos(implode('|', $e), "'multi' is required") !== false && strpos(implode('|', $e), "'namespace' is required") !== false
	&& strpos(implode('|', $e), "'admin_edit_url' is required") !== false, 'each missing required field is refused; an optional one is not', json_encode($e));

$e = implode('|', PluginContracts::errorsFor('ddd_mistyped'));
check(strpos($e, "entry 1: 'type' must be a non-empty string") !== false, 'a text field that is not a string is refused', $e);
check(strpos($e, "entry 1: 'namespace' must be a non-empty string") !== false, 'an empty text field is refused', $e);
check(strpos($e, "entry 1: 'class' must be a class name") !== false, 'a class field that is not a class name is refused', $e);
check(strpos($e, "entry 1: 'admin_edit_url' must be a same-site address") !== false, 'an address on another site is refused', $e);
check(strpos($e, "entry 2: 'admin_edit_url' must be a same-site address") !== false, 'an address starting // is refused', $e);

$e = PluginContracts::errorsFor('eee_noclass');
check(count($e) === 2 && strpos($e[0], "class 'EeeMissing' is not declared in this plugin") !== false
	&& strpos($e[1], "'multi': class 'AaaThing' is not declared in this plugin") !== false,
	'a class the plugin does not have is refused, and so is another plugin\'s class', json_encode($e));

$e = PluginContracts::errorsFor('fff_coreclass');
check(count($e) === 1 && strpos($e[0], "class 'PathHelper' is also a core class") !== false, 'a class name core holds is refused', json_encode($e));

if (PluginHelper::isPluginActive('store')) {
	mkdir("$dir/nnn_borrowed/data", 0770, true);
	file_put_contents("$dir/nnn_borrowed/plugin.json", json_encode(array('name' => 'nnn_borrowed', 'contracts' => array('seo_entity' => array(
		array('type' => 'nnn', 'class' => 'Product', 'multi' => 'MultiNnnThing', 'namespace' => 'nnn', 'admin_edit_url' => '/n?id='))))));
	file_put_contents("$dir/nnn_borrowed/data/things_class.php", "<?php\nclass Product {}\nclass MultiNnnThing {}\n");
	PluginContracts::reset();
	$e = PluginContracts::errorsFor('nnn_borrowed', array());
	check(count($e) === 1 && strpos($e[0], "class 'Product' is also declared by active plugin 'store'") !== false,
		'a class name another active plugin holds is refused', json_encode($e));
}

$e = PluginContracts::errorsFor('ggg_clash');
check(count($e) === 1 && strpos($e[0], "'type' 'thing' is also declared by plugin 'aaa_good'") !== false,
	'a name another plugin holds is refused, naming the plugin', json_encode($e));
check(PluginContracts::errorsFor('ggg_clash', array('bbb_unknown')) === array()
	&& count(PluginContracts::errorsFor('ggg_clash', array('aaa_good'))) === 1,
	'a clash is judged against the plugins named (activation names the active ones)');

$e = PluginContracts::errorsFor('hhh_reserved');
check(count($e) === 1 && strpos($e[0], "core already holds 'type' 'video'") !== false, 'a name core holds is refused', json_encode($e));

$e = PluginContracts::errorsFor('iii_twice');
check(count($e) === 1 && strpos($e[0], "entry 2: 'type' 'iii' is listed twice") !== false, 'a name listed twice in one plugin is refused', json_encode($e));

$e = PluginContracts::errorsFor('jjj_extra');
check(count($e) === 1 && strpos($e[0], "unknown field 'file'") !== false, 'a field the contract does not have is refused', json_encode($e));

$e = PluginContracts::errorsFor('kkk_list');
check(count($e) === 1 && strpos($e[0], 'contracts must be an object') !== false, 'a contracts list (not an object) is refused', json_encode($e));
$e = PluginContracts::errorsFor('lll_notlist');
check(count($e) === 1 && strpos($e[0], 'must be a list of entries') !== false, 'a contract whose value is not a list is refused', json_encode($e));

// A field that names a method.
$method_contract = array('with_method' => array('summary' => 'x', 'status' => 'internal', 'unique' => 'id', 'fields' => array(
	'id' => array('kind' => 'text', 'required' => true), 'class' => array('kind' => 'class', 'required' => true),
	'method' => array('kind' => 'method', 'required' => true, 'of' => 'class'))));
mkdir("$dir/ooo_methods/includes", 0770, true);
file_put_contents("$dir/ooo_methods/includes/OooThing.php",
	"<?php\nclass OooThing {\n\tpublic static function good(\$u) {}\n\tstatic public function alsoGood(\$u) {}\n"
	. "\tpublic function notStatic(\$u) {}\n\tprivate static function hidden(\$u) {}\n}\n");
file_put_contents("$dir/ooo_methods/plugin.json", json_encode(array('name' => 'ooo_methods', 'contracts' => array('with_method' => array(
	array('id' => 'a', 'class' => 'OooThing', 'method' => 'good'),
	array('id' => 'b', 'class' => 'OooThing', 'method' => 'alsoGood'),
	array('id' => 'c', 'class' => 'OooThing', 'method' => 'notStatic'),
	array('id' => 'd', 'class' => 'OooThing', 'method' => 'hidden'),
	array('id' => 'e', 'class' => 'OooThing', 'method' => 'missing'),
	array('id' => 'f', 'class' => 'OooThing', 'method' => 'not a name'),
	array('id' => 'g', 'class' => 'OooMissing', 'method' => 'good'),
)))));
PluginContracts::useForTest($dir, array('ooo_methods'), $method_contract);
$e = PluginContracts::errorsFor('ooo_methods', array());
check(count($e) === 5, 'a public static method passes, written either way round; each other entry is refused once', json_encode($e));
$joined = implode('|', $e);
check(strpos($joined, "entry 3: 'method': 'OooThing' declares no public static method 'notStatic'") !== false
	&& strpos($joined, "entry 4: 'method': 'OooThing' declares no public static method 'hidden'") !== false
	&& strpos($joined, "entry 5: 'method': 'OooThing' declares no public static method 'missing'") !== false,
	'a method that is not static, not public or not there is refused', $joined);
check(strpos($joined, "entry 6: 'method' must be a method name") !== false, 'a method field that is not a name is refused', $joined);
check(strpos($joined, "entry 7: 'class': class 'OooMissing' is not declared") !== false && strpos($joined, 'entry 7: \'method\'') === false,
	'a method of a class the plugin does not have is reported once, as the missing class', $joined);
check(PluginContracts::declarationErrors('m', array('summary' => 'x', 'status' => 'internal', 'fields' => array(
		'method' => array('kind' => 'method', 'required' => true)))) !== array()
	&& PluginContracts::declarationErrors('m', array('summary' => 'x', 'status' => 'internal', 'fields' => array(
		'class' => array('kind' => 'text', 'required' => true), 'method' => array('kind' => 'method', 'required' => true, 'of' => 'class')))) !== array(),
	'a method field must say which class field it belongs to, and that field must be a class');

// A class field that must implement an interface.
$iface_contract = array('with_iface' => array('summary' => 'x', 'status' => 'internal', 'unique' => 'key', 'fields' => array(
	'key' => array('kind' => 'text', 'required' => true),
	'class' => array('kind' => 'class', 'required' => true, 'implements' => 'AccessGateProvider'))));
mkdir("$dir/ppp_iface/includes", 0770, true);
$gate_body = " {\n\tpublic function key(): string { return 'ppp'; }\n\tpublic function label(): string { return 'P'; }\n"
	. "\tpublic function options(): array { return array(); }\n\tpublic function userMayAccess(int \$u, int \$r): bool { return false; }\n}\n";
file_put_contents("$dir/ppp_iface/includes/PppGates.php", "<?php\nclass PppDirect implements AccessGateProvider" . $gate_body
	. "class PppChild extends PppDirect {}\nclass PppGrandchild extends PppChild {}\n"
	. "abstract class PppAbstract implements AccessGateProvider {}\nclass PppPlain {}\nclass PppOther implements Countable, ArrayAccess {}\n");
file_put_contents("$dir/ppp_iface/plugin.json", json_encode(array('name' => 'ppp_iface', 'contracts' => array('with_iface' => array(
	array('key' => 'a', 'class' => 'PppDirect'), array('key' => 'b', 'class' => 'PppChild'), array('key' => 'c', 'class' => 'PppGrandchild'),
	array('key' => 'd', 'class' => 'PppAbstract'), array('key' => 'e', 'class' => 'PppPlain'), array('key' => 'f', 'class' => 'PppOther'),
)))));
PluginContracts::useForTest($dir, array('ppp_iface'), $iface_contract);
$e = PluginContracts::errorsFor('ppp_iface', array());
$joined = implode('|', $e);
check(count($e) === 3, 'a class that implements the interface passes, itself or through a parent or a grandparent; the others are refused', $joined);
check(strpos($joined, "entry 4: 'class': class 'PppAbstract' is abstract") !== false, 'an abstract class is refused: nothing could be made of it', $joined);
check(strpos($joined, "entry 5: 'class': class 'PppPlain' does not implement AccessGateProvider") !== false
	&& strpos($joined, "entry 6: 'class': class 'PppOther' does not implement AccessGateProvider") !== false,
	'a class that implements nothing, or something else, is refused', $joined);
check(PluginContracts::declarationErrors('m', array('summary' => 'x', 'status' => 'internal', 'fields' => array(
		'a' => array('kind' => 'text', 'required' => true, 'implements' => 'AccessGateProvider')))) !== array(),
	"only a class field may say 'implements'");
$threw = false;
try { PluginContracts::instances('with_iface', 'key'); } catch (LogicException $ex) { $threw = true; }
check($threw, 'asking for objects of a field that names no interface throws');
// The stand-in classes are not loadable (the plugin is not really active): every entry is left out, none is fatal.
check(PluginContracts::instances('with_iface') === array(), 'a declared class that does not resolve is left out, and nothing throws');

// A gate declared under a key its class does not report: left out, so both keys deny.
if (PluginHelper::isPluginActive('forum')) {
	mkdir("$dir/qqq_wrongkey", 0770, true);
	file_put_contents("$dir/qqq_wrongkey/plugin.json", json_encode(array('name' => 'qqq_wrongkey', 'contracts' => array('access_gate' => array(
		array('key' => 'someone_elses_key', 'class' => 'ForumAttachmentGate'))))));
	PluginContracts::useForTest($dir, array('qqq_wrongkey'));
	check(AccessGateRegistry::get('someone_elses_key') === null && AccessGateRegistry::get(ForumAttachmentGate::KEY) === null
		&& AccessGateRegistry::userMayAccess('someone_elses_key', 1, 1) === false,
		'a gate declared under a key its class does not report answers for neither key: a gated record stays closed');
}
PluginContracts::useForTest($dir, array_keys($manifests));

// ---------------------------------------------------------------------------
section('the reader: what implements a contract');

$entries = PluginContracts::entries('seo_entity');
$by_type = array();
foreach ($entries as $entry) $by_type[$entry['type']][] = $entry['_plugin'];
check(array_keys($by_type) === array('thing', 'other', 'eee', 'fff', 'iii'),
	'entries come in plugin order then listed order, and an unusable entry is left out', json_encode(array_keys($by_type)));
check($by_type['thing'] === array('aaa_good'), 'of two active plugins holding one name, the first keeps it', json_encode($by_type['thing']));
check(!isset($by_type['video']), "a name core holds never comes from a plugin");
check(count($by_type['iii']) === 1, 'a name listed twice is one entry');
check(!isset($by_type['ccc']) && !isset($by_type['ddd']) && !isset($by_type['jjj']), 'a missing field, a mistyped field or a stray field leaves the entry out');

PluginContracts::useForTest($dir, array('ggg_clash', 'mmm_none'));
$entries = PluginContracts::entries('seo_entity');
check(count($entries) === 1 && $entries[0]['_plugin'] === 'ggg_clash' && $entries[0]['namespace'] === 'elsewhere',
	'only an active plugin implements anything', json_encode($entries));
PluginContracts::useForTest($dir, array());
check(PluginContracts::entries('seo_entity') === array(), 'no active plugin, no entries');

PluginContracts::useForTest($dir, null);
PluginContracts::useUnreadableActiveSetForTest(true);
check(PluginContracts::entries('seo_entity') === array(), 'while the active plugins cannot be read, nothing is implemented');
PluginContracts::useUnreadableActiveSetForTest(false);
PluginContracts::useForTest($dir, array('ggg_clash'));
check(count(PluginContracts::entries('seo_entity')) === 1, 'and that answer is not kept: the next ask reads again');

$threw = false;
try { PluginContracts::entries('no_such_contract'); } catch (LogicException $ex) { $threw = true; }
check($threw, 'asking for a contract nobody declared throws: a caller\'s mistake is loud');

$threw = '';
try {
	SeoPageMetadata::register_entity_class('old_form', 'Old', 'MultiOld', 'plugins/old/data/olds_class.php', 'old', '/plugins/old/admin/admin_old?id=', 'article');
} catch (LogicException $ex) { $threw = $ex->getMessage(); }
check(strpos($threw, 'contracts.seo_entity') !== false && !isset(SeoPageMetadata::entity_classes()['old_form']),
	'the seven-argument call an older plugin makes is refused, naming the fix', $threw);
$threw = false;
try { SeoPageMetadata::register_entity_class('old_form', 'Old', 'MultiOld', 'plugins/old/data/olds_class.php', 'old', '/x?id='); }
catch (LogicException $ex) { $threw = true; }
check($threw, 'and so is one that left the Open Graph type out');

check(PluginContracts::summaryFor('aaa_good') === array('seo_entity' => 'describes its pages for search engines')
	&& PluginContracts::summaryFor('mmm_none') === array() && PluginContracts::summaryFor('bbb_unknown') === array(),
	'a plugin\'s block reads as plain words, switched on or off');

// ---------------------------------------------------------------------------
section('a contract declaration that is not usable is refused');

$bad = array(
	'Bad-Name' => array('summary' => 'x', 'status' => 'alpha', 'fields' => array('a' => array('kind' => 'text', 'required' => true))),
	'no_summary' => array('status' => 'alpha', 'fields' => array('a' => array('kind' => 'text', 'required' => true))),
	'bad_status' => array('summary' => 'x', 'status' => 'done', 'fields' => array('a' => array('kind' => 'text', 'required' => true))),
	'bad_kind' => array('summary' => 'x', 'status' => 'alpha', 'fields' => array('a' => array('kind' => 'closure', 'required' => true))),
	'bad_unique' => array('summary' => 'x', 'status' => 'alpha', 'unique' => 'b', 'fields' => array('a' => array('kind' => 'text', 'required' => true))),
	'stray' => array('summary' => 'x', 'status' => 'alpha', 'runs' => 'code', 'fields' => array('a' => array('kind' => 'text', 'required' => true))),
	'fine' => array('summary' => 'x', 'status' => 'internal', 'fields' => array('a' => array('kind' => 'bool', 'required' => false))),
);
foreach ($bad as $name => $declaration) {
	$problems = PluginContracts::declarationErrors($name, $declaration);
	check(($problems === array()) === ($name === 'fine'), "declaration '{$name}' " . ($name === 'fine' ? 'passes' : 'is refused'), json_encode($problems));
}
PluginContracts::useForTest($dir, array(), $bad);
check(array_keys(PluginContracts::declared()) === array('fine'), 'only a usable declaration reaches the reader', json_encode(array_keys(PluginContracts::declared())));

// ---------------------------------------------------------------------------
section('a contract a plugin owns');

$own = harness_scratch_dir('plugin_contracts') . '/' . bin2hex(random_bytes(4));
$tag = 'Pco' . bin2hex(random_bytes(3));
$put = function (string $plugin, array $manifest, string $php = '') use ($own) {
	mkdir("$own/$plugin/includes", 0770, true);
	file_put_contents("$own/$plugin/plugin.json", json_encode(array('name' => $plugin) + $manifest));
	if ($php !== '') file_put_contents("$own/$plugin/includes/classes.php", "<?php\n" . $php);
};
$put('own_shop', array('ownContracts' => array(
	'delivery' => array('summary' => 'delivers a thing', 'status' => 'alpha', 'unique' => 'key', 'fields' => array(
		'key' => array('kind' => 'text', 'required' => true),
		'class' => array('kind' => 'class', 'required' => true, 'implements' => "{$tag}Delivery"))),
	'ask' => array('summary' => 'asks a thing', 'status' => 'alpha', 'fields' => array(
		'class' => array('kind' => 'class', 'required' => true, 'implements' => "{$tag}Ask"))),
)), "interface {$tag}Delivery {}\nabstract class {$tag}Ask {}\n");
$put('own_user', array('contracts' => array(
	'own_shop.delivery' => array(array('key' => 'van', 'class' => "{$tag}Van")),
	'own_shop.ask' => array(array('class' => "{$tag}Name")),
	'own_absent.thing' => array(array('anything' => 'goes')),
)), "class {$tag}Van implements {$tag}Delivery {}\nclass {$tag}Name extends {$tag}Ask {}\n");
$put('own_wrong', array('contracts' => array(
	'own_shop.nothing' => array(array('a' => 'b')),
	'own_shop.delivery' => array(array('key' => 'van', 'class' => "{$tag}Plain"), array('key' => 'bike')),
	'own_shop.ask' => array(array('class' => "{$tag}Plain")),
)), "class {$tag}Plain {}\n");
$put('own_typo', array('contracts' => array(
	'own_shpo.delivery' => array(array('key' => 'van', 'class' => "{$tag}Van")),
	'own_absent.list' => 'not a list',
	'own_absent.rows' => array('not an object'),
)));
$put('own_throws', array('contracts' => array('own_shop.delivery' => array(array('key' => 'boat', 'class' => "{$tag}Boat")))),
	"class {$tag}Boat implements {$tag}Delivery { public function __construct() { throw new RuntimeException('no'); } }\n");
$put('own_bad', array('ownContracts' => array('Bad-Name' => array('summary' => 'x'))));
$put('own_list', array('ownContracts' => array('not', 'an', 'object')));

PluginContracts::useForTest($own, array('own_shop', 'own_user', 'own_wrong'));
check(array_keys(PluginContracts::ownedBy('own_shop')) === array('own_shop.delivery', 'own_shop.ask')
	&& PluginContracts::declarationOf('own_shop.delivery')['unique'] === 'key' && PluginContracts::ownerOf('own_shop.delivery') === 'own_shop'
	&& PluginContracts::ownerOf('seo_entity') === null && !isset(PluginContracts::declared()['own_shop.delivery']),
	'a plugin\'s contracts are named plugin.contract and are not among core\'s');
check(PluginContracts::errorsFor('own_shop') === array(), 'a well-formed ownContracts block passes', json_encode(PluginContracts::errorsFor('own_shop')));
check(PluginContracts::errorsFor('own_user', array('own_shop')) === array(),
	'entries under an owned contract pass: an interface implemented, a parent class extended, and a contract whose owner is not installed',
	json_encode(PluginContracts::errorsFor('own_user', array('own_shop'))));
$e = implode('|', PluginContracts::errorsFor('own_wrong', array('own_shop', 'own_user')));
check(strpos($e, "'own_shop.nothing': no such contract") !== false, 'a contract its owner does not declare is refused', $e);
check(strpos($e, "'own_shop.delivery' entry 1: 'key' 'van' is also declared by plugin 'own_user'") !== false
	&& strpos($e, "'own_shop.delivery' entry 1: 'class': class '{$tag}Plain' does not implement {$tag}Delivery") !== false
	&& strpos($e, "'own_shop.delivery' entry 2: 'class' is required") !== false
	&& strpos($e, "'own_shop.ask' entry 1: 'class': class '{$tag}Plain' does not implement {$tag}Ask") !== false,
	'and an entry is held to the owner\'s declaration: unique value, interface, parent class, required field', $e);
$e = implode('|', PluginContracts::errorsFor('own_bad'));
check(strpos($e, "ownContracts 'Bad-Name':") !== false && strpos($e, "'status' must be one of") !== false, 'a declaration that is not usable is refused where it is declared', $e);
check(PluginContracts::errorsFor('own_list') === array('ownContracts must be an object of contract => declaration'), 'and so is a block that is a list');

$e = implode('|', PluginContracts::errorsFor('own_typo'));
check(strpos($e, 'own_shpo') === false && strpos($e, "'own_absent.list': must be a list of entries") !== false
	&& strpos($e, "'own_absent.rows' entry 1: an entry must be an object") !== false,
	'under an owner that is not installed, the shape that needs no declaration is still held', $e);
$u = PluginContracts::unreadFor('own_typo');
check(count($u) === 3 && strpos($u[0], "'own_shpo.delivery': plugin 'own_shpo' is not installed") !== false
	&& PluginContracts::unreadFor('own_user') !== array() && PluginContracts::unreadFor('own_wrong') === array(),
	'and a sync is told each contract it could not check, which is how a misspelled owner shows', json_encode($u));

$entries = PluginContracts::entries('own_shop.delivery');
check(count($entries) === 1 && $entries[0]['_plugin'] === 'own_user' && $entries[0]['key'] === 'van',
	'the entries of an owned contract are read like core\'s: first holder keeps a unique value, an unusable entry is left out', json_encode($entries));
require_once("$own/own_shop/includes/classes.php");
require_once("$own/own_user/includes/classes.php");
$made = PluginContracts::instances('own_shop.delivery');
check(count($made) === 1 && get_class($made[0]['object']) === "{$tag}Van", 'and its objects are made the same way');
require_once("$own/own_throws/includes/classes.php");
PluginContracts::useForTest($own, array('own_shop', 'own_throws', 'own_user'));
$made = PluginContracts::instances('own_shop.delivery');
check(count($made) === 1 && get_class($made[0]['object']) === "{$tag}Van", 'a class that throws as it is made is left out alone');
PluginContracts::useForTest($own, array('own_shop', 'own_user', 'own_wrong'));
$body = 'public function count($s): ?array { return null; } public function items($s, int $l): array { return array(); }'
	. ' public function describe(string $r, $s): ?array { return null; } public function triageOptions(): array { return array(); }'
	. ' public function triage(string $r, string $d, $s): void {} public function on(string $e, string $r, array $l): void {}';
$put('trk_a', array('contracts' => array('tracking_source' => array(array('key' => 'trk_a.thing', 'class' => "{$tag}TrkA")))),
	"class {$tag}TrkA implements TrackingSource { public function key(): string { return 'trk_a.thing'; }"
	. " public function label(): string { throw new RuntimeException('no label'); } {$body} }\n");
$put('trk_b', array('contracts' => array('tracking_source' => array(array('key' => 'trk_b.thing', 'class' => "{$tag}TrkB"),
	array('key' => 'trk_b.other', 'class' => "{$tag}TrkB")))),
	"class {$tag}TrkB implements TrackingSource { public function key(): string { return 'trk_b.thing'; }"
	. " public function label(): string { return 'B things'; } {$body} }\n");
require_once("$own/trk_a/includes/classes.php");
require_once("$own/trk_b/includes/classes.php");
PluginContracts::useForTest($own, array('trk_a', 'trk_b'));
Tracking::resetForTests(true);
check(array_diff_key(Tracking::sources(), Tracking::CORE_SOURCES) === array('trk_b.thing' => 'B things'),
	'a tracking source that throws as it is read, or is declared under a key it does not answer, is left out alone', json_encode(Tracking::sources()));
Tracking::source('trk_b.thing', array('label' => 'From code'));
PluginContracts::forgetActiveSet();
check(array_diff_key(Tracking::sources(), Tracking::CORE_SOURCES) === array('trk_b.thing' => 'From code'), 'a key registered in code after the declared read stays code\'s when they are read again', json_encode(Tracking::sources()));
// A plugin that declares a key core's own source holds: refused when it is
// switched on, and one already on does not take the key.
$core_key = array_keys(Tracking::CORE_SOURCES)[0];
$put('trk_c', array('contracts' => array('tracking_source' => array(array('key' => $core_key, 'class' => "{$tag}TrkC")))),
	"class {$tag}TrkC implements TrackingSource { public function key(): string { return '{$core_key}'; }"
	. " public function label(): string { return 'A plugin took it'; } {$body} }\n");
require_once("$own/trk_c/includes/classes.php");
PluginContracts::useForTest($own, array('trk_b', 'trk_c'));
$e = PluginContracts::errorsFor('trk_c');
check(count($e) === 1 && strpos($e[0], "core already holds 'key' '{$core_key}'") !== false, 'a plugin that declares a key core\'s source holds is refused', json_encode($e));
Tracking::resetForTests(true);
check((Tracking::sources()[$core_key] ?? '') !== 'A plugin took it' && isset(Tracking::sources()[$core_key]),
	'and one that is on all the same does not take the key', json_encode(Tracking::sources()));
Tracking::resetForTests(true);

$gate = 'public function label(): string { return \'x\'; } public function options(): array { return array(); }'
	. ' public function userMayAccess(int $u, int $r): bool { return true; }';
$aud = 'public function label(): string { return \'x\'; } public function options(): array { return array(); }'
	. ' public function resolve(int $r): array { return array(); } public function reference_label(int $r): string { return \'\'; }';
$put('thr_keys', array('contracts' => array(
	'access_gate' => array(array('key' => 'thr_bad', 'class' => "{$tag}GateBad"), array('key' => 'thr_good', 'class' => "{$tag}GateGood")),
	'email_audience' => array(array('key' => 'thr_bad', 'class' => "{$tag}AudBad"), array('key' => 'thr_good', 'class' => "{$tag}AudGood")),
)), "class {$tag}GateBad implements AccessGateProvider { public function key(): string { throw new RuntimeException('no'); } {$gate} }\n"
	. "class {$tag}GateGood implements AccessGateProvider { public function key(): string { return 'thr_good'; } {$gate} }\n"
	. "class {$tag}AudBad implements RecipientGroupProvider { public function key(): string { throw new RuntimeException('no'); } {$aud} }\n"
	. "class {$tag}AudGood implements RecipientGroupProvider { public function key(): string { return 'thr_good'; } {$aud} }\n");
require_once("$own/thr_keys/includes/classes.php");
PluginContracts::useForTest($own, array('thr_keys'));
check(AccessGateRegistry::get('thr_good') !== null && AccessGateRegistry::get('thr_bad') === null && AccessGateRegistry::userMayAccess('thr_bad', 1, 1) === false,
	'an access gate whose key() throws is left out alone, and its files stay closed');
check(RecipientGroupProviderRegistry::get('thr_good') !== null && RecipientGroupProviderRegistry::get('thr_bad') === null,
	'an audience whose key() throws is left out alone');
Tracking::resetForTests(true);
PluginContracts::useForTest($own, array('own_shop', 'own_user', 'own_wrong'));
// An internal contract is ours alone.
$put('out_side', array('contracts' => array(
	'access_gate' => array(array('key' => 'out_gate', 'class' => "{$tag}GateGood")),
	'email_audience' => array(array('key' => 'out_aud', 'class' => "{$tag}AudGood")),
	'own_shop.delivery' => array(array('key' => 'cart', 'class' => "{$tag}Van")),
)));
PluginContracts::useForTest($own, array('own_shop', 'out_side', 'thr_keys'));
$keys = function (string $contract): array { return array_column(PluginContracts::entries($contract), 'key'); };
check(in_array('out_gate', $keys('access_gate'), true), 'a plugin Joinery built implements an internal contract');
PluginContracts::useNotOursForTest(array('out_side'));
check(!in_array('out_gate', $keys('access_gate'), true) && in_array('thr_good', $keys('access_gate'), true),
	'the entries a plugin Joinery did not build lists under an internal contract are not read, and ours still are', json_encode($keys('access_gate')));
check(in_array('out_aud', $keys('email_audience'), true) && $keys('own_shop.delivery') === array('cart'),
	'its entries under a public contract, core\'s or a plugin\'s, are read as before');
$u = PluginContracts::unreadFor('out_side');
check(count($u) === 1 && strpos($u[0], "contracts 'access_gate': this contract is for Joinery's own plugins") !== false
	&& PluginContracts::unreadFor('thr_keys') === array(), 'and a sync is told which of its contracts nothing reads', json_encode($u));
PluginContracts::useNotOursForTest(null);
check(in_array('out_gate', $keys('access_gate'), true), 'the real marks are read again after the test');
PluginContracts::useForTest($own, array('own_shop', 'own_user', 'own_wrong'));
$g = PluginContracts::generation();
PluginContracts::forgetActiveSet();
check(PluginContracts::generation() > $g, 'the generation number changes when the active set is forgotten');
check(PluginContracts::summaryFor('own_user') === array('own_shop.delivery' => 'delivers a thing', 'own_shop.ask' => 'asks a thing'),
	'the Plugins page words come from the owner\'s declaration', json_encode(PluginContracts::summaryFor('own_user')));

PluginContracts::useForTest($own, array('own_user', 'own_wrong'));
check(PluginContracts::entries('own_shop.delivery') === array() && PluginContracts::entries('own_absent.thing') === array(),
	'while its owner is off or absent, an owned contract has no entries, and asking is not an error');
$threw = false;
try { PluginContracts::useForTest($own, array('own_shop')); PluginContracts::entries('own_shop.nothing'); } catch (LogicException $ex) { $threw = true; }
check($threw, 'asking an active owner for a contract it does not declare throws');

section('the list and map kinds');

$kinds = array('kinds' => array('summary' => 'lists and maps', 'status' => 'alpha', 'fields' => array(
	'names'  => array('kind' => 'list', 'required' => true),
	'values' => array('kind' => 'map', 'required' => false))));
$put('knd_good', array('contracts' => array('kinds' => array(
	array('names' => array('a', 'b'), 'values' => array('k' => 'v')),
	array('names' => array('only')),
	array('names' => array('c'), 'values' => array()),
))));
$put('knd_bad', array('contracts' => array('kinds' => array(
	array('names' => array()),
	array('names' => 'a'),
	array('names' => array('a', '')),
	array('names' => array('k' => 'a')),
	array('names' => array('a'), 'values' => array('a', 'b')),
	array('names' => array('a'), 'values' => array('k' => 1)),
))));
PluginContracts::useForTest($own, array('knd_good', 'knd_bad'), $kinds);
check(PluginContracts::errorsFor('knd_good') === array(), 'a list of strings and an object of strings pass', json_encode(PluginContracts::errorsFor('knd_good')));
$kind_errors = PluginContracts::errorsFor('knd_bad');
check(count($kind_errors) === 6
	&& count(preg_grep("/'names' must be a list of non-empty strings/", $kind_errors)) === 4
	&& count(preg_grep("/'values' must be an object whose values are strings/", $kind_errors)) === 2,
	'an empty list, a string, an empty item, a keyed list, a list for a map and a number in a map are each refused', json_encode($kind_errors));
check(count(PluginContracts::entries('kinds')) === 3, 'only the usable entries are read', json_encode(PluginContracts::entries('kinds')));

section('a contract found by folder');

$put('fld_own', array('ownContracts' => array(
	'thing' => array('summary' => 'is a thing in a folder', 'status' => 'alpha', 'folder' => 'includes/things', 'fields' => array(
		'class' => array('kind' => 'class', 'required' => true, 'implements' => "{$tag}Thing"))),
)), "interface {$tag}Thing {}\ninterface {$tag}QuietThing extends {$tag}Thing {}\n");
mkdir("$own/fld_own/includes/things", 0770, true);
file_put_contents("$own/fld_own/includes/things/{$tag}ThingB.php", "<?php\n/**\n * class NotThis is only words in a comment\n */\nclass {$tag}ThingB implements {$tag}QuietThing {}\n");
file_put_contents("$own/fld_own/includes/things/{$tag}ThingA.php", "<?php\nfinal class {$tag}ThingA implements {$tag}Thing {}\n");
file_put_contents("$own/fld_own/includes/things/{$tag}ThingBase.php", "<?php\nabstract class {$tag}ThingBase implements {$tag}Thing {}\n");
file_put_contents("$own/fld_own/includes/things/{$tag}Helper.php", "<?php\nclass {$tag}Helper {}\ninterface {$tag}Inside {}\n");
file_put_contents("$own/fld_own/includes/things/notes.txt", "class {$tag}NotPhp {}\n");
file_put_contents("$own/fld_own/includes/things/{$tag}ThingD.php", "<?php\ninterface {$tag}Deep extends {$tag}QuietThing, Countable {}\nabstract class {$tag}DeepBase implements {$tag}Deep { public function count(): int { return 0; } }\nclass {$tag}ThingD extends {$tag}DeepBase {}\n");
$put('fld_clash', array(), '');
mkdir("$own/fld_clash/includes/things", 0770, true);
file_put_contents("$own/fld_clash/includes/things/PathHelper.php", "<?php\nclass PathHelper implements {$tag}Thing {}\n");
$put('fld_other', array(), '');
mkdir("$own/fld_other/includes/things", 0770, true);
file_put_contents("$own/fld_other/includes/things/{$tag}ThingC.php", "<?php\nclass {$tag}ThingC implements {$tag}Thing {}\n");
$put('fld_lists', array('contracts' => array('fld_own.thing' => array(array('class' => "{$tag}ThingA")))));
require_once "$own/fld_own/includes/classes.php";
foreach (glob("$own/fld_o*/includes/things/{$tag}Thing?.php") as $thing_file) require_once $thing_file;

PluginContracts::useForTest($own, array('fld_own', 'fld_other', 'fld_lists', 'own_user'));
check(PluginContracts::errorsFor('fld_own') === array(), 'a declaration that names a folder passes', json_encode(PluginContracts::errorsFor('fld_own')));
check(PluginContracts::declarationOf('fld_own.thing')['folder'] === 'includes/things', 'the declaration keeps its folder');
$found = array();
foreach (PluginContracts::entries('fld_own.thing') as $entry) $found[] = $entry['_plugin'] . ':' . $entry['class'];
check($found === array("fld_own:{$tag}ThingA", "fld_own:{$tag}ThingB", "fld_own:{$tag}ThingD", "fld_other:{$tag}ThingC"),
	'every class in the folder of every active plugin that reaches the interface is an entry, in file order; a helper, abstract classes, interfaces and other files are not',
	json_encode($found));
check(!class_exists("{$tag}Helper", false) && !class_exists("{$tag}ThingBase", false),
	'the helper and the abstract class were decided as text and never loaded');
$made = array();
foreach (PluginContracts::instances('fld_own.thing') as $one) $made[] = get_class($one['object']);
check($made === array("{$tag}ThingA", "{$tag}ThingB", "{$tag}ThingD", "{$tag}ThingC"),
	'instances() makes each, one through an interface that extends the contract\'s and one through a parent and two interfaces', json_encode($made));
check(preg_grep("/includes\/things \(contract 'fld_own.thing'\): class 'PathHelper' is also a core class/", PluginContracts::errorsFor('fld_clash')) !== array()
	&& PluginContracts::errorsFor('fld_other') === array(),
	'a folder class named as a core class is refused, in a plugin with no contracts block too', json_encode(PluginContracts::errorsFor('fld_clash')));
check(preg_grep('/is found by folder \(includes\/things\); nothing is listed for it/', PluginContracts::errorsFor('fld_lists')) !== array(),
	'a plugin that lists entries under a contract found by folder is refused', json_encode(PluginContracts::errorsFor('fld_lists')));
check(PluginContracts::summaryFor('fld_other') === array('fld_own.thing' => 'is a thing in a folder') && PluginContracts::summaryFor('own_user') !== array()
	&& !isset(PluginContracts::summaryFor('own_user')['fld_own.thing']),
	'the Plugins page words name a contract a plugin has classes for, and not one it has none for', json_encode(PluginContracts::summaryFor('fld_other')));
PluginContracts::useForTest($own, array('fld_other'));
check(PluginContracts::entries('fld_own.thing') === array(), 'with its owner off, a contract found by folder has no entries');
PluginContracts::useForTest($own, array('fld_own', 'fld_other'));
PluginContracts::useNotOursForTest(array('fld_other'));
check(count(PluginContracts::entries('fld_own.thing')) === 4, 'a public contract found by folder reads a plugin Joinery did not build');
$put('ifc_own', array('contracts' => array('own_shop.delivery' => array(array('key' => 'sled', 'class' => "{$tag}Sled")))),
	"interface {$tag}Cold extends {$tag}Delivery {}\nclass {$tag}Sled implements {$tag}Cold {}\n");
PluginContracts::useForTest($own, array('own_shop', 'ifc_own'));
check(PluginContracts::errorsFor('ifc_own') === array(), 'a listed class passes the install check through an interface of its own plugin that extends the contract\'s',
	json_encode(PluginContracts::errorsFor('ifc_own')));
PluginContracts::useNotOursForTest(null);

foreach (array(
	'a folder outside includes/ and data/' => array('folder' => 'views/things'),
	'a folder that climbs out' => array('folder' => 'includes/../../x'),
	'a unique field beside a folder' => array('folder' => 'includes/things', 'unique' => 'class'),
) as $label => $extra) {
	$declaration = array('summary' => 's', 'status' => 'alpha', 'fields' => array(
		'class' => array('kind' => 'class', 'required' => true, 'implements' => 'X'))) + $extra;
	check(PluginContracts::declarationErrors('thing', $declaration) !== array(), "refused: {$label}", json_encode(PluginContracts::declarationErrors('thing', $declaration)));
}
check(PluginContracts::declarationErrors('thing', array('summary' => 's', 'status' => 'alpha', 'folder' => 'includes/things', 'fields' => array(
	'class' => array('kind' => 'class', 'required' => true)))) !== array()
	&& PluginContracts::declarationErrors('thing', array('summary' => 's', 'status' => 'alpha', 'folder' => 'includes/things', 'fields' => array(
	'class' => array('kind' => 'class', 'required' => true, 'implements' => 'X'), 'key' => array('kind' => 'text', 'required' => true)))) !== array(),
	'refused: a folder whose one field names no interface, and a folder with a second field');

section('the int kind, a contract with one holder, and the reads that fail closed');

$solo = array(
	'solo' => array('summary' => 'one holder', 'status' => 'alpha', 'single' => true, 'fields' => array(
		'word' => array('kind' => 'text', 'required' => true))),
	'count' => array('summary' => 'whole numbers', 'status' => 'alpha', 'fields' => array(
		'n' => array('kind' => 'int', 'required' => true))),
);
$put('sgl_a', array('contracts' => array('solo' => array(array('word' => 'a')), 'count' => array(array('n' => 5), array('n' => 0)))));
$put('sgl_b', array('contracts' => array('solo' => array(array('word' => 'b')), 'count' => array(array('n' => '5'), array('n' => 1.5), array('n' => true)))));
$put('sgl_two', array('contracts' => array('solo' => array(array('word' => 'x'), array('word' => 'y')))));
$put('sgl_broken', array('contracts' => array('solo' => array(array('wrd' => 'x')))));
$put('sgl_none', array('contracts' => array('count' => array(array('n' => 2)))));

PluginContracts::useForTest($own, array('sgl_a', 'sgl_b'), $solo);
check(PluginContracts::errorsFor('sgl_a') !== array() && count(preg_grep("/has one holder, and plugin 'sgl_b' is it/", PluginContracts::errorsFor('sgl_a'))) === 1,
	'a second plugin listing a single contract is refused, naming the holder', json_encode(PluginContracts::errorsFor('sgl_a')));
check(PluginContracts::errorsFor('sgl_a', array('sgl_a')) === array(), 'and passes when the other holder is not among the active ones');
check(count(preg_grep("/'n' must be a whole number/", PluginContracts::errorsFor('sgl_b', array('sgl_b')))) === 3,
	'a string, a fraction and a bool are not whole numbers', json_encode(PluginContracts::errorsFor('sgl_b', array('sgl_b'))));
check(count(PluginContracts::entries('count')) === 2, 'whole numbers, zero among them, are read', json_encode(PluginContracts::entries('count')));
check(count(PluginContracts::entries('solo')) === 1 && PluginContracts::sole('solo')['_plugin'] === 'sgl_a',
	'with two holders active, one entry is read: the first plugin\'s', json_encode(PluginContracts::entries('solo')));

PluginContracts::useForTest($own, array('sgl_two'), $solo);
check(count(preg_grep('/takes one entry/', PluginContracts::errorsFor('sgl_two'))) === 1 && PluginContracts::sole('solo')['word'] === 'x',
	'two entries of a single contract in one plugin are refused, and the first is the one read');

PluginContracts::useForTest($own, array('sgl_none'), $solo);
check(PluginContracts::sole('solo') === null, 'sole() is null when no active plugin lists the contract');

PluginContracts::useForTest($own, array('sgl_none', 'sgl_broken'), $solo);
$threw = false;
try { PluginContracts::sole('solo'); } catch (RuntimeException $ex) { $threw = strpos($ex->getMessage(), "'sgl_broken' lists 'solo'") !== false; }
check($threw, 'sole() throws when a plugin lists the contract and no entry of it is usable');
check(PluginContracts::entries('solo') === array(), 'where entries() answers with none');
$put('sgl_malformed', array('contracts' => 'not a block'));
PluginContracts::useForTest($own, array('sgl_none', 'sgl_malformed'), $solo);
check(PluginContracts::sole('solo') === null, 'a plugin whose contracts block is not an object holds no entry, and is nobody to sole()');
PluginContracts::useForTest($own, array('sgl_none', 'sgl_broken'), $solo);
$threw = false;
try { PluginContracts::sole('count'); } catch (LogicException $ex) { $threw = true; }
check($threw, 'sole() refuses a contract that is not single');

$solo_internal = $solo;
$solo_internal['solo']['status'] = 'internal';
PluginContracts::useForTest($own, array('sgl_a'), $solo_internal);
PluginContracts::useNotOursForTest(array('sgl_a'));
$threw = false;
try { PluginContracts::sole('solo'); } catch (RuntimeException $ex) { $threw = true; }
check($threw && PluginContracts::entries('solo') === array(),
	'a plugin Joinery did not build that lists an internal single contract is not read, and sole() throws: it is not nobody');
PluginContracts::useNotOursForTest(null);

PluginContracts::useForTest($own, null, $solo);
PluginContracts::useUnreadableActiveSetForTest(true);
$threw = false;
try { PluginContracts::entriesOrFail('solo'); } catch (RuntimeException $ex) { $threw = true; }
$sole_threw = false;
try { PluginContracts::sole('solo'); } catch (RuntimeException $ex) { $sole_threw = true; }
check($threw && $sole_threw && PluginContracts::entries('solo') === array(),
	'with the active plugins unreadable, entriesOrFail() and sole() throw where entries() answers with none');
PluginContracts::useUnreadableActiveSetForTest(false);

check(is_callable(PluginContracts::requireCallable(array('class' => 'PluginContracts', 'method' => 'declared', '_plugin' => 'x'))),
	'requireCallable() gives the method an entry names');
$threw = false;
try { PluginContracts::requireCallable(array('class' => 'PluginContracts', 'go' => 'noSuchMethod', '_plugin' => 'sgl_a'), 'go'); }
catch (RuntimeException $ex) { $threw = strpos($ex->getMessage(), "'sgl_a'") !== false && strpos($ex->getMessage(), 'noSuchMethod') !== false; }
check($threw, 'and throws, naming the plugin and the method, when it cannot be called');

check(PluginContracts::declarationErrors('thing', array('summary' => 's', 'status' => 'alpha', 'single' => true, 'unique' => 'word',
		'fields' => array('word' => array('kind' => 'text', 'required' => true)))) !== array()
	&& PluginContracts::declarationErrors('thing', array('summary' => 's', 'status' => 'alpha', 'single' => 'yes',
		'fields' => array('word' => array('kind' => 'text', 'required' => true)))) !== array(),
	'refused: single beside unique, and single that is not true or false');

section('the real tree: the registries of WP5 read the manifests');

PluginContracts::resetForTests();
PluginContracts::useUnreadableActiveSetForTest(true);
$blocker = EmailSender::transactionalSendBlocker('someone@no-such-domain.invalid');
$threw = false;
try { MailIdentityGuard::isProtectedDomain('no-such-domain.invalid'); } catch (RuntimeException $ex) { $threw = true; }
PluginContracts::useUnreadableActiveSetForTest(false);
PluginContracts::resetForTests();
check($threw && $blocker === 'Mail cannot be sent: the mail identity check could not be read.',
	'with the holder unreadable the protected-domain check throws, and a page asking whether mail can be sent is told why not', json_encode($blocker));
foreach (array('mail_identity', 'direct_recipients', 'direct_contact_gate', 'direct_signing_identity', 'direct_egress', 'email_direct_attempt') as $one) {
	check((PluginContracts::declared()[$one]['single'] ?? false) === true && PluginContracts::declared()[$one]['status'] === 'internal',
		"{$one} has one holder and is ours alone");
}
if (PluginHelper::isPluginActive('mailbox')) {
	check(MailIdentityGuard::isProtectedDomain('no-such-domain.invalid') === false && MailIdentityGuard::resolveDkimSigner('no-such-domain.invalid') === null,
		'the sending-identity checks are answered through the mailbox\'s manifest');
	check(DirectRecipients::hasResolver() && DirectRecipients::resolve('nobody@no-such-domain.invalid') === null,
		'the mailbox answers for the addresses this site hosts');
	$archive = UploadPurposeRegistry::get('mail_import_archive');
	check(is_array($archive) && $archive['source'] === MailImportService::FILE_SOURCE && $archive['restrictions'] === array('fil_private' => true)
		&& !isset($archive['max_bytes']) && UploadPurposeRegistry::authorize('mail_import_archive', 0, array('name' => 'a.mbox', 'size_bytes' => 1)) === 'Sign in required.',
		'the mail archive upload purpose is read from the manifest, and refuses a visitor', json_encode($archive));
	check(SetupSteps::get('mail_import') === null, 'importing old mail is not a setup step');
}
foreach (array('boards' => array('boards_attachment', 'BoardsUploads'), 'sign' => array('sign_document', 'Sign')) as $plugin => $pair) {
	if (!PluginHelper::isPluginActive($plugin)) continue;
	$spec = UploadPurposeRegistry::get($pair[0]);
	check(is_array($spec) && $spec['source'] === $pair[0] && $spec['max_bytes'] === call_user_func(array($pair[1], 'maxUploadBytes'))
		&& $spec['max_bytes'] > 0 && $spec['restrictions'] === call_user_func(array($pair[1], 'uploadRestrictions')),
		"{$plugin}'s upload purpose is read from its manifest with its cap and its restrictions", json_encode($spec));
	check(!file_exists(PathHelper::getIncludePath("plugins/{$plugin}/includes/bootstrap.php")), "{$plugin} has no bootstrap");
}
if (PluginHelper::isPluginActive('joinery_ai')) {
	$step = SetupSteps::get('ai_provider');
	check(is_array($step) && $step['order'] === 70 && is_callable($step['dismiss_line']) && !empty($step['render_when_done'])
		&& count($step['settings_names']) === 7 && $step['settings_source'] === 'joinery_ai',
		'the AI assistant setup step is read from the manifest', json_encode(array_keys((array)$step)));
}
if (PluginHelper::isPluginActive('server_manager')) {
	check(count(preg_grep('/^SmHosting$/', array_column(PluginContracts::entries('activation_landing'), 'class'))) === 1
		&& SmHosting::landingAfterConfirm(new User()) === '', 'Server Manager declares where a buyer lands, and claims nobody it does not know');
}

PluginContracts::resetForTests();
check(isset(PluginContracts::declared()['seo_entity']), 'the real contracts are read again after the test');

harness_finish();
