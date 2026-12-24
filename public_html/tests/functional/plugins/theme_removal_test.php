<?php
/** @joinery-test
 * name: theme_removal
 * tier: test-db
 * alone: true
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/ThemeManager.php, public_html/includes/ThemeRemoval.php, public_html/includes/PluginRemoval.php, public_html/utils/root_request.php, public_html/adm/admin_themes.php, public_html/adm/logic/admin_themes_logic.php]
 */
/**
 * Permanently Delete on a theme, on a tree the web side cannot write.
 *
 * ThemeManager::deleteTheme() marks the row and queues a `remove_theme` root
 * request; root (utils/root_request.php, run here for real as the test's own
 * user, against a request folder of the test's own) checks for itself and
 * removes theme/<name>; the row goes after the files. What this pins, against a
 * fixture theme written under theme/ for the run and removed after it:
 *   - a system theme, the active theme and the applied look are refused when
 *     asked, with nothing queued, and refused by root when the site began to use
 *     the theme after it was asked
 *   - one request however often it is asked; the files and the row stay until
 *     root has run
 *   - the Themes page says what is happening while it waits, when it failed (and
 *     offers it again) and shows no such theme once it is done
 *   - a sync leaves a theme being deleted alone, puts one that root did not
 *     remove back to installed, and removes the row of one whose files are gone
 *   - the vault health row names an unsigned theme only while its files are here
 *
 * Writes go to the test database. Root's folder is a scratch one
 * (RootState::$override), so no request here reaches this machine's root.
 *
 * Run:  php tests/functional/plugins/theme_removal_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/test_plugins.php');
require_once(__DIR__ . '/../../lib/page.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$NAME = 'zzremovaltheme';
$dir = PathHelper::getAbsolutePath('theme/' . $NAME);
$manager = ThemeManager::getInstance();

$root = harness_scratch_dir('theme_removal');
foreach (array('running', 'done', 'failed') as $state) {
	@mkdir($root . '/root_request_outcomes/' . $state, 0770, true);
}
RootState::$override = $root;
RootRequest::$queue_stand_in = null;

$row = function () use ($NAME) { return Theme::get_by_theme_name($NAME); };
$write = function (array $extra = array()) use ($dir, $NAME) {
	@mkdir($dir . '/assets/css', 0755, true);
	file_put_contents($dir . '/theme.json', json_encode($extra + array('name' => $NAME, 'display_name' => 'Removal fixture',
		'version' => '1.0.0', 'description' => 'Harness fixture; safe to delete', 'styles' => array('assets/css/look.css'))));
	file_put_contents($dir . '/assets/css/look.css', ".jy-ui { --jy-radius: 2px }\n");
	foreach (array($dir, $dir . '/assets', $dir . '/assets/css') as $d) { @chmod($d, 0755); }
	foreach (array($dir . '/theme.json', $dir . '/assets/css/look.css') as $f) { @chmod($f, 0644); }
	ThemeHelper::forget($NAME);
};
$queued = function () use ($root) {
	return array_map(function ($f) { return basename($f, '.json'); }, glob($root . '/root_requests/*.json') ?: array());
};
$throws = function (callable $fn) {
	try { $fn(); return ''; } catch (Exception $e) { return $e->getMessage() ?: '(empty)'; }
};
$set = function (string $setting, string $value) {
	Setting::put($setting, $value);
	Globalvars::get_instance()->forget_setting($setting);
};
$slots = array('theme_template' => (string)get_setting_raw('theme_template'), 'theme_look' => (string)get_setting_raw('theme_look'));

// The runner's part around the dispatcher: the request goes to running/, the
// dispatcher runs, and the request ends in done/ or failed/ with its exit code.
// The dispatcher itself is the one root runs, in a process of its own.
$in_child = '$db = DbConnector::get_instance(); $db->set_test_mode(); RootState::$override = ' . var_export($root, true) . ';';
$move = function (string $id, string $from, string $to) use ($root) {
	rename("$root/$from/$id.json", "$root/root_request_outcomes/$to/$id.json");
};
$carry_out = function (string $id) use ($root, $in_child, $move) {
	$move($id, 'root_requests', 'running');
	list($out, , $err) = harness_page_in_child('', array('code' => $in_child
		. '$argv = array("root_request.php", "remove_theme", "--request=' . $id . '"); require(PathHelper::getIncludePath("utils/root_request.php"));'));
	$done = strpos($out, 'removed theme/') !== false || strpos($out, 'is already gone') !== false;
	$move($id, 'root_request_outcomes/running', $done ? 'done' : 'failed');
	file_put_contents("$root/root_request_outcomes/" . ($done ? 'done' : 'failed') . "/$id.exit", $done ? "0\n" : "1\n");
	return array($done, $out . $err);
};
$admin = make_user('theme_removal', 10);
$viewer = make_user('theme_removal_viewer', 8);
// The Themes page, and the fixture's row of it ('' when it is not listed).
$page = function (array $request = array()) use ($in_child, $admin, $NAME) {
	list($html, , $err) = harness_page_in_child('', $request + array('uri' => '/admin/admin_themes', 'user' => $admin->key, 'level' => 10,
		'code' => $in_child . 'require(PathHelper::getIncludePath("adm/admin_themes.php"));'));
	preg_match('~<tr><td><strong>Removal fixture</strong>.*?</tr>~s', $html, $m);
	return array($m[0] ?? '', $html, $err);
};

harness_remove_tree($dir);
if ($row()) { $row()->permanent_delete(); }
harness_defer(function () use ($dir, $row, $set, $slots, $NAME) {
	foreach ($slots as $setting => $value) {
		if ((string)get_setting_raw($setting) !== $value) { $set($setting, $value); }
	}
	harness_remove_tree($dir);
	if ($row()) { $row()->permanent_delete(); }
	ThemeHelper::forget($NAME);
	RootState::$override = null;
});

// ---------------------------------------------------------------------------
section('What the site uses is refused when it is asked');

$write();
$manager->sync();
check($row() && $row()->get('thm_status') === 'installed' && $row()->is_style(), 'the fixture registers, installed');

$r = $row(); $r->set('thm_is_system', true); $r->save();
$said = $throws(function () use ($manager, $NAME) { $manager->deleteTheme($NAME); });
check(strpos($said, 'Cannot delete system theme') === 0, 'a system theme', $said);
$r = $row(); $r->set('thm_is_system', false); $r->save();

$write(array('is_system' => true));
$said = $throws(function () use ($manager, $NAME) { $manager->deleteTheme($NAME); });
check(strpos($said, 'is_system in its manifest') !== false, 'one only its manifest calls a system theme', $said);
$write();

$set('theme_template', $NAME);
$said = $throws(function () use ($manager, $NAME) { $manager->deleteTheme($NAME); });
check(strpos($said, 'Cannot delete active theme') === 0, 'the active theme', $said);
$set('theme_template', $slots['theme_template']);

$set('theme_look', $NAME);
$said = $throws(function () use ($manager, $NAME) { $manager->deleteTheme($NAME); });
check(strpos($said, 'while it is the applied look') !== false, 'the applied look', $said);
$set('theme_look', '');

check($queued() === array() && $row()->get('thm_status') === 'installed' && is_file($dir . '/theme.json'),
	'none of them queued a request or touched the theme');

// ---------------------------------------------------------------------------
section('Permanently Delete asks root, and the theme waits');

list(, $html, $err) = $page(array('post' => array('action' => 'delete', 'theme_name' => $NAME)));
check(strpos($html, 'is being deleted. The host removes its files within a few minutes.') !== false,
	'the page says the theme is being deleted', substr($err, 0, 400));
$ids = $queued();
check(count($ids) === 1, 'one request is queued', implode(',', $ids));
$id = $ids[0] ?? '';
$body = json_decode((string)@file_get_contents("$root/root_requests/$id.json"), true);
check(($body['kind'] ?? '') === 'remove_theme' && ($body['args'] ?? null) === array('name' => $NAME)
	&& ($body['requested_by'] ?? 0) === (int)$admin->key, 'it carries the name and who asked, nothing else', json_encode($body));
check(strpos($html, 'data-request="' . $id . '"') !== false, 'and the page follows it');
check($row()->is_uninstalled() && $row()->get_remove_request_id() === $id && $row()->removal_pending(), 'the row says deleted and records the request');
check(is_file($dir . '/theme.json'), 'the files are untouched: they are root\'s to remove');
check($manager->deleteTheme($NAME, 1) === $id && $queued() === array($id), 'asked again, it answers the same request');

list($cell) = $page();
check(strpos($cell, 'Files being removed by the host (request queued; <a href="/admin/admin_themes?removal_request=' . $id . '">transcript</a>)') !== false,
	'the list says what it waits for', $cell);
check($cell !== '' && strpos($cell, '<form') === false && strpos($cell, 'Files being removed</span>') !== false, 'and offers no action on it');
list(, $html) = $page(array('get' => array('removal_request' => $id)));
check(strpos($html, 'data-request="' . $id . '"') !== false, 'the transcript link shows the request');
$said = $throws(function () use ($manager, $NAME) { $manager->applyLook($NAME); });
check(strpos($said, 'is being deleted') !== false, 'it cannot be applied as the look', $said);
$said = $throws(function () use ($manager, $NAME) { $manager->activate($NAME); });
check(strpos($said, 'is being deleted') !== false, 'nor activated', $said);
$manager->sync();
check($row() && $row()->is_uninstalled() && $row()->get_remove_request_id() === $id, 'a sync leaves it as it is');

// ---------------------------------------------------------------------------
section('Root checks for itself');

$set('theme_look', $NAME);
list($done, $said) = $carry_out($id);
check(!$done && strpos($said, 'remove_theme refused:') !== false && strpos($said, 'applied look') !== false,
	'a theme applied as the look since it was asked is refused by root', $said);
check(is_file($dir . '/theme.json'), 'with its files untouched');
$set('theme_look', '');
list($cell) = $page();
check(strpos($cell, 'Its files could not be removed (request failed, exit 1; ') !== false && strpos($cell, 'Permanently Delete') !== false,
	'the page says it failed, with the transcript, and offers it again', $cell);

$again = $manager->deleteTheme($NAME, (int)$admin->key);
check($again !== '' && $again !== $id && $queued() === array($again), 'asked again, a new request is queued');
$write(array('is_system' => true));
list($done, $said) = $carry_out($again);
check(!$done && strpos($said, 'is_system in its manifest') !== false && is_dir($dir), 'a manifest that says is_system is refused by root', $said);
$write();
$manager->sync();
check($row()->get('thm_status') === 'installed' && $row()->get_remove_request_id() === '', 'a sync puts a theme root did not remove back to installed');

// A request nobody's deletion stands behind: the queue is the web user's to write.
list($done, $said) = $carry_out(RootRequest::submit('remove_theme', array('name' => $NAME)));
check(!$done && strpos($said, "'installed', not uninstalled") !== false && is_dir($dir), 'a request for a theme nobody deleted is refused', $said);
list($done, $said) = $carry_out(RootRequest::submit('remove_theme', array('name' => '../theme/' . $NAME)));
check(!$done && strpos($said, 'is not a theme name') !== false && is_dir($dir), 'and one that names a path', $said);
list($done, $said) = $carry_out(RootRequest::submit('remove_theme', array('name' => array($NAME))));
check(!$done && strpos($said, "'' is not a theme name") !== false && is_dir($dir), 'and one whose name is no name at all', $said);

// ---------------------------------------------------------------------------
section('A look whose files are missing');

$manager->applyLook($NAME);
harness_remove_tree($dir);
ThemeHelper::forget($NAME);
$manager->sync();
list($cell, $html) = $page();
check($manager->activeLook() === '' && $manager->missingLook() === $NAME && strpos($html, 'zzremovaltheme is chosen, and its files are missing') !== false,
	'the page says which look is chosen and that its files are missing');
check(strpos($cell, 'Missing Files') !== false && strpos($cell, 'value="remove_look"') !== false, 'and offers to remove it', $cell);
check((CoreSettingOptions::looks()[$NAME] ?? '') === $NAME . ' (files missing)', 'the settings page lists it, so a save there keeps it');
$manager->removeLook();
check($manager->missingLook() === '' && $throws(function () use ($manager, $NAME) { $manager->deleteTheme($NAME); }) === '', 'once removed, the theme can be deleted');
$manager->sync();
check($row() === null && !isset(CoreSettingOptions::looks()[$NAME]), 'and nothing of it is left');
$write();
$manager->sync();

// ---------------------------------------------------------------------------
section('The files go, then the row');

$id = $manager->deleteTheme($NAME, (int)$admin->key);
list($done, $said) = $carry_out($id);
check($done && preg_match('~removed theme/' . $NAME . ' \(5 files and directories\)~', $said) === 1 && !file_exists($dir),
	'root removes the directory', $said);
check($row() !== null && $row()->is_uninstalled(), 'and leaves the row to the web side');
check(!in_array($NAME, MarketplaceClient::local_names('theme'), true), 'the marketplace counts it as not installed');
list($cell, $html, $err) = $page(array('user' => $viewer->key, 'level' => 8));
check(strpos($html, 'Installed Themes') !== false && $cell === '', 'the next view of the page shows no such theme, whoever looks', substr($err, 0, 400));
check($row() === null, 'its row is gone');

$write();
$manager->sync();
$id = $manager->deleteTheme($NAME);
$carry_out($id);
$manager->sync();
check($row() === null, 'a sync removes the row too, when nobody opened the page');

// Files put back before anyone looked: an installed theme again, whether root
// keeps the outcome or not.
$write();
$manager->sync();
$id = $manager->deleteTheme($NAME);
$carry_out($id);
$write();
list($kept) = $page();
foreach (glob($root . '/root_request_outcomes/*/*') as $f) { unlink($f); }
list($cell) = $page();
check(RootRequest::status($id)['state'] === 'unknown' && $cell === $kept && strpos($cell, 'removed') === false && strpos($cell, 'Inactive') !== false,
	'one whose files were put back reads as an installed theme, with root\'s outcome or without', $cell);
$manager->sync();
check($row()->get('thm_status') === 'installed' && is_dir($dir), 'and a sync makes it one');

$write();
$manager->sync();
harness_remove_tree($dir);
check($manager->deleteTheme($NAME) === '' && $row() === null && $queued() === array(),
	'a theme whose files were gone before is deleted at once, with nothing asked of root');

// A page theme: a styling one is never named.
$write(array('styles' => null));
$manager->sync();
$r = $row(); $r->set('thm_trust', 'unsigned'); $r->save();
$named = function () use ($NAME) { return strpos((string)VaultHealth::checkUnsignedExtensions()['reason'], $NAME) !== false; };
check($named(), 'the vault health row names an unsigned theme whose files are here');
harness_remove_tree($dir);
check($row() !== null && !$named(), 'and not the row of one whose files are gone');

harness_finish();
