<?php
/** @joinery-test
 * name: fork_security
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/ForkSecurity.php, public_html/includes/ForkSecurityTrackingSource.php, public_html/includes/PluginProvisioning.php, public_html/includes/Tracking.php, public_html/contracts.json, public_html/plugins/**plugin.json, public_html/theme/**theme.json]
 */
/**
 * A local fork that lacks a security fix is told on its own site
 * (fork_security_notice.md): the site works the answer out by itself once an
 * hour, records it for its management node, and shows what still stands at
 * the top of every admin page and in Needs You.
 *
 * Pinned here:
 *  - which packages are forks, and which of them are in use;
 *  - the recorded section: `since` carried, the newest five fixes of a fork
 *    named, the bounds, and "none" told from "not said";
 *  - a fork whose answer turns to "not known" keeps what was recorded, until
 *    its own manifest lists the fix;
 *  - a record is read through its shape and bounds, nothing taken as given;
 *  - the checks of the hourly report are never cut for the section;
 *  - the Needs You source: who sees it, the sentence, one entry a fix, a
 *    followed fix out and back, what ends it;
 *  - core's source holds its key over a plugin's.
 *
 * The forks are stand-ins in a scratch folder and the upgrade source is the
 * test's own. A sandboxed plugin with updates off has no stand-in here: none
 * is in the tree, and one cannot be made without a folder under plugins/.
 *
 * Run: php tests/run.php db --only=public_html/tests/unit/fork_security_test.php
 *
 * @version 1.1 - the count of fixes not named is carried while the answer is not known; a theme named as the look in use
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$suffix = strtolower(LibraryFunctions::random_string(6));
$scratch = harness_scratch_dir('fork_security');

/** A stand-in fork's folder, with the fixes its own manifest lists. */
function fs_fork_dir(string $scratch, string $name, array $own_fixes, string $type = 'plugin'): string {
	$dir = $scratch . '/' . $type . '_' . $name;
	@mkdir($dir, 0755, true);
	file_put_contents($dir . '/' . ($type === 'theme' ? 'theme.json' : 'plugin.json'),
		json_encode(array('name' => $name, 'version' => '1.4.1', 'receives_upgrades' => false) + ($own_fixes ? array('security_fixes' => $own_fixes) : array())));
	return $dir;
}

/** A fork as ForkSecurity::forks() gives it. */
function fs_fork(string $scratch, string $name, array $own_fixes = array(), bool $in_use = true, string $type = 'plugin'): array {
	return array('type' => $type, 'name' => $name, 'dir' => fs_fork_dir($scratch, $name, $own_fixes, $type), 'version' => '1.4.1', 'in_use' => $in_use);
}

/** One surveyed fork, as ForkSecurity::survey() gives it. */
function fs_surveyed(string $name, ?array $fixes, ?array $own = array(), string $type = 'plugin'): array {
	return array('type' => $type, 'name' => $name, 'version' => '1.4.1', 'known' => $fixes !== null, 'fixes' => $fixes ?? array(), 'own' => $own);
}

/** The versions a section names for one fork. */
function fs_versions(array $section, string $name): array {
	foreach ($section['lacking'] as $entry) {
		if ($entry['name'] === $name) {
			return array_column($entry['fixes'], 'version');
		}
	}
	return array();
}

/** A session that holds one permission level. */
function fs_session(int $level) {
	return new class($level) {
		private $level;
		public function __construct(int $level) { $this->level = $level; }
		public function get_permission() { return $this->level; }
	};
}

$forks = array();
ForkSecurity::forks_for_tests(function () use (&$forks) { return $forks; });
harness_defer(function () {
	ForkSecurity::forks_for_tests(null);
	ForkSecurityTrackingSource::forget();
});

// ------------------------------------------------------------------ forks()

section('Which packages are forks, and which are in use');

$row = function (string $name, bool $updates, int $active) {
	$p = new Plugin(NULL);
	$p->set('plg_name', $name);
	$p->set('plg_receives_upgrades', $updates);
	$p->set('plg_active', $active);
	return $p;
};
$theme_row = function (string $name, bool $updates, bool $active, bool $system) {
	$t = new Theme(NULL);
	$t->set('thm_name', $name);
	$t->set('thm_receives_upgrades', $updates);
	$t->set('thm_is_active', $active);
	$t->set('thm_is_system', $system);
	return $t;
};
$real_plugins = array_values(array_filter(array_map('basename', glob(PathHelper::getIncludePath('plugins') . '/*', GLOB_ONLYDIR)),
	function ($n) { return !SandboxPlugins::isSandboxed($n); }));
