<?php
/** @joinery-test
 * name: plugin_files_gone_uninstall
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A plugin that is off and whose folder is gone is uninstalled by sync()
 * (PluginManager::inactivePluginsWithFilesGone() then uninstall()), so a
 * removed plugin never sits on the Plugins page as an error nobody can clear.
 * An active plugin whose folder went is only switched off on that sync.
 *
 * Runs in the test database with made-up plugin rows that have no folder.
 *
 * Run: php tests/unit/plugin_files_gone_uninstall_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$manager = PluginManager::getInstance();
$names = array('zzgoneoff', 'zzgoneon');
foreach ($names as $n) {
	check(!is_dir(PathHelper::getAbsolutePath('plugins/' . $n)), "plugins/$n has no folder");
}

$make = function (string $name, int $active) {
	$old = Plugin::get_by_plugin_name($name);
	if ($old) {
		$old->permanent_delete();
	}
	$p = new Plugin(null);
	$p->set('plg_name', $name);
	$p->set('plg_status', $active ? 'active' : 'inactive');
	$p->set('plg_active', $active);
	$p->set('plg_install_error', 'Missing plugin.json');
	$p->set('plg_metadata', json_encode(array('name' => $name, 'version' => '1.0', 'settings' => array())));
	$p->save();
	return $p;
};

try {
	$make('zzgoneoff', 0);
	$make('zzgoneon', 1);

	section('Which rows sync uninstalls');
	$gone = $manager->inactivePluginsWithFilesGone();
	check(in_array('zzgoneoff', $gone, true), 'a plugin that is off with its folder gone is named');
	check(!in_array('zzgoneon', $gone, true), 'an active one with its folder gone is not (it is switched off first, removed a sync later)');
	foreach ($gone as $n) {
		check(!is_dir(PathHelper::getAbsolutePath('plugins/' . $n)), "every named plugin has no folder ($n)");
	}

	section('Uninstall works with the folder gone');
	$threw = null;
	try {
		$manager->uninstall('zzgoneoff');
	} catch (Throwable $e) {
		$threw = $e->getMessage();
	}
	check($threw === null, 'uninstall does not need plugin.json' . ($threw ? " ($threw)" : ''));
	$after = Plugin::get_by_plugin_name('zzgoneoff');
	check($after && $after->is_uninstalled(), 'the row is the uninstalled record');
	check($after && !$after->get('plg_install_error'), 'and carries no error');
	check(!in_array('zzgoneoff', $manager->inactivePluginsWithFilesGone(), true), 'an uninstalled row is not named again');
} finally {
	foreach ($names as $n) {
		$p = Plugin::get_by_plugin_name($n);
		if ($p) {
			$p->permanent_delete();
		}
	}
}

harness_finish();
