<?php
/** @joinery-test
 * name: page_admin
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/joinery_pages/admin/admin_component_edit.php, public_html/plugins/joinery_pages/admin/admin_page_edit.php, public_html/plugins/joinery_pages/admin/admin_components.php, public_html/plugins/joinery_pages/data/page_contents_class.php, public_html/plugins/joinery_pages/data/ab_tests_class.php, public_html/plugins/joinery_pages/admin/admin_ab_tests.php, public_html/includes/ComponentRenderer.php, public_html/includes/SessionControl.php]
 */
/**
 * What the page and block editors save, and what their list finds.
 *
 *  - **A conversion counts on a page that shows no tested content**: nothing on
 *    a purchase or a sign-up has loaded the A/B class before the visitor event
 *    is recorded.
 *  - **Restoring a version saves it**: the form's address still names the
 *    version when the form is sent.
 *  - **The components list's search** looks at title and slug.
 *  - **A page can be tested again** once its last test has a winner; that test's
 *    result stays on the panel, and a form left open from it changes nothing.
 *  - **A block has no A/B test**: its editor offers none, and one stored as
 *    running picks nothing, counts nothing and leaves the block as it is.
 *
 * Each request runs in a process of its own (tests/lib/page.php).
 *
 * Run: php plugins/joinery_pages/tests/page_admin_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
harness_boot();

$run = bin2hex(random_bytes(4));
$admin = make_user('PgAdmin' . $run, 10);

/** The versions a record's saves leave go with it. */
$versions_go = function (string $type, int $id) {
	harness_defer(function () use ($type, $id) {
		foreach (new MultiContentVersion(array('type' => $type, 'foreign_key_id' => $id)) as $v) {
			(new ContentVersion((int)$v->key, TRUE))->permanent_delete();
		}
	});
};

$page = new Page(NULL);
$page->set('pag_title', 'First title ' . $run);
$page->set('pag_link', 'pga-' . $run);
$page->set('pag_published_time', gmdate('Y-m-d H:i:s'));
$page->save();
$page->load();
harness_register_row('pag_pages', 'pag_page_id', $page->key);
$versions_go(ContentVersion::TYPE_PAGE, (int)$page->key);

// ---------------------------------------------------------------------------
section('A conversion counts where no tested content was shown');

$test = new AbTest(NULL);
$test->set('abx_entity_type', 'Page');
$test->set('abx_entity_id', (int)$page->key);
$test->set('abx_status', AbTest::STATUS_ACTIVE);
$test->set('abx_conversion_event_type', VisitorEvent::TYPE_PURCHASE);
$test->save();
$test->load();
harness_register_row('abx_ab_tests', 'abx_ab_test_id', $test->key);
$variant = new AbTestVariant(NULL);
$variant->set('abv_abx_ab_test_id', (int)$test->key);
$variant->set('abv_name', 'shown');
$variant->set('abv_overrides', array());
$variant->save();
$variant->load();
harness_register_row('abv_variants', 'abv_variant_id', $variant->key);

foreach (array('1' => 'with statistics on', '0' => 'with statistics off') as $statistics => $when) {
	$visitor = 'pga' . $statistics . $run;
	$before = (int)(new AbTestVariant((int)$variant->key, TRUE))->get('abv_rewards');
	list($said) = harness_page_in_child('', array(
		'uri' => '/cart_confirm',
		'post' => array(),
		'cookie' => array('ab_' . $test->key => (string)$variant->key),
		'settings' => array('visitor_statistics' => (string)$statistics),
		'code' => 'echo class_exists("AbTest", false) ? "loaded" : "not loaded";
			SessionControl::get_instance()->save_visitor_event(' . (int)VisitorEvent::TYPE_PURCHASE . ', FALSE, NULL, NULL, NULL, ' . var_export($visitor, true) . ');',
	));
	foreach (new MultiVisitorEvent(array('vse_visitor_id' => $visitor)) as $event) {
		harness_register_row('vse_visitor_events', $event::$pkey_column, $event->key);
	}
	$after = (int)(new AbTestVariant((int)$variant->key, TRUE))->get('abv_rewards');
	check($said === 'not loaded', "$when: nothing had loaded the A/B class before the purchase", $said);
	check($after === $before + 1, "$when: the purchase counts for the variant the visitor saw", "$before then $after");
}

// ---------------------------------------------------------------------------
section('Restoring a version of a block');

