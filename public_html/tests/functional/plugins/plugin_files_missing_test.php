<?php
/** @joinery-test
 * name: plugin_files_missing
 * tier: test-db
 * slow: true
 * env: dev-only
 * needs: [test-db]
 * timeout: 300
 * alone: true
 * covers: [public_html/includes/PluginManager.php, public_html/includes/AbstractExtensionManager.php, public_html/data/plugins_class.php, public_html/adm/admin_plugins.php, public_html/utils/upgrade.php]
 */
/**
 * A plugin whose folder is missing keeps its records, for a folder can be gone
 * because the upgrade source did not answer when a container started:
 *   - one that is on is switched off by sync() and marked, and comes back on
 *     by itself once its files are back, whatever it requires comes first
 *   - one that requires it goes off with it, and comes back with it
 *   - one a person switched off stays off, and its records stay too
 *   - only a row nobody ever installed is uninstalled by sync()
 *   - the Plugins page says what becomes of it, and Uninstall there is what
 *     deletes its records
 *   - a scheduled task an admin had switched off stays off when the plugin
 *     comes back, or is switched on again by a person
 *   - an upgrade downloads it with the rest (extensions_to_download()), and a
 *     theme whose folder is missing too: a site whose active theme is missing
 *     cannot be upgraded without it
 *
 * Runs in the test database with made-up plugins and themes.
 *
 * Run: php tests/functional/plugins/plugin_files_missing_test.php
 *
 * @version 1.1 - one whose files are here and that requires one whose files are gone
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/test_plugins.php');
require_once(__DIR__ . '/../../lib/page.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$queue_dir = (string)RootRequest::$queue_stand_in;

// The second requires the first, and its name sorts before it, so a sync that
// takes the rows by name meets it first.
$BASE = 'zzmissingbase';
$NEEDS = 'zzmissingabove';
$FOUND = 'zzmissingfound';
$NAMES = array($BASE, $NEEDS, $FOUND);
$TABLE = 'zfm_things';
$dir_of = function (string $name): string { return PathHelper::getIncludePath('plugins/' . $name); };

$write = function (string $name) use ($dir_of, $BASE, $NEEDS, $TABLE) {
	$dir = $dir_of($name);
	mkdir($dir . '/data', 0755, true);
	$manifest = array('name' => 'Missing files fixture ' . $name, 'version' => '1.0.0', 'description' => 'Harness fixture; safe to delete', 'receives_upgrades' => true);
	if ($name === $NEEDS) { $manifest['depends'] = array($BASE => '*'); }
	file_put_contents($dir . '/plugin.json', json_encode($manifest));
	if ($name === $BASE) {
		file_put_contents($dir . '/data/zfm_things_class.php', "<?php\nclass ZfmThing extends SystemBase {\n\tpublic static \$prefix = 'zfm';\n\tpublic static \$tablename = '$TABLE';\n"
			. "\tpublic static \$pkey_column = 'zfm_thing_id';\n\tpublic static \$field_specifications = array(\n"
			. "\t\t'zfm_thing_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),\n\t\t'zfm_label' => array('type'=>'varchar(64)'),\n\t);\n}\n"
			. "class MultiZfmThing extends SystemMultiBase {\n\tprotected static \$model_class = 'ZfmThing';\n}\n");
	}
};
$cleanup = function () use ($db, $NAMES, $TABLE, $dir_of, $queue_dir) {
	foreach ($NAMES as $n) { harness_remove_tree($dir_of($n)); }
	$db->exec("DELETE FROM thm_themes WHERE thm_name LIKE 'zzmissing%'");
	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_plugin_name LIKE 'zzmissing%'");
	foreach (glob($queue_dir . '/*.json') ?: array() as $f) {
		$r = json_decode((string)file_get_contents($f), true);
		if (in_array($r['args']['name'] ?? '', $NAMES, true)) { @unlink($f); }
	}
	$db->exec("DROP TABLE IF EXISTS $TABLE CASCADE");
	$db->exec('DROP SEQUENCE IF EXISTS zfm_things_zfm_thing_id_seq CASCADE');
	$db->prepare('DELETE FROM del_deletion_rules WHERE del_target_table = ?')->execute(array($TABLE));
	foreach ($NAMES as $n) {
		foreach (array('pil_plugin_install_ledger' => 'pil_plugin', 'plm_plugin_migrations' => 'plm_plugin_name', 'plv_plugin_versions' => 'plv_plugin_name', 'plg_plugins' => 'plg_name') as $t => $c) {
			$db->prepare("DELETE FROM $t WHERE $c = ?")->execute(array($n));
		}
	}
};
$cleanup();
harness_defer($cleanup);

$row = function (string $name) { return Plugin::get_by_plugin_name($name); };
$on = function (string $name) use ($row) { return (bool)$row($name)->is_active(); };
$records = function () use ($db, $TABLE): int {
	return $db->query("SELECT to_regclass('$TABLE') IS NOT NULL")->fetchColumn() ? (int)$db->query("SELECT COUNT(*) FROM $TABLE")->fetchColumn() : -1;
};
/** One sync; its lines about these fixtures. */
$sync = function () use ($manager): array {
	return array_values(array_filter($manager->sync()['warnings'] ?? array(), function ($line) { return strpos((string)$line, "'zzmissing") !== false; }));
};
$said = function (array $lines, string $name, string $what): bool {
	foreach ($lines as $line) { if (strpos($line, "'$name'") !== false && strpos($line, $what) !== false) { return true; } }
	return false;
};
$admin = make_user('files_missing_admin', 10);
/** The Plugins page's row of a fixture (with no folder it goes by its bare name): its text, the actions it posts, its HTML. */
$shown = function (string $name) use ($admin): array {
	list($html, , $err) = harness_page_in_child('', array('uri' => '/admin/admin_plugins', 'user' => $admin->key, 'level' => 10,
		'code' => 'DbConnector::get_instance()->set_test_mode(); require(PathHelper::getIncludePath("adm/admin_plugins.php"));'));
	foreach (preg_split('~(?=<tr\b)~', $html) as $tr) {
		if (strpos($tr, $name) !== false) {
			preg_match_all('~name="action" value="([a-z_]+)"~', $tr, $m);
			return array(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($tr), ENT_QUOTES)), $m[1], html_entity_decode($tr, ENT_QUOTES));
		}
	}
	return array('(no row) ' . substr($err, 0, 300), array(), '');
};