$real_themes = array_map('basename', glob(PathHelper::getIncludePath('theme') . '/*', GLOB_ONLYDIR));
if (count($real_plugins) < 2 || count($real_themes) < 3) {
	harness_skip('the fork rule against real folders', 'this tree has too few plugin or theme folders to stand in');
} else {
	$others = array_values($real_themes);
	$found = ForkSecurity::forks_of(
		array($row($real_plugins[0], false, 1), $row($real_plugins[1], false, 0), $row($real_plugins[0] . '_gone_' . $suffix, false, 1), $row($real_plugins[1], true, 1)),
		array($theme_row($others[0], false, true, false), $theme_row($others[1], false, false, true), $theme_row($others[2], false, false, false),
			$theme_row($others[0] . '_gone_' . $suffix, false, true, false), $theme_row($others[1], true, true, false)), '');
	$by = array();
	foreach ($found as $f) { $by[$f['type'] . '/' . $f['name']] = $f; }
	check(count($found) === 5, 'updates off and a folder make a fork; updates on, or no folder, do not', json_encode(array_keys($by)));
	check(($by['plugin/' . $real_plugins[0]]['in_use'] ?? null) === true && ($by['plugin/' . $real_plugins[1]]['in_use'] ?? null) === false,
		'a plugin is in use when it is switched on');
	check(($by['theme/' . $others[0]]['in_use'] ?? null) === true && ($by['theme/' . $others[1]]['in_use'] ?? null) === true
		&& ($by['theme/' . $others[2]]['in_use'] ?? null) === false, 'a theme is in use when it is the active one or a system one');
	check(is_dir($by['plugin/' . $real_plugins[0]]['dir'] ?? '') && is_dir($by['theme/' . $others[0]]['dir'] ?? ''), 'each names its folder');
	$as_look = ForkSecurity::forks_of(array(), array($theme_row($others[2], false, false, false)), $others[2]);
	$not_look = ForkSecurity::forks_of(array(), array($theme_row($others[2], false, false, false)), $others[0]);
	check(($as_look[0]['in_use'] ?? null) === true && ($not_look[0]['in_use'] ?? null) === false,
		'and a theme that is neither is in use when it is the look in use', json_encode(array($as_look, $not_look)));
	$site_look = (string)ThemeManager::getInstance()->activeLook();
	$asked = ForkSecurity::forks_of(array(), array($theme_row($others[2], false, false, false)));
	check(($asked[0]['in_use'] ?? null) === ($site_look === $others[2]), 'with no look given, the site\'s own is asked');
}

// ---------------------------------------------------------------- section()

section('The recorded section');

$now = '2026-12-27 09:00:04';
$later = '2026-12-27 10:00:07';
$none = ForkSecurity::section(array(), null, $now);
check($none === array('lacking' => array(), 'more' => 0), 'no fork: an empty list, which says "none"', json_encode($none));
check(ForkSecurity::section(array(fs_surveyed('store', array())), null, $now) === $none, 'a fork that lacks nothing is not listed');

$first = ForkSecurity::section(array(fs_surveyed('store', array('1.4.2' => 'A coupon could be used twice'))), null, $now);
check($first['lacking'] === array(array('type' => 'plugin', 'name' => 'store', 'version' => '1.4.1',
	'fixes' => array(array('version' => '1.4.2', 'line' => 'A coupon could be used twice', 'since' => $now)), 'more' => 0)) && $first['more'] === 0,
	'a fork that lacks one fix is listed with its line and when it was first recorded', json_encode($first));

$second = ForkSecurity::section(array(fs_surveyed('store', array('1.4.2' => 'A coupon could be used twice', '1.4.5' => 'A second hole'))), $first, $later);
check(array_column($second['lacking'][0]['fixes'], 'since', 'version') === array('1.4.2' => $now, '1.4.5' => $later),
	'`since` is carried for a fix the last record had and is now for a new one', json_encode($second));
$again = ForkSecurity::section(array(fs_surveyed('store', array('1.4.2' => 'x'))), array('lacking' => 'no'), $later);
check($again['lacking'][0]['fixes'][0]['since'] === $later, 'a last record that is not a section gives now');

$many = array();
for ($i = 1; $i <= 21; $i++) { $many[] = fs_surveyed(sprintf('fork%02d', $i), array('1.0.1' => 'A hole')); }
shuffle($many);
$capped = ForkSecurity::section($many, null, $now);
check(count($capped['lacking']) === ForkSecurity::FORKS_MAX && $capped['more'] === 1 && $capped['lacking'][0]['name'] === 'fork01'
	&& $capped['lacking'][19]['name'] === 'fork20', '21 forks give 20 in name order and count the last', json_encode(array_column($capped['lacking'], 'name')));

$six = array('1.4.2' => 'a', '1.4.3' => 'b', '1.4.9' => 'c', '1.4.10' => 'd', '1.5.0' => 'e', '1.4.4' => 'f');
$newest = ForkSecurity::section(array(fs_surveyed('store', $six)), null, $now);
check(fs_versions($newest, 'store') === array('1.4.3', '1.4.4', '1.4.9', '1.4.10', '1.5.0') && $newest['lacking'][0]['more'] === 1,
	'six fixes give the five newest, with 1.4.10 above 1.4.9, and count the oldest', json_encode($newest['lacking'][0]));