$type = new Component(NULL);
$type->set('com_type_key', 'pga_' . $run);
$type->set('com_title', 'Page admin test ' . $run);
$type->set('com_is_active', true);
$type->set('com_config_schema', array('fields' => array(array('name' => 'heading', 'label' => 'Heading', 'type' => 'textinput'))));
$type->save();
$type->load();
harness_register_row('com_components', 'com_component_id', $type->key);

$new_block = function (string $title, string $slug, string $heading) use ($type, $admin, $versions_go): PageContent {
	$block = new PageContent(NULL);
	$block->set('pac_title', $title);
	$block->set('pac_location_name', $slug);
	$block->set('pac_com_component_id', (int)$type->key);
	$block->set('pac_usr_user_id', (int)$admin->key);
	$block->set_config(array('heading' => $heading));
	$block->save();
	$block->load();
	harness_register_row('pac_page_contents', 'pac_page_content_id', $block->key);
	$versions_go(ContentVersion::TYPE_PAGE_CONTENT, (int)$block->key);
	return $block;
};
$block = $new_block('Pga hello ' . $run, 'pga-first-' . $run, 'Old heading');
$block->set_config(array('heading' => 'New heading'));
$block->save();
$version = (new MultiContentVersion(array('type' => ContentVersion::TYPE_PAGE_CONTENT, 'foreign_key_id' => (int)$block->key), array('content_version_id' => 'DESC')))->first();
$other = $new_block('Pga other ' . $run, 'pga-second-' . $run, 'Heading of the other');

$as_admin = array('user' => (int)$admin->key, 'level' => 10);
$editor = 'plugins/joinery_pages/admin/admin_component_edit.php';
$with_version = array('pac_page_content_id' => (string)$block->key, 'cvn_content_version_id' => (string)$version->key);
list($shown) = harness_page_in_child($editor, $as_admin + array('get' => $with_version));
check(strpos($shown, 'value="Old heading"') !== false && strpos($shown, 'Save to restore this version') !== false, 'the version is shown in the form', strlen($shown) . ' bytes');
check((new PageContent((int)$block->key, TRUE))->get_config() === array('heading' => 'New heading'), 'and showing it saves nothing');

$form = array('edit_primary_key_value' => (string)$block->key, 'pac_page_content_id' => (string)$block->key, 'pac_title' => 'Pga hello ' . $run,
	'pac_location_name' => 'pga-first-' . $run, 'pac_com_component_id' => (string)$type->key, 'heading' => 'Old heading, corrected');
list(, $status, $err) = harness_page_in_child($editor, $as_admin + array('get' => $with_version, 'post' => $form));
$now = (new PageContent((int)$block->key, TRUE))->get_config();
check($status === 302 && $now === array('heading' => 'Old heading, corrected'), 'saved from that address, it holds what the form showed', $status . ' ' . json_encode($now) . ' ' . trim(substr($err, 0, 200)));

list($shown) = harness_page_in_child($editor, $as_admin + array('get' => array('pac_page_content_id' => (string)$other->key, 'cvn_content_version_id' => (string)$version->key)));
check(strpos($shown, 'value="Heading of the other"') !== false && strpos($shown, 'Save to restore this version') === false, 'a version of another block is not shown in its place', strlen($shown) . ' bytes');

// ---------------------------------------------------------------------------
section('Restoring a version of a page');

$page->set('pag_title', 'Second title ' . $run);
$page->save();
$version = (new MultiContentVersion(array('type' => ContentVersion::TYPE_PAGE, 'foreign_key_id' => (int)$page->key), array('content_version_id' => 'DESC')))->first();
$editor = 'plugins/joinery_pages/admin/admin_page_edit.php';
$with_version = array('pag_page_id' => (string)$page->key, 'cvn_content_version_id' => (string)$version->key);
list($shown) = harness_page_in_child($editor, $as_admin + array('get' => $with_version));
check(strpos($shown, 'value="First title ' . $run . '"') !== false, 'the version\'s title is in the form', strlen($shown) . ' bytes');
$form = array('edit_primary_key_value' => (string)$page->key, 'pag_title' => 'First title ' . $run, 'pag_link' => 'pga-' . $run, 'pag_is_published' => '1', 'pag_fil_file_id' => '');
list(, $status, $err) = harness_page_in_child($editor, $as_admin + array('get' => $with_version, 'post' => $form));
$now = (new Page((int)$page->key, TRUE))->get('pag_title');
check($status === 302 && $now === 'First title ' . $run, 'and saved from that address, it is the page\'s title', $status . ' ' . $now . ' ' . trim(substr($err, 0, 200)));

// ---------------------------------------------------------------------------
section('The components list\'s search');

