<?php
/** @joinery-test
 * name: plugin_contracts
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: includes/PluginContracts.php, contracts.json, data/seo_page_metadata_class.php, includes/EntityPhotoRegistry.php, includes/TierGatedContentRegistry.php, includes/ProfileDashboardRegistry.php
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
foreach ((array)glob($plugin_dir . '/*/plugin.json') as $path) {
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

// Registries a plugin fills by declaring. A call to one of these in a plugin's
// bootstrap or route file is a registration made by running code.
$declared_only = array('register_entity_class', 'EntityPhotoRegistry::register', 'TierGatedContentRegistry::register',
	'ProfileDashboardRegistry::register');
$callers = array();
foreach (array_merge((array)glob($plugin_dir . '/*/includes/bootstrap.php'), (array)glob($plugin_dir . '/*/serve.php')) as $file) {
	$source = (string)file_get_contents($file);
	foreach ($declared_only as $call) {
		if (strpos($source, $call) !== false) {
			$callers[] = substr($file, strlen($plugin_dir) + 1) . ': ' . $call;
		}
	}
}
check($callers === array(), 'no plugin bootstrap or route file registers a search metadata type, a photo type or gated content by running code', json_encode($callers));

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

PluginContracts::resetForTests();
check(isset(PluginContracts::declared()['seo_entity']), 'the real contracts are read again after the test');

harness_finish();