$five = $six;
unset($five['1.5.0']);
$with_five = ForkSecurity::section(array(fs_surveyed('store', $five)), null, $now);
$with_sixth = ForkSecurity::section(array(fs_surveyed('store', $six)), $with_five, $later);
check(in_array('1.5.0', fs_versions($with_sixth, 'store'), true) && !in_array('1.4.2', fs_versions($with_sixth, 'store'), true),
	'a sixth, newer fix is named and the oldest is the one counted', json_encode(fs_versions($with_sixth, 'store')));

$long = array();
for ($i = 1; $i <= 20; $i++) {
	$fixes = array();
	for ($j = 1; $j <= 5; $j++) { $fixes['1.0.' . $j] = str_repeat('x', 200); }
	$long[] = fs_surveyed(sprintf('long%02d_', $i) . str_repeat('n', 100), $fixes);
}
$bounded = ForkSecurity::section($long, null, $now);
check(strlen(json_encode($bounded)) <= ForkSecurity::SECTION_BYTES_MAX && count($bounded['lacking']) < 20
	&& count($bounded['lacking']) + $bounded['more'] === 20, 'a section that would pass its size stops before the entry that would, and counts the rest',
	strlen(json_encode($bounded)) . ' bytes, ' . count($bounded['lacking']) . ' forks, more ' . $bounded['more']);

$odd = ForkSecurity::section(array(fs_surveyed('store', array('1.4' => 'two numbers', '1.4.2' => "two\nlines " . str_repeat('y', 300))),
	fs_surveyed('bad name', array('1.0.1' => 'x')), fs_surveyed('core', array('1.0.1' => 'x'), array(), 'core')), null, $now);
check(count($odd['lacking']) === 1 && fs_versions($odd, 'store') === array('1.4.2') && mb_strlen($odd['lacking'][0]['fixes'][0]['line']) === 200
	&& strpos($odd['lacking'][0]['fixes'][0]['line'], "\n") === false, 'a version that is not three numbers, a name or a type that is not one are left out; a line is one line of 200',
	json_encode($odd));

// ----------------------------------------------------- "not known" keeps it

section('A fork whose answer is not known keeps what was recorded');

$kept = ForkSecurity::section(array(fs_surveyed('store', null)), $second, '2026-12-27 11:00:00');
check(array_column($kept['lacking'][0]['fixes'] ?? array(), 'since', 'version') === array('1.4.2' => $now, '1.4.5' => $later),
	'both fixes stay, each with its first `since`', json_encode($kept));
$partly = ForkSecurity::section(array(fs_surveyed('store', null, array('1.4.2'))), $second, '2026-12-27 11:00:00');
check(fs_versions($partly, 'store') === array('1.4.5'), 'one the copy lists since then is dropped');
$unread = ForkSecurity::section(array(fs_surveyed('store', null, null)), $second, '2026-12-27 11:00:00');
check(fs_versions($unread, 'store') === array('1.4.2', '1.4.5'), 'a manifest that cannot be read lists nothing, so both stay');
check(ForkSecurity::section(array(fs_surveyed('own_plugin', null)), $second, $later)['lacking'] === array(),
	'a fork with no answer and nothing recorded is not listed, and one no longer surveyed is dropped');

// Seven lacking: five named, two counted. The count is carried with the names.
$seven = array();
for ($i = 1; $i <= 7; $i++) { $seven['1.0.' . $i] = 'Hole ' . $i; }
$known7 = ForkSecurity::section(array(fs_surveyed('store', $seven)), null, $now);
$down7 = ForkSecurity::section(array(fs_surveyed('store', null)), $known7, $later);
check(fs_versions($known7, 'store') === array('1.0.3', '1.0.4', '1.0.5', '1.0.6', '1.0.7') && $known7['lacking'][0]['more'] === 2
	&& fs_versions($down7, 'store') === fs_versions($known7, 'store') && $down7['lacking'][0]['more'] === 2,
	'seven lacking, then not known: the five named and the count of two are both kept', json_encode($down7['lacking'][0] ?? null));
$listed5 = ForkSecurity::section(array(fs_surveyed('store', null, array('1.0.3', '1.0.4', '1.0.5', '1.0.6', '1.0.7'))), $down7, $later);
check(count($listed5['lacking']) === 1 && $listed5['lacking'][0]['fixes'] === array() && $listed5['lacking'][0]['more'] === 2,
	'the copy then lists the five named: the entry stays for the two not named, so the record does not say "none"', json_encode($listed5));
check(ForkSecurity::normalize($listed5)['lacking'] === $listed5['lacking'], 'and such an entry reads back as written');
$named_again = ForkSecurity::section(array(fs_surveyed('store', array('1.0.1' => 'Hole 1', '1.0.2' => 'Hole 2'))), $listed5, '2026-12-27 12:00:00');
check(fs_versions($named_again, 'store') === array('1.0.1', '1.0.2') && $named_again['lacking'][0]['more'] === 0, 'known again, the two are named and nothing is counted');