$list = function (string $term) use ($as_admin, $run): array {
	list($html) = harness_page_in_child('plugins/joinery_pages/admin/admin_components.php', $as_admin + array('get' => array('searchterm' => $term)));
	return array(strpos($html, 'pga-first-' . $run) !== false, strpos($html, 'pga-second-' . $run) !== false);
};
check($list('HELLO ' . $run) === array(true, false), 'a word of the title finds that block', json_encode($list('HELLO ' . $run)));
check($list('second-' . $run) === array(false, true), 'a part of the slug finds that one', json_encode($list('second-' . $run)));
check($list('nothing-' . $run) === array(false, false), 'and what neither holds finds none', json_encode($list('nothing-' . $run)));
$found = array();
foreach (new MultiPageContent(array('components_only' => true, 'component_id' => (int)$type->key, 'slug' => 'pga-second-' . $run)) as $b) { $found[] = (int)$b->key; }
check($found === array((int)$other->key), 'a component type asked for holds beside "components only"', json_encode($found));

// ---------------------------------------------------------------------------
section('A page\'s next A/B test');

$page_screen = 'plugins/joinery_pages/admin/admin_page.php';
$at_page = $as_admin + array('get' => array('pag_page_id' => (string)$page->key));
$panel = function () use ($page_screen, $at_page): string {
	return harness_page_in_child($page_screen, $at_page)[0];
};
$tests_of = function (string $class, int $id): array {
	$ids = array();
	foreach (new MultiAbTest(array('entity_type' => $class, 'entity_id' => $id), array('abx_ab_test_id' => 'ASC')) as $t) $ids[] = (int)$t->key;
	return $ids;
};
$variants_of = function (int $test_id): array {
	$held = array();
	foreach (new MultiAbTestVariant(array('test_id' => $test_id, 'deleted' => false), array('abv_variant_id' => 'ASC')) as $v) {
		$held[$v->get('abv_name')] = array((int)$v->get('abv_trials'), (int)$v->get('abv_rewards'));
	}
	return $held;
};
$press = function (string $action, ?int $test_id = null, array $more = array()) use ($page_screen, $at_page, $page) {
	return harness_page_in_child($page_screen, $at_page + array('post' => array('abtest_entity_class' => 'Page', 'abtest_entity_id' => (string)$page->key,
		'abtest_action' => $action) + ($test_id === null ? array() : array('abtest_test_id' => (string)$test_id)) + $more));
};
// The rows the panel makes go with the run.
harness_defer(function () use ($tests_of, $page, $test) {
	foreach (array_diff($tests_of('Page', (int)$page->key), array((int)$test->key)) as $id) {
		foreach (new MultiAbTestVariant(array('test_id' => $id)) as $v) (new AbTestVariant((int)$v->key, TRUE))->permanent_delete();
		(new AbTest($id, TRUE))->permanent_delete();
	}
});

$press('create_test');
check($tests_of('Page', (int)$page->key) === array((int)$test->key), 'while a test runs, no second one starts', json_encode($tests_of('Page', (int)$page->key)));
check(strpos($panel(), 'value="create_test"') === false && strpos($panel(), 'name="abtest_test_id" value="' . $test->key . '"') !== false, 'and the panel offers none; its forms name the test they are about');

$variant = new AbTestVariant((int)$variant->key, TRUE);
$variant->set('abv_trials', 40);
$variant->set('abv_rewards', 10);
$variant->set('abv_overrides', array('pag_title' => 'Winning title ' . $run));
$variant->save();
$press('crown', (int)$test->key, array('winner_abv_variant_id' => (string)$variant->key));
$now = new AbTest((int)$test->key, TRUE);
check($now->get('abx_status') === AbTest::STATUS_CROWNED && (new Page((int)$page->key, TRUE))->get('pag_title') === 'Winning title ' . $run, 'the winner is the page\'s title', $now->get('abx_status'));
$html = $panel();
check(strpos($html, 'Start another A/B test') !== false, 'with a winner chosen, the panel offers another test');
check(strpos($html, '25.00%') !== false && strpos($html, '>Winner<') !== false && strpos($html, 'Title: Winning title ' . $run) !== false, 'and shows the finished one\'s counts, winner and what it changed');
check(strpos($html, 'value="reset_counters"') === false && strpos($html, 'value="save_variant"') === false && strpos($html, 'value="activate"') === false, 'which nothing on the panel can change');