// The upgrade's own functions, taken out of its script: the script runs when loaded.
$source = (string)file_get_contents(PathHelper::getIncludePath('utils/upgrade.php'));
$code = '';
foreach (array('get_installed_extension_names', 'extensions_with_files_missing', 'extensions_to_download') as $function) {
	$code .= preg_match('/^\tfunction ' . $function . '\(.*?^\t}$/ms', $source, $m) === 1 ? $m[0] . "\n" : '';
}
eval('function upgrade_echo($m) { throw new Exception((string)$m); } ' . $code);
/** What an upgrade downloads of these fixtures from a source that publishes them all: all of it, and what of it is fetched again. */
$downloads = function (string $type) use ($NAMES): array {
	$got = extensions_to_download(PathHelper::getIncludePath($type === 'theme' ? 'theme' : 'plugins'), $type, array_merge($NAMES, array('zzmissinglook')));
	return array($got['names'], $got['missing']);
};
$fetched = function () use ($downloads): array { return $downloads('plugin')[1]; };

// ---------------------------------------------------------------------------
section('A plugin that is on, and its folder goes');

$write($BASE);
$manager->install($BASE, false);
$manager->activate($BASE);
$db->exec("INSERT INTO $TABLE (zfm_label) VALUES ('a person''s record')");
check($on($BASE) && $records() === 1 && $row($BASE)->files_missing_since() === '', 'the fixture is on, with a record');
check($fetched() === array(), 'an upgrade has nothing to fetch again', implode(', ', $fetched()));