// A real survey, the source up and then down with nothing remembered.
$copy_files = array();
foreach (array('plugins', 'themes') as $list) {
	foreach (array('json', 'failed') as $ext) {
		$file = PathHelper::getSiteRoot() . '/cache/marketplace_' . $list . '.' . $ext;
		$copy_files[$file] = array(is_file($file) ? file_get_contents($file) : null, is_file($file) ? filemtime($file) : null);
	}
}
harness_defer(function () use ($copy_files) {
	MarketplaceClient::catalog_fetcher(null);
	foreach ($copy_files as $file => $had) {
		@unlink($file);
		if ($had[0] !== null) {
			file_put_contents($file, $had[0]);
			@touch($file, $had[1]);
		}
	}
});
$forget_copy = function () use ($copy_files) {
	foreach (array_keys($copy_files) as $file) { @unlink($file); }
};
$source_says = null;
$asks = 0;
$own_source = function ($type) use (&$source_says, &$asks) { $asks++; return $source_says; };
$new_request = function () use ($own_source) { MarketplaceClient::catalog_fetcher($own_source); };

$alpha = 'fsalpha' . $suffix;
$beta = 'fsbeta' . $suffix;
$resting = 'fsrest' . $suffix;
$forks = array(fs_fork($scratch, $alpha), fs_fork($scratch, $beta, array('1.0.1' => 'done here')), fs_fork($scratch, $resting, array(), false));
$source_says = array('bytes' => 600, 'items' => array(
	array('directory_name' => $alpha, 'version' => '1.0.2', 'security_fixes' => array('1.0.1' => 'A hole')),
	array('directory_name' => $beta, 'version' => '1.0.2', 'security_fixes' => array('1.0.1' => 'A hole')),
	array('directory_name' => $resting, 'version' => '1.0.2', 'security_fixes' => array('1.0.1' => 'A hole')),
));
$forget_copy();
$new_request();
if (MarketplaceClient::is_root()) {
	harness_skip('a survey against a stand-in source', 'this is the site releases come from: it has no source to ask');
} else {
	$survey = ForkSecurity::survey();
	$by = array_column($survey, null, 'name');
	check(count($survey) === 2 && !isset($by[$resting]), 'a fork that is not in use is not asked about', json_encode(array_keys($by)));
	check(($by[$alpha]['known'] ?? null) === true && ($by[$alpha]['fixes'] ?? null) === array('1.0.1' => 'A hole') && ($by[$alpha]['own'] ?? null) === array(),
		'a fork in use that lacks a fix answers known, with the line', json_encode($by[$alpha] ?? null));
	check(($by[$beta]['known'] ?? null) === true && ($by[$beta]['fixes'] ?? null) === array() && ($by[$beta]['own'] ?? null) === array('1.0.1'),
		'one that lists the fix answers known, with none');
	$up = ForkSecurity::for_report(null, $now);
	check(fs_versions($up, $alpha) === array('1.0.1') && fs_versions($up, $beta) === array(), 'the hour\'s section lists the one that lacks it', json_encode($up));

	$source_says = null;
	$forget_copy();
	$new_request();
	$down_survey = array_column(ForkSecurity::survey(), null, 'name');
	check(($down_survey[$alpha]['known'] ?? null) === false, 'with the source down and nothing remembered the answer is not known');
	$down = ForkSecurity::for_report($up, $later);
	check(fs_versions($down, $alpha) === array('1.0.1') && ($down['lacking'][0]['fixes'][0]['since'] ?? '') === $now,
		'and the fix stays recorded, with its first `since`', json_encode($down));
	file_put_contents($forks[0]['dir'] . '/plugin.json', json_encode(array('name' => $alpha, 'version' => '1.4.1', 'security_fixes' => array('1.0.1' => 'made here'))));
	check(ForkSecurity::for_report($down, $later) === $none, 'until the copy lists it');
	fs_fork_dir($scratch, $alpha, array());
}
MarketplaceClient::catalog_fetcher(null);

// --------------------------------------------------------------- standing()

section('Only what still stands is shown');

$forks = array(fs_fork($scratch, 'store'), fs_fork($scratch, 'look', array(), true, 'theme'));
$recorded = ForkSecurity::normalize(array('more' => 0, 'lacking' => array(
	array('type' => 'plugin', 'name' => 'store', 'version' => '1.4.0', 'more' => 2, 'fixes' => array(
		array('version' => '1.4.2', 'line' => 'A coupon could be used twice', 'since' => $now), array('version' => '1.4.5', 'line' => 'A second hole', 'since' => $later))),
	array('type' => 'theme', 'name' => 'look', 'version' => '2.0.0', 'more' => 0, 'fixes' => array(array('version' => '2.0.1', 'line' => 'A script in a title', 'since' => $now))),
)));
$stands = ForkSecurity::standing($recorded);
check(count($stands['lacking']) === 2 && $stands['lacking'][0]['version'] === '1.4.1' && $stands['lacking'][0]['more'] === 2,
	'a recorded fix of a fork in use stays, with the copy\'s version as it is now', json_encode($stands));
