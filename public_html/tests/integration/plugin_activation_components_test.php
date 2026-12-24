<?php
/** @joinery-test
 * name: plugin_activation_components
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Switching a plugin on makes the page blocks it ships usable at once: a block
 * type never seen here is made, and one switched off while the plugin's files
 * were away is switched on again, with no themes sync between. A block added
 * to a plugin that is on is registered by Sync with Filesystem. A block the
 * database refuses never keeps a plugin off, stops no other block and no sync
 * (an upgrade syncs the themes, then the plugins and their tables), and Sync
 * says so.
 *
 * The fixture plugin is written under plugins/ for the run and installed on
 * the test database.
 *
 * @version 1.1 - one Sync answers for the new block and the refused one
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/test_plugins.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$name = 'zzblocks';
$type_key = 'zzblocks_widget';
$dir = rtrim(PathHelper::getIncludePath(''), '/') . '/plugins/' . $name;
$db = DbConnector::get_instance()->get_db_link();
$clean = function () use ($dir, $db, $name, $type_key) {
	if (is_dir($dir)) {
		foreach (tree_walk($dir, RecursiveIteratorIterator::CHILD_FIRST) as $p) {
			$p->isDir() ? @rmdir($p->getPathname()) : @unlink($p->getPathname());
		}
		@rmdir($dir);
	}
	foreach (array('pil_plugin_install_ledger' => 'pil_plugin', 'paw_plugin_area_words' => 'paw_plugin', 'plg_plugins' => 'plg_name') as $table => $col) {
		$db->prepare("DELETE FROM $table WHERE $col = ?")->execute(array($name));
	}
	$db->prepare('DELETE FROM com_components WHERE com_type_key IN (?, ?, ?)')->execute(array($type_key, 'zzblocks_second', 'zzblocks_zlast'));
	PluginHelper::forgetActiveSet();
};
$clean();
harness_defer($clean);

@mkdir("$dir/views/components", 0755, true);
file_put_contents("$dir/plugin.json", json_encode(array('name' => 'Page block fixture', 'version' => '1.0.0',
	'description' => 'Harness fixture; safe to delete', 'author' => 'Joinery', 'license' => 'PolyForm-Noncommercial-1.0.0', 'status' => 'experimental')));
copy(PathHelper::getIncludePath('plugins/joinery_blog/LICENSE.md'), "$dir/LICENSE.md");
file_put_contents("$dir/views/components/$type_key.json", json_encode(array('title' => 'HarnessTest widget', 'config_schema' => array('fields' => array()))));
file_put_contents("$dir/views/components/$type_key.php", '<p>widget</p>');

$manager = PluginManager::getInstance();

section('A plugin switched on for the first time');
$manager->install($name);
$manager->activate($name);
$type = Component::GetByColumn('com_type_key', $type_key, true);
check($type && $type->get('com_is_active') && !$type->get('com_delete_time'), 'its block type is there and on');
check($type && $type->get('com_requires_plugin') === $name, 'and needs its plugin', $type ? (string)$type->get('com_requires_plugin') : '');

section('A block type switched off while the plugin was away');
$manager->deactivate($name);
$type->set('com_is_active', false);
$type->save();
$manager->activate($name);
$type = Component::GetByColumn('com_type_key', $type_key, true);
check($type && $type->get('com_is_active'), 'is on again once the plugin is');

section('A block the database refuses');
$manager->deactivate($name);
$too_long = array('title' => 'HarnessTest widget', 'category' => str_repeat('c', 80), 'config_schema' => array('fields' => array()));
file_put_contents("$dir/views/components/$type_key.json", json_encode($too_long));
$db->prepare('DELETE FROM com_components WHERE com_type_key IN (?, ?)')->execute(array($type_key, 'zzblocks_zlast'));
file_put_contents("$dir/views/components/zzblocks_zlast.json", json_encode(array('title' => 'HarnessTest last', 'config_schema' => array('fields' => array()))));
file_put_contents("$dir/views/components/zzblocks_zlast.php", '<p>last</p>');
$threw = '';
try { $manager->activate($name); } catch (Throwable $e) { $threw = $e->getMessage(); }
$row = Plugin::GetByColumn('plg_name', $name);
check($threw === '' && $row && (int)$row->get('plg_active') === 1, 'does not keep the plugin off', $threw);
$last = Component::GetByColumn('com_type_key', 'zzblocks_zlast', true);
check($last && $last->get('com_is_active') && !Component::GetByColumn('com_type_key', $type_key, true),
	'nor the good block after it: that one is registered, the refused one is not');
try { $themes = ThemeManager::getInstance()->sync(); } catch (Throwable $e) { $themes = array('threw' => $e->getMessage()); }
check(array_keys($themes['components']['failed'] ?? array()) === array($type_key), 'the themes sync goes on and names it',
	json_encode($themes['threw'] ?? ($themes['components'] ?? null)));
$inside = null;
try {
	$inside = DbConnector::transaction(function () { ThemeManager::getInstance()->syncComponentTypes(); return (int)DbConnector::get_instance()->get_db_link()->query('SELECT 1')->fetchColumn(); });
} catch (Throwable $e) { $inside = $e->getMessage(); }
check($inside === 1, 'and a transaction it runs in stays usable', (string)$inside);

section('A block added by a newer version of a plugin that is on');
file_put_contents("$dir/views/components/zzblocks_second.json", json_encode(array('title' => 'HarnessTest second', 'config_schema' => array('fields' => array()))));
file_put_contents("$dir/views/components/zzblocks_second.php", '<p>second</p>');
$result = $manager->sync();
$second = Component::GetByColumn('com_type_key', 'zzblocks_second', true);
check($second && $second->get('com_is_active'), 'Sync with Filesystem registers it, beside the refused one', json_encode($result['warnings'] ?? array()));
check(strpos(implode(' ', (array)($result['warnings'] ?? array())), 'page blocks not registered') !== false,
	'and says the refused one under what needs attention', json_encode($result['warnings'] ?? array()));

harness_finish();