harness_remove_tree($dir_of($BASE));
$lines = $sync();
check(!$on($BASE) && $said($lines, $BASE, 'it was switched off'), 'sync switches it off and says so', implode(' | ', $lines));
check($row($BASE)->files_missing_since() !== '', 'and marks its row');
$sync();
$sync();
check($records() === 1 && !$row($BASE)->is_uninstalled(), 'its record is there after two syncs more', (string)$records());
check($downloads('plugin') === array(array($BASE), array($BASE)), 'an upgrade downloads it again', json_encode($downloads('plugin')));
check(extensions_to_download(PathHelper::getIncludePath('plugins'), 'plugin', array('another')) === array('names' => array(), 'missing' => array()), 'but not from a source that does not publish it');
list($text, $actions, $html) = $shown($BASE);
check(strpos($text, 'it comes back on once its files are back') !== false && strpos($text, 'The next upgrade fetches them') !== false,
	'the Plugins page says what becomes of it', $text);
check($actions === array('uninstall') && strpos($html, 'delete its data now') !== false, 'and offers Uninstall, which asks first', implode(', ', $actions));

$write($BASE);
list($text) = $shown($BASE);
check(strpos($text, 'the next sync switches it on again') !== false, 'with the files back it says when', $text);
$lines = $sync();
check($on($BASE) && $said($lines, $BASE, 'switched on again'), 'the next sync switches it on again', implode(' | ', $lines));
check($records() === 1 && $row($BASE)->files_missing_since() === '', 'with its record, and the mark is gone');
check($sync() === array(), 'and the sync after that has nothing to say');

// ---------------------------------------------------------------------------
section('Two of them, one requiring the other');

$write($NEEDS);
$manager->install($NEEDS, false);
$manager->activate($NEEDS);
harness_remove_tree($dir_of($BASE));
harness_remove_tree($dir_of($NEEDS));
$sync();
$lines = $sync();
check(!$on($BASE) && !$on($NEEDS) && $row($BASE)->files_missing_since() !== '' && $row($NEEDS)->files_missing_since() !== '',
	'both are off and marked after two syncs', implode(' | ', $lines));
$write($NEEDS);
$lines = $sync();
check(!$on($NEEDS) && $said($lines, $NEEDS, 'the next sync tries again') && $row($NEEDS)->files_missing_since() !== '',
	'one whose files are back waits for the one it requires, and keeps its mark', implode(' | ', $lines));
$write($BASE);
$lines = $sync();
check($on($BASE) && $on($NEEDS) && $records() === 1, 'one sync brings both back', implode(' | ', $lines));

// ---------------------------------------------------------------------------
section('One whose own files are here, requiring one whose files are gone');

// Its deactivate.php is told who switches it off: true for the system, which puts it back itself.
$told = harness_scratch_dir('plugin_files_missing') . '/told';
file_put_contents($dir_of($NEEDS) . '/deactivate.php', '<?php function ' . $NEEDS . '_deactivate($by_itself = false) { file_put_contents(' . var_export($told, true) . ', var_export($by_itself, true)); }');
harness_remove_tree($dir_of($BASE));
$lines = $sync();
check(!$on($BASE) && !$on($NEEDS) && $said($lines, $NEEDS, "it requires '$BASE', whose files are missing"), 'both go off in one sync, and it says why', implode(' | ', $lines));
check($row($NEEDS)->files_missing_of() === $BASE && $row($BASE)->files_missing_of() === '', 'the one that is here is marked with the one it waits for');
check((string)@file_get_contents($told) === 'true', 'its deactivate.php is told that it comes back by itself', (string)@file_get_contents($told));
$lines = $sync();
check(!$on($NEEDS) && $lines === array(), 'it stays off, and is not tried again, while that one is gone', implode(' | ', $lines));
list($text) = $shown($NEEDS);
check(strpos($text, "It requires $BASE, whose files are missing, so it was switched off. It comes back on with it.") !== false, 'the Plugins page says so', $text);
$write($BASE);
$lines = $sync();
check($on($BASE) && $on($NEEDS) && $row($NEEDS)->files_missing_of() === '' && $records() === 1, 'one sync brings both back', implode(' | ', $lines));