fs_fork_dir($scratch, 'store', array('1.4.2' => 'made here'));
check(fs_versions(ForkSecurity::standing($recorded), 'store') === array('1.4.5'), 'a fix goes when the copy\'s manifest lists it');
fs_fork_dir($scratch, 'store', array('1.4.2' => 'made here', '1.4.5' => 'made here'));
$all_named = ForkSecurity::standing($recorded);
check(array_column($all_named['lacking'], 'name') === array('store', 'look') && $all_named['lacking'][0]['fixes'] === array() && $all_named['lacking'][0]['more'] === 2,
	'a fork that lists every named fix stays while the record counts fixes it did not name', json_encode($all_named['lacking'][0] ?? null));
fs_fork_dir($scratch, 'look', array('2.0.1' => 'made here'), 'theme');
check(array_column(ForkSecurity::standing($recorded)['lacking'], 'name') === array('store'), 'and one with nothing counted goes when it lists them all');
fs_fork_dir($scratch, 'look', array(), 'theme');
fs_fork_dir($scratch, 'store', array());
$forks[0]['in_use'] = false;
check(array_column(ForkSecurity::standing($recorded)['lacking'], 'name') === array('look'), 'a plugin that is switched off is not shown');
$forks = array($forks[1]);
check(array_column(ForkSecurity::standing($recorded)['lacking'], 'name') === array('look'), 'nor one that takes updates again, or whose folder is gone');
$asked = 0;
ForkSecurity::forks_for_tests(function () use (&$asked) { $asked++; return array(); });
ForkSecurity::standing(array('lacking' => array(), 'more' => 3, 'unreadable' => 0));
check($asked === 0, 'a record that names nothing reads no fork');
ForkSecurity::forks_for_tests(function () use (&$forks) { return $forks; });

// -------------------------------------------------------------- normalize()

section('A record is read through its shape and bounds');

check(ForkSecurity::normalize(null) === null && ForkSecurity::normalize('none') === null && ForkSecurity::normalize(array('more' => 0)) === null
	&& ForkSecurity::normalize(array('lacking' => 'none')) === null, 'what is not a section is not one');
check(ForkSecurity::normalize(array('lacking' => array())) === array('lacking' => array(), 'more' => 0, 'unreadable' => 0), 'an empty list is "none"');
$fix = array('version' => '1.0.1', 'line' => 'A hole', 'since' => $now);
$name_128 = str_repeat('n', 128);
$read = ForkSecurity::normalize(array('more' => '4', 'lacking' => array(
	array('type' => 'plugin', 'name' => 'good', 'version' => '1.0.0', 'more' => 1, 'fixes' => array($fix,
		array('version' => '1.0', 'line' => 'two numbers'), array('version' => '1.0.1', 'line' => 'twice'), 'not a fix',
		array('version' => '1.0.2', 'line' => str_repeat('z', 300) . "\x07", 'since' => 'yesterday'))),
	array('type' => 'plugin', 'name' => 'with/slash', 'fixes' => array($fix)),
	array('type' => 'plugin', 'name' => $name_128 . 'n', 'fixes' => array($fix)),
	array('type' => 'core', 'name' => 'core', 'fixes' => array($fix)),
	array('type' => 'theme', 'name' => $name_128, 'fixes' => array($fix)),
	array('type' => 'plugin', 'name' => 'good', 'fixes' => array($fix)),
	'not an entry',
	array('type' => 'plugin', 'name' => 'empty', 'fixes' => array()),
)));
check($read['more'] === 4 && array_column($read['lacking'], 'name') === array('good', $name_128), 'a name with a slash, one of 129 characters, a type that is not one and a name given twice are left out; one of 128 is kept',
	json_encode(array_column($read['lacking'], 'name')));
check($read['unreadable'] === 8, 'and each is counted, with the fixes that did not fit', (string)$read['unreadable']);
check(array_column($read['lacking'][0]['fixes'], 'version') === array('1.0.1', '1.0.2') && mb_strlen($read['lacking'][0]['fixes'][1]['line']) === 200
	&& $read['lacking'][0]['fixes'][1]['since'] === '' && $read['lacking'][0]['more'] === 1, 'a line is cut at 200 with no control character, and a time that is not one is blank',
	json_encode($read['lacking'][0]));
$thirty = array();
for ($i = 1; $i <= 30; $i++) { $thirty[] = array('type' => 'plugin', 'name' => 'f' . $i, 'fixes' => array($fix, array('version' => '1.0.2', 'line' => 'b'),
	array('version' => '1.0.3', 'line' => 'c'), array('version' => '1.0.4', 'line' => 'd'), array('version' => '1.0.5', 'line' => 'e'), array('version' => '1.0.6', 'line' => 'f'))); }
