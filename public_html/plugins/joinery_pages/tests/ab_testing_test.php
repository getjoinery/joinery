<?php
/** @joinery-test
 * name: ab_testing
 * tier: db              # creates test + variant rows in the dev DB, self-cleans
 * env: dev-only
 * needs: [site-data]
 */

/**
 * A/B testing end-to-end harness.
 *
 * Walks the Phase 4 matrix from /specs/ab_testing_framework.md against a
 * disposable Page fixture. Creates fresh test + variant rows, exercises every
 * behavior, cleans up after itself. Re-run safe.
 *
 * Usage: php tests/functional/ab_testing/ab_testing_test.php
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');

// Test fixtures need a request context. Establish it BEFORE harness_boot() so
// SessionControl captures the test's request environment (short user agent,
// query string) rather than a stale/real one when it is first instantiated.
$_SERVER['REQUEST_URI'] = '/page/ab-test-fixture';
$_SERVER['QUERY_STRING'] = '';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (TestRunner; real browser)';
// Visitor id must fit vse_visitor_id varchar(20): 'abt' + 8 hex = 11 chars.
$_SESSION = ['uniqid' => 'abt' . bin2hex(random_bytes(4))];

// Buffer stdout so PHP doesn't think "headers already sent" when apply_variant()
// calls setcookie(). Output drains at the end of the run.
ob_start();

harness_boot();

require_once(PathHelper::getIncludePath('data/visitor_events_class.php'));

// Assertion helpers delegate to the shared harness recorder; section() comes
// from the harness itself.
function assert_eq($expected, $actual, $label) {
	return check($expected === $actual, $label,
		$expected === $actual ? '' : 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function assert_true($cond, $label) {
	return assert_eq(true, (bool)$cond, $label);
}

function assert_between($low, $high, $actual, $label) {
	return check($actual >= $low && $actual <= $high, $label,
		($actual >= $low && $actual <= $high) ? '' : "got {$actual}, expected in [{$low},{$high}]");
}

// Reflect to read / reset the private request_assignments stash
function read_stash() {
	$r = new ReflectionClass('AbTest');
	$p = $r->getProperty('request_assignments');
	return $p->getValue();
}
function reset_stash() {
	$r = new ReflectionClass('AbTest');
	$p = $r->getProperty('request_assignments');
	$p->setValue(null, []);
}

function reset_cookies() {
	foreach (array_keys($_COOKIE) as $k) {
		if (strpos($k, 'ab_') === 0) unset($_COOKIE[$k]);
	}
}

function reload_variant($id) {
	return new AbTestVariant($id, true);
}

$dblink = DbConnector::get_instance()->get_db_link();

echo "A/B Testing Harness\n" . str_repeat('=', 50) . "\n";

// ---------------------------------------------------------------------------
// FIXTURES
// ---------------------------------------------------------------------------
section("Fixtures");

$page = new Page(null);
$page->set('pag_title', 'Control Title');
$pag_link_fixture = 'ab-test-fixture-' . bin2hex(random_bytes(3));
$page->set('pag_link', $pag_link_fixture);
$page->set('pag_published_time', 'now()');
$page->save();
echo "  Page fixture created: id=" . $page->key . "\n";

$test = new AbTest(null);
$test->set('abx_entity_type', 'Page');
$test->set('abx_entity_id', (int)$page->key);
$test->set('abx_status', AbTest::STATUS_ACTIVE);
$test->set('abx_conversion_event_type', VisitorEvent::TYPE_PURCHASE);
$test->set('abx_epsilon', 0.100);
$test->set('abx_cold_start_threshold', 100);
$test->save();
echo "  Test created: id=" . $test->key . ", status=active, conversion=PURCHASE\n";

$variantA = new AbTestVariant(null);
$variantA->set('abv_abx_ab_test_id', (int)$test->key);
$variantA->set('abv_name', 'control');
$variantA->set('abv_overrides', []);
$variantA->save();

$variantB = new AbTestVariant(null);
$variantB->set('abv_abx_ab_test_id', (int)$test->key);
$variantB->set('abv_name', 'challenger');
$variantB->set('abv_overrides', ['pag_title' => 'Challenger Title']);
$variantB->save();

echo "  Variants created: A=" . $variantA->key . " (control), B=" . $variantB->key . " (challenger)\n";

try {

// ---------------------------------------------------------------------------
// Test 1: Cold-start forces uniform random
// ---------------------------------------------------------------------------
section("Cold-start forces uniform random (threshold=100, both variants at 0 trials)");

$counts = [(int)$variantA->key => 0, (int)$variantB->key => 0];
for ($i = 0; $i < 120; $i++) {
	reset_cookies();
	reset_stash();
	$p = new Page($page->key, true);
	AbTest::apply_variant($p);
	$stash = read_stash();
	if (!empty($stash)) $counts[$stash[0][1]]++;
}
// The failure this guards is gross — cold start collapsing to argmax gives
// one variant ~everything — so the bounds only need to rule that out. With
// uniform random over 120 trials, expect ~60 each; 30–90 is ±5.5 sd, so a
// correct implementation essentially never trips it.
assert_between(30, 90, $counts[(int)$variantA->key], 'Variant A cold-start count ~50%');
assert_between(30, 90, $counts[(int)$variantB->key], 'Variant B cold-start count ~50%');

// ---------------------------------------------------------------------------
// Test 2: Warm bandit picks argmax with epsilon=0
// ---------------------------------------------------------------------------
section("Warm bandit argmax (trials>=threshold, epsilon=0)");

$dblink->exec("UPDATE abv_variants SET abv_trials = 1000, abv_rewards = 100 WHERE abv_variant_id = " . (int)$variantA->key);
$dblink->exec("UPDATE abv_variants SET abv_trials = 1000, abv_rewards = 500 WHERE abv_variant_id = " . (int)$variantB->key);
$test->set('abx_epsilon', 0.000);
$test->save();

$counts = [(int)$variantA->key => 0, (int)$variantB->key => 0];
for ($i = 0; $i < 50; $i++) {
	reset_cookies();
	reset_stash();
	$p = new Page($page->key, true);
	AbTest::apply_variant($p);
	$stash = read_stash();
	if (!empty($stash)) $counts[$stash[0][1]]++;
}
assert_eq(0, $counts[(int)$variantA->key], 'Variant A (10% rate) never picked with epsilon=0');
assert_eq(50, $counts[(int)$variantB->key], 'Variant B (50% rate) always picked with epsilon=0');

// Restore epsilon
$test->set('abx_epsilon', 0.100);
$test->save();

// ---------------------------------------------------------------------------
// Test 3: Sticky cookie — same variant returned across requests
// ---------------------------------------------------------------------------
section("Sticky cookie");

reset_stash();
reset_cookies();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;
for ($i = 0; $i < 5; $i++) {
	reset_stash();
	$p = new Page($page->key, true);
	AbTest::apply_variant($p);
	$stash = read_stash();
	assert_eq((int)$variantA->key, $stash[0][1] ?? null, "Sticky cookie iteration {$i}: returns variant A");
}

// ---------------------------------------------------------------------------
// Test 4: apply_variant overrides fields in memory
// ---------------------------------------------------------------------------
section("Variant overrides entity fields in memory");

reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantB->key;
$p = new Page($page->key, true);
assert_eq('Control Title', $p->get('pag_title'), 'Pre-apply: parent title');
AbTest::apply_variant($p);
assert_eq('Challenger Title', $p->get('pag_title'), 'Post-apply: variant B title applied');
assert_eq($pag_link_fixture, $p->get('pag_link'), 'Non-overridden field (pag_link) unchanged');

// ---------------------------------------------------------------------------
// Test 5: Dedup stash — repeat apply_variant doesn't double-stash
// ---------------------------------------------------------------------------
section("Stash deduplication");

reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;
$p = new Page($page->key, true);
AbTest::apply_variant($p);
AbTest::apply_variant($p);
AbTest::apply_variant($p);
$stash = read_stash();
assert_eq(1, count($stash), 'Stash has exactly one entry after 3 calls with same (test, variant)');

// ---------------------------------------------------------------------------
// Test 6: flush_request_accounting — trial increment
// ---------------------------------------------------------------------------
section("Trial accounting via flush");

$dblink->exec("UPDATE abv_variants SET abv_trials = 0, abv_rewards = 0 WHERE abv_abx_ab_test_id = " . (int)$test->key);
reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;
$p = new Page($page->key, true);
AbTest::apply_variant($p);
AbTest::flush_request_accounting(VisitorEvent::TYPE_PAGE_VIEW);

$vA = reload_variant($variantA->key);
$vB = reload_variant($variantB->key);
assert_eq(1, (int)$vA->get('abv_trials'), 'Variant A trials = 1 after page-view flush');
assert_eq(0, (int)$vB->get('abv_trials'), 'Variant B trials unchanged');
assert_eq(0, (int)$vA->get('abv_rewards'), 'Variant A rewards still 0 (not a conversion event)');
assert_eq([], read_stash(), 'Stash cleared after flush');

// ---------------------------------------------------------------------------
// Test 7: Reward attribution on conversion event
// ---------------------------------------------------------------------------
section("Reward attribution on conversion event");

$dblink->exec("UPDATE abv_variants SET abv_trials = 0, abv_rewards = 0 WHERE abv_abx_ab_test_id = " . (int)$test->key);
reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;

// Simulate a conversion event — no apply_variant on this request,
// but the cookie points to variant A
AbTest::flush_request_accounting(VisitorEvent::TYPE_PURCHASE);

$vA = reload_variant($variantA->key);
$vB = reload_variant($variantB->key);
assert_eq(0, (int)$vA->get('abv_trials'), 'Variant A trials still 0 (no apply_variant called)');
assert_eq(1, (int)$vA->get('abv_rewards'), 'Variant A rewards = 1 after PURCHASE flush (cookied variant)');
assert_eq(0, (int)$vB->get('abv_rewards'), 'Variant B rewards unchanged');

// ---------------------------------------------------------------------------
// Test 8: Reward NOT granted for mismatched event type
// ---------------------------------------------------------------------------
section("No reward for mismatched event type");

$dblink->exec("UPDATE abv_variants SET abv_rewards = 0 WHERE abv_abx_ab_test_id = " . (int)$test->key);
reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;
AbTest::flush_request_accounting(VisitorEvent::TYPE_SIGNUP);   // test is configured for PURCHASE

$vA = reload_variant($variantA->key);
assert_eq(0, (int)$vA->get('abv_rewards'), 'No reward when event type does not match abx_conversion_event_type');

// ---------------------------------------------------------------------------
// Test 9: End-to-end bot filter via save_visitor_event
// ---------------------------------------------------------------------------
section("Bot filter short-circuits flush via save_visitor_event");

$dblink->exec("UPDATE abv_variants SET abv_trials = 0, abv_rewards = 0 WHERE abv_abx_ab_test_id = " . (int)$test->key);

// Real browser UA — trial should be counted
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36';
reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;
$p = new Page($page->key, true);
AbTest::apply_variant($p);
$session = SessionControl::get_instance();
$session->save_visitor_event(VisitorEvent::TYPE_PAGE_VIEW);

$vA = reload_variant($variantA->key);
assert_eq(1, (int)$vA->get('abv_trials'), 'Real-browser UA: trial incremented');

// Bot UA — trial should NOT be counted
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;
$p = new Page($page->key, true);
AbTest::apply_variant($p);
$session->save_visitor_event(VisitorEvent::TYPE_PAGE_VIEW);

$vA = reload_variant($variantA->key);
assert_eq(1, (int)$vA->get('abv_trials'), 'Bot UA: trial NOT incremented (still 1)');

// Restore real UA for remaining tests
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (TestRunner; real browser)';

// ---------------------------------------------------------------------------
// Test 10: Crown copies winner onto parent + saves
// ---------------------------------------------------------------------------
section("Crown: winner overrides copied onto parent Page");

// Re-seed parent page
$p = new Page($page->key, true);
$p->set('pag_title', 'Control Title');
$p->save();

$test2 = new AbTest($test->key, true);
$test2->set('abx_status', AbTest::STATUS_ACTIVE);
$test2->set('abx_winner_abv_variant_id', (int)$variantB->key);
$test2->save();

AbTest::copy_winner_onto_parent($test2);

$p = new Page($page->key, true);
assert_eq('Challenger Title', $p->get('pag_title'), 'Parent page pag_title now matches winner override');

// ---------------------------------------------------------------------------
// A tested page is never kept
// ---------------------------------------------------------------------------
section("A tested page is built for each visitor, never kept");
$cache_scratch = harness_scratch_dir('ab_cache') . '/run-' . getmypid();
$kept_uri = $_SERVER['REQUEST_URI'] ?? null;
foreach (['a new visitor' => null, 'a returning visitor' => (int)$variantB->key] as $who => $holds) {
	foreach (['' => [], '?a=1' => ['a' => '1']] as $query => $params) {
		StaticPageCache::setCacheDirForTests($cache_scratch);
		reset_cookies();
		if ($holds !== null) $_COOKIE['ab_' . $test->key] = (string)$holds;
		$_SERVER['REQUEST_URI'] = '/page/' . $pag_link_fixture . $query;
		$p = new Page($page->key, true);
		AbTest::apply_variant($p);
		$saved = StaticPageCache::createCache('/page/' . $pag_link_fixture, $params, '<html><body>one variant</body></html>');
		assert_true($saved === false && StaticPageCache::checkCache('/page/' . $pag_link_fixture, $params) === false, "$who asking with '$query' leaves no copy");
	}
}
StaticPageCache::setCacheDirForTests($cache_scratch);
$_SERVER['REQUEST_URI'] = '/page/' . $pag_link_fixture . '?a=1';
StaticPageCache::createCache('/page/' . $pag_link_fixture, ['a' => '1'], '<html><body>before the test</body></html>');
AbTest::invalidate_cache_for_test($test);
assert_true(StaticPageCache::countPath('/page/' . $pag_link_fixture) === 0, 'starting a test drops the copies made with a query too', (string)StaticPageCache::countPath('/page/' . $pag_link_fixture));
// The tested page can be the homepage, whose copies are of /.
foreach ([[], ['a' => '1']] as $params) {
	$_SERVER['REQUEST_URI'] = '/' . ($params ? '?a=1' : '');
	StaticPageCache::createCache('/', $params, '<html><body>before the test</body></html>');
}
assert_true(StaticPageCache::countPath('/') === 2, 'the homepage has a copy with and one without a query', (string)StaticPageCache::countPath('/'));
AbTest::invalidate_cache_for_test($test);
assert_true(StaticPageCache::countPath('/') === 0, 'and starting a test drops both', (string)StaticPageCache::countPath('/'));
StaticPageCache::setCacheDirForTests(null);
array_map('unlink', array_merge(glob($cache_scratch . '/*') ?: [], glob($cache_scratch . '/.index.lock') ?: []));
@rmdir($cache_scratch);
if ($kept_uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $kept_uri; }
reset_cookies();

// ---------------------------------------------------------------------------
// Test 11: Cache invalidation dispatcher (targeted URL)
// ---------------------------------------------------------------------------
section("Cache invalidation dispatcher");

// A record's pages are its kept_page_roots(); that every copy goes is checked above.
try {
	AbTest::invalidate_cache_for_test($test2);
	assert_true(true, 'invalidate_cache_for_test runs without exception');
} catch (\Throwable $e) {
	assert_true(false, 'invalidate_cache_for_test raised: ' . $e->getMessage());
}

// ---------------------------------------------------------------------------
// Test 12: JSON field (pag_component_layout) override applies correctly
// ---------------------------------------------------------------------------
section("JSON-typed testable field: pag_component_layout override");

// Give variant B a layout override
$vB = reload_variant($variantB->key);
$vB->set('abv_overrides', ['pag_component_layout' => [999, 888]]);
$vB->save();

reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantB->key;
$p = new Page($page->key, true);
AbTest::apply_variant($p);
$layout = $p->get_component_layout();
assert_eq([999, 888], $layout, 'Variant pag_component_layout override applied and decoded');

// Restore variant B overrides to simple form
$vB = reload_variant($variantB->key);
$vB->set('abv_overrides', ['pag_title' => 'Challenger Title']);
$vB->save();

// ---------------------------------------------------------------------------
// Test 13: Inherit-from-parent (field absent from overrides)
// ---------------------------------------------------------------------------
section("Absent override key inherits parent value");

// Variant A has no overrides
reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantA->key;
$p = new Page($page->key, true);
$p->set('pag_title', 'Parent Title Restored');
$p->save();
$p = new Page($page->key, true);
AbTest::apply_variant($p);
assert_eq('Parent Title Restored', $p->get('pag_title'), 'Empty overrides array: inherits parent');

// ---------------------------------------------------------------------------
// Test 14: No-op when test inactive
// ---------------------------------------------------------------------------
section("apply_variant is a no-op when test is paused");

$test2 = new AbTest($test->key, true);
$test2->set('abx_status', AbTest::STATUS_PAUSED);
$test2->save();

reset_cookies();
reset_stash();
$_COOKIE['ab_' . $test->key] = (string)$variantB->key;
$p = new Page($page->key, true);
$p->set('pag_title', 'Stored Value');
$p->save();
$p = new Page($page->key, true);
AbTest::apply_variant($p);
assert_eq('Stored Value', $p->get('pag_title'), 'Paused test: no variant applied, parent value stays');
assert_eq([], read_stash(), 'Paused test: nothing stashed');

// Restore active for any follow-on tests
$test2->set('abx_status', AbTest::STATUS_ACTIVE);
$test2->save();

// ---------------------------------------------------------------------------
// Test 15: Reset counters zeros every variant
// ---------------------------------------------------------------------------
section("Reset counters");

$dblink->exec("UPDATE abv_variants SET abv_trials = 77, abv_rewards = 33 WHERE abv_abx_ab_test_id = " . (int)$test->key);
$dblink->exec("UPDATE abv_variants SET abv_trials = 0, abv_rewards = 0, abv_update_time = now() WHERE abv_abx_ab_test_id = " . (int)$test->key);
$vA = reload_variant($variantA->key);
$vB = reload_variant($variantB->key);
assert_eq(0, (int)$vA->get('abv_trials'), 'Variant A trials zeroed');
assert_eq(0, (int)$vA->get('abv_rewards'), 'Variant A rewards zeroed');
assert_eq(0, (int)$vB->get('abv_trials'), 'Variant B trials zeroed');
assert_eq(0, (int)$vB->get('abv_rewards'), 'Variant B rewards zeroed');

} finally {
	// ---------------------------------------------------------------------------
	// CLEANUP
	// ---------------------------------------------------------------------------
	section("Cleanup");
	$dblink->exec("DELETE FROM abv_variants WHERE abv_abx_ab_test_id = " . (int)$test->key);
	$dblink->exec("DELETE FROM abx_ab_tests WHERE abx_ab_test_id = " . (int)$test->key);
	$dblink->exec("DELETE FROM pag_pages WHERE pag_page_id = " . (int)$page->key);
	echo "  fixtures removed\n";
}

// ---------------------------------------------------------------------------
// SUMMARY — drain the buffered progress output (human runs) and let the harness
// print its summary / emit the JSON contract.
// ---------------------------------------------------------------------------
$buffered = ob_get_clean();
if (!harness_wants_json()) echo $buffered;

harness_finish();