// A theme that needs a plugin keeps a person from switching it off, and not this.
$look = PathHelper::getIncludePath('theme/zzmissinglook');
mkdir($look, 0755);
harness_defer(function () use ($look) { harness_remove_tree($look); });
file_put_contents($look . '/theme.json', json_encode(array('name' => 'zzmissinglook', 'version' => '1.0.0', 'requires_plugins' => array($NEEDS))));
$was = (string)Globalvars::get_instance()->get_setting('theme_template');
harness_set_setting_mem('theme_template', 'zzmissinglook');
$holds = (string)$manager->themeHold($NEEDS);
harness_remove_tree($dir_of($BASE));
$lines = $sync();
check($holds !== '' && !$on($NEEDS) && !$on($BASE), 'a theme that requires it does not hold it on', $holds . ' | ' . implode(' | ', $lines));
harness_set_setting_mem('theme_template', $was);
harness_remove_tree($look);
$write($BASE);
$sync();
unlink($dir_of($NEEDS) . '/deactivate.php');

// ---------------------------------------------------------------------------
section('Its scheduled tasks');

$tasks = array();
foreach (array('ZfmRuns' => true, 'ZfmStopped' => false) as $class => $is_on) {
	$task = new ScheduledTask(NULL);
	foreach (array('sct_name' => $class, 'sct_task_class' => $class, 'sct_plugin_name' => $BASE, 'sct_is_active' => $is_on) as $k => $v) { $task->set($k, $v); }
	$task->save();
	$tasks[$class] = (int)$task->key;
}
$running = function () use ($tasks): array {
	return array_keys(array_filter($tasks, function ($id) { return (bool)(new ScheduledTask($id, TRUE))->get('sct_is_active'); }));
};
check($running() === array('ZfmRuns'), 'one runs, and an admin switched the other off');
harness_remove_tree($dir_of($BASE));
harness_remove_tree($dir_of($NEEDS));
$sync();
check($running() === array(), 'with the plugin off neither runs', implode(', ', $running()));
$write($BASE);
$write($NEEDS);
$sync();
check($on($BASE) && $running() === array('ZfmRuns'), 'when it comes back by itself, only the one that ran runs again', implode(', ', $running()));
$manager->deactivate($NEEDS);
$manager->deactivate($BASE);
$manager->deactivate($BASE);
$manager->activate($BASE);
check($running() === array('ZfmRuns'), 'the same when a person switches it off, twice even, and on', implode(', ', $running()));
$manager->activate($BASE);
check($running() === array('ZfmRuns'), 'and when Activate is sent twice', implode(', ', $running()));
$manager->deactivate($BASE);
$manager->install($BASE, false);
$manager->activate($BASE);
check($running() === array('ZfmRuns'), 'and when its package is installed again while it is off', implode(', ', $running()));
harness_remove_tree($dir_of($BASE));
$sync();
$write($BASE);
$manager->install($BASE, false);
$lines = $sync();
check($on($BASE) && $running() === array('ZfmRuns'), 'files put back by installing its package: the next sync switches it on, with the one that ran',
	implode(' | ', $lines) . ' ' . implode(', ', $running()));
$manager->deactivate($BASE);
$meta = json_decode((string)$row($BASE)->get('plg_metadata'), true);
unset($meta['_suspended_tasks']);
Plugin::updateColumns((int)$row($BASE)->key, array('plg_metadata' => json_encode($meta)));
$manager->deactivate($BASE);
$manager->activate($BASE);
check(count($running()) === 2, 'one switched off before that was noted, and Deactivate sent once more: all of them run', implode(', ', $running()));
$manager->activate($NEEDS);