$wide = ForkSecurity::normalize(array('more' => 99999, 'lacking' => $thirty));
check(count($wide['lacking']) === 20 && $wide['more'] === ForkSecurity::MORE_MAX && count($wide['lacking'][0]['fixes']) === 5 && $wide['lacking'][0]['more'] === 1,
	'30 forks give 20, six fixes give five, and a count is held to its bound', $wide['more'] . ', ' . count($wide['lacking']));

// ----------------------------------------------------------- the hourly report

section('The hourly report carries it, and its checks come first');

$report = array('checked' => $now, 'checks' => array(array('plugin' => 'core', 'key' => 'composer', 'label' => 'x', 'state' => 'verified', 'reason' => '')));
check(PluginProvisioning::withForkSecurity($report, null) === $report, 'no section: the report does not say');
$with = PluginProvisioning::withForkSecurity($report, $first);
check($with['fork_security'] === $first && $with['checks'] === $report['checks'], 'the section rides beside the checks');
$full = $report;
for ($i = 0; $i < PluginProvisioning::FLEET_CHECKS_MAX; $i++) {
	// 160 characters that JSON writes as six bytes each: the checks alone are about 52 KiB.
	$full['checks'][] = array('plugin' => 'p' . $i, 'key' => 'k', 'label' => 'A check', 'state' => 'unmet', 'reason' => str_repeat('é', 160));
}
check(strlen(json_encode($full)) < PluginProvisioning::FLEET_REPORT_BYTES_MAX
	&& strlen(json_encode($full + array('fork_security' => $bounded))) > PluginProvisioning::FLEET_REPORT_BYTES_MAX, 'the stand-in report fits alone and not with the section');
$gave_way = PluginProvisioning::withForkSecurity($full, $bounded);
check($gave_way['checks'] === $full['checks'] && $gave_way['fork_security'] === array('lacking' => array(), 'more' => 20)
	&& strlen(json_encode($gave_way)) < 65536, 'checks that fill the report leave the section empty, its `more` counting the forks, and every check is still there',
	strlen(json_encode($gave_way)) . ' bytes');
check(strlen(json_encode(PluginProvisioning::withForkSecurity($report, $bounded))) <= PluginProvisioning::FLEET_REPORT_BYTES_MAX,
	'the largest section fits beside a small report');

// Fifty full reasons in letters JSON writes as six bytes each: about 150 KiB, which the agent would drop whole (card 375).
$huge = $report;
for ($i = 1; $i < PluginProvisioning::FLEET_CHECKS_MAX; $i++) {
	$huge['checks'][] = array('plugin' => 'p' . $i, 'key' => 'k' . $i, 'label' => 'A check', 'state' => 'unmet',
		'reason' => $i <= 3 ? 'short ' . $i : str_repeat('é', PluginProvisioning::FLEET_REASON_MAX));
}
$fitted = PluginProvisioning::fitChecks($huge);
$bytes = strlen(json_encode($fitted));
$lengths = array_unique(array_map('mb_strlen', array_column(array_slice($fitted['checks'], 4), 'reason')));
check(strlen(json_encode($huge)) > 65536 && $bytes <= PluginProvisioning::FLEET_REPORT_BYTES_MAX && $bytes > PluginProvisioning::FLEET_REPORT_BYTES_MAX - 600,
	'checks too long for the record are cut to fit it, and no shorter than it takes', $bytes . ' bytes');
check(count($fitted['checks']) === PluginProvisioning::FLEET_CHECKS_MAX
	&& array_map(function ($c) { unset($c['reason']); return $c; }, $fitted['checks']) === array_map(function ($c) { unset($c['reason']); return $c; }, $huge['checks']),
	'every check is still there, with its name and state');
check(array_slice($fitted['checks'], 0, 4) === array_slice($huge['checks'], 0, 4) && count($lengths) === 1 && mb_substr(end($fitted['checks'])['reason'], -1) === '…',
	'only the longest reasons are cut, all to one length, and say so', implode(', ', $lengths));
$wordy = $huge;
foreach ($wordy['checks'] as $i => $c) { $wordy['checks'][$i]['label'] = str_repeat('é', 300); }
check(strlen(json_encode(PluginProvisioning::fitChecks($wordy))) <= PluginProvisioning::FLEET_REPORT_BYTES_MAX, 'labels that fill it by themselves are cut after the reasons');
check(PluginProvisioning::fitChecks($full) === $full && PluginProvisioning::fitChecks(array('checked' => $now, 'checks' => array()))['checks'] === array(), 'a report that fits is left alone');