$press('reset_counters', (int)$test->key);
$press('activate', (int)$test->key);
check($variants_of((int)$test->key) === array('shown' => array(40, 10)) && (new AbTest((int)$test->key, TRUE))->get('abx_status') === AbTest::STATUS_CROWNED, 'a form left open from before leaves its counts and its winner', json_encode($variants_of((int)$test->key)));

$press('create_test');
$ids = $tests_of('Page', (int)$page->key);
check(count($ids) === 2 && $variants_of((int)end($ids)) === array('control' => array(0, 0)), 'the next test starts, with a control of its own', json_encode($ids));
$second = (int)end($ids);
check(strpos($panel(), 'name="abtest_test_id" value="' . $second . '"') !== false && strpos($panel(), 'Title: Winning title ' . $run) !== false, 'the panel is about the new test, with the finished one\'s result below it');

$press('save_variant', (int)$test->key, array('abv_variant_id' => (string)$variant->key, 'abv_name' => 'moved'));
$press('crown', (int)$test->key, array('winner_abv_variant_id' => (string)$variant->key));
check($variants_of((int)$test->key) === array('shown' => array(40, 10)) && count($variants_of($second)) === 1 && (new AbTest($second, TRUE))->get('abx_status') === AbTest::STATUS_DRAFT,
	'a form of the finished test changes neither that test nor the new one', json_encode(array($variants_of((int)$test->key), $variants_of($second))));
$press('activate', $second);
check((new AbTest($second, TRUE))->get('abx_status') === AbTest::STATUS_ACTIVE, 'and the new test\'s own form works on it', (string)(new AbTest($second, TRUE))->get('abx_status'));

// ---------------------------------------------------------------------------
section('A block has no A/B test');

$block_test = new AbTest(NULL);
$block_test->set('abx_entity_type', 'PageContent');
$block_test->set('abx_entity_id', (int)$block->key);
$block_test->set('abx_status', AbTest::STATUS_ACTIVE);
$block_test->set('abx_conversion_event_type', VisitorEvent::TYPE_PURCHASE);
$block_test->save();
$block_test->load();
harness_register_row('abx_ab_tests', 'abx_ab_test_id', $block_test->key);
$block_variant = new AbTestVariant(NULL);
$block_variant->set('abv_abx_ab_test_id', (int)$block_test->key);
$block_variant->set('abv_name', 'other body');
$block_variant->set('abv_overrides', array('pac_body' => 'Body of the variant'));
$block_variant->save();
$block_variant->load();
harness_register_row('abv_variants', 'abv_variant_id', $block_variant->key);

list($html, $status) = harness_page_in_child('plugins/joinery_pages/admin/admin_component_edit.php', $as_admin + array('get' => array('pac_page_content_id' => (string)$block->key)));
check($status === 200 && strpos($html, 'value="Pga hello ' . $run . '"') !== false && strpos($html, 'abtest_') === false, 'the block editor has no test panel', $status . ' ' . strlen($html) . ' bytes');

list($said, $status, $err) = harness_page_in_child('', array('uri' => '/', 'code' => '
	$block = new PageContent(' . (int)$block->key . ', TRUE);
	$before = $block->get("pac_body");
	ComponentRenderer::render_component($block);
	$chosen = (new ReflectionProperty("AbTest", "request_assignments"))->getValue();
	echo json_encode(array($block->get("pac_body") === $before, count($chosen), isset($_COOKIE["ab_' . (int)$block_test->key . '"])));'));
check($said === '[true,0,false]', 'a test of a block stored as running: the block is drawn as it is, and no variant is picked', $said . ' ' . trim(substr($err, 0, 200)));

harness_page_in_child('', array('uri' => '/cart_confirm', 'post' => array(), 'cookie' => array('ab_' . $block_test->key => (string)$block_variant->key),
	'code' => 'AbTest::flush_request_accounting(' . (int)VisitorEvent::TYPE_PURCHASE . ');'));
check($variants_of((int)$block_test->key) === array('other body' => array(0, 0)), 'and a visitor shown one before counts for nothing', json_encode($variants_of((int)$block_test->key)));

list($html) = harness_page_in_child('plugins/joinery_pages/admin/admin_ab_tests.php', $as_admin);
$row = preg_match('/<tr[^>]*>(?:(?!<\/tr>).)*PageContent #' . (int)$block->key . '\\b(?:(?!<\/tr>).)*<\/tr>/s', $html, $m) ? $m[0] : '';
check(strpos($row, '>ended<') !== false, 'the list of tests says it has ended', $row === '' ? 'no row, ' . strlen($html) . ' bytes' : trim(strip_tags($row)));

harness_finish();