// ---------------------------------------------------------------------------
section('A plugin a person switched off');

$manager->deactivate($NEEDS);
harness_remove_tree($dir_of($NEEDS));
$manager->deactivate($BASE);
harness_remove_tree($dir_of($BASE));
$sync();
$lines = $sync();
check($records() === 1 && !$row($BASE)->is_uninstalled() && $row($BASE)->files_missing_since() === '', 'keeps its record too, and is not marked', implode(' | ', $lines));
list($text, $actions) = $shown($BASE);
check(strpos($text, 'Its records are kept.') !== false && strpos($text, 'comes back on') === false && $actions === array('uninstall'), 'the page says so and offers Uninstall', $text);
$write($BASE);
$sync();
check(!$on($BASE) && $records() === 1, 'and with its files back it stays off');

// ---------------------------------------------------------------------------
section('What a person asks for is done');

$manager->activate($BASE);
harness_remove_tree($dir_of($BASE));
$sync();
check($row($BASE)->files_missing_since() !== '', 'one that was on is marked');
$manager->uninstall($BASE);
check($row($BASE)->is_uninstalled() && $records() === -1, 'uninstalled by a person with its folder gone: its table goes');
check($row($BASE)->files_missing_since() === '' && !in_array($BASE, $fetched(), true), 'the mark is gone, and an upgrade does not fetch it');
$write($BASE);
$sync();
check(!$on($BASE) && $row($BASE)->is_uninstalled(), 'files put back later switch nothing on');
harness_remove_tree($dir_of($BASE));

// ---------------------------------------------------------------------------
section('A row nobody ever installed, and a local fork');

$write($FOUND);
$sync();
check($row($FOUND) && !$row($FOUND)->is_uninstalled(), 'a sync makes a row for a folder it finds');
harness_remove_tree($dir_of($FOUND));
$gone = $manager->pluginsWithFilesGone();
check(in_array($FOUND, $gone['found'], true) && !in_array($NEEDS, array_merge($gone['found'], $gone['on']), true), 'with the folder gone it is one to clear; one that was installed is not');
$sync();
check($row($FOUND)->is_uninstalled(), 'and sync clears it, for it holds nothing');
check(in_array($NEEDS, $fetched(), true), 'an upgrade fetches the installed one that is off');
Plugin::updateColumns((int)$row($NEEDS)->key, array('plg_receives_upgrades' => false));
check(!in_array($NEEDS, $fetched(), true), 'but no local fork');
list($text) = $shown($NEEDS);
check(strpos($text, 'put them back by hand') !== false, 'and the page says that', $text);

// ---------------------------------------------------------------------------
section('A theme whose folder is missing');

$theme = new Theme(NULL);
foreach (array('thm_name' => 'zzmissinglook', 'thm_display_name' => 'Missing files fixture', 'thm_status' => 'active', 'thm_receives_upgrades' => true) as $k => $v) { $theme->set($k, $v); }
$theme->save();
check($downloads('theme') === array(array('zzmissinglook'), array('zzmissinglook')), 'an upgrade downloads it', json_encode($downloads('theme')));
Theme::updateColumns((int)$theme->key, array('thm_receives_upgrades' => false));
check($downloads('theme') === array(array(), array()), 'but no local fork');

$active = (string)Globalvars::get_instance()->get_setting('theme_template');
check($active === '' || in_array($active, extensions_to_download(PathHelper::getIncludePath('theme'), 'theme', array($active))['names'], true), 'a theme that is here is downloaded as ever');
preg_match_all('/\$(theme|plugin)s_to_download\s*=\s*\$(theme|plugin)_choice\[\'names\'\];/', $source, $m);
check($m[1] === array('theme', 'plugin') && $m[2] === $m[1], 'and that list is what the upgrade downloads');

harness_finish();