ForkSecurity::forks_for_tests(function () { throw new RuntimeException('the rows could not be read'); });
check(ForkSecurity::for_report($first, $later) === $first, 'a section that throws gives the last section again');
check(ForkSecurity::for_report(null, $later) === null, 'and nothing when there is none, so the report says "not said"');
ForkSecurity::forks_for_tests(function () use (&$forks) { return $forks; });
harness_set_setting_mem(PluginProvisioning::FLEET_REPORT_SETTING, json_encode($with));
$back = ForkSecurity::recorded();
check($back !== null && fs_versions($back, 'store') === array('1.4.2'), 'the recorded report is read back with its section', json_encode($back));
harness_set_setting_mem(PluginProvisioning::FLEET_REPORT_SETTING, json_encode($report));
check(ForkSecurity::recorded() === null, 'a report without the section did not say');

// ------------------------------------------------------- the Needs You source

section('The Needs You source');

$need = Access::level('config:read');
$may = fs_session($need);
$may_not = fs_session($need - 1);
$source = new ForkSecurityTrackingSource();
$trk = 'fstest.t' . $suffix;
$fs_store = 'fsstore' . $suffix;
$fs_look = 'fslook' . $suffix;
$record = function (array $section) {
	harness_set_setting_mem(PluginProvisioning::FLEET_REPORT_SETTING, json_encode(array('checked' => '2026-12-27 09:00:04', 'checks' => array(), 'fork_security' => $section)));
	ForkSecurityTrackingSource::forget();
};
/** Remove every link this run made. */
function fs_links_cleanup(string $mark): void {
	foreach (new MultiTrackingLink(array('trl_source' => ForkSecurityTrackingSource::KEY)) as $link) {
		if (strpos((string)$link->get('trl_source_ref'), $mark) !== false) {
			$link->permanent_delete();
		}
	}
}
register_shutdown_function('fs_links_cleanup', $suffix);

check($source->key() === 'core.fork_security' && Tracking::is_key($source->key()), 'its key is a key');
check(ForkSecurityTrackingSource::sentence(1, 1, false) === 'A local fork lacks a security fix.'
	&& ForkSecurityTrackingSource::sentence(2, 3, false) === '2 local forks lack 3 security fixes.'
	&& ForkSecurityTrackingSource::sentence(1, 2, false) === '1 local fork lacks 2 security fixes.'
	&& ForkSecurityTrackingSource::sentence(1, 1, true) === 'At least 1 local fork lacks 1 security fix.'
	&& ForkSecurityTrackingSource::sentence(0, 0, true) === 'Local forks here lack security fixes.', 'the sentence, for one, for several, and for a record that left something out');

$forks = array(fs_fork($scratch, $fs_store), fs_fork($scratch, $fs_look, array(), true, 'theme'));
$one = array('more' => 0, 'lacking' => array(array('type' => 'plugin', 'name' => $fs_store, 'version' => '1.4.1', 'more' => 0,
	'fixes' => array(array('version' => '1.4.2', 'line' => 'A coupon could be used twice', 'since' => $now)))));
$record($one);
$asked = 0;
ForkSecurity::forks_for_tests(function () use (&$forks, &$asked) { $asked++; return $forks; });
check($source->count($may_not) === null && $source->items($may_not, 50) === array() && $source->describe('plugin/' . $fs_store . '/1.4.2', $may_not) === null && $asked === 0,
	'a viewer who may not open the Plugins page gets nothing, and nothing is read for them');
$c = $source->count($may);
check($c !== null && $c['needs_you'] === 1 && $c['sentence'] === 'A local fork lacks a security fix.' && $c['url'] === '/admin/admin_updates' && $c['level'] === 'warning',
	'one fix: the one-fix sentence, a warning, the Updates page', json_encode($c));
$items = $source->items($may, 50);
$ref = 'plugin/' . $fs_store . '/1.4.2';
check(count($items) === 1 && $items[0]['ref'] === $ref && $items[0]['title'] === 'Plugin ' . $fs_store . ' (local fork) lacks security fix 1.4.2'
	&& $items[0]['detail'] === 'A coupon could be used twice. The copy here is 1.4.1.' && $items[0]['when'] === $now && $items[0]['url'] === '/admin/admin_plugins',
	'one entry a fix: its ref, title, line, `since` and page', json_encode($items));
$source->count($may);
check($asked === 1, 'worked out once a request', (string)$asked);
$d = $source->describe($ref, $may);
check($d !== null && strpos($d['text'], 'list its version all the same') !== false && strpos($d['text'], 'Updates from Joinery') !== false
	&& $d['state'] === 'lacking since 2026-12-27', 'describing one says what ends it, and since when', json_encode($d));
$refused = '';
try { $source->triage($ref, 'resolved', $may); } catch (TrackingException $e) { $refused = $e->getMessage(); }
check($source->triageOptions() === array() && strpos($refused, 'not settled here') !== false, 'nothing settles it from the inbox');

