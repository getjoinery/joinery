<?php
/** @joinery-test
 * name: stale_flag_clears
 * tier: test-db
 * env: any
 * needs: []
 * covers: [public_html/includes/AbstractExtensionManager.php, public_html/includes/PluginManager.php, public_html/includes/ThemeManager.php]
 */
/**
 * A plugin or theme flagged stale (its source stopped listing it) that the
 * source lists again goes back to the status its own switch says: a plugin to
 * active or inactive, a theme to active or installed. One the source still
 * does not list stays stale, and a sync with an empty list clears nothing.
 *
 * Run: php tests/run.php test-db --filter=stale_flag_clears
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/test_plugins.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
$db = DbConnector::get_instance()->get_db_link();
$clear = function ($manager, array $names): int {
	$m = new ReflectionMethod($manager, 'clearStaleAdvertised');
	return (int)$m->invoke($manager, $names);
};
$status = function (string $table, string $prefix, string $name) use ($db): string {
	$q = $db->prepare("SELECT {$prefix}_status FROM {$table} WHERE {$prefix}_name = ?");
	$q->execute(array($name));
	return (string)$q->fetchColumn();
};

try {
	section('Plugins');
	$names = array();
	foreach (array('on' => 1, 'off' => 0, 'gone' => 1) as $tag => $active) {
		$p = new Plugin(NULL);
		$p->set('plg_name', 'hts_' . $tag . '_' . $suffix);
		$p->set('plg_active', $active);
		$p->set('plg_status', 'stale');
		$p->save();
		harness_register_model('Plugin', (int)$p->key);
		$names[$tag] = 'hts_' . $tag . '_' . $suffix;
	}
	$pm = PluginManager::getInstance();
	check($clear($pm, array()) === 0 && $status('plg_plugins', 'plg', $names['on']) === 'stale', 'an empty list clears nothing');
	check($clear($pm, array($names['on'], $names['off'])) === 2, 'the two the source lists again are cleared');
	check($status('plg_plugins', 'plg', $names['on']) === 'active', 'a switched-on plugin goes back to active');
	check($status('plg_plugins', 'plg', $names['off']) === 'inactive', 'a switched-off plugin goes back to inactive');
	check($status('plg_plugins', 'plg', $names['gone']) === 'stale', 'one the source still does not list stays stale');

	section('Themes');
	$tnames = array();
	foreach (array('on' => true, 'off' => false) as $tag => $active) {
		$t = new Theme(NULL);
		$t->set('thm_name', 'hts_' . $tag . '_' . $suffix);
		$t->set('thm_is_active', $active);
		$t->set('thm_status', 'stale');
		$t->save();
		harness_register_model('Theme', (int)$t->key);
		$tnames[$tag] = 'hts_' . $tag . '_' . $suffix;
	}
	$tm = ThemeManager::getInstance();
	check($clear($tm, array_values($tnames)) === 2, 'both themes the source lists again are cleared');
	check($status('thm_themes', 'thm', $tnames['on']) === 'active', 'the active theme goes back to active');
	check($status('thm_themes', 'thm', $tnames['off']) === 'installed', 'any other theme goes back to installed, a theme\'s own word');
} catch (Throwable $e) {
	check(false, 'uncaught exception', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