$three = $one;
$three['lacking'][0]['fixes'][] = array('version' => '1.4.5', 'line' => 'A second hole.', 'since' => $later);
$three['lacking'][] = array('type' => 'theme', 'name' => $fs_look, 'version' => '2.0.0', 'more' => 0, 'fixes' => array(array('version' => '2.0.1', 'line' => 'A script in a title', 'since' => $now)));
$record($three);
$c = $source->count($may);
check($c['needs_you'] === 3 && $c['sentence'] === '2 local forks lack 3 security fixes.', 'two forks and three fixes: the counted sentence', json_encode($c));
check(array_column($source->items($may, 50), 'url') === array('/admin/admin_plugins', '/admin/admin_plugins', '/admin/admin_themes')
	&& count($source->items($may, 2)) === 2, 'a theme\'s entry goes to the Themes page, and the limit holds');
$left = $three;
$left['more'] = 2;
$left['lacking'][0]['more'] = 1;
$record($left);
$c = $source->count($may);
check($c['needs_you'] === 6 && $c['sentence'] === 'At least 2 local forks lack 3 security fixes.', 'a record that left something out says "at least" and counts it', json_encode($c));
$record(array('lacking' => array(), 'more' => 4));
$c = $source->count($may);
check($c !== null && $c['needs_you'] === 4 && $c['sentence'] === 'Local forks here lack security fixes.' && $source->items($may, 50) === array(),
	'a record with no room to name any still says so', json_encode($c));
$record(array('lacking' => array(), 'more' => 0));
check($source->count($may) === null, 'a record that says "none" adds nothing to the line');

// Followed on a card, and back when the card is finished with the fix still lacking.
Tracking::sources();
Tracking::resetForTests();
Tracking::add($source);
$noted = array();
Tracking::tracker($trk, array(
	'label'    => 'Make a test thing',
	'start'    => function ($s, $r) { return '/profile/x/track'; },
	'describe' => function ($r, $session) { return array('label' => 'Thing ' . $r, 'url' => '/profile/x?c=' . $r); },
	'note'     => function ($r, $text) use (&$noted) { $noted[] = $text; },
));
$record($three);
Tracking::link(ForkSecurityTrackingSource::KEY, $ref, $trk, '41', 0);
$c = $source->count($may);
check($c['needs_you'] === 2 && !in_array($ref, array_column($source->items($may, 50), 'ref'), true) && $source->describe($ref, $may) !== null,
	'a followed fix is out of the count and the entries, and still described', json_encode($c));
$second_ref = 'plugin/' . $fs_store . '/1.4.5';
check(in_array($second_ref, array_column($source->items($may, 50), 'ref'), true), 'a second fix of the same fork is its own entry while the first is followed');
Tracking::finished($trk, '41');
ForkSecurityTrackingSource::forget();
check($source->count($may)['needs_you'] === 3 && in_array($ref, array_column($source->items($may, 50), 'ref'), true),
	'its card finished with the fix still lacking, it waits again');
$relinked = true;
try { Tracking::link(ForkSecurityTrackingSource::KEY, $ref, $trk, '42', 0); } catch (TrackingException $e) { $relinked = false; }
check($relinked && $source->count($may)['needs_you'] === 2, 'and can be followed afresh');
fs_fork_dir($scratch, $fs_store, array('1.4.2' => 'made here', '1.4.5' => 'made here'));
ForkSecurityTrackingSource::forget();
check($source->describe($ref, $may) === null && $source->count($may)['needs_you'] === 1, 'a fix the copy lists is gone at once, before the next record');
fs_links_cleanup($suffix);

// ------------------------------------------------------- core's own source

section('Core\'s source holds its key');

Tracking::resetForTests(true);
check(Tracking::has_source('core.fork_security') && array_keys(Tracking::sources())[0] === 'core.fork_security', 'it is a source, read first, with the declared ones',
	implode(', ', array_keys(Tracking::sources())));
Tracking::resetForTests();
check(!Tracking::has_source('core.fork_security'), 'forgotten with them');
Tracking::resetForTests(true);
check(Tracking::has_source('core.fork_security'), 'and read again with them');
$contracts = json_decode((string)file_get_contents(PathHelper::getIncludePath('contracts.json')), true);
check(in_array('core.fork_security', (array)($contracts['tracking_source']['reserved'] ?? array()), true)
	&& array_keys(Tracking::CORE_SOURCES) === (array)($contracts['tracking_source']['reserved'] ?? array()),
	'contracts.json reserves exactly core\'s keys, so a plugin that declares one is refused');
$boot = (string)file_get_contents(PathHelper::getIncludePath('includes/Tracking.php'));
check(strpos($boot, 'self::CORE_SOURCES') !== false && strpos($boot, 'self::CORE_SOURCES') < strpos($boot, 'PluginContracts::instances($contract)'),
	'boot() reads core\'s before it asks for the plugins\' declarations, so a plugin\'s cannot take the key');

Tracking::resetForTests();
harness_finish();
